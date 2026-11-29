<?php
/** @var string $html */
/** @var array<int,array{nivel:int,texto:string,id:string}> $toc */
/** @var string|null $atualizado */
/** @var string $versao */
/** @var string $primeiroNome */
/** @var string $csrf */
?>
<section class="page-head manual-head">
    <div>
        <span class="eyebrow">Ajuda</span>
        <h1>Manual do sistema</h1>
        <p class="page-sub">
            Tudo o que o SOMASE faz, na ordem em que você usa: contas, lançamentos, cartão, importação e relatórios.
            <?php if ($atualizado): ?>Atualizado em <?= htmlspecialchars($atualizado) ?> · versão do banco <?= htmlspecialchars($versao) ?>.<?php endif; ?>
        </p>
    </div>
    <div class="page-actions">
        <button type="button" class="button button-ghost" data-print-manual>Imprimir / salvar PDF</button>
        <form method="post" action="/boas-vindas/reabrir">
            <input type="hidden" name="_csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <button type="submit" class="button button-ghost">Rever primeiros passos</button>
        </form>
    </div>
</section>

<div class="manual-layout">
    <aside class="manual-toc" aria-label="Índice do manual">
        <p class="manual-toc-title">Neste manual</p>
        <nav>
            <?php foreach ($toc as $item): ?>
                <a class="manual-toc-link nivel-<?= (int) $item['nivel'] ?>" href="#<?= htmlspecialchars($item['id']) ?>">
                    <?= htmlspecialchars($item['texto']) ?>
                </a>
            <?php endforeach; ?>
        </nav>
    </aside>

    <article class="manual-body">
        <?= $html ?>
    </article>
</div>

<script>
    document.querySelector('[data-print-manual]')?.addEventListener('click', function () { window.print(); });
</script>
