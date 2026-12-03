<?php
/** @var App\View\View $view */
/** @var App\Support\Paginator $paginator */
/** @var string $path */
/** @var array<string, mixed> $query */
if ($paginator->total === 0) {
    return;
}
?>
<nav class="pagination" aria-label="Paginação">
    <span>Mostrando <?= e($paginator->from()) ?>–<?= e($paginator->to()) ?> de <?= e($paginator->totalLabel()) ?><?php if ($paginator->capped && !$paginator->hasNext()): ?> · use a busca ou os filtros para ver os demais<?php endif; ?></span>
    <?php if ($paginator->pages > 1): ?>
        <div class="pagination__links">
            <?php if ($paginator->hasPrevious()): ?>
                <a class="btn btn--sm" href="<?= e($view->url($path, $query, ['page' => $paginator->page - 1])) ?>" rel="prev"><?= icon('chevron-left') ?> Anterior</a>
            <?php endif; ?>
            <span class="btn btn--sm btn--ghost" aria-current="page">Página <?= e($paginator->page) ?> de <?= e($paginator->pages) ?></span>
            <?php if ($paginator->hasNext()): ?>
                <a class="btn btn--sm" href="<?= e($view->url($path, $query, ['page' => $paginator->page + 1])) ?>" rel="next">Próxima <?= icon('chevron-right') ?></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</nav>
