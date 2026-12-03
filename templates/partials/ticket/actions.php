<?php
/** @var App\View\View $view */
/** @var App\Domain\Ticket $ticket */
/** @var App\Domain\WorkOrder|null $workOrder */
/** @var list<App\Domain\User> $staff */
use App\Domain\Limits;
use App\Domain\Role;

$user = $view->user;
assert($user !== null);
$policy = $view->policy;
$can = [
    'assume' => $policy->assumeTicket($user, $ticket)->allowed,
    'workOrder' => $policy->createWorkOrder($user, $ticket)->allowed,
    'resolve' => $policy->resolveRemotely($user, $ticket)->allowed,
    'close' => $policy->closeTicket($user, $ticket)->allowed,
    'reopen' => $policy->reopenTicket($user, $ticket)->allowed,
    'edit' => $policy->editTicket($user, $ticket)->allowed,
    'transfer' => $policy->transferTicket($user, $ticket)->allowed && $staff !== [],
    'cancel' => $policy->cancelTicket($user, $ticket)->allowed,
];
if (!in_array(true, $can, true)) {
    return;
}
$isClient = $user->role === Role::Client;
// Um <details> abre sozinho quando o formulário dele voltou com erro.
$open = static fn (string $form, bool $default = false): string => $default || $view->failedForm($form) ? ' open' : '';
?>
<section class="card" aria-labelledby="acoes-title">
    <header class="card__header"><h2 id="acoes-title"><?= icon('zap') ?> Ações</h2></header>
    <div class="card__body actions-panel">
        <?php if ($can['assume']): ?>
            <form method="post" action="/tickets/<?= e($ticket->id) ?>/assume">
                <?= $view->csrfField() ?>
                <button class="btn btn--primary btn--block" type="submit"><?= icon('user') ?> Assumir chamado</button>
            </form>
        <?php endif; ?>

        <?php if ($can['workOrder']): ?>
            <details class="action action--primary"<?= $open('work-order', true) ?>>
                <summary><?= icon('clipboard') ?> Criar ordem de serviço</summary>
                <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/work-orders">
                    <?= $view->csrfField() ?><?= $view->formTag('work-order') ?>
                    <label class="label" for="wo-notes">Orientações para o técnico (opcional)</label>
                    <textarea class="input" id="wo-notes" name="notes" rows="3" maxlength="<?= Limits::NOTES_MAX ?>" placeholder="Horário de acesso, materiais, contato no local..."<?= $view->formFieldAttrs('work-order', 'notes', 'wo-notes-hint') ?>><?= e($view->formOld('work-order', 'notes')) ?></textarea>
                    <?= $view->formFieldError('work-order', 'notes') ?>
                    <p class="field__hint" id="wo-notes-hint">Prazo automático: <?= e($ticket->priority->slaHours()) ?> h (prioridade <?= e(mb_strtolower($ticket->priority->label())) ?>). Todos os técnicos serão avisados.</p>
                    <button class="btn btn--primary" type="submit">Criar OS</button>
                </form>
            </details>
        <?php endif; ?>

        <?php if ($can['resolve']): ?>
            <details class="action"<?= $open('resolve') ?>>
                <summary><?= icon('check-circle') ?> Resolver sem visita</summary>
                <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/resolve">
                    <?= $view->csrfField() ?><?= $view->formTag('resolve') ?>
                    <label class="label" for="resolution">Solução aplicada</label>
                    <textarea class="input" id="resolution" name="resolution" rows="3" required minlength="<?= Limits::RESOLUTION_MIN ?>" maxlength="<?= Limits::TEXT_MAX ?>" placeholder="Ex.: senha redefinida por acesso remoto"<?= $view->formFieldAttrs('resolve', 'resolution', 'resolution-hint') ?>><?= e($view->formOld('resolve', 'resolution')) ?></textarea>
                    <?= $view->formFieldError('resolve', 'resolution') ?>
                    <p class="field__hint" id="resolution-hint">Mínimo de <?= Limits::RESOLUTION_MIN ?> caracteres. O cliente recebe a solução e confirma o encerramento (ou reabre).</p>
                    <button class="btn btn--success" type="submit">Marcar como resolvido</button>
                </form>
            </details>
        <?php endif; ?>

        <?php if ($can['close']): ?>
            <form method="post" action="/tickets/<?= e($ticket->id) ?>/close"<?= $isClient ? '' : ' data-confirm="Encerrar este chamado sem a confirmação do cliente?"' ?>>
                <?= $view->csrfField() ?>
                <button class="btn btn--success btn--block" type="submit"><?= icon('check') ?> <?= $isClient ? 'Confirmar solução e encerrar' : 'Encerrar chamado' ?></button>
            </form>
        <?php endif; ?>

        <?php if ($can['reopen']): ?>
            <details class="action"<?= $open('reopen') ?>>
                <summary><?= icon('rotate') ?> Reabrir chamado</summary>
                <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/reopen">
                    <?= $view->csrfField() ?><?= $view->formTag('reopen') ?>
                    <label class="label" for="reopen-reason">O que ainda não está funcionando?</label>
                    <textarea class="input" id="reopen-reason" name="reason" rows="3" required minlength="<?= Limits::REOPEN_REASON_MIN ?>" maxlength="<?= Limits::REASON_MAX ?>"<?= $view->formFieldAttrs('reopen', 'reason', 'reopen-hint') ?>><?= e($view->formOld('reopen', 'reason')) ?></textarea>
                    <?= $view->formFieldError('reopen', 'reason') ?>
                    <p class="field__hint" id="reopen-hint">Mínimo de <?= Limits::REOPEN_REASON_MIN ?> caracteres. O chamado volta para a fila com este texto.</p>
                    <button class="btn" type="submit">Reabrir</button>
                </form>
            </details>
        <?php endif; ?>

        <?php if ($can['edit']): ?>
            <a class="btn btn--block" href="/tickets/<?= e($ticket->id) ?>/edit"><?= icon('edit') ?> Editar chamado</a>
        <?php endif; ?>

        <?php if ($can['transfer']): ?>
            <details class="action"<?= $open('transfer') ?>>
                <summary><?= icon('user') ?> Transferir responsável</summary>
                <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/transfer">
                    <?= $view->csrfField() ?><?= $view->formTag('transfer') ?>
                    <label class="label" for="transfer-owner">Nova pessoa responsável</label>
                    <select class="input" id="transfer-owner" name="owner_id" required<?= $view->formFieldAttrs('transfer', 'owner_id', 'transfer-hint') ?>>
                        <?php foreach ($staff as $person): ?>
                            <option value="<?= e($person->id) ?>"<?= $view->formOld('transfer', 'owner_id') === (string) $person->id ? ' selected' : '' ?>><?= e($person->name) ?> · <?= e($person->role->label()) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= $view->formFieldError('transfer', 'owner_id') ?>
                    <p class="field__hint" id="transfer-hint">Atual: <?= e($ticket->assignedToName ?? 'ninguém') ?>. A nova pessoa é avisada e passa a receber as notificações do chamado.</p>
                    <button class="btn" type="submit">Transferir</button>
                </form>
            </details>
        <?php endif; ?>

        <?php if ($can['cancel']): ?>
            <details class="action action--danger"<?= $open('cancel') ?>>
                <summary><?= icon('x-circle') ?> Cancelar chamado</summary>
                <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/cancel" data-confirm="Cancelar este chamado? Esta ação não pode ser desfeita.">
                    <?= $view->csrfField() ?><?= $view->formTag('cancel') ?>
                    <label class="label" for="cancel-reason">Motivo do cancelamento</label>
                    <input class="input" id="cancel-reason" name="reason" required minlength="<?= Limits::REASON_MIN ?>" maxlength="<?= Limits::REASON_MAX ?>" value="<?= e($view->formOld('cancel', 'reason')) ?>"<?= $view->formFieldAttrs('cancel', 'reason', $workOrder !== null && $workOrder->currentTeam() !== [] ? 'cancel-hint' : null) ?>>
                    <?= $view->formFieldError('cancel', 'reason') ?>
                    <?php if ($workOrder !== null && $workOrder->currentTeam() !== []): ?><p class="field__hint" id="cancel-hint">Os técnicos da OS serão avisados imediatamente.</p><?php endif; ?>
                    <button class="btn btn--danger" type="submit">Cancelar chamado</button>
                </form>
            </details>
        <?php endif; ?>
    </div>
</section>
