<?php
namespace App\Models;

use App\Core\Model;
use PDO;

class Account extends Model
{
    protected string $table = 'accounts';

    public function forUser(int $userId, bool $activeOnly = false): array
    {
        $sql = 'SELECT * FROM accounts WHERE user_id = :user_id';
        if ($activeOnly) $sql .= " AND status = 'active'";
        $sql .= " ORDER BY parent_id IS NOT NULL, status = 'active' DESC, name ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['user_id' => $userId]);
        $contas = $stmt->fetchAll();

        $nomes = [];
        foreach ($contas as $conta) {
            $nomes[(int) $conta->id] = (string) $conta->name;
        }
        foreach ($contas as $conta) {
            $pai = (int) ($conta->parent_id ?? 0);
            $conta->display_name = $pai > 0 && isset($nomes[$pai]) ? '↳ ' . $conta->name : (string) $conta->name;
            $conta->parent_name  = $pai > 0 ? ($nomes[$pai] ?? null) : null;
        }

        return $contas;
    }

    /**
     * Contas organizadas em grupos: conta principal, modalidades vinculadas
     * e total consolidado. Conta cujo pai nao existe (ou e de outro usuario)
     * e tratada como principal.
     *
     * @return array<int,array{account:object,children:array<int,object>,total:float}>
     */
    public function groupedForUser(int $userId): array
    {
        $contas = $this->forUser($userId);
        $porId = [];
        foreach ($contas as $conta) {
            $porId[(int) $conta->id] = $conta;
        }

        $grupos = [];
        foreach ($contas as $conta) {
            $pai = (int) ($conta->parent_id ?? 0);
            if ($pai > 0 && isset($porId[$pai]) && (int) $porId[$pai]->parent_id === 0) {
                continue; // entra no grupo do pai
            }
            $grupos[(int) $conta->id] = [
                'account'  => $conta,
                'children' => [],
                'total'    => (float) $conta->current_balance,
            ];
        }

        foreach ($contas as $conta) {
            $pai = (int) ($conta->parent_id ?? 0);
            if ($pai > 0 && isset($grupos[$pai])) {
                $grupos[$pai]['children'][] = $conta;
                $grupos[$pai]['total'] += (float) $conta->current_balance;
            }
        }

        foreach ($grupos as &$grupo) {
            usort($grupo['children'], static fn(object $a, object $b): int => strcasecmp((string) $a->name, (string) $b->name));
        }
        unset($grupo);

        return array_values($grupos);
    }

    public function findForUser(int $id, int $userId): ?object
    {
        $stmt = $this->pdo->prepare('SELECT * FROM accounts WHERE id = :id AND user_id = :user_id LIMIT 1');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $account = $stmt->fetch();
        return $account ?: null;
    }

    /** Contas que podem receber modalidades (principais, sem pai). */
    public function primaryForUser(int $userId, bool $activeOnly = false): array
    {
        $sql = 'SELECT * FROM accounts WHERE user_id = :user_id AND parent_id IS NULL';
        if ($activeOnly) $sql .= " AND status = 'active'";
        $sql .= ' ORDER BY name ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['user_id' => $userId]);
        return $stmt->fetchAll();
    }

    /** Modalidades vinculadas a uma conta principal. */
    public function childrenOf(int $parentId, int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM accounts WHERE parent_id = :parent AND user_id = :user_id ORDER BY name ASC');
        $stmt->execute(['parent' => $parentId, 'user_id' => $userId]);
        return $stmt->fetchAll();
    }

    /** Quantas modalidades estao vinculadas (0 = pode excluir sem ressalva). */
    public function countChildren(int $id, int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM accounts WHERE parent_id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    public function create(int $userId, array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO accounts
                (user_id, parent_id, name, bank_name, bank_code, account_type, agency, account_number,
                 investment_type_id, investment_rate, investment_rate_period,
                 initial_balance, current_balance, initial_date, status, notes)
             VALUES (:user_id, :parent_id, :name, :bank_name, :bank_code, :account_type, :agency, :account_number,
                     :investment_type_id, :investment_rate, :investment_rate_period,
                     :initial_balance, :current_balance, :initial_date, :status, :notes)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'parent_id' => $data['parent_id'] ?? null,
            'name' => $data['name'],
            'bank_name' => $data['bank_name'],
            'bank_code' => $data['bank_code'] ?? null,
            'account_type' => $data['account_type'],
            'agency' => $data['agency'],
            'account_number' => $data['account_number'],
            'investment_type_id' => $data['investment_type_id'] ?? null,
            'investment_rate' => $data['investment_rate'] ?? null,
            'investment_rate_period' => $data['investment_rate_period'] ?? 'annual',
            'initial_balance' => $data['initial_balance'],
            'current_balance' => $data['initial_balance'],
            'initial_date' => $data['initial_date'],
            'status' => $data['status'],
            'notes' => $data['notes'],
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function update(int $id, int $userId, array $data): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE accounts SET parent_id = :parent_id, name = :name, bank_name = :bank_name, bank_code = :bank_code, account_type = :account_type,
                agency = :agency, account_number = :account_number,
                investment_type_id = :investment_type_id, investment_rate = :investment_rate,
                investment_rate_period = :investment_rate_period,
                status = :status, notes = :notes
             WHERE id = :id AND user_id = :user_id'
        );
        return $stmt->execute([
            'id' => $id,
            'user_id' => $userId,
            'parent_id' => $data['parent_id'] ?? null,
            'name' => $data['name'],
            'bank_name' => $data['bank_name'],
            'bank_code' => $data['bank_code'] ?? null,
            'account_type' => $data['account_type'],
            'agency' => $data['agency'],
            'account_number' => $data['account_number'],
            'investment_type_id' => $data['investment_type_id'] ?? null,
            'investment_rate' => $data['investment_rate'] ?? null,
            'investment_rate_period' => $data['investment_rate_period'] ?? 'annual',
            'status' => $data['status'],
            'notes' => $data['notes'],
        ]);
    }

    public function setBalance(int $id, int $userId, float $balance): void
    {
        $stmt = $this->pdo->prepare('UPDATE accounts SET current_balance = :balance WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['balance' => number_format($balance, 2, '.', ''), 'id' => $id, 'user_id' => $userId]);
    }

    public function totalBalance(int $userId): float
    {
        $stmt = $this->pdo->prepare("SELECT COALESCE(SUM(current_balance), 0) FROM accounts WHERE user_id = :user_id AND status = 'active'");
        $stmt->execute(['user_id' => $userId]);
        return (float) $stmt->fetchColumn();
    }

    public function balanceForUpdate(int $id, int $userId): ?float
    {
        $stmt = $this->pdo->prepare('SELECT current_balance FROM accounts WHERE id = :id AND user_id = :user_id FOR UPDATE');
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (float) $value;
    }

    public function delete(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM accounts WHERE id = :id AND user_id = :user_id');
        return $stmt->execute(['id' => $id, 'user_id' => $userId]);
    }
}
