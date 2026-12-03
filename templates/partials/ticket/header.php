<?php
/** @var App\View\View $view */
/** @var App\Domain\Ticket $ticket */
?>
<div class="page-header">
    <div class="ticket-head">
        <span class="category-icon" aria-hidden="true"><?= icon($ticket->category->icon()) ?></span>
        <div>
            <?= $view->partial('breadcrumb', ['items' => [['Chamados', '/tickets'], [$ticket->code()]]]) ?>
            <h1><?= e($ticket->title) ?></h1>
            <div class="ticket-meta">
                <span class="badge badge--<?= e($ticket->status->tone()) ?>"><?= e($ticket->status->label()) ?></span>
                <?= $view->partial('priority', ['priority' => $ticket->priority]) ?>
                <span><?= icon('tag') ?><?= e($ticket->category->label()) ?></span>
                <span><?= icon('building') ?><?= e($ticket->companyName) ?></span>
                <span><?= icon('clock') ?>aberto <?= e(relative_time($ticket->createdAt, $view->now())) ?> por <?= e($ticket->openedByName) ?></span>
                <?php if ($ticket->reopenCount > 0): ?><span class="badge badge--rose badge--plain">Reaberto <?= e($ticket->reopenCount) ?>×</span><?php endif; ?>
            </div>
        </div>
    </div>
</div>
