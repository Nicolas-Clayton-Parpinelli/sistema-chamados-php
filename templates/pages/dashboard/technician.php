<?php
/** @var App\View\View $view */
/** @var list<App\Domain\WorkOrder> $mine */
/** @var list<App\Domain\WorkOrder> $available */
/** @var array{id: int, name: string, assignments: int, completed: int, active: int, left: int, avg_hours: ?float, on_time_rate: ?float}|null $performance */
/** @var list<App\Domain\Notification> $notifications */
use App\Domain\WorkOrderTab;

$view->share('title', 'Painel');
$overdueCount = count(array_filter($mine, static fn (App\Domain\WorkOrder $wo): bool => $wo->isOverdue($view->now())));
?>
<div class="page-header">
    <div>
        <h1>Olá, <?= e($view->user?->firstName()) ?></h1>
        <p>Suas ordens de serviço em andamento e as que estão esperando um técnico.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--primary" href="<?= e(WorkOrderTab::Available->url()) ?>"><?= icon('clipboard') ?> OS disponíveis</a>
    </div>
</div>

<section class="stats" aria-label="Indicadores">
    <a class="stat" href="<?= e(WorkOrderTab::Mine->url()) ?>">
        <span class="stat__icon"><?= icon('tool') ?></span>
        <div><div class="stat__label">Minhas OS em andamento</div><div class="stat__value"><?= e(count($mine)) ?></div></div>
    </a>
    <a class="stat" href="<?= e(WorkOrderTab::Available->url()) ?>">
        <span class="stat__icon stat__icon--warning"><?= icon('hourglass') ?></span>
        <div><div class="stat__label">Disponíveis para aceitar</div><div class="stat__value"><?= e(count($available)) ?></div></div>
    </a>
    <div class="stat">
        <span class="stat__icon stat__icon--danger"><?= icon('alert') ?></span>
        <div><div class="stat__label">Minhas OS atrasadas</div><div class="stat__value"><?= e($overdueCount) ?></div></div>
    </div>
    <div class="stat">
        <span class="stat__icon stat__icon--success"><?= icon('target') ?></span>
        <div>
            <div class="stat__label">No prazo (30 dias)</div>
            <div class="stat__value"><?= $performance === null || $performance['on_time_rate'] === null ? '—' : e(format_number($performance['on_time_rate'], 0)) . '%' ?></div>
            <div class="stat__hint"><?= e($performance['completed'] ?? 0) ?> OS concluídas</div>
        </div>
    </div>
</section>

<div class="grid grid--sidebar">
    <div class="stack">
        <section class="card">
            <header class="card__header"><h2><?= icon('tool') ?> Minhas OS em andamento</h2></header>
            <?php if ($mine === []): ?>
                <?= $view->partial('empty', ['iconName' => 'clipboard', 'title' => 'Nenhuma OS com você', 'text' => 'Aceite uma OS disponível para começar um atendimento.']) ?>
            <?php else: ?>
                <?= $view->partial('work_order_list', ['workOrders' => $mine]) ?>
            <?php endif; ?>
        </section>

        <section class="card">
            <header class="card__header">
                <h2><?= icon('hourglass') ?> Aguardando técnico</h2>
                <a class="btn btn--sm btn--ghost" href="<?= e(WorkOrderTab::Available->url()) ?>">Ver todas <?= icon('arrow-right') ?></a>
            </header>
            <?php if ($available === []): ?>
                <?= $view->partial('empty', ['iconName' => 'check-circle', 'title' => 'Nenhuma OS disponível', 'text' => 'Quando uma OS for criada, você recebe uma notificação.']) ?>
            <?php else: ?>
                <?= $view->partial('work_order_list', ['workOrders' => $available]) ?>
            <?php endif; ?>
        </section>
    </div>
    <aside class="stack">
        <?= $view->partial('notifications_card', ['notifications' => $notifications]) ?>
    </aside>
</div>
