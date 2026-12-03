<?php
/** @var App\View\View $view */
/** @var list<App\Domain\Company> $companies */
/** @var App\Support\Paginator $paginator */
/** @var array{search: string, status: App\Domain\ActivityFilter|null} $filters */
/** @var array<string, mixed> $query */
$view->share('title', 'Empresas');
?>
<div class="page-header">
    <div>
        <h1>Empresas clientes</h1>
        <p>Empresas atendidas pelo suporte. Usuários de uma empresa desativada não conseguem entrar.</p>
    </div>
    <div class="page-header__actions"><a class="btn btn--primary" href="/companies/new"><?= icon('plus') ?> Nova empresa</a></div>
</div>

<section class="card">
    <form class="filters" method="get" action="/companies" role="search">
        <label class="sr-only" for="c-q">Buscar empresas</label>
        <input class="input grow" id="c-q" type="search" name="q" value="<?= e($filters['search']) ?>" placeholder="Nome, e-mail ou CNPJ">
        <label class="sr-only" for="c-status">Situação</label>
        <select class="input" id="c-status" name="status">
            <option value="">Ativas e inativas</option>
            <option value="active"<?= $filters['status'] === App\Domain\ActivityFilter::Active ? ' selected' : '' ?>>Somente ativas</option>
            <option value="inactive"<?= $filters['status'] === App\Domain\ActivityFilter::Inactive ? ' selected' : '' ?>>Somente inativas</option>
        </select>
        <button class="btn" type="submit"><?= icon('filter') ?> Filtrar</button>
    </form>

    <?php if ($companies === []): ?>
        <?= $view->partial('empty', ['iconName' => 'building', 'title' => 'Nenhuma empresa encontrada', 'text' => 'Ajuste a busca ou cadastre uma nova empresa.']) ?>
    <?php else: ?>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Tabela de empresas">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Empresa</th>
                        <th scope="col" class="hide-sm">Cidade</th>
                        <th scope="col" class="num">Chamados abertos</th>
                        <th scope="col" class="num hide-sm">Total</th>
                        <th scope="col" class="num hide-sm">Usuários</th>
                        <th scope="col">Situação</th>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($companies as $company): ?>
                        <tr>
                            <td>
                                <a class="table__title" href="/tickets?status=all&amp;company=<?= e($company->id) ?>"><?= e($company->name) ?></a>
                                <span class="table__sub"><?= e($company->formattedCnpj()) ?> · <?= e($company->email) ?></span>
                            </td>
                            <td class="hide-sm"><?= e(trim(($company->city ?? '') . ($company->state !== null ? '/' . $company->state : ''), '/')) ?: '<span class="muted">—</span>' ?></td>
                            <td class="num"><?= e($company->openTickets) ?></td>
                            <td class="num hide-sm"><?= e($company->totalTickets) ?></td>
                            <td class="num hide-sm"><?= e($company->userCount) ?></td>
                            <td><span class="badge badge--<?= $company->isActive ? 'success' : 'neutral' ?>"><?= $company->isActive ? 'Ativa' : 'Inativa' ?></span></td>
                            <td class="num nowrap">
                                <a class="btn btn--sm btn--ghost" href="/companies/<?= e($company->id) ?>/edit"><?= icon('edit') ?> Editar</a>
                                <form class="inline-form" method="post" action="/companies/<?= e($company->id) ?>/toggle"<?= $company->isActive ? ' data-confirm="Desativar esta empresa? Os usuários dela não conseguirão mais entrar."' : '' ?>>
                                    <?= $view->csrfField() ?>
                                    <input type="hidden" name="active" value="<?= $company->isActive ? '0' : '1' ?>">
                                    <button class="btn btn--sm <?= $company->isActive ? 'btn--danger' : '' ?>" type="submit"><?= $company->isActive ? 'Desativar' : 'Reativar' ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?= $view->partial('pagination', ['paginator' => $paginator, 'path' => '/companies', 'query' => $query]) ?>
</section>
