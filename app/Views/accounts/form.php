<?php
$editing = !empty($account);
$value = static fn(string $key, mixed $default = '') => htmlspecialchars((string) ($account->$key ?? $default));
$codigoAtual = trim((string) ($account->bank_code ?? ''));
$parentOptions  = $parentOptions ?? [];
$parentSelected = $parentSelected ?? null;
$parentAccount  = $parentAccount ?? null;
$typeSelected   = $typeSelected ?? null;
$suggestedName  = $suggestedName ?? '';
$childrenCount  = (int) ($childrenCount ?? 0);
$bancoValor     = (string) ($account->bank_name ?? $parentAccount->bank_name ?? '');
$codigoValor    = (string) ($account->bank_code ?? $parentAccount->bank_code ?? '');
$cardBrands     = $cardBrands ?? [];
$tipoAtual      = (string) ($account->account_type ?? $typeSelected ?? 'checking');
?>
<section class="form-intro">
    <a class="back-link" href="/contas">‹ Voltar para contas</a>
    <span class="eyebrow">Organização financeira</span>
    <h2 class="page-heading"><?= $editing ? 'Editar conta' : 'Nova conta' ?></h2>
    <p class="page-subtitle">Cadastre onde o seu dinheiro fica guardado.</p>
    <?php if (!$editing && $parentAccount): ?>
        <p class="form-note">Nova modalidade de <strong><?= htmlspecialchars($parentAccount->name) ?></strong>. O banco foi preenchido automaticamente — informe o tipo e o saldo.</p>
    <?php endif; ?>
</section>

<form method="post" action="<?= $editing ? '/contas/' . (int) $account->id . '/atualizar' : '/contas' ?>" class="form-card">
    <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">

    <div class="form-grid">
        <label class="field field-wide">
            <span>Nome da conta</span>
            <input type="text" name="name" value="<?= $value('name', $suggestedName) ?>" placeholder="Ex.: Conta principal" required maxlength="120" autofocus>
        </label>

        <div class="field bank-field">
            <span id="bank-label">Banco ou instituição <em>opcional</em></span>
            <div class="bank-picker<?= $codigoAtual !== '' ? ' has-code' : '' ?>"
                 data-bank-picker
                 data-endpoint="/api/bancos">
                <span class="bank-code-chip" data-bank-chip <?= $codigoAtual === '' ? 'hidden' : '' ?>><?= htmlspecialchars($codigoAtual) ?></span>
                <input type="text"
                       id="bank-search"
                       name="bank_name"
                       value="<?= htmlspecialchars($bancoValor) ?>"
                       placeholder="Digite o nome ou o código (ex.: 260, Nubank)"
                       maxlength="120"
                       autocomplete="off"
                       spellcheck="false"
                       role="combobox"
                       aria-expanded="false"
                       aria-autocomplete="list"
                       aria-controls="bank-list"
                       aria-labelledby="bank-label"
                       data-bank-input>
                <input type="hidden" name="bank_code" value="<?= htmlspecialchars($codigoValor) ?>" data-bank-code>
                <ul class="bank-list" id="bank-list" role="listbox" aria-label="Bancos brasileiros" hidden data-bank-list></ul>
            </div>
            <small class="field-hint">Lista oficial do Banco Central (código COMPE): digite o nome ou o número — 001, 260, 341…</small>
        </div>

        <label class="field">
            <span>Tipo de conta</span>
            <select name="account_type" required data-account-type>
                <?php foreach (['checking' => 'Conta corrente', 'savings' => 'Conta poupança', 'investment' => 'Conta investimento', 'credit_card' => 'Cartão de crédito', 'cash' => 'Carteira / dinheiro', 'other' => 'Outros'] as $key => $label): ?>
                    <option value="<?= $key ?>" <?= $tipoAtual === $key ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
            <small class="field-hint">Cartão de crédito tem limite, bandeira e vencimento de fatura próprios.</small>
        </label>

        <label class="field field-wide">
            <span>Faz parte de outra conta? <em>opcional</em></span>
            <?php if ($childrenCount > 0): ?>
                <input type="hidden" name="parent_id" value="<?= (int) ($account->parent_id ?? 0) ?>">
                <input type="text" value="Conta principal — agrupa <?= $childrenCount ?> modalidade(s)" disabled>
                <small class="field-note">Esta conta já agrupa modalidades e não pode ser vinculada a outra. Para desfazer, edite cada modalidade.</small>
            <?php else: ?>
                <select name="parent_id" data-parent-select>
                    <option value="">Conta independente</option>
                    <?php foreach ($parentOptions as $pai): ?>
                        <option value="<?= (int) $pai->id ?>"
                                data-bank="<?= htmlspecialchars((string) ($pai->bank_name ?? '')) ?>"
                                data-code="<?= htmlspecialchars((string) ($pai->bank_code ?? '')) ?>"
                            <?= (int) $parentSelected === (int) $pai->id ? 'selected' : '' ?>>
                            <?= htmlspecialchars($pai->name) ?><?= $pai->bank_name ? ' — ' . htmlspecialchars($pai->bank_name) : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <small class="field-note">Use quando corrente, poupança e investimento são do mesmo banco. A modalidade herda o banco e aparece agrupada em Contas.</small>
            <?php endif; ?>
        </label>

        <div class="field field-wide card-account-fields" data-card-fields <?= $tipoAtual === 'credit_card' ? '' : 'hidden' ?>>
            <div class="form-grid">
                <label class="field">
                    <span>Limite do cartão <em>opcional</em></span>
                    <div class="input-prefix">
                        <b>R$</b>
                        <input type="number" name="credit_limit" value="<?= $value('credit_limit') ?>" step="0.01" min="0" placeholder="Ex.: 5000.00" data-card-limit>
                    </div>
                </label>
                <label class="field">
                    <span>Limite disponível <em>opcional</em></span>
                    <div class="input-prefix">
                        <b>R$</b>
                        <input type="number" name="credit_available" value="<?= $value('credit_available') ?>" step="0.01" min="0" placeholder="Igual ao limite">
                    </div>
                    <small class="field-note">Em branco começa igual ao limite. O sistema desconta a fatura atual para mostrar o disponível.</small>
                </label>
                <label class="field">
                    <span>Final do cartão <em>opcional</em></span>
                    <input type="text" name="card_last4" value="<?= $value('card_last4') ?>" inputmode="numeric" maxlength="4" pattern="[0-9]{4}" placeholder="1234">
                    <small class="field-note">Os 4 últimos dígitos, para diferenciar cartões do mesmo banco.</small>
                </label>
                <label class="field">
                    <span>Bandeira <em>opcional</em></span>
                    <select name="card_brand">
                        <option value="">Não informada</option>
                        <?php foreach ($cardBrands as $brandKey => $brandLabel): ?>
                            <option value="<?= htmlspecialchars((string) $brandKey) ?>" <?= ($account->card_brand ?? '') === $brandKey ? 'selected' : '' ?>><?= htmlspecialchars((string) $brandLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field">
                    <span>Vencimento da fatura <em>opcional</em></span>
                    <div class="input-suffix">
                        <input type="number" name="invoice_due_day" value="<?= $value('invoice_due_day') ?>" min="1" max="31" step="1" placeholder="Ex.: 10">
                        <b>dia</b>
                    </div>
                    <small class="field-note">Dia do mês em que a fatura vence.</small>
                </label>
            </div>
        </div>

        <div class="field field-wide investment-account-fields" data-investment-fields <?= $tipoAtual === 'investment' ? '' : 'hidden' ?>>
            <div class="form-grid">
                <label class="field">
                    <span>Tipo de investimento <em>opcional</em></span>
                    <select name="investment_type_id">
                        <option value="">Não informado</option>
                        <?php foreach (($investmentTypes ?? []) as $type): ?>
                            <option value="<?= (int) $type->id ?>" <?= ((int) ($account->investment_type_id ?? 0) === (int) $type->id) ? 'selected' : '' ?>><?= htmlspecialchars($type->name) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="field-note">Usado para estimar a receita. <a href="/investimentos/tipos">Gerenciar tipos</a>.</small>
                </label>
                <label class="field">
                    <span>Taxa contratada <em>opcional</em></span>
                    <div class="input-suffix">
                        <input type="number" name="investment_rate" value="<?= $value('investment_rate') ?>" step="0.000001" min="0" placeholder="Ex.: 110">
                        <b>%</b>
                    </div>
                    <small class="field-note">Percentual do índice (CDB 110% do CDI) ou taxa cheia se prefixado.</small>
                </label>
                <label class="field">
                    <span>Periodicidade da taxa</span>
                    <select name="investment_rate_period">
                        <option value="annual" <?= ($account->investment_rate_period ?? 'annual') === 'annual' ? 'selected' : '' ?>>Ao ano</option>
                        <option value="monthly" <?= ($account->investment_rate_period ?? '') === 'monthly' ? 'selected' : '' ?>>Ao mês</option>
                    </select>
                </label>
            </div>
        </div>

        <?php if (!$editing): ?>
            <label class="field">
                <span>Saldo inicial</span>
                <div class="input-prefix">
                    <b>R$</b>
                    <input type="number" name="initial_balance" value="<?= $value('initial_balance', '0.00') ?>" step="0.01" min="0" required>
                </div>
            </label>

            <label class="field">
                <span>Data do saldo inicial</span>
                <input type="date" name="initial_date" value="<?= $value('initial_date', date('Y-m-d')) ?>" required>
            </label>
        <?php endif; ?>

        <label class="field" data-bank-only>
            <span>Agência <em>opcional</em></span>
            <input type="text" name="agency" value="<?= $value('agency') ?>" maxlength="40">
        </label>

        <label class="field" data-bank-only>
            <span>Número da conta <em>opcional</em></span>
            <input type="text" name="account_number" value="<?= $value('account_number') ?>" maxlength="80">
        </label>

        <label class="field">
            <span>Status</span>
            <select name="status">
                <option value="active" <?= ($account->status ?? 'active') === 'active' ? 'selected' : '' ?>>Ativa</option>
                <option value="inactive" <?= ($account->status ?? '') === 'inactive' ? 'selected' : '' ?>>Inativa</option>
            </select>
        </label>

        <label class="field field-wide">
            <span>Observações <em>opcional</em></span>
            <textarea name="notes" rows="4" maxlength="2000" placeholder="Detalhes úteis sobre esta conta"><?= $value('notes') ?></textarea>
        </label>
    </div>

    <div class="form-actions">
        <a href="/contas" class="button button-ghost">Cancelar</a>
        <button class="button button-primary" type="submit"><?= $editing ? 'Salvar conta' : 'Cadastrar conta' ?></button>
    </div>
</form>
<script>
(function () {
    var select = document.querySelector('[data-account-type]');
    var investimento = document.querySelector('[data-investment-fields]');
    var cartao = document.querySelector('[data-card-fields]');
    var saldo = document.querySelector('input[name="initial_balance"]');
    var camposBanco = document.querySelectorAll('[data-bank-only]');
    if (!select) return;
    function atualizar() {
        var tipo = select.value;
        if (investimento) investimento.hidden = tipo !== 'investment';
        if (cartao) cartao.hidden = tipo !== 'credit_card';
        // Agência e número da conta não fazem sentido no cartão.
        camposBanco.forEach(function (campo) { campo.hidden = tipo === 'credit_card'; });
        // Cartao comeca sem saldo: o que existe e limite e fatura, nao dinheiro.
        if (saldo && tipo === 'credit_card' && (saldo.value === '' || saldo.value === '0.00')) {
            saldo.value = '0.00';
        }
    }
    select.addEventListener('change', atualizar);
    atualizar();
})();

(function () {
    var select = document.querySelector('[data-parent-select]');
    if (!select) return;
    var banco = document.querySelector('[data-bank-input]');
    var codigo = document.querySelector('[data-bank-code]');
    select.addEventListener('change', function () {
        var option = select.options[select.selectedIndex];
        if (!option || !option.value) return;
        if (banco && !banco.value.trim() && option.dataset.bank) banco.value = option.dataset.bank;
        if (codigo && !codigo.value.trim() && option.dataset.code) codigo.value = option.dataset.code;
    });
})();
</script>
