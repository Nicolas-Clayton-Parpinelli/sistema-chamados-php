<?php
/** @var App\View\View $view */
/** @var App\Domain\Ticket $ticket */
use App\Domain\TicketStatus;

$showResolution = $ticket->resolution !== null && in_array($ticket->status, [TicketStatus::Resolved, TicketStatus::Closed], true);
?>
<section class="card" aria-labelledby="descricao">
    <header class="card__header"><h2 id="descricao"><?= icon('message') ?> Descrição</h2></header>
    <div class="card__body">
        <p class="prose mb-0"><?= e($ticket->description) ?></p>
        <?php if ($showResolution): ?>
            <hr>
            <h3 class="mb-2 flex text-success"><?= icon('check-circle') ?> Solução aplicada</h3>
            <p class="prose mb-0"><?= e((string) $ticket->resolution) ?></p>
        <?php endif; ?>
        <?php if ($ticket->status === TicketStatus::Cancelled && $ticket->cancelReason !== null): ?>
            <hr>
            <h3 class="mb-2 flex text-danger"><?= icon('x-circle') ?> Motivo do cancelamento</h3>
            <p class="prose mb-0"><?= e($ticket->cancelReason) ?></p>
        <?php endif; ?>
    </div>
</section>
