<?php
/** @var App\View\View $view */
/** @var App\Domain\Ticket $ticket */
/** @var list<App\Domain\Attachment> $attachments */
use App\Service\AttachmentService;

$user = $view->user;
assert($user !== null);
$canUpload = $view->policy->uploadAttachment($user, $ticket)->allowed && count($attachments) < AttachmentService::MAX_FILES_PER_TICKET;
?>
<section class="card" id="anexos" aria-labelledby="anexos-title">
    <header class="card__header"><h2 id="anexos-title"><?= icon('paperclip') ?> Anexos <span class="muted text-sm">(<?= e(count($attachments)) ?>)</span></h2></header>
    <div class="card__body stack">
        <?php if ($attachments === []): ?>
            <p class="muted text-sm mb-0">Nenhum arquivo anexado.</p>
        <?php else: ?>
            <ul class="attachments">
                <?php foreach ($attachments as $attachment): ?>
                    <li class="attachment">
                        <?= icon($attachment->opensInBrowser() ? 'eye' : 'download') ?>
                        <div class="list__main">
                            <a href="/attachments/<?= e($attachment->id) ?>"<?= $attachment->opensInBrowser() ? ' target="_blank" rel="noopener"' : '' ?>><?= e($attachment->originalName) ?></a>
                            <span class="table__sub"><?= e(format_bytes($attachment->sizeBytes)) ?> · <?= e($attachment->uploadedByName) ?> · <?= e(relative_time($attachment->createdAt, $view->now())) ?></span>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($canUpload): ?>
            <form class="form" method="post" action="/tickets/<?= e($ticket->id) ?>/attachments" enctype="multipart/form-data">
                <?= $view->csrfField() ?>
                <div class="file-drop">
                    <label class="label" for="new-attachments">Adicionar arquivos</label>
                    <span class="file-picker">
                        <input id="new-attachments" type="file" name="attachments[]" multiple required accept="<?= e(AttachmentService::acceptAttribute()) ?>" data-file-input="new-attachments-list" aria-describedby="new-attachments-status">
                        <span class="btn btn--sm" aria-hidden="true"><?= icon('paperclip') ?> Escolher arquivos</span>
                    </span>
                    <span class="text-sm muted" id="new-attachments-status" data-file-status>Nenhum arquivo escolhido</span>
                    <ul class="file-list" id="new-attachments-list"></ul>
                </div>
                <button class="btn btn--primary btn--sm" type="submit">Enviar anexos</button>
            </form>
        <?php endif; ?>
    </div>
</section>
