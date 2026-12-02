<?php
/** @var App\View\View $view */
/** @var App\Domain\Company|null $company */
use App\Domain\Limits;
use App\Support\BrazilianStates;

$isEdit = $company !== null;
$view->share('title', $isEdit ? 'Editar empresa' : 'Nova empresa');
$state = $view->old('state', $company->state ?? 'SP');
?>
<div class="page-header">
    <div>
        <div class="breadcrumb"><a href="/companies">Empresas</a> <?= icon('chevron-right') ?> <?= $isEdit ? e($company->name) : 'Nova' ?></div>
        <h1><?= $isEdit ? 'Editar empresa' : 'Nova empresa' ?></h1>
    </div>
</div>

<section class="card">
    <form class="form card__body" method="post" action="<?= $isEdit ? '/companies/' . e($company->id) : '/companies' ?>" novalidate>
        <?= $view->csrfField() ?>
        <div class="form-row">
            <div class="field">
                <label for="name">Razão social <span class="required" aria-hidden="true">*</span></label>
                <input class="input" id="name" name="name" required minlength="<?= Limits::NAME_MIN ?>" maxlength="<?= Limits::COMPANY_NAME_MAX ?>" value="<?= e($view->old('name', $company->name ?? '')) ?>"<?= $view->fieldAttrs('name') ?>>
                <?= $view->fieldError('name') ?>
            </div>
            <div class="field">
                <label for="cnpj">CNPJ <span class="required" aria-hidden="true">*</span></label>
                <input class="input" id="cnpj" name="cnpj" required inputmode="numeric" maxlength="18" placeholder="00.000.000/0000-00" value="<?= e($view->old('cnpj', $company !== null ? $company->formattedCnpj() : '')) ?>"<?= $view->fieldAttrs('cnpj') ?>>
                <?= $view->fieldError('cnpj') ?>
            </div>
        </div>
        <div class="form-row">
            <div class="field">
                <label for="email">E-mail <span class="required" aria-hidden="true">*</span></label>
                <input class="input" id="email" name="email" type="email" required maxlength="<?= Limits::EMAIL_MAX ?>" value="<?= e($view->old('email', $company->email ?? '')) ?>"<?= $view->fieldAttrs('email') ?>>
                <?= $view->fieldError('email') ?>
            </div>
            <div class="field">
                <label for="phone">Telefone</label>
                <input class="input" id="phone" name="phone" type="tel" maxlength="20" value="<?= e($view->old('phone', (string) ($company->phone ?? ''))) ?>"<?= $view->fieldAttrs('phone') ?>>
                <?= $view->fieldError('phone') ?>
            </div>
        </div>
        <div class="field">
            <label for="address">Endereço</label>
            <input class="input" id="address" name="address" maxlength="<?= Limits::ADDRESS_MAX ?>" value="<?= e($view->old('address', (string) ($company->address ?? ''))) ?>"<?= $view->fieldAttrs('address') ?>>
            <?= $view->fieldError('address') ?>
        </div>
        <div class="form-row">
            <div class="field">
                <label for="city">Cidade</label>
                <input class="input" id="city" name="city" maxlength="<?= Limits::CITY_MAX ?>" value="<?= e($view->old('city', (string) ($company->city ?? ''))) ?>"<?= $view->fieldAttrs('city') ?>>
                <?= $view->fieldError('city') ?>
            </div>
            <div class="field">
                <label for="state">Estado</label>
                <select class="input" id="state" name="state"<?= $view->fieldAttrs('state') ?>>
                    <option value="">—</option>
                    <?php foreach (BrazilianStates::ALL as $uf => $name): ?>
                        <option value="<?= e($uf) ?>"<?= $state === $uf ? ' selected' : '' ?>><?= e($name) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $view->fieldError('state') ?>
            </div>
        </div>
        <div class="form-actions">
            <a class="btn btn--ghost" href="/companies">Cancelar</a>
            <button class="btn btn--primary" type="submit"><?= $isEdit ? 'Salvar alterações' : 'Cadastrar empresa' ?></button>
        </div>
    </form>
</section>
