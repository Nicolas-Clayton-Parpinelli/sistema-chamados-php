<?php
/** @var App\View\View $view */
/** @var App\Domain\Ticket $ticket */
?>
<div class="page-header">
    <div class="ticket-head">
        <span class="category-icon" title="<?= e($ticket->category->label()) ?>"><?= icon($ticket->category->icon()) ?></span>
        <div>
            <nav class="breadcrumb" aria-label="Você está em"><a href="/tickets">Chamados</a> <?= icon('chevron-right') ?> <span class="code" aria-current="page"><?= e($ticket->code()) ?></span></nav>
            <h1><?= e($ticket->title) ?></h1>
            <div class="ticket-meta">
                <span class="badge badge--<?= e($ticket->status->tone()) ?>"><?= e($ticket->status->label()) ?></span>
                <?= $view->partial('priority', ['priority' => $ticket->priority]) ?>
                <span><?= icon('building') ?><?= e($ticket->companyName) ?></span>
                <span><?= icon('clock') ?>aberto <?= e(relative_time($ticket->createdAt, $view->now())) ?> por <?= e($ticket->openedByName) ?></span>
                <?php if ($ticket->reopenCount > 0): ?><span class="badge badge--warning badge--plain">Reaberto <?= e($ticket->reopenCount) ?>×</span><?php endif; ?>
            </div>
        </div>
    </div>
</div>
