<?php
/** @var App\View\View $view */
/** @var App\Domain\Ticket|null $ticket */
/** @var list<App\Domain\Company> $companies */
use App\Domain\Category;
use App\Domain\Limits;
use App\Domain\Priority;

$editing = $ticket !== null;
$view->share('title', $editing ? 'Editar chamado' : 'Abrir chamado');
$user = $view->user;
$canPriority = !$editing || ($user !== null && $view->policy->changePriority($user, $ticket)->allowed);
$value = static fn (string $field, string $current): string => $view->old($field, $current);
?>
<div class="page-header">
    <div>
        <?= $view->partial('breadcrumb', ['items' => $editing
            ? [['Chamados', '/tickets'], [$ticket->code(), '/tickets/' . $ticket->id], ['Editar']]
            : [['Chamados', '/tickets'], ['Novo']]]) ?>
        <h1><?= $editing ? 'Editar chamado' : 'Abrir chamado' ?></h1>
        <p><?= $editing ? 'Ajuste as informações do chamado. Se já houver técnico na OS, ele será avisado da mudança.' : 'Descreva o problema com o máximo de detalhes. Quanto mais informação, mais rápido o atendimento.' ?></p>
    </div>
</div>

<div class="grid grid--sidebar">
    <section class="card">
        <form class="form card__body" method="post" action="<?= $editing ? '/tickets/' . e($ticket->id) : '/tickets' ?>" enctype="multipart/form-data" novalidate>
            <?= $view->csrfField() ?>

            <?php if (!$editing && $companies !== []): ?>
                <div class="field">
                    <label for="company_id">Empresa <span class="required" aria-hidden="true">*</span></label>
                    <select class="input" id="company_id" name="company_id" required<?= $view->fieldAttrs('company_id') ?>>
                        <option value="">Selecione a empresa que pediu o atendimento</option>
                        <?php foreach ($companies as $company): ?>
                            <option value="<?= e($company->id) ?>"<?= $view->old('company_id') === (string) $company->id ? ' selected' : '' ?>><?= e($company->name) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= $view->fieldError('company_id') ?>
                </div>
            <?php endif; ?>

            <div class="field">
                <label for="title">Título <span class="required" aria-hidden="true">*</span></label>
                <input class="input" id="title" name="title" minlength="<?= Limits::TITLE_MIN ?>" maxlength="<?= Limits::TITLE_MAX ?>" required placeholder="Ex.: Impressora do caixa não imprime" value="<?= e($value('title', $ticket->title ?? '')) ?>"<?= $view->fieldAttrs('title') ?>>
                <?= $view->fieldError('title') ?>
            </div>

            <div class="form-row">
                <div class="field">
                    <label for="category">Categoria <span class="required" aria-hidden="true">*</span></label>
                    <select class="input" id="category" name="category" required<?= $view->fieldAttrs('category') ?>>
                        <option value="">Selecione</option>
                        <?php foreach (Category::cases() as $category): ?>
                            <option value="<?= e($category->value) ?>"<?= $value('category', $ticket?->category->value ?? '') === $category->value ? ' selected' : '' ?>><?= e($category->label()) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= $view->fieldError('category') ?>
                </div>
                <?php if ($canPriority): ?>
                    <div class="field">
                        <label for="priority">Prioridade <span class="required" aria-hidden="true">*</span></label>
                        <select class="input" id="priority" name="priority" required aria-describedby="priority-hint"<?= $view->fieldAttrs('priority') ?>>
                            <?php foreach (Priority::cases() as $priority): ?>
                                <option value="<?= e($priority->value) ?>"<?= $value('priority', $ticket?->priority->value ?? 'medium') === $priority->value ? ' selected' : '' ?>><?= e($priority->label()) ?> — atendimento em até <?= e($priority->slaHours()) ?> h</option>
                            <?php endforeach; ?>
                        </select>
                        <p class="field__hint" id="priority-hint">Alta: o problema para o trabalho da empresa.</p>
                        <?= $view->fieldError('priority') ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="field">
                <label for="description">Descrição <span class="required" aria-hidden="true">*</span></label>
                <textarea class="input" id="description" name="description" rows="7" minlength="<?= Limits::DESCRIPTION_MIN ?>" maxlength="<?= Limits::TEXT_MAX ?>" required placeholder="O que aconteceu? Desde quando? Já tentaram alguma solução? Aparece alguma mensagem de erro?"<?= $view->fieldAttrs('description') ?>><?= e($value('description', $ticket->description ?? '')) ?></textarea>
                <?= $view->fieldError('description') ?>
            </div>

            <div class="field">
                <label for="address">Local do atendimento</label>
                <input class="input" id="address" name="address" maxlength="<?= Limits::ADDRESS_MAX ?>" placeholder="Endereço e setor (ex.: Rua Tiradentes, 88 — recepção)" value="<?= e($value('address', $ticket->address ?? '')) ?>"<?= $view->fieldAttrs('address') ?>>
                <?= $view->fieldError('address') ?>
            </div>

            <?php if (!$editing): ?>
                <div class="field">
                    <span class="label" id="attachments-label">Anexos</span>
                    <div class="file-drop">
                        <?= icon('paperclip', 'icon--lg') ?>
                        <label for="attachments">Fotos do problema, prints de erro ou arquivos de log</label>
                        <span class="file-picker">
                            <input id="attachments" type="file" name="attachments[]" multiple accept="<?= e(App\Service\AttachmentService::acceptAttribute()) ?>" data-file-input="attachments-list" aria-describedby="attachments-status attachments-hint">
                            <span class="btn btn--sm" aria-hidden="true"><?= icon('paperclip') ?> Escolher arquivos</span>
                        </span>
                        <span class="text-sm muted" id="attachments-status" data-file-status>Nenhum arquivo escolhido</span>
                        <ul class="file-list" id="attachments-list"></ul>
                    </div>
                    <p class="field__hint" id="attachments-hint">Até 10 arquivos de 5 MB: imagens, PDF, TXT, ZIP, DOCX ou XLSX.</p>
                </div>
            <?php endif; ?>

            <div class="form-actions">
                <a class="btn btn--ghost" href="<?= $editing ? '/tickets/' . e($ticket->id) : '/tickets' ?>">Cancelar</a>
                <button class="btn btn--primary" type="submit"><?= icon($editing ? 'check' : 'plus') ?> <?= $editing ? 'Salvar alterações' : 'Abrir chamado' ?></button>
            </div>
        </form>
    </section>

    <aside class="card">
        <div class="card__header"><h2><?= icon('info') ?> Como funciona</h2></div>
        <div class="card__body">
            <ol class="text-sm mb-0">
                <li>Nossa equipe recebe o chamado e faz a triagem.</li>
                <li>Se precisar de visita, criamos uma ordem de serviço com prazo pela prioridade.</li>
                <li>Um técnico aceita a OS e atende no local, podendo chamar apoio.</li>
                <li>Você é avisado a cada etapa e confirma quando estiver resolvido.</li>
            </ol>
        </div>
    </aside>
</div>
