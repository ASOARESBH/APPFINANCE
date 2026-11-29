<?php
namespace App\Models;

use App\Core\Model;
use App\Services\Documents\TextExtractor;

/**
 * Memoria da importacao em lote (migration 0009).
 *
 * Cada linha importada com categoria e/ou centro de custo vira uma regra
 * "descricao normalizada -> categoria + centro". Na proxima importacao a
 * previa consulta estas regras antes do historico de lancamentos, o que faz
 * o sistema aprender inclusive com descricoes de cartao que mudam de formato
 * ("Uber - NuPay", "EBW*Spotify - NuPay").
 */
class ImportRule extends Model
{
    protected string $table = 'import_rules';

    /** Tamanho maximo do padrao (mesmo limite da coluna). */
    public const PATTERN_MAX = 160;

    /**
     * Normaliza a descricao para virar chave de comparacao: minusculas, sem
     * acento, sem pontuacao repetida e com espacos simples.
     */
    public static function normalizePattern(string $description): string
    {
        $texto = TextExtractor::normalize($description);
        $texto = preg_replace('/[^a-z0-9]+/', ' ', $texto) ?? '';
        $texto = trim(preg_replace('/\s+/', ' ', $texto) ?? '');
        return mb_substr($texto, 0, self::PATTERN_MAX);
    }

    /** Regras do usuario, das mais usadas para as menos usadas. */
    public function forUser(int $userId, ?string $type = null): array
    {
        $sql = 'SELECT * FROM import_rules WHERE user_id = :user_id';
        $params = ['user_id' => $userId];
        if ($type !== null) {
            $sql .= ' AND type = :type';
            $params['type'] = $type;
        }
        $sql .= ' ORDER BY hits DESC, CHAR_LENGTH(pattern) DESC, id DESC LIMIT 1000';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Grava/atualiza a regra aprendida com a linha importada. Sem categoria e
     * sem centro de custo nao ha o que aprender.
     *
     * @return bool true quando a regra e nova (usado no resumo da importacao)
     */
    public function remember(
        int $userId,
        ?int $accountId,
        string $type,
        string $description,
        ?int $categoryId,
        ?int $costCenterId
    ): bool {
        if ($categoryId === null && $costCenterId === null) {
            return false;
        }
        $pattern = self::normalizePattern($description);
        if ($pattern === '') {
            return false;
        }
        $type = $type === 'income' ? 'income' : 'expense';

        $stmt = $this->pdo->prepare(
            'INSERT INTO import_rules (user_id, account_id, type, pattern, category_id, cost_center_id, hits, last_used_at)
             VALUES (:user_id, :account_id, :type, :pattern, :category_id, :cost_center_id, 1, NOW())
             ON DUPLICATE KEY UPDATE
                category_id = VALUES(category_id),
                cost_center_id = VALUES(cost_center_id),
                account_id = VALUES(account_id),
                hits = hits + 1,
                last_used_at = NOW()'
        );
        $stmt->execute([
            'user_id' => $userId,
            'account_id' => $accountId,
            'type' => $type,
            'pattern' => $pattern,
            'category_id' => $categoryId,
            'cost_center_id' => $costCenterId,
        ]);
        // ON DUPLICATE KEY UPDATE devolve 1 no insert e 2 no update.
        return $stmt->rowCount() === 1;
    }

    /**
     * Melhor regra para a descricao informada.
     *
     * Pontuacao: descricao identica vence sempre; em seguida vale a regra cujo
     * texto aparece dentro da descricao (ou vice-versa) e, por ultimo, a que
     * compartilha mais palavras significativas. Empate resolve por `hits`.
     */
    public function bestMatch(int $userId, string $type, string $description): ?object
    {
        $alvo = self::normalizePattern($description);
        if ($alvo === '') {
            return null;
        }

        $melhor = null;
        $melhorNota = 0.0;
        foreach ($this->forUser($userId, $type) as $regra) {
            $padrao = (string) $regra->pattern;
            if ($padrao === '') {
                continue;
            }
            $nota = 0.0;
            if ($padrao === $alvo) {
                $nota = 1000.0;
            } elseif (str_contains($alvo, $padrao) || str_contains($padrao, $alvo)) {
                $nota = 500.0 + min(mb_strlen($padrao), mb_strlen($alvo));
            } else {
                $nota = $this->tokenScore($padrao, $alvo);
            }
            if ($nota <= 0) {
                continue;
            }
            // Desempate: mais usada primeiro, depois padrao mais longo.
            $nota += min(99, (int) $regra->hits) + mb_strlen($padrao) / 1000;
            if ($nota > $melhorNota) {
                $melhorNota = $nota;
                $melhor = $regra;
            }
        }

        return $melhorNota >= 300 ? $melhor : null;
    }

    /**
     * Semelhanca por palavras: exige ao menos duas palavras em comum e que
     * elas cubram 60% do texto mais curto (evita casar "uber" com tudo).
     */
    private function tokenScore(string $padrao, string $alvo): float
    {
        $ignorar = ['de', 'da', 'do', 'das', 'dos', 'para', 'com', 'sem', 'the', 'and', 'ltda', 'me', 'sa', 'e'];
        $palavras = static function (string $texto) use ($ignorar): array {
            $itens = array_filter(
                explode(' ', $texto),
                static fn(string $p): bool => mb_strlen($p) >= 4 && !in_array($p, $ignorar, true)
            );
            return array_values(array_unique($itens));
        };

        $a = $palavras($padrao);
        $b = $palavras($alvo);
        if (count($a) < 2 || count($b) < 2) {
            return 0.0;
        }
        $comuns = array_intersect($a, $b);
        if (count($comuns) < 2) {
            return 0.0;
        }
        $cobertura = count($comuns) / min(count($a), count($b));
        if ($cobertura < 0.6) {
            return 0.0;
        }
        return 200.0 + $cobertura * 50;
    }

    /** Quantas regras o usuario ja tem (usado nos textos da tela). */
    public function countForUser(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM import_rules WHERE user_id = :user_id');
        $stmt->execute(['user_id' => $userId]);
        return (int) $stmt->fetchColumn();
    }
}
