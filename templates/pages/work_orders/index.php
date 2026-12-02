<?php
/** @var App\View\View $view */
/** @var list<App\Domain\WorkOrder> $workOrders */
/** @var App\Support\Paginator $paginator */
/** @var array{status: string, search: string} $filters */
/** @var array<string, mixed> $query */
/** @var DateTimeImmutable $now */
$view->share('title', 'Ordens de serviço');
$tabs = ['active' => 'Em aberto', 'available' => 'Sem técnico', 'overdue' => 'Atrasadas', 'completed' => 'Concluídas', 'cancelled' => 'Canceladas', 'all' => 'Todas'];
?>
<div class="page-header">
    <div>
        <h1>Ordens de serviço</h1>
        <p>Acompanhe as OS da equipe técnica: quem está atendendo, prazos e atrasos.</p>
    </div>
</div>

<section class="card">
    <nav class="tabs" aria-label="Situação">
        <?php foreach ($tabs as $key => $label): ?>
            <a class="tab" href="<?= e($view->url('/work-orders', $query, ['status' => $key, 'page' => null])) ?>"<?= $filters['status'] === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <form class="filters" method="get" action="/work-orders" role="search">
        <input type="hidden" name="status" value="<?= e($filters['status']) ?>">
        <label class="sr-only" for="wo-q">Buscar</label>
        <input class="input grow" id="wo-q" type="search" name="q" value="<?= e($filters['search']) ?>" placeholder="Título do chamado ou empresa">
        <button class="btn" type="submit"><?= icon('search') ?> Buscar</button>
    </form>
    <?php if ($workOrders === []): ?>
        <?= $view->partial('empty', ['iconName' => 'clipboard', 'title' => 'Nenhuma ordem de serviço aqui', 'text' => 'As OS aparecem quando um atendente encaminha um chamado para a equipe técnica.']) ?>
    <?php else: ?>
        <?= $view->partial('work_order_list', ['workOrders' => $workOrders, 'now' => $now]) ?>
    <?php endif; ?>
    <?= $view->partial('pagination', ['paginator' => $paginator, 'path' => '/work-orders', 'query' => $query]) ?>
</section>
