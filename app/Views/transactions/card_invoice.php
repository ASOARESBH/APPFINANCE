<?php
/** @var object $cartao */
/** @var array<int,object> $itens */
/** @var float $total */
/** @var array<int,object> $origens */
/** @var array<int,object> $historico */
/** @var float $pagoTotal */
/** @var array<int,int> $preSelecionados */
$money = static fn ($valor): string => 'R$ ' . number_format((float) $valor, 2, ',', '.');
$limite = $cartao->credit_limit ?? null;
$disponivel = $cartao->credit_available ?? $limite;
$hoje = date('Y-m-d');
$marcados = array_map('intval', (array) $preSelecionados);
// Vindo do "Pagar fatura" de um lançamento, já abre no modo "somente as marcadas".
$modoInicial = $marcados === [] ? 'total' : 'selected';
$todosMarcados = $marcados === [] || count(array_intersect($marcados, array_map(static fn ($i) => (int) $i->id, $itens))) === count($itens);
?>
<section class="page-head">
    <div>
        <span class="eyebrow">Cartão de crédito</span>
        <h1><?= htmlspecialchars($cartao->name) ?></h1>
        <p class="page-sub">
            <?= htmlspecialchars($cartao->bank_name ?? '') ?>
            <?php if (!empty($cartao->card_last4)): ?> · final <?= htmlspecialchars($cartao->card_last4) ?><?php endif; ?>
            <?php if (!empty($cartao->invoice_due_day)): ?> · fatura vence dia <?= (int) $cartao->invoice_due_day ?><?php endif; ?>
        </p>
    </div>
    <div class="page-actions">
        <a class="button button-ghost" href="/lancamentos?account_id=<?= (int) $cartao->id ?>&status=">Ver lançamentos</a>
        <a class="button button-ghost" href="/contas">Contas</a>
    </div>
</section>

<section class="invoice-summary">
    <div class="invoice-stat is-primary">
        <span>Fatura em aberto</span>
        <strong><?= $money($total) ?></strong>
        <small><?= count($itens) ?> compra(s) não liquidada(s)</small>
    </div>
    <div class="invoice-stat">
        <span>Já pago</span>
        <strong><?= $money($pagoTotal) ?></strong>
        <small>histórico de pagamentos deste cartão</small>
    </div>
    <div class="invoice-stat">
        <span>Limite total</span>
        <strong><?= $limite !== null ? $money($limite) : '—' ?></strong>
        <small>disponível informado: <?= $disponivel !== null ? $money($disponivel) : '—' ?></small>
    </div>
</section>

<?php if (!$itens): ?>
    <section class="panel">
        <div class="empty-state">
            <span class="empty-icon">✓</span>
            <h3>Fatura zerada</h3>
            <p>Nenhuma compra em aberto neste cartão. Novas compras entram aqui como pendentes até você pagar a fatura.</p>
            <a class="button button-primary" href="/lancamentos/novo">Novo lançamento</a>
        </div>
    </section>
<?php else: ?>
<form method="post" action="/cartoes/<?= (int) $cartao->id ?>/fatura/pagar" class="invoice-form" data-invoice-form>
    <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars($csrf) ?>">
    <section class="panel">
        <div class="panel-heading">
            <div><span class="eyebrow">Compras em aberto</span><h3>O que entra neste pagamento</h3></div>
            <label class="invoice-check-all"><input type="checkbox" data-invoice-all <?= $todosMarcados ? 'checked' : '' ?>> Marcar todas</label>
        </div>
        <div class="transaction-table-wrap">
            <table class="data-table invoice-table">
                <thead><tr>
                    <th class="select-col"></th><th>Data</th><th>Descrição</th><th>Categoria</th>
                    <th>Vencimento</th><th class="align-right">Valor</th><th class="align-right">Já pago</th><th class="align-right">Em aberto</th>
                </tr></thead>
                <tbody>
                <?php foreach ($itens as $item): ?>
                    <?php $marcado = $marcados === [] || in_array((int) $item->id, $marcados, true); ?>
                    <tr>
                        <td class="select-cell">
                            <input type="checkbox" name="ids[]" value="<?= (int) $item->id ?>"
                                   data-invoice-item data-open="<?= htmlspecialchars((string) $item->open_amount) ?>"
                                   <?= $marcado ? 'checked' : '' ?> aria-label="Incluir <?= htmlspecialchars($item->description) ?>">
                        </td>
                        <td data-label="Data"><?= date('d/m/Y', strtotime($item->transaction_date)) ?></td>
                        <td data-label="Descrição">
                            <strong><?= htmlspecialchars($item->description) ?></strong>
                            <?php if ((float) $item->settled > 0): ?><small class="invoice-partial">parcialmente pago</small><?php endif; ?>
                        </td>
                        <td data-label="Categoria"><?= htmlspecialchars($item->category_name ?? '—') ?></td>
                        <td data-label="Vencimento"><?= $item->due_date ? date('d/m/Y', strtotime($item->due_date)) : '—' ?></td>
                        <td data-label="Valor" class="align-right amount negative">-<?= $money($item->amount) ?></td>
                        <td data-label="Já pago" class="align-right"><?= (float) $item->settled > 0 ? $money($item->settled) : '—' ?></td>
                        <td data-label="Em aberto" class="align-right"><strong><?= $money($item->open_amount) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="invoice-selected">
            Selecionado: <strong data-invoice-selected><?= $money($total) ?></strong>
            <span class="muted-text">— o pagamento abate primeiro as compras mais antigas</span>
        </p>
    </section>

    <section class="panel">
        <div class="panel-heading"><div><span class="eyebrow">Pagamento</span><h3>Quanto e de onde sai</h3></div></div>

        <div class="invoice-mode">
            <label class="invoice-radio">
                <input type="radio" name="mode" value="total" <?= $modoInicial === 'total' ? 'checked' : '' ?> data-invoice-mode>
                <span><strong>Pagar a fatura toda</strong><small>quita todas as compras em aberto</small></span>
            </label>
            <label class="invoice-radio">
                <input type="radio" name="mode" value="selected" <?= $modoInicial === 'selected' ? 'checked' : '' ?> data-invoice-mode>
                <span><strong>Somente as compras marcadas</strong><small>útil para adiantar ou separar por banco</small></span>
            </label>
            <label class="invoice-radio">
                <input type="radio" name="mode" value="amount" data-invoice-mode>
                <span><strong>Outro valor (parcial)</strong><small>paga um valor e abate as mais antigas</small></span>
            </label>
        </div>

        <div class="invoice-amount" data-invoice-amount hidden>
            <label class="field" for="invoice-amount"><span>Valor a pagar</span>
                <input type="text" id="invoice-amount" name="amount" inputmode="decimal" placeholder="0,00" data-invoice-amount-input>
            </label>
        </div>

        <div class="invoice-sources" data-invoice-sources>
            <div class="invoice-source-row" data-invoice-source>
                <label class="field"><span>Conta de origem</span>
                    <select data-invoice-account name="source_account[]">
                        <?php foreach ($origens as $origem): ?>
                            <option value="<?= (int) $origem->id ?>">
                                <?= htmlspecialchars($origem->name) ?> — saldo <?= $money($origem->current_balance) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field"><span>Valor</span>
                    <input type="text" inputmode="decimal" placeholder="0,00" data-invoice-value
                           name="source_value[]" value="<?= number_format($total, 2, ',', '') ?>">
                </label>
                <button type="button" class="button button-ghost invoice-remove" data-invoice-remove title="Remover esta conta">×</button>
            </div>
        </div>

        <div class="invoice-actions">
            <button type="button" class="button button-ghost" data-invoice-add>+ Adicionar outra conta</button>
            <span class="invoice-balance">
                Rateado: <strong data-invoice-allocated>R$ 0,00</strong>
                · Falta: <strong data-invoice-left>R$ 0,00</strong>
            </span>
        </div>

        <div class="invoice-footer">
            <label class="field"><span>Data do pagamento</span>
                <input type="date" name="paid_on" value="<?= $hoje ?>" required>
            </label>
            <label class="field"><span>Observação (opcional)</span>
                <input type="text" name="note" maxlength="255" placeholder="Ex.: paguei metade no Nubank e metade no C6">
            </label>
            <button type="submit" class="button button-primary" data-invoice-submit>Registrar pagamento</button>
        </div>
        <p class="muted-text invoice-hint">
            O pagamento sai das contas informadas e entra no cartão como transferência interna:
            não vira receita nem despesa nova, só liquida a fatura e movimenta o saldo das contas.
        </p>
    </section>
</form>
<?php endif; ?>

<?php if ($historico): ?>
<section class="panel">
    <div class="panel-heading"><div><span class="eyebrow">Histórico</span><h3>Pagamentos desta fatura</h3></div></div>
    <div class="transaction-table-wrap">
        <table class="data-table">
            <thead><tr><th>Data</th><th>Valor</th><th>Contas</th><th>Compras</th><th>Observação</th></tr></thead>
            <tbody>
            <?php foreach ($historico as $pagamento): ?>
                <tr>
                    <td><?= date('d/m/Y', strtotime($pagamento->paid_on)) ?></td>
                    <td class="amount negative">-<?= $money($pagamento->amount) ?></td>
                    <td><?= htmlspecialchars($pagamento->origens ?? '—') ?></td>
                    <td><?= (int) $pagamento->itens ?></td>
                    <td><?= htmlspecialchars($pagamento->note ?? '—') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<script src="/assets/js/card-invoice.js?v=1" defer></script>
