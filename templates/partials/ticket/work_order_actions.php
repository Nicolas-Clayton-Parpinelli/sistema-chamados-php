<?php
/** @var App\View\View $view */
/** @var App\Domain\WorkOrder $workOrder */
/** @var list<App\Domain\User> $technicians */
/** @var bool $overdue */
use App\Domain\Limits;
use App\Service\WorkOrderService;

$user = $view->user;
assert($user !== null);
$policy = $view->policy;
$wo = $workOrder;
$member = $wo->member($user->id);
$team = $wo->currentTeam();
$candidates = array_values(array_filter($technicians, static fn (App\Domain\User $t): bool => $wo->member($t->id) === null));
$minReport = $overdue ? Limits::OVERDUE_JUSTIFICATION_MIN : Limits::WORK_REPORT_MIN;
?>
<div class="actions-panel">
    <?php if ($policy->acceptWorkOrder($user, $wo)): ?>
        <form method="post" action="/work-orders/<?= e($wo->id) ?>/accept">
            <?= $view->csrfField() ?>
            <button class="btn btn--primary btn--block" type="submit"><?= icon('check') ?> Aceitar esta OS</button>
        </form>
    <?php endif; ?>

    <?php if ($policy->completeWorkOrderPart($user, $wo)): ?>
        <details class="action action--primary" open>
            <summary><?= icon('check-circle') ?> Concluir a minha parte</summary>
            <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/complete">
                <?= $view->csrfField() ?>
                <label class="label" for="complete-notes"><?= $overdue ? 'O que foi feito e por que atrasou' : 'O que foi feito' ?></label>
                <textarea class="input" id="complete-notes" name="notes" rows="3" required minlength="<?= $minReport ?>" maxlength="<?= Limits::TEXT_MAX ?>" placeholder="Descreva o serviço realizado, peças trocadas e testes feitos."></textarea>
                <?php if ($overdue): ?><p class="field__hint">A OS está atrasada: a justificativa é obrigatória (mín. <?= $minReport ?> caracteres).</p><?php endif; ?>
                <button class="btn btn--success" type="submit"><?= icon('check') ?> Registrar conclusão</button>
            </form>
        </details>
    <?php endif; ?>

    <?php if ($policy->addTechnician($user, $wo) && $candidates !== [] && count($team) < WorkOrderService::MAX_TECHNICIANS): ?>
        <details class="action">
            <summary><?= icon('user-plus') ?> Chamar técnico de apoio</summary>
            <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/technicians">
                <?= $view->csrfField() ?>
                <label class="label" for="technician_id">Técnico</label>
                <select class="input" id="technician_id" name="technician_id" required>
                    <?php foreach ($candidates as $candidate): ?>
                        <option value="<?= e($candidate->id) ?>"><?= e($candidate->name) ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="btn" type="submit">Adicionar como apoio</button>
            </form>
        </details>
    <?php endif; ?>

    <?php if ($policy->leaveWorkOrder($user, $wo)): ?>
        <details class="action action--danger">
            <summary><?= icon('logout') ?> Sair da OS (pedir substituição)</summary>
            <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/leave" data-confirm="Sair desta OS? O atendente será avisado.">
                <?= $view->csrfField() ?>
                <label class="label" for="leave-reason">Motivo</label>
                <input class="input" id="leave-reason" name="reason" required minlength="<?= Limits::REASON_MIN ?>" maxlength="<?= Limits::REASON_MAX ?>" placeholder="Ex.: emergência familiar, precisei ir a outro cliente">
                <?php if (count($team) === 1): ?>
                    <p class="field__hint">Como você é o único técnico, a OS volta a ficar disponível para todos.</p>
                <?php elseif ($member?->isPrimary() === true): ?>
                    <p class="field__hint">O técnico de apoio mais antigo vira o principal.</p>
                <?php endif; ?>
                <button class="btn btn--danger" type="submit">Sair da OS</button>
            </form>
        </details>
    <?php endif; ?>

    <?php if ($policy->cancelWorkOrder($user, $wo)): ?>
        <details class="action action--danger">
            <summary><?= icon('x-circle') ?> Cancelar OS</summary>
            <form class="action__body" method="post" action="/work-orders/<?= e($wo->id) ?>/cancel" data-confirm="Cancelar esta ordem de serviço? O chamado volta para a triagem.">
                <?= $view->csrfField() ?>
                <label class="label" for="wo-cancel-reason">Motivo</label>
                <input class="input" id="wo-cancel-reason" name="reason" required minlength="<?= Limits::REASON_MIN ?>" maxlength="<?= Limits::REASON_MAX ?>">
                <button class="btn btn--danger" type="submit">Cancelar OS</button>
            </form>
        </details>
    <?php endif; ?>
</div>
