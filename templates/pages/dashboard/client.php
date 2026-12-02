<?php
/** @var App\View\View $view */
/** @var array<string, int> $counts */
/** @var list<App\Domain\Ticket> $recent */
/** @var array{created: int, resolved: int, active: int, avg_resolution_hours: ?float, avg_first_response_minutes: ?float, sla_rate: ?float, overdue: int, reopened: int} $summary */
/** @var list<App\Domain\Notification> $notifications */
$view->share('title', 'Painel');
$awaitingConfirmation = $counts['resolved'];
?>
<div class="page-header">
    <div>
        <h1>Olá, <?= e($view->user?->firstName()) ?></h1>
        <p>Acompanhe os chamados de <?= e($view->user?->companyName) ?>.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--primary" href="/tickets/new"><?= icon('plus') ?> Abrir chamado</a>
    </div>
</div>

<?php if ($awaitingConfirmation > 0): ?>
    <div class="alert alert--info" role="status">
        <?= icon('info') ?>
        <p><strong><?= e($awaitingConfirmation) ?> chamado(s) resolvido(s) aguardando a sua confirmação.</strong>
        Confira se o problema foi solucionado e encerre, ou reabra se ainda houver algo errado. <a href="/tickets?status=resolved">Ver chamados resolvidos</a></p>
    </div>
<?php endif; ?>

<section class="stats" aria-label="Indicadores">
    <a class="stat" href="/tickets?status=active">
        <span class="stat__icon"><?= icon('ticket') ?></span>
        <div><div class="stat__label">Em andamento</div><div class="stat__value"><?= e($summary['active']) ?></div></div>
    </a>
    <a class="stat" href="/tickets?status=resolved">
        <span class="stat__icon stat__icon--warning"><?= icon('check-circle') ?></span>
        <div><div class="stat__label">Aguardando sua confirmação</div><div class="stat__value"><?= e($awaitingConfirmation) ?></div></div>
    </a>
    <div class="stat">
        <span class="stat__icon stat__icon--success"><?= icon('clock') ?></span>
        <div><div class="stat__label">Tempo médio de solução</div><div class="stat__value"><?= e(format_hours($summary['avg_resolution_hours'])) ?></div><div class="stat__hint">últimos 30 dias</div></div>
    </div>
    <div class="stat">
        <span class="stat__icon stat__icon--violet"><?= icon('zap') ?></span>
        <div><div class="stat__label">Primeira resposta</div><div class="stat__value"><?= $summary['avg_first_response_minutes'] === null ? '—' : e(format_hours($summary['avg_first_response_minutes'] / 60)) ?></div><div class="stat__hint">tempo médio até a triagem</div></div>
    </div>
</section>

<div class="grid grid--sidebar">
    <section class="card">
        <header class="card__header">
            <h2><?= icon('ticket') ?> Chamados recentes</h2>
            <a class="btn btn--sm btn--ghost" href="/tickets">Ver todos <?= icon('arrow-right') ?></a>
        </header>
        <?php if ($recent === []): ?>
            <?= $view->partial('empty', ['title' => 'Nenhum chamado ainda', 'text' => 'Quando algo der problema, abra um chamado e a nossa equipe entra em ação.']) ?>
        <?php else: ?>
            <?= $view->partial('ticket_list', ['tickets' => $recent, 'showCompany' => false]) ?>
        <?php endif; ?>
    </section>
    <aside class="stack">
        <?= $view->partial('notifications_card', ['notifications' => $notifications]) ?>
    </aside>
</div>
