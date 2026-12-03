<?php
/** @var App\View\View $view */
/** @var App\Service\TicketDetails $details */
use App\Domain\Role;
use App\Domain\TicketStatus;

$ticket = $details->ticket;
$user = $view->user;
assert($user !== null);
$view->share('title', $ticket->code() . ' · ' . $ticket->title);
$past = array_values(array_filter($details->workOrders, static fn (App\Domain\WorkOrder $w): bool => !$w->status->isActive()));
?>
<?= $view->partial('ticket/header', ['ticket' => $ticket]) ?>

<?php if ($ticket->status === TicketStatus::Resolved && $user->role === Role::Client && $view->policy->closeTicket($user, $ticket)->allowed): ?>
    <div class="alert alert--info" role="status">
        <?= icon('check-circle') ?>
        <p><strong>O atendimento foi concluído.</strong> Confira se está tudo certo: confirme para encerrar o chamado ou reabra explicando o que ainda não funciona.</p>
    </div>
<?php endif; ?>

<?php $actions = $view->partial('ticket/actions', ['ticket' => $ticket, 'workOrder' => $details->activeWorkOrder, 'staff' => $details->staff]); ?>
<div class="grid grid--sidebar ticket-layout<?= trim($actions) === '' ? ' ticket-layout--no-actions' : '' ?>">
    <?php if (trim($actions) !== ''): ?>
        <?php /* Primeiro no HTML: no celular e no leitor de tela, a próxima ação vem logo depois do título. */ ?>
        <div class="ticket-layout__actions"><?= $actions ?></div>
    <?php endif; ?>
    <div class="stack ticket-layout__main">
        <?= $view->partial('ticket/description', ['ticket' => $ticket]) ?>
        <?php if ($details->activeWorkOrder !== null): ?>
            <?= $view->partial('ticket/work_order', ['workOrder' => $details->activeWorkOrder, 'technicians' => $details->technicians]) ?>
        <?php endif; ?>
        <?= $view->partial('ticket/comments', ['ticket' => $ticket, 'comments' => $details->comments]) ?>
        <?= $view->partial('ticket/timeline', ['events' => $details->events]) ?>
    </div>

    <aside class="stack ticket-layout__aside" aria-label="Dados do chamado">
        <?= $view->partial('ticket/details', ['ticket' => $ticket]) ?>
        <?= $view->partial('ticket/attachments', ['ticket' => $ticket, 'attachments' => $details->attachments]) ?>
        <?php if ($past !== []): ?>
            <?= $view->partial('ticket/past_work_orders', ['workOrders' => $past]) ?>
        <?php endif; ?>
    </aside>
</div>
