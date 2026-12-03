<?php
/** @var App\View\View $view */
/** @var list<App\Domain\User> $users */
/** @var App\Support\Paginator $paginator */
/** @var array{search: string, role: App\Domain\Role|null, status: App\Domain\ActivityFilter|null} $filters */
/** @var array<string, mixed> $query */
/** @var list<int> $protectedIds contas da demonstração, que não podem ser desativadas */
/** @var list<int> $lockedIds com o login bloqueado agora por tentativas erradas */
use App\Domain\Role;

$view->share('title', 'Usuários');
$me = $view->user;
?>
<div class="page-header">
    <div>
        <h1>Usuários</h1>
        <p>Equipe interna (administradores, atendentes e técnicos) e usuários das empresas clientes.</p>
    </div>
    <div class="page-header__actions"><a class="btn btn--primary" href="/users/new"><?= icon('user-plus') ?> Novo usuário</a></div>
</div>

<section class="card">
    <form class="filters" method="get" action="/users" role="search">
        <label class="sr-only" for="u-q">Buscar usuários</label>
        <input class="input grow" id="u-q" type="search" name="q" value="<?= e($filters['search']) ?>" placeholder="Nome ou e-mail">
        <label class="sr-only" for="u-role">Perfil</label>
        <select class="input" id="u-role" name="role">
            <option value="">Todos os perfis</option>
            <?php foreach (Role::cases() as $role): ?>
                <option value="<?= e($role->value) ?>"<?= $filters['role'] === $role ? ' selected' : '' ?>><?= e($role->label()) ?></option>
            <?php endforeach; ?>
        </select>
        <label class="sr-only" for="u-status">Situação</label>
        <select class="input" id="u-status" name="status">
            <option value="">Ativos e inativos</option>
            <option value="active"<?= $filters['status'] === App\Domain\ActivityFilter::Active ? ' selected' : '' ?>>Somente ativos</option>
            <option value="inactive"<?= $filters['status'] === App\Domain\ActivityFilter::Inactive ? ' selected' : '' ?>>Somente inativos</option>
        </select>
        <button class="btn" type="submit"><?= icon('filter') ?> Filtrar</button>
    </form>

    <?php if ($users === []): ?>
        <?= $view->partial('empty', ['iconName' => 'users', 'title' => 'Nenhum usuário encontrado', 'text' => 'Ajuste os filtros ou cadastre um novo usuário.']) ?>
    <?php else: ?>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Tabela de usuários">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Nome</th>
                        <th scope="col">Perfil</th>
                        <th scope="col" class="hide-sm">Empresa</th>
                        <th scope="col" class="hide-sm">Último acesso</th>
                        <th scope="col">Situação</th>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $row):
                        $role = $row->role;
                        $active = $row->isActive;
                        $lastLogin = $row->lastLoginAt; ?>
                        <tr>
                            <td>
                                <span class="table__title"><?= e($row->name) ?></span>
                                <span class="table__sub"><?= e($row->email) ?></span>
                            </td>
                            <td><span class="badge badge--plain badge--<?= $role->isStaff() ? 'primary' : ($role === Role::Technician ? 'violet' : 'neutral') ?>"><?= e($role->label()) ?></span></td>
                            <td class="hide-sm"><?= $row->companyName !== null ? e($row->companyName) : '<span class="muted">Equipe interna</span>' ?></td>
                            <td class="hide-sm nowrap"><?= $lastLogin !== null ? e(relative_time($lastLogin, $view->now())) : '<span class="muted">Nunca</span>' ?></td>
                            <td>
                                <span class="badge badge--<?= $active ? 'success' : 'neutral' ?>"><?= $active ? 'Ativo' : 'Inativo' ?></span>
                                <?php if (in_array($row->id, $lockedIds, true)): ?><span class="badge badge--danger"><?= icon('lock') ?> Login bloqueado</span><?php endif; ?>
                            </td>
                            <td class="num nowrap">
                                <a class="btn btn--sm btn--ghost" href="/users/<?= e($row->id) ?>/edit"><?= icon('edit') ?> Editar</a>
                                <?php if (in_array($row->id, $lockedIds, true)): ?>
                                    <form class="inline-form" method="post" action="/users/<?= e($row->id) ?>/unlock" data-confirm="Liberar o login desta pessoa? Confirme antes com ela que as tentativas não eram dela.">
                                        <?= $view->csrfField() ?>
                                        <button class="btn btn--sm" type="submit"><?= icon('lock') ?> Desbloquear</button>
                                    </form>
                                <?php endif; ?>
                                <?php if (in_array($row->id, $protectedIds, true)): ?>
                                    <span class="table__note"><?= icon('lock') ?> Conta fixa da demonstração</span>
                                <?php elseif ($row->id !== $me?->id): ?>
                                    <form class="inline-form" method="post" action="/users/<?= e($row->id) ?>/toggle"<?= $active ? ' data-confirm="Desativar este usuário? Ele não conseguirá mais entrar."' : '' ?>>
                                        <?= $view->csrfField() ?>
                                        <input type="hidden" name="active" value="<?= $active ? '0' : '1' ?>">
                                        <button class="btn btn--sm <?= $active ? 'btn--danger' : '' ?>" type="submit"><?= $active ? 'Desativar' : 'Reativar' ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?= $view->partial('pagination', ['paginator' => $paginator, 'path' => '/users', 'query' => $query]) ?>
</section>
