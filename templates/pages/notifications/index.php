<?php
/** @var App\View\View $view */
/** @var list<App\Domain\Notification> $notifications */
/** @var App\Support\Paginator $paginator */
$view->share('title', 'Notificações');
?>
<div class="page-header">
    <div>
        <h1>Notificações</h1>
        <p>Avisos sobre os chamados e ordens de serviço em que você está envolvido.</p>
    </div>
    <?php if ($view->unreadNotifications() > 0): ?>
        <div class="page-header__actions">
            <form method="post" action="/notifications/read-all">
                <?= $view->csrfField() ?>
                <button class="btn" type="submit"><?= icon('check') ?> Marcar todas como lidas</button>
            </form>
        </div>
    <?php endif; ?>
</div>

<section class="card">
    <?php if ($notifications === []): ?>
        <?= $view->partial('empty', ['iconName' => 'bell', 'title' => 'Tudo em dia', 'text' => 'Você não tem notificações.']) ?>
    <?php else: ?>
        <?php foreach ($notifications as $notification): ?>
            <div class="notification<?= $notification->isRead ? '' : ' notification--unread' ?>">
                <span class="notification__dot" aria-hidden="true"></span>
                <div class="notification__body">
                    <form method="post" action="/notifications/<?= e($notification->id) ?>/open">
                        <?= $view->csrfField() ?>
                        <button class="link-button" type="submit"><?= e($notification->message) ?><?= $notification->isRead ? '' : '<span class="sr-only"> (não lida)</span>' ?></button>
                    </form>
                    <time datetime="<?= e($notification->createdAt->format(DATE_ATOM)) ?>"><?= e(format_datetime($notification->createdAt)) ?> · <?= e(relative_time($notification->createdAt, $view->now())) ?></time>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
    <?= $view->partial('pagination', ['paginator' => $paginator, 'path' => '/notifications', 'query' => []]) ?>
</section>
