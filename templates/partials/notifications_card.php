<?php
/** @var App\View\View $view */
/** @var list<App\Domain\Notification> $notifications */
?>
<section class="card">
    <header class="card__header">
        <h2><?= icon('bell') ?> Notificações</h2>
        <a class="btn btn--sm btn--ghost" href="/notifications">Ver todas<span class="sr-only"> as notificações</span> <?= icon('arrow-right') ?></a>
    </header>
    <?php if ($notifications === []): ?>
        <div class="card__body"><p class="muted text-sm mb-0">Você não tem notificações.</p></div>
    <?php else: ?>
        <?php foreach ($notifications as $notification): ?>
            <div class="notification<?= $notification->isRead ? '' : ' notification--unread' ?>">
                <span class="notification__dot" aria-hidden="true"></span>
                <div class="notification__body">
                    <form method="post" action="/notifications/<?= e($notification->id) ?>/open">
                        <?= $view->csrfField() ?>
                        <button class="link-button" type="submit"><?= e($notification->message) ?><?= $notification->isRead ? '' : '<span class="sr-only"> (não lida)</span>' ?></button>
                    </form>
                    <time datetime="<?= e($notification->createdAt->format(DATE_ATOM)) ?>"><?= e(relative_time($notification->createdAt, $view->now())) ?></time>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
