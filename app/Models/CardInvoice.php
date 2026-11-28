<?php
namespace App\Models;

use App\Core\Model;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Fatura do cartão de crédito: o que está em aberto e o pagamento.
 *
 * Regra de negócio:
 *  - compra no cartão nasce PENDENTE (não movimenta conta bancária);
 *  - a fatura em aberto é a soma das compras ainda não liquidadas
 *    (valor da compra menos o que já foi pago por ela);
 *  - pagar a fatura é uma saída de dinheiro de uma ou mais contas para o
 *    cartão. O valor é rateado entre as compras mais antigas primeiro;
 *  - compra só vira "Paga" quando a soma dos pagamentos fecha o valor dela.
 *    Enquanto faltar, continua pendente (com o quanto já foi pago).
 *
 * Tabelas (migration 0010):
 *  card_invoice_payments        -> um pagamento (data, valor, cartão)
 *  card_invoice_payment_items   -> quanto de cada compra aquele pagamento abateu
 *  card_invoice_payment_sources -> de qual conta saiu cada parte do dinheiro
 */
class CardInvoice extends Model
{
    protected string $table = 'card_invoice_payments';

    /** Tolerância de centavo para considerar uma compra liquidada. */
    private const TOLERANCIA = 0.005;

    /** SQL base das compras em aberto de um cartão. */
    private function openItemsSql(): string
    {
        return "SELECT * FROM (
                    SELECT t.id, t.description, t.amount, t.transaction_date, t.due_date, t.status,
                           t.category_id, t.cost_center_id,
                           c.name AS category_name,
                           COALESCE((SELECT SUM(i.amount) FROM card_invoice_payment_items i WHERE i.transaction_id = t.id), 0) AS settled,
                           t.amount - COALESCE((SELECT SUM(i.amount) FROM card_invoice_payment_items i WHERE i.transaction_id = t.id), 0) AS open_amount
                    FROM transactions t
                    LEFT JOIN categories c ON c.id = t.category_id
                    WHERE t.user_id = :user_id
                      AND t.account_id = :card_id
                      AND t.type = 'expense'
                      AND t.status <> 'cancelled'
                ) AS abertas
                WHERE abertas.open_amount > " . self::TOLERANCIA . "
                ORDER BY abertas.transaction_date ASC, abertas.id ASC";
    }

    /**
     * Compras ainda não liquidadas do cartão (mais antigas primeiro).
     * @return array<int,object>
     */
    public function openItems(int $userId, int $cardId): array
    {
        $stmt = $this->pdo->prepare($this->openItemsSql());
        $stmt->execute(['user_id' => $userId, 'card_id' => $cardId]);
        return $stmt->fetchAll();
    }

    /** Total em aberto de um cartão. */
    public function openTotal(int $userId, int $cardId): float
    {
        $total = 0.0;
        foreach ($this->openItems($userId, $cardId) as $item) {
            $total += (float) $item->open_amount;
        }
        return round($total, 2);
    }

    /**
     * Fatura em aberto por cartão, em uma única consulta.
     * @return array<int,float> account_id => valor em aberto
     */
    public function openByCard(int $userId): array
    {
        $sql = "SELECT t.account_id,
                       SUM(t.amount - COALESCE((SELECT SUM(i.amount) FROM card_invoice_payment_items i WHERE i.transaction_id = t.id), 0)) AS aberto
                FROM transactions t
                JOIN accounts a ON a.id = t.account_id AND a.user_id = t.user_id
                WHERE t.user_id = :user_id
                  AND a.account_type = 'credit_card'
                  AND t.type = 'expense'
                  AND t.status <> 'cancelled'
                GROUP BY t.account_id";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(['user_id' => $userId]);
        } catch (Throwable $e) {
            // Banco ainda sem a 0010: a fatura volta a ser o saldo do cartão.
            return [];
        }
        $mapa = [];
        foreach ($stmt->fetchAll() as $linha) {
            $valor = round((float) $linha->aberto, 2);
            if ($valor > self::TOLERANCIA) {
                $mapa[(int) $linha->account_id] = $valor;
            }
        }
        return $mapa;
    }

    /** Quanto já foi pago de um cartão (histórico completo). */
    public function paidTotal(int $userId, int $cardId): float
    {
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(amount), 0) FROM card_invoice_payments WHERE user_id = :user_id AND card_account_id = :card_id'
        );
        $stmt->execute(['user_id' => $userId, 'card_id' => $cardId]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Histórico de pagamentos do cartão, do mais recente para o mais antigo.
     * @return array<int,object>
     */
    public function history(int $userId, int $cardId, int $limite = 12): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT p.*,
                    (SELECT COUNT(*) FROM card_invoice_payment_items i WHERE i.payment_id = p.id) AS itens,
                    (SELECT GROUP_CONCAT(a.name ORDER BY a.name SEPARATOR ' + ')
                       FROM card_invoice_payment_sources s JOIN accounts a ON a.id = s.account_id
                      WHERE s.payment_id = p.id) AS origens
             FROM card_invoice_payments p
             WHERE p.user_id = :user_id AND p.card_account_id = :card_id
             ORDER BY p.paid_on DESC, p.id DESC
             LIMIT " . max(1, min(50, $limite))
        );
        $stmt->execute(['user_id' => $userId, 'card_id' => $cardId]);
        return $stmt->fetchAll();
    }

    /**
     * Registra o pagamento da fatura.
     *
     * $input:
     *   paid_on       data do pagamento (Y-m-d, padrão hoje)
     *   mode          total | selected | amount
     *   ids           ids das compras quando mode = selected
     *   amount        valor quando mode = amount (parcial livre)
     *   allocations   [account_id => valor] de onde sai o dinheiro
     *   note          observação opcional
     *
     * @return array{payment_id:int,amount:float,items:int,transfers:int,settled:float,remaining:float}
     */
    public function pay(int $userId, int $cardId, array $input): array
    {
        $contas = new Account();
        $cartao = $contas->findForUser($cardId, $userId);
        if (!$cartao) {
            throw new InvalidArgumentException('Cartão não encontrado.');
        }
        if (($cartao->account_type ?? '') !== 'credit_card') {
            throw new InvalidArgumentException('A conta escolhida não é um cartão de crédito.');
        }

        $paidOn = $this->data($input['paid_on'] ?? null);
        $mode = (string) ($input['mode'] ?? 'total');
        if (!in_array($mode, ['total', 'selected', 'amount'], true)) {
            $mode = 'total';
        }

        // 1) Quais compras entram neste pagamento
        $abertas = $this->openItems($userId, $cardId);
        if ($abertas === []) {
            throw new InvalidArgumentException('Este cartão não tem fatura em aberto.');
        }
        $porId = [];
        foreach ($abertas as $item) {
            $porId[(int) $item->id] = $item;
        }
        $selecionadas = [];
        if ($mode === 'selected') {
            $ids = array_filter(array_map('intval', (array) ($input['ids'] ?? [])));
            if ($ids === []) {
                throw new InvalidArgumentException('Selecione pelo menos uma compra da fatura.');
            }
            foreach ($ids as $id) {
                if (!isset($porId[$id])) {
                    throw new InvalidArgumentException('Uma das compras selecionadas não está em aberto neste cartão.');
                }
                $selecionadas[$id] = $porId[$id];
            }
        } else {
            $selecionadas = $porId;
        }

        $disponivel = 0.0;
        foreach ($selecionadas as $item) {
            $disponivel += (float) $item->open_amount;
        }
        $disponivel = round($disponivel, 2);

        // 2) Quanto será pago
        if ($mode === 'amount') {
            $valor = round($this->valor($input['amount'] ?? null, 'Valor do pagamento'), 2);
            if ($valor <= 0) {
                throw new InvalidArgumentException('Informe um valor maior que zero.');
            }
            if ($valor > $disponivel + self::TOLERANCIA) {
                throw new InvalidArgumentException('O valor é maior que a fatura em aberto (R$ ' . number_format($disponivel, 2, ',', '.') . ').');
            }
        } else {
            $valor = $disponivel;
        }

        // 3) De onde sai o dinheiro (rateio entre contas)
        $rateio = [];
        $alocacoes = (array) ($input['allocations'] ?? []);
        foreach ($alocacoes as $accountId => $valorConta) {
            $accountId = (int) $accountId;
            if ($accountId <= 0) {
                continue;
            }
            $parte = round($this->valor($valorConta, 'Valor por conta', true), 2);
            if ($parte <= 0) {
                continue;
            }
            if ($accountId === $cardId) {
                throw new InvalidArgumentException('O cartão não pode ser a conta de origem do pagamento.');
            }
            $origem = $contas->findForUser($accountId, $userId);
            if (!$origem) {
                throw new InvalidArgumentException('Conta de origem inválida.');
            }
            if (($origem->account_type ?? '') === 'credit_card') {
                throw new InvalidArgumentException('Use uma conta bancária para pagar a fatura — cartão não paga cartão.');
            }
            if (isset($rateio[$accountId])) {
                $rateio[$accountId] += $parte;
            } else {
                $rateio[$accountId] = $parte;
            }
        }
        if ($rateio === []) {
            throw new InvalidArgumentException('Informe de qual conta sai o pagamento.');
        }
        $somaRateio = round(array_sum($rateio), 2);
        if (abs($somaRateio - $valor) > 0.011) {
            throw new InvalidArgumentException(
                'A soma das contas (R$ ' . number_format($somaRateio, 2, ',', '.')
                . ') precisa ser igual ao valor pago (R$ ' . number_format($valor, 2, ',', '.') . ').'
            );
        }

        // 4) Grava tudo em uma transação só
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO card_invoice_payments (user_id, card_account_id, paid_on, amount, note)
                 VALUES (:user_id, :card_id, :paid_on, :amount, :note)'
            );
            $stmt->execute([
                'user_id' => $userId, 'card_id' => $cardId, 'paid_on' => $paidOn,
                'amount'  => number_format($valor, 2, '.', ''),
                'note'    => $this->texto($input['note'] ?? null),
            ]);
            $paymentId = (int) $this->pdo->lastInsertId();

            // 4.1 Rateio entre as compras: mais antigas primeiro
            $restante = $valor;
            $liquidadas = 0;
            $abateu = 0.0;
            $itensAbatidos = 0;
            $insertItem = $this->pdo->prepare(
                'INSERT INTO card_invoice_payment_items (payment_id, transaction_id, amount) VALUES (:payment_id, :tx, :amount)'
            );
            $marcarPaga = $this->pdo->prepare(
                "UPDATE transactions SET status = 'paid', payment_date = :paid_on WHERE id = :id AND user_id = :user_id"
            );
            foreach ($selecionadas as $item) {
                if ($restante <= self::TOLERANCIA) {
                    break;
                }
                $aberto = round((float) $item->open_amount, 2);
                $parte = round(min($aberto, $restante), 2);
                if ($parte <= 0) {
                    continue;
                }
                $insertItem->execute([
                    'payment_id' => $paymentId, 'tx' => (int) $item->id,
                    'amount' => number_format($parte, 2, '.', ''),
                ]);
                $restante = round($restante - $parte, 2);
                $abateu += $parte;
                $itensAbatidos++;
                if ($parte + self::TOLERANCIA >= $aberto) {
                    $marcarPaga->execute(['paid_on' => $paidOn, 'id' => (int) $item->id, 'user_id' => $userId]);
                    $liquidadas++;
                }
            }

            // 4.2 Saída do dinheiro: uma transferência por conta de origem
            $movements = new AccountMovement();
            $transacoes = new Transaction();
            $transfers = 0;
            $insertSource = $this->pdo->prepare(
                'INSERT INTO card_invoice_payment_sources (payment_id, account_id, amount, transaction_id, transfer_id)
                 VALUES (:payment_id, :account_id, :amount, :transaction_id, :transfer_id)'
            );
            foreach ($rateio as $accountId => $parte) {
                $transferId = $this->uuid();
                $descricao = 'PAGAMENTO FATURA ' . mb_strtoupper((string) $cartao->name, 'UTF-8');
                $saidaId = (int) $transacoes->create([
                    'user_id' => $userId, 'account_id' => $accountId, 'category_id' => null, 'cost_center_id' => null,
                    'type' => 'transfer', 'description' => mb_substr($descricao, 0, 180), 'amount' => number_format($parte, 2, '.', ''),
                    'transaction_date' => $paidOn, 'due_date' => null, 'payment_date' => $paidOn,
                    'status' => 'paid', 'payment_method' => null,
                    'notes' => 'Pagamento de fatura do cartão ' . $cartao->name,
                    'recurrence_id' => null, 'recurrence_key' => null, 'transfer_id' => $transferId,
                ]);
                $transacoes->create([
                    'user_id' => $userId, 'account_id' => $cardId, 'category_id' => null, 'cost_center_id' => null,
                    'type' => 'transfer', 'description' => mb_substr($descricao, 0, 180), 'amount' => number_format($parte, 2, '.', ''),
                    'transaction_date' => $paidOn, 'due_date' => null, 'payment_date' => $paidOn,
                    'status' => 'paid', 'payment_method' => null,
                    'notes' => 'Fatura paga pela conta ' . ($contas->findForUser($accountId, $userId)->name ?? ''),
                    'recurrence_id' => null, 'recurrence_key' => null, 'transfer_id' => $transferId,
                ]);
                $movements->record($accountId, $saidaId, $transferId, 'transfer', -1 * $parte, $paidOn);
                $insertSource->execute([
                    'payment_id' => $paymentId, 'account_id' => $accountId,
                    'amount' => number_format($parte, 2, '.', ''),
                    'transaction_id' => $saidaId, 'transfer_id' => $transferId,
                ]);
                $transfers++;
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $abertoDepois = $this->openTotal($userId, $cardId);

        return [
            'payment_id' => $paymentId,
            'amount'     => $valor,
            'items'      => $itensAbatidos,
            'settled'    => $liquidadas,
            'transfers'  => $transfers,
            'remaining'  => $abertoDepois,
        ];
    }

    /** Data do pagamento (padrão hoje). */
    private function data(mixed $valor): string
    {
        $texto = trim((string) ($valor ?? ''));
        if ($texto === '') {
            return date('Y-m-d');
        }
        $data = \DateTimeImmutable::createFromFormat('Y-m-d', $texto) ?: \DateTimeImmutable::createFromFormat('d/m/Y', $texto);
        if (!$data) {
            throw new InvalidArgumentException('Data do pagamento inválida.');
        }
        return $data->format('Y-m-d');
    }

    /** Converte "1.234,56" ou "1234.56" em float. */
    private function valor(mixed $valor, string $campo, bool $opcional = false): float
    {
        $texto = trim((string) ($valor ?? ''));
        if ($texto === '') {
            if ($opcional) {
                return 0.0;
            }
            throw new InvalidArgumentException($campo . ' é obrigatório.');
        }
        $texto = str_replace(['R$', ' ', '.'], '', $texto);
        $texto = str_replace(',', '.', $texto);
        if (!is_numeric($texto)) {
            throw new InvalidArgumentException($campo . ' inválido.');
        }
        return (float) $texto;
    }

    private function texto(mixed $valor): ?string
    {
        $texto = trim((string) ($valor ?? ''));
        if ($texto === '') {
            return null;
        }
        return mb_substr(mb_strtoupper($texto, 'UTF-8'), 0, 255);
    }

    private function uuid(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            random_int(0, 65535), random_int(0, 65535), random_int(0, 65535),
            random_int(0, 4095) | 0x4000, random_int(0, 16383) | 0x8000,
            random_int(0, 65535), random_int(0, 65535), random_int(0, 65535)
        );
    }
}
