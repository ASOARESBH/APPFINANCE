<?php
/**
 * Teste da fatura do cartão (migration 0010).
 *
 * Roda contra o banco configurado no .env e limpa tudo o que criou.
 *   php tests/CardInvoiceTest.php
 *
 * Cobre: compra pendente não mexe em saldo, fatura em aberto, pagamento
 * parcial com rateio entre duas contas, compra marcada individualmente e
 * pagamento total zerando a fatura.
 */
require_once __DIR__ . '/../app/bootstrap.php';

use App\Core\Database;
use App\Models\Account;
use App\Models\CardInvoice;
use App\Models\Transaction;

$pdo = Database::getInstance();
$userId = 1;
$criadas = [];
$rotulo = 'Teste fatura ' . date('YmdHis');

function ok(bool $condicao, string $mensagem): void
{
    if (!$condicao) {
        throw new RuntimeException('FALHA: ' . $mensagem);
    }
    echo "OK: {$mensagem}\n";
}

function igual(float $esperado, float $obtido, string $mensagem): void
{
    ok(abs($esperado - $obtido) < 0.011, $mensagem . ' (esperado ' . number_format($esperado, 2, ',', '.') . ', obtido ' . number_format($obtido, 2, ',', '.') . ')');
}

try {
    $contas = new Account();
    $cartao = $contas->create($userId, [
        'name' => $rotulo . ' Cartão', 'bank_name' => 'Nubank', 'account_type' => 'credit_card',
        'agency' => null, 'account_number' => null, 'credit_limit' => 5000.00,
        'initial_balance' => 0.00, 'initial_date' => date('Y-m-d'), 'status' => 'active', 'notes' => null,
    ]);
    $criadas[] = $cartao;
    $bancoA = $contas->create($userId, [
        'name' => $rotulo . ' Nubank Conta', 'bank_name' => 'Nubank', 'account_type' => 'checking',
        'agency' => null, 'account_number' => null, 'initial_balance' => 3000.00,
        'initial_date' => date('Y-m-d'), 'status' => 'active', 'notes' => null,
    ]);
    $criadas[] = $bancoA;
    $bancoB = $contas->create($userId, [
        'name' => $rotulo . ' C6 Conta', 'bank_name' => 'C6 Bank', 'account_type' => 'checking',
        'agency' => null, 'account_number' => null, 'initial_balance' => 2000.00,
        'initial_date' => date('Y-m-d'), 'status' => 'active', 'notes' => null,
    ]);
    $criadas[] = $bancoB;

    $transacoes = new Transaction();
    $compras = [];
    foreach ([['Compra A', 100.00, '-20 days'], ['Compra B', 50.00, '-10 days'], ['Compra C', 30.00, '-2 days']] as [$nome, $valor, $quando]) {
        $compras[] = (int) $transacoes->create([
            'user_id' => $userId, 'account_id' => $cartao, 'category_id' => null, 'cost_center_id' => null,
            'type' => 'expense', 'description' => $rotulo . ' ' . $nome, 'amount' => number_format($valor, 2, '.', ''),
            'transaction_date' => date('Y-m-d', strtotime($quando)), 'due_date' => date('Y-m-10', strtotime('+1 month')),
            'payment_date' => null, 'status' => 'pending', 'payment_method' => 'credit_card',
            'notes' => null, 'recurrence_id' => null, 'recurrence_key' => null, 'transfer_id' => null,
        ]);
    }

    $fatura = new CardInvoice();
    igual(180.00, $fatura->openTotal($userId, $cartao), 'Fatura em aberto soma as três compras pendentes');

    $saldoA = (float) $contas->findForUser($bancoA, $userId)->current_balance;
    $saldoB = (float) $contas->findForUser($bancoB, $userId)->current_balance;

    // 1) Pagamento parcial livre de R$ 60,00: R$ 30,00 do Nubank + R$ 30,00 do C6
    $r1 = $fatura->pay($userId, $cartao, [
        'paid_on' => date('Y-m-d'), 'mode' => 'amount', 'amount' => '60,00',
        'allocations' => [$bancoA => '30,00', $bancoB => '30,00'], 'note' => 'Parcial metade/metade',
    ]);
    igual(120.00, $r1['remaining'], 'Pagamento parcial deixa R$ 120,00 em aberto');
    ok($r1['transfers'] === 2, 'Pagamento em duas contas gera duas transferências');
    igual($saldoA - 30.00, (float) $contas->findForUser($bancoA, $userId)->current_balance, 'Saldo do Nubank cai R$ 30,00');
    igual($saldoB - 30.00, (float) $contas->findForUser($bancoB, $userId)->current_balance, 'Saldo do C6 cai R$ 30,00');

    $statusCompra = $pdo->prepare('SELECT status, payment_date FROM transactions WHERE id = :id');
    $statusCompra->execute(['id' => $compras[0]]);
    $primeira = $statusCompra->fetch(PDO::FETCH_OBJ);
    ok($primeira->status === 'pending', 'Compra abatida em parte continua pendente');
    ok($primeira->payment_date === null, 'Compra pendente não recebe data de pagamento');

    // 2) Quitar só a primeira compra (R$ 40,00 que faltam), saindo do Nubank
    $r2 = $fatura->pay($userId, $cartao, [
        'paid_on' => date('Y-m-d'), 'mode' => 'selected', 'ids' => [$compras[0]],
        'allocations' => [$bancoA => '40,00'], 'note' => 'Fecha a Compra A',
    ]);
    igual(80.00, $r2['remaining'], 'Depois de quitar a compra A restam R$ 80,00');
    ok($r2['settled'] === 1, 'Compra A foi marcada como paga');
    $statusCompra->execute(['id' => $compras[0]]);
    $primeira = $statusCompra->fetch(PDO::FETCH_OBJ);
    ok($primeira->status === 'paid' && $primeira->payment_date !== null, 'Compra quitada fica paga com data de pagamento');

    // 3) Pagamento total do restante, dividido entre as duas contas
    $r3 = $fatura->pay($userId, $cartao, [
        'paid_on' => date('Y-m-d'), 'mode' => 'total',
        'allocations' => [$bancoA => '40,00', $bancoB => '40,00'], 'note' => 'Fecha a fatura',
    ]);
    igual(0.00, $r3['remaining'], 'Pagamento total zera a fatura');
    ok($r3['settled'] === 2, 'As duas compras restantes foram liquidadas');
    igual(0.00, $fatura->openTotal($userId, $cartao), 'Nenhuma compra em aberto');
    igual(180.00, $fatura->paidTotal($userId, $cartao), 'Total pago no cartão é R$ 180,00');
    ok(count($fatura->history($userId, $cartao)) === 3, 'Histórico guarda os três pagamentos');

    // 4) Saldos finais: A pagou 30 + 40 + 40 = 110; B pagou 30 + 40 = 70
    igual($saldoA - 110.00, (float) $contas->findForUser($bancoA, $userId)->current_balance, 'Nubank movimentou R$ 110,00 no total');
    igual($saldoB - 70.00, (float) $contas->findForUser($bancoB, $userId)->current_balance, 'C6 movimentou R$ 70,00 no total');

    // 5) Regras de proteção
    try {
        $fatura->pay($userId, $cartao, ['mode' => 'total', 'allocations' => [$bancoA => '10,00']]);
        ok(false, 'Deveria recusar pagamento sem fatura em aberto');
    } catch (Throwable $e) {
        ok(str_contains($e->getMessage(), 'fatura em aberto'), 'Recusa pagar cartão sem fatura em aberto');
    }
    try {
        $fatura->pay($userId, $bancoA, ['mode' => 'total', 'allocations' => [$bancoB => '10,00']]);
        ok(false, 'Deveria recusar conta que não é cartão');
    } catch (Throwable $e) {
        ok(str_contains($e->getMessage(), 'não é um cartão'), 'Recusa pagar conta que não é cartão');
    }

    echo "\nTodos os testes da fatura passaram.\n";
} finally {
    foreach ($criadas as $contaId) {
        $pdo->prepare('DELETE FROM card_invoice_payments WHERE user_id = :u AND card_account_id = :c')->execute(['u' => $userId, 'c' => $contaId]);
        $pdo->prepare('DELETE FROM account_movements WHERE account_id = :a')->execute(['a' => $contaId]);
        $pdo->prepare('DELETE FROM transactions WHERE user_id = :u AND account_id = :a')->execute(['u' => $userId, 'a' => $contaId]);
        $pdo->prepare('DELETE FROM accounts WHERE id = :a AND user_id = :u')->execute(['a' => $contaId, 'u' => $userId]);
    }
}
