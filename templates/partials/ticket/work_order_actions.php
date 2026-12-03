<?php
/** @var App\View\View $view */
/** @var App\Domain\WorkOrder $workOrder */
/** @var list<App\Domain\User> $technicians */
/** @var bool $overdue */
use App\Domain\Limits;

$user = $view->user;
assert($user !== null);
$policy = $view->policy;
$wo = $workOrder;
$member = $wo->member($user->id);
$team = $wo->currentTeam();
$candidates = array_values(array_filter($technicians, static fn (App\Domain\User $t): bool => $wo->member($t->id) === null));
$open = static fn (string $form, bool $default = false): string => $default || $view->failedForm($form) ? ' open' : '';
?>
<div class="actions-panel">
    <?php if ($policy->acceptWorkOrder($user, $wo)->allowed): ?>
        <form method="post" action="/work-orders/<?= e($wo->id) ?>/accept">
            <?= $view->csrfField() ?>
            <button class="btn btn--primary btn--block" type="submit"><?= icon('check') ?> Aceitar esta OS</button>
        </form>
    <?php endif; ?>

    <?php if ($policy->completeWorkOrderPart($user, $wo)->allowed): ?>
        <details class="action action--primary"<?= $open('complete', true) ?>>
            <summary><?= icon('check-circle') ?> Concluir a minha parte</summary>
            <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/complete">
                <?= $view->csrfField() ?><?= $view->formTag('complete') ?>
                <label class="label" for="complete-notes">O que foi feito</label>
                <textarea class="input" id="complete-notes" name="notes" rows="3" required minlength="<?= Limits::WORK_REPORT_MIN ?>" maxlength="<?= Limits::TEXT_MAX ?>" placeholder="Descreva o serviço realizado, peças trocadas e testes feitos."<?= $view->formFieldAttrs('complete', 'notes', 'complete-hint') ?>><?= e($view->formOld('complete', 'notes')) ?></textarea>
                <?= $view->formFieldError('complete', 'notes') ?>
                <p class="field__hint" id="complete-hint">Mínimo de <?= Limits::WORK_REPORT_MIN ?> caracteres. O cliente vê este relatório.</p>
                <?php if ($overdue): ?>
                    <label class="label" for="complete-delay">Por que atrasou</label>
                    <textarea class="input" id="complete-delay" name="delay_reason" rows="2" required minlength="<?= Limits::OVERDUE_JUSTIFICATION_MIN ?>" maxlength="<?= Limits::TEXT_MAX ?>" placeholder="Ex.: a peça chegou do fornecedor só no dia seguinte."<?= $view->formFieldAttrs('complete', 'delay_reason', 'complete-delay-hint') ?>><?= e($view->formOld('complete', 'delay_reason')) ?></textarea>
                    <?= $view->formFieldError('complete', 'delay_reason') ?>
                    <p class="field__hint" id="complete-delay-hint">A OS passou do prazo: o motivo é obrigatório (mínimo de <?= Limits::OVERDUE_JUSTIFICATION_MIN ?> caracteres) e entra no relatório de prazos.</p>
                <?php endif; ?>
                <button class="btn btn--success" type="submit"><?= icon('check') ?> Registrar conclusão</button>
            </form>
        </details>
    <?php endif; ?>

    <?php if ($policy->finishWorkOrder($user, $wo)->allowed): ?>
        <details class="action action--primary"<?= $open('finish', true) ?>>
            <summary><?= icon('check-circle') ?> Concluir a OS pela equipe</summary>
            <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/finish">
                <?= $view->csrfField() ?><?= $view->formTag('finish') ?>
                <label class="label" for="finish-justification">Justificativa</label>
                <textarea class="input" id="finish-justification" name="justification" rows="3" required minlength="<?= Limits::OVERDUE_JUSTIFICATION_MIN ?>" maxlength="<?= Limits::TEXT_MAX ?>"<?= $view->formFieldAttrs('finish', 'justification', 'finish-hint') ?>><?= e($view->formOld('finish', 'justification')) ?></textarea>
                <?= $view->formFieldError('finish', 'justification') ?>
                <p class="field__hint" id="finish-hint">Mínimo de <?= Limits::OVERDUE_JUSTIFICATION_MIN ?> caracteres. Quem ficou na equipe já concluiu, mas alguém saiu sem terminar. Conclua aqui se o serviço está completo, ou chame um técnico de apoio para o que faltou.</p>
                <button class="btn btn--success" type="submit">Concluir OS e resolver o chamado</button>
            </form>
        </details>
    <?php endif; ?>

    <?php if ($candidates !== [] && $policy->addTechnician($user, $wo)->allowed): ?>
        <details class="action"<?= $open('add-technician') ?>>
            <summary><?= icon('user-plus') ?> Chamar técnico de apoio</summary>
            <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/technicians">
                <?= $view->csrfField() ?><?= $view->formTag('add-technician') ?>
                <label class="label" for="technician_id">Técnico</label>
                <select class="input" id="technician_id" name="technician_id" required<?= $view->formFieldAttrs('add-technician', 'technician_id', 'technician-hint') ?>>
                    <?php foreach ($candidates as $candidate): ?>
                        <option value="<?= e($candidate->id) ?>"><?= e($candidate->name) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $view->formFieldError('add-technician', 'technician_id') ?>
                <p class="field__hint" id="technician-hint"><?= count($team) ?> de <?= Limits::MAX_TECHNICIANS_PER_WORK_ORDER ?> técnicos nesta OS.</p>
                <button class="btn" type="submit">Adicionar como apoio</button>
            </form>
        </details>
    <?php endif; ?>

    <?php if ($policy->leaveWorkOrder($user, $wo)->allowed): ?>
        <details class="action action--danger"<?= $open('leave') ?>>
            <summary><?= icon('logout') ?> Sair da OS (pedir substituição)</summary>
            <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/leave" data-confirm="Sair desta OS? O atendente será avisado.">
                <?= $view->csrfField() ?><?= $view->formTag('leave') ?>
                <label class="label" for="leave-reason">Motivo</label>
                <input class="input" id="leave-reason" name="reason" required minlength="<?= Limits::REASON_MIN ?>" maxlength="<?= Limits::REASON_MAX ?>" placeholder="Ex.: emergência familiar, precisei ir a outro cliente" value="<?= e($view->formOld('leave', 'reason')) ?>"<?= $view->formFieldAttrs('leave', 'reason', 'leave-hint') ?>>
                <?= $view->formFieldError('leave', 'reason') ?>
                <p class="field__hint" id="leave-hint">
                    <?php if (count($team) === 1): ?>
                        Como você é o único técnico, a OS volta a ficar disponível para todos.
                    <?php elseif ($member?->isPrimary() === true): ?>
                        O técnico de apoio mais antigo vira o principal.
                    <?php else: ?>
                        O restante da equipe continua o atendimento.
                    <?php endif; ?>
                </p>
                <button class="btn btn--danger" type="submit">Sair da OS</button>
            </form>
        </details>
    <?php endif; ?>

    <?php if ($policy->cancelWorkOrder($user, $wo)->allowed): ?>
        <details class="action action--danger"<?= $open('cancel-work-order') ?>>
            <summary><?= icon('x-circle') ?> Cancelar OS</summary>
            <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/cancel" data-confirm="Cancelar esta ordem de serviço? O chamado volta para a triagem.">
                <?= $view->csrfField() ?><?= $view->formTag('cancel-work-order') ?>
                <label class="label" for="wo-cancel-reason">Motivo</label>
                <input class="input" id="wo-cancel-reason" name="reason" required minlength="<?= Limits::REASON_MIN ?>" maxlength="<?= Limits::REASON_MAX ?>" value="<?= e($view->formOld('cancel-work-order', 'reason')) ?>"<?= $view->formFieldAttrs('cancel-work-order', 'reason') ?>>
                <?= $view->formFieldError('cancel-work-order', 'reason') ?>
                <button class="btn btn--danger" type="submit">Cancelar OS</button>
            </form>
        </details>
    <?php endif; ?>
</div>
