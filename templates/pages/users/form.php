<?php
/** @var App\View\View $view */
/** @var App\Domain\User|null $editing */
/** @var list<App\Domain\Company> $companies */
/** @var bool $protected */
use App\Domain\Limits;
use App\Domain\Role;

$isEdit = $editing !== null;
$view->share('title', $isEdit ? 'Editar usuário' : 'Novo usuário');
$role = $view->old('role', $editing?->role->value ?? 'attendant');
?>
<div class="page-header">
    <div>
        <div class="breadcrumb"><a href="/users">Usuários</a> <?= icon('chevron-right') ?> <?= $isEdit ? e($editing->name) : 'Novo' ?></div>
        <h1><?= $isEdit ? 'Editar usuário' : 'Novo usuário' ?></h1>
    </div>
</div>

<section class="card">
    <form class="form card__body" method="post" action="<?= $isEdit ? '/users/' . e($editing->id) : '/users' ?>" novalidate>
        <?= $view->csrfField() ?>
        <?php if ($protected): ?>
            <div class="alert alert--warning mb-0"><?= icon('lock') ?><p>Conta de demonstração: e-mail, perfil e senha ficam bloqueados para que todos os visitantes consigam entrar.</p></div>
        <?php endif; ?>
        <div class="form-row">
            <div class="field">
                <label for="name">Nome completo <span class="required" aria-hidden="true">*</span></label>
                <input class="input" id="name" name="name" required minlength="<?= Limits::NAME_MIN ?>" maxlength="<?= Limits::NAME_MAX ?>" value="<?= e($view->old('name', $editing->name ?? '')) ?>"<?= $view->fieldAttrs('name') ?>>
                <?= $view->fieldError('name') ?>
            </div>
            <div class="field">
                <label for="email">E-mail <span class="required" aria-hidden="true">*</span></label>
                <input class="input" id="email" name="email" type="email" required maxlength="<?= Limits::EMAIL_MAX ?>" value="<?= e($view->old('email', $editing->email ?? '')) ?>"<?= $view->fieldAttrs('email') ?><?= $protected ? ' readonly' : '' ?>>
                <?= $view->fieldError('email') ?>
            </div>
        </div>
        <div class="form-row">
            <div class="field">
                <label for="role">Perfil <span class="required" aria-hidden="true">*</span></label>
                <select class="input" id="role" name="role" required aria-describedby="role-hint"<?= $view->fieldAttrs('role') ?>>
                    <?php foreach (Role::cases() as $option): ?>
                        <option value="<?= e($option->value) ?>"<?= $role === $option->value ? ' selected' : '' ?><?= $protected && $role !== $option->value ? ' disabled' : '' ?>><?= e($option->label()) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="field__hint" id="role-hint">Cliente: usuário de uma empresa atendida. Os outros perfis são da equipe interna.</p>
                <?= $view->fieldError('role') ?>
            </div>
            <div class="field">
                <label for="company_id">Empresa (somente para clientes)</label>
                <select class="input" id="company_id" name="company_id"<?= $view->fieldAttrs('company_id') ?>>
                    <option value="">—</option>
                    <?php foreach ($companies as $company): ?>
                        <option value="<?= e($company->id) ?>"<?= $view->old('company_id', (string) ($editing->companyId ?? '')) === (string) $company->id ? ' selected' : '' ?>><?= e($company->name) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $view->fieldError('company_id') ?>
            </div>
        </div>
        <div class="field">
            <label for="phone">Telefone</label>
            <input class="input" id="phone" name="phone" type="tel" maxlength="20" value="<?= e($view->old('phone', (string) ($editing->phone ?? ''))) ?>"<?= $view->fieldAttrs('phone') ?>>
            <?= $view->fieldError('phone') ?>
        </div>
        <?php if (!$protected): ?>
            <div class="form-row">
                <div class="field">
                    <label for="password"><?= $isEdit ? 'Nova senha (deixe em branco para manter)' : 'Senha' ?><?= $isEdit ? '' : ' <span class="required" aria-hidden="true">*</span>' ?></label>
                    <input class="input" id="password" name="password" type="password" autocomplete="new-password" minlength="<?= Limits::PASSWORD_MIN ?>" maxlength="<?= Limits::PASSWORD_MAX_BYTES ?>" aria-describedby="pw-hint"<?= $isEdit ? '' : ' required' ?><?= $view->fieldAttrs('password') ?>>
                    <p class="field__hint" id="pw-hint">Mínimo de 8 caracteres, com letras e números.</p>
                    <?= $view->fieldError('password') ?>
                </div>
                <div class="field">
                    <label for="password_confirmation">Confirme a senha</label>
                    <input class="input" id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password"<?= $view->fieldAttrs('password_confirmation') ?>>
                    <?= $view->fieldError('password_confirmation') ?>
                </div>
            </div>
        <?php endif; ?>
        <div class="form-actions">
            <a class="btn btn--ghost" href="/users">Cancelar</a>
            <button class="btn btn--primary" type="submit"><?= $isEdit ? 'Salvar alterações' : 'Cadastrar usuário' ?></button>
        </div>
    </form>
</section>
