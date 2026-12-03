<?php
/** @var App\View\View $view */
/** @var App\Domain\TicketCounts $counts */
/** @var list<App\Domain\Ticket> $queue */
/** @var list<App\Domain\Ticket> $mine */
/** @var list<App\Domain\WorkOrder> $awaiting */
/** @var list<App\Domain\WorkOrder> $overdue */
/** @var array{created: int, resolved: int, active: int, avg_resolution_hours: ?float, avg_first_response_minutes: ?float, sla_rate: ?float, overdue: int, reopened: int} $summary */
/** @var list<array{day: string, created: int, resolved: int}> $daily */
/** @var list<App\Domain\Notification> $notifications */
use App\Domain\TicketListView;
use App\Domain\TicketStatus;

$view->share('title', 'Painel');
$user = $view->user;
$queueCount = $counts->queue();
$queueUrl = '/tickets?status=' . TicketListView::Queue->value;
?>
<div class="page-header">
    <div>
        <h1>Olá, <?= e($user?->firstName()) ?></h1>
        <p>Resumo do atendimento: o que está na fila, com você e fora do prazo.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn" href="<?= e($queueUrl) ?>"><?= icon('inbox') ?> Fila de triagem</a>
    </div>
</div>

<section class="stats" aria-label="Indicadores">
    <a class="stat" href="<?= e($queueUrl) ?>">
        <span class="stat__icon stat__icon--violet"><?= icon('inbox') ?></span>
        <div><div class="stat__label">Aguardando triagem</div><div class="stat__value"><?= e($queueCount) ?></div><div class="stat__hint">abertos ou reabertos</div></div>
    </a>
    <a class="stat" href="/tickets?status=<?= e(TicketListView::Active->value) ?>">
        <span class="stat__icon"><?= icon('ticket') ?></span>
        <div><div class="stat__label">Chamados em andamento</div><div class="stat__value"><?= e($summary['active']) ?></div><div class="stat__hint"><?= e($counts->of(TicketStatus::AwaitingTechnician)) ?> aguardando técnico</div></div>
    </a>
    <a class="stat" href="/work-orders?status=overdue">
        <span class="stat__icon stat__icon--danger"><?= icon('alert') ?></span>
        <div><div class="stat__label">OS com prazo estourado</div><div class="stat__value"><?= e($summary['overdue']) ?></div><div class="stat__hint">precisam de atenção</div></div>
    </a>
    <a class="stat" href="/reports">
        <span class="stat__icon stat__icon--success"><?= icon('target') ?></span>
        <div><div class="stat__label">OS dentro do prazo</div><div class="stat__value"><?= $summary['sla_rate'] === null ? '—' : e(format_number($summary['sla_rate'], 0)) . '%' ?></div><div class="stat__hint">últimos 30 dias</div></div>
    </a>
</section>

<div class="grid grid--sidebar">
    <div class="stack">
        <section class="card">
            <header class="card__header">
                <h2><?= icon('chart') ?> Últimos 14 dias</h2>
                <span class="muted text-sm">Resolução média: <?= e(format_hours($summary['avg_resolution_hours'])) ?></span>
            </header>
            <div class="card__body"><?= $view->partial('daily_chart', ['daily' => $daily]) ?></div>
        </section>

        <section class="card">
            <header class="card__header">
                <h2><?= icon('inbox') ?> Fila de triagem</h2>
                <a class="btn btn--sm btn--ghost" href="<?= e($queueUrl) ?>">Ver todos<span class="sr-only"> da fila de triagem</span> <?= icon('arrow-right') ?></a>
            </header>
            <?php if ($queue === []): ?>
                <?= $view->partial('empty', ['iconName' => 'check-circle', 'title' => 'Fila zerada', 'text' => 'Nenhum chamado esperando triagem. Bom trabalho!']) ?>
            <?php else: ?>
                <?= $view->partial('ticket_list', ['tickets' => $queue]) ?>
            <?php endif; ?>
        </section>

        <section class="card">
            <header class="card__header">
                <h2><?= icon('user') ?> Chamados com você</h2>
                <a class="btn btn--sm btn--ghost" href="/tickets?scope=<?= e(App\Domain\TicketFilters::SCOPE_MINE) ?>">Ver todos<span class="sr-only"> os meus chamados</span> <?= icon('arrow-right') ?></a>
            </header>
            <?php if ($mine === []): ?>
                <?= $view->partial('empty', ['title' => 'Nada com você agora', 'text' => 'Assuma um chamado da fila para começar o atendimento.']) ?>
            <?php else: ?>
                <?= $view->partial('ticket_list', ['tickets' => $mine]) ?>
            <?php endif; ?>
        </section>
    </div>

    <aside class="stack">
        <section class="card">
            <header class="card__header"><h2><?= icon('alert') ?> Prazo estourado</h2></header>
            <?php if ($overdue === []): ?>
                <div class="card__body"><p class="muted text-sm mb-0">Nenhuma OS atrasada.</p></div>
            <?php else: ?>
                <ul class="list">
                    <?php foreach ($overdue as $wo): ?>
                        <li class="list__item">
                            <div class="list__main">
                                <a class="list__title" href="/tickets/<?= e($wo->ticketId) ?>#os"><?= e($wo->ticketTitle) ?></a>
                                <div class="list__meta"><span class="code"><?= e($wo->code()) ?></span><span class="text-danger">venceu <?= e(relative_time($wo->deadlineAt, $view->now())) ?></span></div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="card">
            <header class="card__header"><h2><?= icon('hourglass') ?> OS sem técnico</h2></header>
            <?php if ($awaiting === []): ?>
                <div class="card__body"><p class="muted text-sm mb-0">Todas as OS já têm técnico.</p></div>
            <?php else: ?>
                <ul class="list">
                    <?php foreach ($awaiting as $wo): ?>
                        <li class="list__item">
                            <div class="list__main">
                                <a class="list__title" href="/tickets/<?= e($wo->ticketId) ?>#os"><?= e($wo->ticketTitle) ?></a>
                                <div class="list__meta"><span class="code"><?= e($wo->code()) ?></span><span>criada <?= e(relative_time($wo->createdAt, $view->now())) ?></span></div>
                            </div>
                            <?= $view->partial('priority', ['priority' => $wo->priority]) ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <?= $view->partial('notifications_card', ['notifications' => $notifications]) ?>
    </aside>
</div>
