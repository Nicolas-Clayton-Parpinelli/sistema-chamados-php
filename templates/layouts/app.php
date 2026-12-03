<?php
/** @var App\View\View $view */
/** @var string $content */
use App\Domain\Role;

$user = $view->user;
$pageTitle = $view->shared('title');
$title = is_string($pageTitle) ? $pageTitle . ' · ' . $view->appName : $view->appName;
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex">
    <title><?= e($title) ?></title>
    <link rel="icon" href="<?= e($view->asset('img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e($view->asset('css/app.css')) ?>">
    <script type="module" src="<?= e($view->asset('js/app.js')) ?>"></script>
</head>
<body>
<a class="skip-link" href="#conteudo">Pular para o conteúdo</a>
<div class="app">
    <?php if ($user !== null): ?>
    <aside class="sidebar" id="menu-principal" aria-label="Menu principal">
        <button class="icon-button sidebar__close" type="button" data-menu-close aria-label="Fechar menu"><?= icon('x') ?></button>
        <a class="brand" href="/">
            <span class="brand__mark"><?= icon('logo') ?></span>
            <span><?= e($view->appName) ?></span>
        </a>
        <nav class="nav">
            <p class="nav__label">Geral</p>
            <a class="nav__link" href="/"<?= $view->current('/') ?>><?= icon('home') ?> Painel</a>
            <a class="nav__link" href="/tickets"<?= $view->current('/tickets') ?>><?= icon('ticket') ?> <?= $user->role === Role::Client ? 'Meus chamados' : 'Chamados' ?></a>
            <?php if ($user->role->isInternal()): ?>
                <a class="nav__link" href="/work-orders"<?= $view->current('/work-orders') ?>><?= icon('clipboard') ?> Ordens de serviço</a>
            <?php endif; ?>
            <a class="nav__link" href="/notifications"<?= $view->current('/notifications') ?>>
                <?= icon('bell') ?> Notificações
                <?php if ($view->unreadNotifications() > 0): ?><span class="nav__count"><span class="sr-only">(</span><?= e($view->unreadNotifications()) ?><span class="sr-only"> não lidas)</span></span><?php endif; ?>
            </a>

            <?php if ($view->policy->viewReports($user) || $view->policy->manageUsers($user) || $view->policy->manageCompanies($user)): ?>
                <p class="nav__label">Gestão</p>
                <?php if ($view->policy->viewReports($user)): ?>
                    <a class="nav__link" href="/reports"<?= $view->current('/reports') ?>><?= icon('chart') ?> Relatórios</a>
                <?php endif; ?>
                <?php if ($view->policy->manageCompanies($user)): ?>
                    <a class="nav__link" href="/companies"<?= $view->current('/companies') ?>><?= icon('building') ?> Empresas</a>
                <?php endif; ?>
                <?php if ($view->policy->manageUsers($user)): ?>
                    <a class="nav__link" href="/users"<?= $view->current('/users') ?>><?= icon('users') ?> Usuários</a>
                <?php endif; ?>
                <?php if ($view->policy->viewAuditLog($user)): ?>
                    <a class="nav__link" href="/audit"<?= $view->current('/audit') ?>><?= icon('shield') ?> Auditoria</a>
                <?php endif; ?>
            <?php endif; ?>
        </nav>
        <div class="sidebar__footer">
            <a class="avatar" href="/profile" title="Meu perfil"><span aria-hidden="true"><?= e($user->initials()) ?></span><span class="sr-only">Meu perfil</span></a>
            <div class="user-meta">
                <strong><?= e($user->name) ?></strong>
                <span><?= e($user->role === Role::Client ? (string) $user->companyName : $user->role->label()) ?></span>
            </div>
            <form method="post" action="/logout">
                <?= $view->csrfField() ?>
                <button class="icon-button" type="submit" title="Sair" aria-label="Sair do sistema"><?= icon('logout') ?></button>
            </form>
        </div>
    </aside>
    <?php endif; ?>

    <div class="main">
        <?php if ($view->demoMode): ?>
            <aside class="demo-banner" aria-label="Aviso"><?= icon('info') ?> Ambiente de demonstração: os dados voltam ao estado inicial uma vez por dia.</aside>
        <?php endif; ?>
        <?php if ($user !== null): ?>
        <header class="topbar">
            <button class="icon-button menu-toggle" type="button" data-menu-toggle aria-controls="menu-principal" aria-expanded="false" aria-label="Abrir menu"><?= icon('menu') ?></button>
            <form class="topbar__search" method="get" action="/tickets" role="search" aria-label="Busca rápida de chamados">
                <label class="sr-only" for="busca-global">Buscar em todos os chamados</label>
                <?= icon('search') ?>
                <input class="input" id="busca-global" type="search" name="q" maxlength="<?= App\Domain\TicketFilters::SEARCH_MAX ?>" placeholder="Buscar chamado por título ou número" autocomplete="off">
                <input type="hidden" name="status" value="all">
            </form>
            <div class="topbar__actions">
                <?php if ($view->policy->createTicket($user)->allowed): ?>
                    <a class="btn btn--primary btn--sm" href="/tickets/new" aria-label="Abrir chamado"><?= icon('plus') ?> <span>Abrir chamado</span></a>
                <?php endif; ?>
                <?php $unread = $view->unreadNotifications(); ?>
                <a class="icon-button" href="/notifications" data-notification-link aria-label="<?= e($unread === 0 ? 'Notificações' : 'Notificações: ' . plural($unread, 'não lida', 'não lidas')) ?>">
                    <?= icon('bell') ?>
                    <span class="icon-button__dot" data-notification-count aria-hidden="true"<?= $unread === 0 ? ' hidden' : '' ?>><?= e($unread > 99 ? '99+' : $unread) ?></span>
                </a>
            </div>
        </header>
        <?php endif; ?>

        <main class="content" id="conteudo" tabindex="-1">
            <?= $view->partial('flash') ?>
            <?= $content ?>
        </main>
    </div>
</div>
</body>
</html>
