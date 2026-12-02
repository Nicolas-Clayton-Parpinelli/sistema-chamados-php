<?php
/** @var App\View\View $view */
/** @var App\Domain\Ticket $ticket */
/** @var App\Domain\WorkOrder|null $workOrder */
use App\Domain\Limits;
use App\Domain\Role;

$user = $view->user;
assert($user !== null);
$policy = $view->policy;
$can = [
    'assume' => $policy->assumeTicket($user, $ticket),
    'workOrder' => $policy->createWorkOrder($user, $ticket),
    'resolve' => $policy->resolveRemotely($user, $ticket),
    'close' => $policy->closeTicket($user, $ticket),
    'reopen' => $policy->reopenTicket($user, $ticket),
    'edit' => $policy->editTicket($user, $ticket),
    'cancel' => $policy->cancelTicket($user, $ticket),
];
if (!in_array(true, $can, true)) {
    return;
}
?>
<section class="card priority-first" aria-labelledby="acoes-title">
    <header class="card__header"><h2 id="acoes-title"><?= icon('zap') ?> Ações</h2></header>
    <div class="card__body actions-panel">
        <?php if ($can['assume']): ?>
            <form method="post" action="/tickets/<?= e($ticket->id) ?>/assume">
                <?= $view->csrfField() ?>
                <button class="btn btn--primary btn--block" type="submit"><?= icon('user') ?> Assumir chamado</button>
            </form>
        <?php endif; ?>

        <?php if ($can['workOrder']): ?>
            <details class="action action--primary" open>
                <summary><?= icon('clipboard') ?> Criar ordem de serviço</summary>
                <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/work-orders">
                    <?= $view->csrfField() ?>
                    <label class="label" for="wo-notes">Orientações para o técnico (opcional)</label>
                    <textarea class="input" id="wo-notes" name="notes" rows="3" maxlength="<?= Limits::NOTES_MAX ?>" placeholder="Horário de acesso, materiais, contato no local..."></textarea>
                    <p class="field__hint">Prazo automático: <?= e($ticket->priority->slaHours()) ?> h (prioridade <?= e(mb_strtolower($ticket->priority->label())) ?>). Todos os técnicos serão avisados.</p>
                    <button class="btn btn--primary" type="submit">Criar OS</button>
                </form>
            </details>
        <?php endif; ?>

        <?php if ($can['resolve']): ?>
            <details class="action">
                <summary><?= icon('check-circle') ?> Resolver sem visita</summary>
                <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/resolve">
                    <?= $view->csrfField() ?>
                    <label class="label" for="resolution">Solução aplicada</label>
                    <textarea class="input" id="resolution" name="resolution" rows="3" required minlength="<?= Limits::RESOLUTION_MIN ?>" maxlength="<?= Limits::TEXT_MAX ?>" placeholder="Ex.: senha redefinida por acesso remoto"></textarea>
                    <button class="btn btn--success" type="submit">Marcar como resolvido</button>
                </form>
            </details>
        <?php endif; ?>

        <?php if ($can['close']): ?>
            <form method="post" action="/tickets/<?= e($ticket->id) ?>/close">
                <?= $view->csrfField() ?>
                <button class="btn btn--success btn--block" type="submit"><?= icon('check') ?> <?= $user->role === Role::Client ? 'Confirmar solução e encerrar' : 'Encerrar chamado' ?></button>
            </form>
        <?php endif; ?>

        <?php if ($can['reopen']): ?>
            <details class="action">
                <summary><?= icon('rotate') ?> Reabrir chamado</summary>
                <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/reopen">
                    <?= $view->csrfField() ?>
                    <label class="label" for="reopen-reason">O que ainda não está funcionando?</label>
                    <textarea class="input" id="reopen-reason" name="reason" rows="3" required minlength="<?= Limits::REOPEN_REASON_MIN ?>" maxlength="<?= Limits::REASON_MAX ?>"></textarea>
                    <button class="btn" type="submit">Reabrir</button>
                </form>
            </details>
        <?php endif; ?>

        <?php if ($can['edit']): ?>
            <a class="btn btn--block" href="/tickets/<?= e($ticket->id) ?>/edit"><?= icon('edit') ?> Editar chamado</a>
        <?php endif; ?>

        <?php if ($can['cancel']): ?>
            <details class="action action--danger">
                <summary><?= icon('x-circle') ?> Cancelar chamado</summary>
                <form class="action__body" method="post" action="/tickets/<?= e($ticket->id) ?>/cancel" data-confirm="Cancelar este chamado? Esta ação não pode ser desfeita.">
                    <?= $view->csrfField() ?>
                    <label class="label" for="cancel-reason">Motivo do cancelamento</label>
                    <input class="input" id="cancel-reason" name="reason" required minlength="<?= Limits::REASON_MIN ?>" maxlength="<?= Limits::REASON_MAX ?>">
                    <?php if ($workOrder !== null && $workOrder->currentTeam() !== []): ?><p class="field__hint">Os técnicos da OS serão avisados imediatamente.</p><?php endif; ?>
                    <button class="btn btn--danger" type="submit">Cancelar chamado</button>
                </form>
            </details>
        <?php endif; ?>
    </div>
</section>
