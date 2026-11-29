<?php
namespace App\Core;

use PDO;
use Throwable;

/**
 * Aplica as migrations pendentes direto pelo PHP, sem phpMyAdmin.
 *
 * Existe para acabar com o vaivem "subi os arquivos, agora preciso importar
 * o SQL". Quando o codigo novo encontra o banco antigo, o ErrorHandler chama
 * autoApply(): as migrations pendentes sao executadas e a pagina e recarregada
 * ja com a estrutura certa. O /_atualizar.php usa o mesmo motor no botao
 * manual e para baixar o SQL pendente.
 *
 * Regras de seguranca:
 *  - so roda se AUTO_MIGRATE nao estiver desligado no .env;
 *  - usa GET_LOCK do MySQL, entao dois acessos simultaneos nao aplicam duas vezes;
 *  - respeita um intervalo minimo (COOLDOWN) depois de uma tentativa que falhou,
 *    para nao repetir erro a cada visita;
 *  - os arquivos sao idempotentes: aplicar de novo nao altera dados.
 */
class Migrator
{
    /** Nome do lock cooperativo no MySQL. */
    private const LOCK_NAME = 'somase_migrate';
    /** Segundos de espera entre duas tentativas que falharam. */
    private const COOLDOWN = 60;
    /** Segundos de espera pelo lock de outro processo. */
    private const LOCK_TIMEOUT = 10;
    /** Erros de SQL que significam "isso ja existe", tratados como sucesso. */
    private const ERROS_TOLERADOS = '/duplicate column|duplicate key name|already exists|duplicate entry|check that column\/key exists|unknown column .* in .*default/i';

    /** Atualizacao automatica ligada? (AUTO_MIGRATE=false desliga) */
    public static function enabled(): bool
    {
        $valor = strtolower(trim((string) ($_ENV['AUTO_MIGRATE'] ?? 'true')));
        return !in_array($valor, ['false', '0', 'off', 'nao', 'não', 'no'], true);
    }

    /** Caminho do arquivo que guarda a ultima tentativa. */
    private static function markerPath(): string
    {
        return STORAGE_PATH . '/cache/auto-migrate.json';
    }

    /** Ultima tentativa automatica registrada (ou null). */
    public static function lastRun(): ?array
    {
        $arquivo = self::markerPath();
        if (!is_file($arquivo)) {
            return null;
        }
        $dados = json_decode((string) @file_get_contents($arquivo), true);
        return is_array($dados) ? $dados : null;
    }

    /** Grava o resultado da tentativa para o painel e para o cooldown. */
    private static function saveMarker(array $dados): void
    {
        $pasta = dirname(self::markerPath());
        if (!is_dir($pasta)) {
            @mkdir($pasta, 0775, true);
        }
        $dados['ts'] = time();
        $dados['quando'] = date('Y-m-d H:i:s');
        @file_put_contents(
            self::markerPath(),
            json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            LOCK_EX
        );
    }

    /**
     * Executa um arquivo .sql comando por comando.
     *
     * @return array{applied:int,skipped:int,errors:array<int,string>}
     */
    public static function applyFile(string $arquivo, ?PDO $pdo = null): array
    {
        $caminho = BASE_PATH . '/database/migrations/' . $arquivo;
        if (!is_file($caminho)) {
            return ['applied' => 0, 'skipped' => 0, 'errors' => ['arquivo não encontrado: ' . $arquivo]];
        }
        if ($pdo === null) {
            $pdo = Database::getInstance();
        }

        $sql = (string) file_get_contents($caminho);
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        $sql = preg_replace('/^\s*#.*$/m', '', $sql) ?? $sql;
        $sql = preg_replace('#/\*.*?\*/#s', '', $sql) ?? $sql;

        $aplicados = 0;
        $ignorados = 0;
        $erros = [];
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            if ($stmt === '' || strtoupper($stmt) === 'DO 0') {
                continue;
            }
            try {
                $pdo->exec($stmt);
                $aplicados++;
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                if (preg_match(self::ERROS_TOLERADOS, $msg)) {
                    $ignorados++;
                    continue;
                }
                $erros[] = mb_substr($msg, 0, 320);
            }
        }
        return ['applied' => $aplicados, 'skipped' => $ignorados, 'errors' => $erros];
    }

    /**
     * Aplica todas as migrations pendentes, na ordem.
     *
     * @return array{files:array<int,string>,applied:int,skipped:int,errors:array<int,string>,remaining:array<int,string>,ok:bool}
     */
    public static function applyPending(string $origem = 'manual'): array
    {
        $pendentes = Schema::pendingFiles();
        $resultado = [
            'files' => [], 'applied' => 0, 'skipped' => 0,
            'errors' => [], 'remaining' => $pendentes, 'ok' => $pendentes === [],
        ];
        if ($pendentes === []) {
            return $resultado;
        }

        $pdo = Database::getInstance();
        foreach ($pendentes as $arquivo) {
            $r = self::applyFile($arquivo, $pdo);
            $resultado['files'][] = $arquivo;
            $resultado['applied'] += $r['applied'];
            $resultado['skipped'] += $r['skipped'];
            foreach ($r['errors'] as $erro) {
                $resultado['errors'][] = $arquivo . ': ' . $erro;
            }
            Logger::info('migration.aplicada', [
                'origem' => $origem, 'arquivo' => $arquivo,
                'aplicados' => $r['applied'], 'ignorados' => $r['skipped'],
                'erros' => $r['errors'],
            ]);
        }

        Schema::reset();
        $resultado['remaining'] = Schema::pendingFiles();
        $resultado['ok'] = $resultado['remaining'] === [];
        // Mantem o cache de entrada coerente: se ficou tudo aplicado, as
        // proximas visitas nem consultam o information_schema.
        Schema::markBootCache($resultado['ok']);
        Logger::info($resultado['ok'] ? 'migration.concluida' : 'migration.incompleta', [
            'origem' => $origem, 'arquivos' => $resultado['files'],
            'restantes' => $resultado['remaining'], 'erros' => count($resultado['errors']),
        ]);
        return $resultado;
    }

    /**
     * Caminho automatico: chamado quando o codigo novo encontra banco antigo.
     *
     * @return array{status:string,aplicou:bool,resultado:array<string,mixed>|null}
     */
    public static function autoApply(string $origem = 'requisicao'): array
    {
        $pendentes = Schema::pendingFiles();
        if ($pendentes === []) {
            return ['status' => 'atualizado', 'aplicou' => false, 'resultado' => null];
        }
        if (!self::enabled()) {
            return ['status' => 'desativado', 'aplicou' => false, 'resultado' => null];
        }

        $ultimo = self::lastRun();
        if ($ultimo !== null && ($ultimo['ok'] ?? true) === false
            && (time() - (int) ($ultimo['ts'] ?? 0)) < self::COOLDOWN) {
            return ['status' => 'aguardando', 'aplicou' => false, 'resultado' => null];
        }

        $pdo = Database::getInstance();
        $lock = 0;
        try {
            $lock = (int) $pdo->query("SELECT GET_LOCK('" . self::LOCK_NAME . "', " . self::LOCK_TIMEOUT . ')')->fetchColumn();
        } catch (Throwable $e) {
            Logger::warning('migration.lock_falhou', ['erro' => $e->getMessage()]);
        }
        if ($lock !== 1) {
            return ['status' => 'ocupado', 'aplicou' => false, 'resultado' => null];
        }

        try {
            $resultado = self::applyPending($origem);
        } catch (Throwable $e) {
            Logger::error('migration.falhou', ['origem' => $origem, 'erro' => $e->getMessage()]);
            self::saveMarker(['ok' => false, 'origem' => $origem, 'erros' => [$e->getMessage()]]);
            return ['status' => 'erro', 'aplicou' => false, 'resultado' => null];
        } finally {
            try {
                $pdo->query("SELECT RELEASE_LOCK('" . self::LOCK_NAME . "')");
            } catch (Throwable $e) {
                // sem problema: o lock cai quando a conexao fecha
            }
        }

        self::saveMarker([
            'ok'      => $resultado['ok'],
            'origem'  => $origem,
            'arquivos' => $resultado['files'],
            'aplicados' => $resultado['applied'],
            'erros'   => $resultado['errors'],
        ]);

        return [
            'status'    => $resultado['ok'] ? 'aplicado' : 'parcial',
            'aplicou'   => $resultado['files'] !== [],
            'resultado' => $resultado,
        ];
    }

    /**
     * SQL das migrations pendentes, pronto para colar no phpMyAdmin.
     * Vazio quando o banco ja esta atualizado.
     */
    public static function pendingSql(): string
    {
        $pendentes = Schema::pendingFiles();
        if ($pendentes === []) {
            return '';
        }
        $partes = [];
        foreach ($pendentes as $arquivo) {
            $caminho = BASE_PATH . '/database/migrations/' . $arquivo;
            if (!is_file($caminho)) {
                continue;
            }
            $partes[] = "-- ============================================================\n"
                . "-- SOMASE — atualização do banco (" . $arquivo . ")\n"
                . "-- Gerado em " . date('d/m/Y H:i') . "\n"
                . "-- Cole este conteúdo no phpMyAdmin (aba SQL) do banco do sistema.\n"
                . "-- Pode ser executado mais de uma vez: só cria o que falta.\n"
                . "-- ============================================================\n\n"
                . trim((string) file_get_contents($caminho)) . "\n";
        }
        return implode("\n\n", $partes);
    }

    /** Resumo curto para a tela de diagnostico. */
    public static function statusLabel(): string
    {
        $pendentes = Schema::pendingFiles();
        if ($pendentes === []) {
            return 'Banco atualizado';
        }
        if (!self::enabled()) {
            return 'Atualização automática desligada no .env';
        }
        $ultimo = self::lastRun();
        if ($ultimo !== null && ($ultimo['ok'] ?? true) === false) {
            return 'Tentativa automática falhou em ' . ($ultimo['quando'] ?? '?')
                . (($ultimo['erros'] ?? []) !== [] ? ': ' . mb_substr((string) ($ultimo['erros'][0] ?? ''), 0, 160) : '');
        }
        return 'Pendente: ' . implode(', ', $pendentes) . ' (aplicação automática na próxima visita)';
    }
}
