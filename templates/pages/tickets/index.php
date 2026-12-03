<?php
/** @var App\View\View $view */
/** @var App\Service\TicketList $list */
/** @var App\Domain\TicketFilters $filters */
/** @var list<App\Domain\Company> $companies */
use App\Domain\Category;
use App\Domain\Priority;
use App\Domain\Role;
use App\Domain\TicketListView;
use App\Domain\TicketStatus;

$user = $view->user;
$isClient = $user?->role === Role::Client;
$view->share('title', $isClient ? 'Meus chamados' : 'Chamados');
$counts = $list->counts;
$query = $filters->toQuery();
/** @var list<array{0: TicketListView|TicketStatus, 1: string, 2: int|null}> $tabs aba, rótulo, contador */
$tabs = $isClient
    ? [
        [TicketListView::All, 'Todos', null],
        [TicketListView::Active, 'Em andamento', null],
        [TicketStatus::Resolved, 'Aguardando sua confirmação', $counts['resolved'] ?? 0],
        [TicketStatus::Closed, 'Encerrados', null],
    ]
    : [
        [TicketListView::Active, 'Em andamento', null],
        [TicketListView::Queue, 'Aguardando triagem', ($counts['open'] ?? 0) + ($counts['reopened'] ?? 0)],
        [TicketStatus::AwaitingTechnician, 'Aguardando técnico', $counts['awaiting_technician'] ?? 0],
        [TicketStatus::Resolved, 'Resolvidos', $counts['resolved'] ?? 0],
        [TicketListView::All, 'Todos', null],
    ];
$tickets = $list->tickets;
?>
<div class="page-header">
    <div>
        <h1><?= $isClient ? 'Meus chamados' : 'Chamados' ?></h1>
        <p><?= $isClient ? 'Todos os chamados abertos pela sua empresa.' : 'Acompanhe, filtre e atenda os chamados das empresas clientes.' ?></p>
    </div>
</div>

<section class="card">
    <nav class="tabs" aria-label="Situação">
        <?php foreach ($tabs as [$tab, $label, $count]): ?>
            <a class="tab" href="<?= e($view->url('/tickets', $query, ['status' => $tab->value, 'page' => null])) ?>"<?= $filters->status === $tab ? ' aria-current="page"' : '' ?>>
                <?= e($label) ?><?php if ($count !== null && $count > 0): ?> <span class="tab__count"><span class="sr-only">(</span><?= e($count) ?><span class="sr-only">)</span></span><?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <form class="filters" method="get" action="/tickets" role="search">
        <input type="hidden" name="status" value="<?= e($filters->status->value) ?>">
        <label class="sr-only" for="f-q">Buscar chamados</label>
        <input class="input grow" id="f-q" type="search" name="q" maxlength="<?= App\Domain\TicketFilters::SEARCH_MAX ?>" value="<?= e($filters->search) ?>" placeholder="Título, descrição ou número (ex.: CH-00012)">
        <label class="sr-only" for="f-priority">Prioridade</label>
        <select class="input" id="f-priority" name="priority">
            <option value="">Todas as prioridades</option>
            <?php foreach (Priority::cases() as $p): ?>
                <option value="<?= e($p->value) ?>"<?= $filters->priority === $p ? ' selected' : '' ?>><?= e($p->label()) ?></option>
            <?php endforeach; ?>
        </select>
        <label class="sr-only" for="f-category">Categoria</label>
        <select class="input" id="f-category" name="category">
            <option value="">Todas as categorias</option>
            <?php foreach (Category::cases() as $c): ?>
                <option value="<?= e($c->value) ?>"<?= $filters->category === $c ? ' selected' : '' ?>><?= e($c->label()) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($companies !== []): ?>
            <label class="sr-only" for="f-company">Empresa</label>
            <select class="input" id="f-company" name="company">
                <option value="">Todas as empresas</option>
                <?php foreach ($companies as $company): ?>
                    <option value="<?= e($company->id) ?>"<?= $filters->companyId === $company->id ? ' selected' : '' ?>><?= e($company->name) ?></option>
                <?php endforeach; ?>
            </select>
            <label class="checkbox"><input type="checkbox" name="scope" value="mine"<?= $filters->mine ? ' checked' : '' ?>> Só os meus</label>
        <?php endif; ?>
        <button class="btn" type="submit"><?= icon('filter') ?> Filtrar</button>
    </form>

    <?php if ($tickets === []): ?>
        <?php $filtered = $filters->search !== '' || $filters->priority !== null || $filters->category !== null || $filters->companyId !== null || $filters->mine; ?>
        <?= $view->partial('empty', $filtered
            ? ['iconName' => 'search', 'title' => 'Nenhum chamado com esses filtros', 'text' => 'Tente outro filtro ou limpe a busca.', 'action' => ['href' => $view->url('/tickets', ['status' => $filters->status->value]), 'label' => 'Limpar filtros']]
            : ['iconName' => 'inbox', 'title' => 'Nenhum chamado aqui', 'text' => $isClient ? 'Quando sua empresa abrir um chamado, ele aparece nesta lista.' : 'Nada nesta situação no momento.']) ?>
    <?php else: ?>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Tabela de chamados">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Chamado</th>
                        <?php if (!$isClient): ?><th scope="col" class="hide-sm">Empresa</th><?php endif; ?>
                        <th scope="col">Situação</th>
                        <th scope="col" class="hide-sm">Prioridade</th>
                        <th scope="col" class="hide-sm">Responsável</th>
                        <th scope="col" class="hide-sm">Aberto</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tickets as $ticket): ?>
                        <tr>
                            <td>
                                <a class="table__title" href="/tickets/<?= e($ticket->id) ?>"><?= e($ticket->title) ?></a>
                                <span class="table__sub"><span class="code"><?= e($ticket->code()) ?></span> · <?= e($ticket->category->label()) ?></span>
                            </td>
                            <?php if (!$isClient): ?><td class="hide-sm"><?= e($ticket->companyName) ?></td><?php endif; ?>
                            <td><span class="badge badge--<?= e($ticket->status->tone()) ?>"><?= e($ticket->status->label()) ?></span></td>
                            <td class="hide-sm"><?= $view->partial('priority', ['priority' => $ticket->priority]) ?></td>
                            <td class="hide-sm"><?= $ticket->assignedToName !== null ? e($ticket->assignedToName) : '<span class="muted">—</span>' ?></td>
                            <td class="hide-sm nowrap"><time datetime="<?= e($ticket->createdAt->format(DATE_ATOM)) ?>" title="<?= e(format_datetime($ticket->createdAt)) ?>"><?= e(relative_time($ticket->createdAt, $view->now())) ?></time></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?= $view->partial('pagination', ['paginator' => $list->paginator, 'path' => '/tickets', 'query' => $query]) ?>
</section>
