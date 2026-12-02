<?php
/** @var App\View\View $view */
/** @var bool $protected */
use App\Domain\Limits;
$view->share('title', 'Meu perfil');
$user = $view->user;
assert($user !== null);
?>
<div class="page-header">
    <div>
        <h1>Meu perfil</h1>
        <p>Seus dados de contato e a sua senha de acesso.</p>
    </div>
</div>

<div class="grid grid--2">
    <section class="card">
        <header class="card__header"><h2><?= icon('user') ?> Dados pessoais</h2></header>
        <form class="form card__body" method="post" action="/profile" novalidate>
            <?= $view->csrfField() ?>
            <div class="field">
                <label for="name">Nome <span class="required" aria-hidden="true">*</span></label>
                <input class="input" id="name" name="name" required minlength="<?= Limits::NAME_MIN ?>" maxlength="<?= Limits::NAME_MAX ?>" autocomplete="name" value="<?= e($view->old('name', $user->name)) ?>"<?= $view->fieldAttrs('name') ?>>
                <?= $view->fieldError('name') ?>
            </div>
            <div class="field">
                <label for="email">E-mail</label>
                <input class="input" id="email" value="<?= e($user->email) ?>" disabled aria-describedby="email-hint">
                <p class="field__hint" id="email-hint">Para trocar o e-mail, fale com o administrador.</p>
            </div>
            <div class="field">
                <label for="phone">Telefone</label>
                <input class="input" id="phone" name="phone" type="tel" maxlength="20" autocomplete="tel" placeholder="(18) 99999-0000" value="<?= e($view->old('phone', (string) $user->phone)) ?>"<?= $view->fieldAttrs('phone') ?>>
                <?= $view->fieldError('phone') ?>
            </div>
            <dl class="details">
                <dt>Perfil</dt><dd><?= e($user->role->label()) ?></dd>
                <?php if ($user->companyName !== null): ?><dt>Empresa</dt><dd><?= e($user->companyName) ?></dd><?php endif; ?>
            </dl>
            <div class="form-actions"><button class="btn btn--primary" type="submit">Salvar</button></div>
        </form>
    </section>

    <section class="card">
        <header class="card__header"><h2><?= icon('lock') ?> Alterar senha</h2></header>
        <?php if ($protected): ?>
            <div class="card__body"><p class="muted mb-0">A senha das contas de demonstração não pode ser alterada, para que todos os visitantes consigam entrar.</p></div>
        <?php else: ?>
            <form class="form card__body" method="post" action="/profile/password" novalidate>
                <?= $view->csrfField() ?>
                <div class="field">
                    <label for="current_password">Senha atual</label>
                    <input class="input" id="current_password" name="current_password" type="password" autocomplete="current-password" required<?= $view->fieldAttrs('current_password') ?>>
                    <?= $view->fieldError('current_password') ?>
                </div>
                <div class="field">
                    <label for="password">Nova senha</label>
                    <input class="input" id="password" name="password" type="password" autocomplete="new-password" minlength="<?= Limits::PASSWORD_MIN ?>" maxlength="<?= Limits::PASSWORD_MAX_BYTES ?>" required aria-describedby="password-hint"<?= $view->fieldAttrs('password') ?>>
                    <p class="field__hint" id="password-hint">Mínimo de 8 caracteres, com letras e números.</p>
                    <?= $view->fieldError('password') ?>
                </div>
                <div class="field">
                    <label for="password_confirmation">Confirme a nova senha</label>
                    <input class="input" id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required<?= $view->fieldAttrs('password_confirmation') ?>>
                    <?= $view->fieldError('password_confirmation') ?>
                </div>
                <div class="form-actions"><button class="btn btn--primary" type="submit">Alterar senha</button></div>
            </form>
        <?php endif; ?>
    </section>
</div>
