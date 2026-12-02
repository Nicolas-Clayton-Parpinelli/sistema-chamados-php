<?php
/** @var App\View\View $view */
/** @var list<App\Domain\TicketEvent> $events */
?>
<section class="card" aria-labelledby="historico-title">
    <header class="card__header"><h2 id="historico-title"><?= icon('clock') ?> Linha do tempo</h2></header>
    <div class="card__body">
        <ol class="timeline">
            <?php foreach ($events as $event): ?>
                <li class="timeline__item">
                    <span class="timeline__dot" aria-hidden="true"><?= icon($event->type->icon()) ?></span>
                    <div class="timeline__body">
                        <p><?= e($event->description) ?><?php if ($event->userName !== null): ?> <span class="muted">— <?= e($event->userName) ?></span><?php endif; ?></p>
                        <time datetime="<?= e($event->createdAt->format(DATE_ATOM)) ?>"><?= e(format_datetime($event->createdAt)) ?></time>
                    </div>
                </li>
            <?php endforeach; ?>
        </ol>
    </div>
</section>
