<?php
/** @var App\View\View $view */
/** @var list<App\Domain\WorkOrder> $workOrders */
/** @var App\Support\Paginator $paginator */
/** @var App\Domain\WorkOrderFilters $filters */
use App\Domain\WorkOrderListView;
use App\Domain\WorkOrderStatus;

$view->share('title', 'Ordens de serviço');
$query = $filters->toQuery();
$tabs = [
    [WorkOrderListView::Active, 'Em aberto'],
    [WorkOrderStatus::Available, 'Sem técnico'],
    [WorkOrderListView::Overdue, 'Atrasadas'],
    [WorkOrderStatus::Completed, 'Concluídas'],
    [WorkOrderStatus::Cancelled, 'Canceladas'],
    [WorkOrderListView::All, 'Todas'],
];
?>
<div class="page-header">
    <div>
        <h1>Ordens de serviço</h1>
        <p>Acompanhe as OS da equipe técnica: quem está atendendo, prazos e atrasos.</p>
    </div>
</div>

<section class="card">
    <nav class="tabs" aria-label="Situação">
        <?php foreach ($tabs as [$tab, $label]): ?>
            <a class="tab" href="<?= e($view->url('/work-orders', $query, ['status' => $tab->value, 'page' => null])) ?>"<?= $filters->status === $tab ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <form class="filters" method="get" action="/work-orders" role="search">
        <input type="hidden" name="status" value="<?= e($filters->status->value) ?>">
        <label class="sr-only" for="wo-q">Buscar ordens de serviço</label>
        <input class="input grow" id="wo-q" type="search" name="q" maxlength="<?= App\Domain\TicketFilters::SEARCH_MAX ?>" value="<?= e($filters->search) ?>" placeholder="Título do chamado, empresa ou número (OS-00012)">
        <button class="btn" type="submit"><?= icon('search') ?> Buscar</button>
    </form>
    <?php if ($workOrders === []): ?>
        <?= $view->partial('empty', $filters->search !== ''
            ? ['iconName' => 'search', 'title' => 'Nenhuma OS encontrada', 'text' => 'Nenhuma ordem de serviço corresponde à busca.', 'action' => ['href' => $view->url('/work-orders', ['status' => $filters->status->value]), 'label' => 'Limpar busca']]
            : ['iconName' => 'clipboard', 'title' => 'Nenhuma ordem de serviço aqui', 'text' => 'As OS aparecem quando um atendente encaminha um chamado para a equipe técnica.']) ?>
    <?php else: ?>
        <?= $view->partial('work_order_list', ['workOrders' => $workOrders]) ?>
    <?php endif; ?>
    <?= $view->partial('pagination', ['paginator' => $paginator, 'path' => '/work-orders', 'query' => $query]) ?>
</section>
