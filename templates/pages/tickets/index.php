<?php
/** @var App\View\View $view */
/** @var list<App\Domain\Ticket> $tickets */
/** @var App\Support\Paginator $paginator */
/** @var array{status: string, priority: string, category: string, search: string, scope: string, company_id: int} $filters */
/** @var array<string, mixed> $query */
/** @var list<App\Domain\Company> $companies */
/** @var array<string, int> $counts */
use App\Domain\Category;
use App\Domain\Priority;
use App\Domain\Role;

$user = $view->user;
$isClient = $user?->role === Role::Client;
$view->share('title', $isClient ? 'Meus chamados' : 'Chamados');
$tabs = $isClient
    ? ['' => 'Todos', 'active' => 'Em andamento', 'resolved' => 'Aguardando confirmação', 'closed' => 'Encerrados']
    : ['active' => 'Em andamento', 'queue' => 'Aguardando triagem', 'awaiting_technician' => 'Aguardando técnico', 'resolved' => 'Resolvidos', '' => 'Todos'];
$tabCount = static function (string $key) use ($counts): ?int {
    return match ($key) {
        'queue' => $counts['open'] + $counts['reopened'],
        'awaiting_technician', 'resolved' => $counts[$key],
        default => null,
    };
};
?>
<div class="page-header">
    <div>
        <h1><?= $isClient ? 'Meus chamados' : 'Chamados' ?></h1>
        <p><?= $isClient ? 'Todos os chamados abertos pela sua empresa.' : 'Acompanhe, filtre e atenda os chamados das empresas clientes.' ?></p>
    </div>
    <?php if ($user !== null && $view->policy->createTicket($user)): ?>
        <div class="page-header__actions"><a class="btn btn--primary" href="/tickets/new"><?= icon('plus') ?> Abrir chamado</a></div>
    <?php endif; ?>
</div>

<section class="card">
    <nav class="tabs" aria-label="Situação">
        <?php foreach ($tabs as $key => $label):
            $count = $tabCount($key); ?>
            <a class="tab" href="<?= e($view->url('/tickets', $query, ['status' => $key === '' ? 'all' : $key, 'page' => null])) ?>"<?= $filters['status'] === $key || ($key === '' && $filters['status'] === 'all') ? ' aria-current="page"' : '' ?>>
                <?= e($label) ?><?php if ($count !== null && $count > 0): ?> <span class="tab__count"><?= e($count) ?></span><?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <form class="filters" method="get" action="/tickets" role="search">
        <input type="hidden" name="status" value="<?= e($filters['status']) ?>">
        <label class="sr-only" for="f-q">Buscar</label>
        <input class="input grow" id="f-q" type="search" name="q" value="<?= e($filters['search']) ?>" placeholder="Título, descrição ou número do chamado">
        <label class="sr-only" for="f-priority">Prioridade</label>
        <select class="input" id="f-priority" name="priority">
            <option value="">Todas as prioridades</option>
            <?php foreach (Priority::cases() as $p): ?>
                <option value="<?= e($p->value) ?>"<?= $filters['priority'] === $p->value ? ' selected' : '' ?>><?= e($p->label()) ?></option>
            <?php endforeach; ?>
        </select>
        <label class="sr-only" for="f-category">Categoria</label>
        <select class="input" id="f-category" name="category">
            <option value="">Todas as categorias</option>
            <?php foreach (Category::cases() as $c): ?>
                <option value="<?= e($c->value) ?>"<?= $filters['category'] === $c->value ? ' selected' : '' ?>><?= e($c->label()) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($companies !== []): ?>
            <label class="sr-only" for="f-company">Empresa</label>
            <select class="input" id="f-company" name="company">
                <option value="">Todas as empresas</option>
                <?php foreach ($companies as $company): ?>
                    <option value="<?= e($company->id) ?>"<?= $filters['company_id'] === $company->id ? ' selected' : '' ?>><?= e($company->name) ?></option>
                <?php endforeach; ?>
            </select>
            <label class="checkbox"><input type="checkbox" name="scope" value="mine"<?= $filters['scope'] === 'mine' ? ' checked' : '' ?>> Só os meus</label>
        <?php endif; ?>
        <button class="btn" type="submit"><?= icon('filter') ?> Filtrar</button>
    </form>

    <?php if ($tickets === []): ?>
        <?= $view->partial('empty', ['iconName' => 'search', 'title' => 'Nenhum chamado encontrado', 'text' => 'Tente outro filtro ou limpe a busca.']) ?>
    <?php else: ?>
        <div class="table-wrap">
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
                            <td class="hide-sm nowrap"><time datetime="<?= e($ticket->createdAt->format(DATE_ATOM)) ?>" title="<?= e(format_datetime($ticket->createdAt)) ?>"><?= e(relative_time($ticket->createdAt)) ?></time></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?= $view->partial('pagination', ['paginator' => $paginator, 'path' => '/tickets', 'query' => $query]) ?>
</section>
