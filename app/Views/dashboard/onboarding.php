<?php
/**
 * Primeiros passos — aparece no painel até o usuário ter conta e lançamento.
 * Variáveis: $onboarding (App\Models\Onboarding::status), $csrf.
 */
if (empty($onboarding['show'])) {
    return;
}
$passos = $onboarding['steps'];
$concluidos = (int) $onboarding['done'];
$total = (int) $onboarding['total'];
$percentual = $total > 0 ? (int) round(($concluidos / $total) * 100) : 0;
?>
<section class="onboarding-card" aria-labelledby="onboarding-title">
    <div class="onboarding-head">
        <div>
            <span class="eyebrow">Primeiros passos</span>
            <h2 id="onboarding-title">Comece pela conta, depois lance</h2>
            <p>O SOMASE precisa saber <strong>onde</strong> o dinheiro está antes de registrar o que entra e sai. Leva dois minutos.</p>
        </div>
        <form method="post" action="/boas-vindas/dispensar" class="onboarding-dismiss">
            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <button type="submit" class="button button-ghost button-small">Já sei, esconder</button>
        </form>
    </div>

    <div class="onboarding-progress" role="img" aria-label="<?= $concluidos ?> de <?= $total ?> passos concluídos">
        <span style="width: <?= $percentual ?>%"></span>
    </div>
    <p class="onboarding-count"><?= $concluidos ?> de <?= $total ?> concluídos</p>

    <ol class="onboarding-steps">
        <?php foreach ($passos as $passo): ?>
            <li class="onboarding-step<?= $passo['done'] ? ' is-done' : '' ?>">
                <span class="onboarding-number" aria-hidden="true"><?= $passo['done'] ? '✓' : (int) $passo['numero'] ?></span>
                <div class="onboarding-text">
                    <strong><?= htmlspecialchars($passo['titulo']) ?></strong>
                    <small><?= htmlspecialchars($passo['descricao']) ?></small>
                </div>
                <a class="button <?= $passo['done'] ? 'button-ghost' : 'button-primary' ?> button-small" href="<?= htmlspecialchars($passo['url']) ?>">
                    <?= $passo['done'] ? 'Revisar' : htmlspecialchars($passo['cta']) ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ol>

    <p class="onboarding-foot">
        Dúvida em algum passo? O <a href="/manual">Manual do sistema</a> explica cada tela, do cadastro ao pagamento da fatura.
    </p>
</section>
