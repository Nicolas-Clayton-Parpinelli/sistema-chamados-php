<?php
/** @var App\View\View $view */
/** @var App\Domain\Ticket $ticket */
?>
<section class="card" aria-labelledby="detalhes-title">
    <header class="card__header"><h2 id="detalhes-title"><?= icon('info') ?> Detalhes</h2></header>
    <div class="card__body">
        <dl class="details">
            <dt>Número</dt><dd class="code"><?= e($ticket->code()) ?></dd>
            <dt>Empresa</dt><dd><?= e($ticket->companyName) ?></dd>
            <dt>Aberto por</dt><dd><?= e($ticket->openedByName) ?></dd>
            <dt>Responsável</dt><dd><?= $ticket->assignedToName !== null ? e($ticket->assignedToName) : '<span class="muted">Aguardando triagem</span>' ?></dd>
            <dt>Categoria</dt><dd><?= e($ticket->category->label()) ?></dd>
            <dt>Aberto em</dt><dd><?= e(format_datetime($ticket->createdAt)) ?></dd>
            <?php if ($ticket->resolvedAt !== null): ?><dt>Resolvido em</dt><dd><?= e(format_datetime($ticket->resolvedAt)) ?></dd><?php endif; ?>
            <?php if ($ticket->closedAt !== null): ?><dt>Encerrado em</dt><dd><?= e(format_datetime($ticket->closedAt)) ?></dd><?php endif; ?>
            <?php if ($ticket->address !== null): ?><dt>Local</dt><dd><?= e($ticket->address) ?></dd><?php endif; ?>
        </dl>
    </div>
</section>
