<?php
namespace App\Models;

use App\Core\Model;
use PDO;
use Throwable;

/**
 * Primeiros passos do usuário novo.
 *
 * A ordem importa: sem conta cadastrada não existe lançamento, e sem
 * lançamento não existe saldo. O painel mostra esse roteiro até o usuário
 * concluir (ter conta e lançamento) ou fechar o aviso.
 *
 * A dispensa fica em users.onboarding_dismissed_at (migration 0011), então
 * vale para qualquer navegador — não volta a aparecer a cada login.
 */
class Onboarding extends Model
{
    protected string $table = 'users';

    /**
     * Situação do roteiro para o painel.
     *
     * @return array{show:bool,steps:array<int,array{numero:int,titulo:string,descricao:string,url:string,cta:string,done:bool}>,done:int,total:int}
     */
    public function status(int $userId): array
    {
        $contas = $this->contar('SELECT COUNT(*) FROM accounts WHERE user_id = :u AND status <> :inativo', $userId, ['inativo' => 'inactive']);
        $categorias = $this->contar('SELECT COUNT(*) FROM categories WHERE user_id = :u', $userId);
        $lancamentos = $this->contar('SELECT COUNT(*) FROM transactions WHERE user_id = :u', $userId);
        $dispensado = $this->dispensado($userId);

        $passos = [
            [
                'numero'   => 1,
                'titulo'   => 'Cadastre sua primeira conta',
                'descricao' => 'Banco, carteira, poupança ou cartão de crédito. É de onde o dinheiro entra e sai.',
                'url'      => '/contas/nova',
                'cta'      => 'Cadastrar conta',
                'done'     => $contas > 0,
            ],
            [
                'numero'   => 2,
                'titulo'   => 'Confira as categorias',
                'descricao' => 'As categorias padrão já vêm criadas. Ajuste ou crie as suas para achar tudo depois.',
                'url'      => '/categorias',
                'cta'      => 'Ver categorias',
                'done'     => $categorias > 0,
            ],
            [
                'numero'   => 3,
                'titulo'   => 'Faça o primeiro lançamento',
                'descricao' => 'Com a conta pronta, registre uma receita ou despesa e acompanhe o saldo.',
                'url'      => '/lancamentos/novo',
                'cta'      => 'Novo lançamento',
                'done'     => $lancamentos > 0,
            ],
        ];

        $concluidos = count(array_filter($passos, static fn (array $p): bool => $p['done']));

        return [
            'show'  => !$dispensado && ($contas === 0 || $lancamentos === 0),
            'steps' => $passos,
            'done'  => $concluidos,
            'total' => count($passos),
        ];
    }

    /** Marca o roteiro como visto/fechado pelo usuário. */
    public function dismiss(int $userId): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET onboarding_dismissed_at = NOW() WHERE id = :id');
        $stmt->execute(['id' => $userId]);
    }

    /** Reabre o roteiro (usado pelo botão "ver primeiros passos" no manual). */
    public function reopen(int $userId): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET onboarding_dismissed_at = NULL WHERE id = :id');
        $stmt->execute(['id' => $userId]);
    }

    public function dispensado(int $userId): bool
    {
        try {
            $stmt = $this->pdo->prepare('SELECT onboarding_dismissed_at FROM users WHERE id = :id');
            $stmt->execute(['id' => $userId]);
            return (bool) $stmt->fetchColumn();
        } catch (Throwable $e) {
            // Banco sem a 0011: o roteiro aparece sempre que faltar conta/lançamento.
            return false;
        }
    }

    private function contar(string $sql, int $userId, array $extra = []): int
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(['u' => $userId] + $extra);
            return (int) $stmt->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}
