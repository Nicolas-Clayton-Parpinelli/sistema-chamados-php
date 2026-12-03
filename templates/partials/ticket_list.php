<?php
/** @var App\View\View $view */
/** @var list<App\Domain\Ticket> $tickets */
$showCompany = !isset($showCompany) || $showCompany === true;
?>
<ul class="list">
    <?php foreach ($tickets as $ticket): ?>
        <li class="list__item">
            <span class="category-icon" aria-hidden="true"><?= icon($ticket->category->icon()) ?></span>
            <div class="list__main">
                <a class="list__title" href="/tickets/<?= e($ticket->id) ?>"><?= e($ticket->title) ?></a>
                <div class="list__meta">
                    <span class="code"><?= e($ticket->code()) ?></span>
                    <span><?= e($ticket->category->label()) ?></span>
                    <?php if ($showCompany): ?><span><?= icon('building') ?><?= e($ticket->companyName) ?></span><?php endif; ?>
                    <span><?= icon('clock') ?><time datetime="<?= e($ticket->createdAt->format(DATE_ATOM)) ?>"><?= e(relative_time($ticket->createdAt, $view->now())) ?></time></span>
                </div>
            </div>
            <div class="list__aside">
                <span class="badge badge--<?= e($ticket->status->tone()) ?>"><?= e($ticket->status->label()) ?></span>
                <?= $view->partial('priority', ['priority' => $ticket->priority]) ?>
            </div>
        </li>
    <?php endforeach; ?>
</ul>
