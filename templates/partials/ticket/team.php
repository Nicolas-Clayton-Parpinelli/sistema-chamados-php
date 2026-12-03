<?php
/** @var App\View\View $view */
/** @var App\Domain\WorkOrder $workOrder */
use App\Domain\Limits;

$user = $view->user;
assert($user !== null);
$internal = $view->policy->seeInternalDetails($user);
// O cliente vê só quem está na equipe agora; a equipe interna vê também quem saiu e o motivo.
$members = $internal ? $workOrder->team : $workOrder->currentTeam();
$canRemove = $view->policy->removeTechnician($user, $workOrder)->allowed;
?>
<div>
    <h3 class="label">Equipe técnica</h3>
    <?php if ($members === []): ?>
        <p class="muted text-sm mb-0">Nenhum técnico aceitou esta OS ainda. Todos os técnicos foram avisados.</p>
    <?php else: ?>
        <ul class="team">
            <?php foreach ($members as $m):
                $form = 'remove-' . $m->technicianId; ?>
                <li class="team__member<?= $m->isCurrent() ? '' : ' team__member--left' ?>">
                    <span class="avatar avatar--sm" aria-hidden="true"><?= e($m->initials()) ?></span>
                    <div class="team__info">
                        <strong><?= e($m->name) ?><?= $m->technicianId === $user->id ? ' (você)' : '' ?></strong>
                        <span>
                            <?= e($m->role->label()) ?> · entrou <?= e(relative_time($m->joinedAt, $view->now())) ?>
                            <?php if ($m->leftAt !== null): ?> · saiu <?= e(relative_time($m->leftAt, $view->now())) ?><?php endif; ?>
                            <?php if ($m->phone !== null && $internal): ?> · <a href="tel:<?= e(preg_replace('/\D+/', '', $m->phone)) ?>"><?= e($m->phone) ?></a><?php endif; ?>
                        </span>
                        <?php if (!$m->isCurrent() && $m->leaveReason !== null): ?>
                            <span class="text-sm muted">Motivo da saída: <?= e($m->leaveReason) ?></span>
                        <?php endif; ?>
                        <?php if ($m->delayReason !== null && $internal): ?>
                            <span class="text-sm muted">Motivo do atraso: <?= e($m->delayReason) ?></span>
                        <?php endif; ?>
                    </div>
                    <span class="badge badge--<?= e($m->status->tone()) ?>"><?= e($m->status->label()) ?></span>
                    <?php if ($m->isCurrent() && !$m->isCompleted() && $canRemove): ?>
                        <details class="action action--danger team__remove"<?= $view->failedForm($form) ? ' open' : '' ?>>
                            <summary aria-label="Remover <?= e($m->name) ?> da OS"><?= icon('x') ?> Remover</summary>
                            <form class="action__body" method="post" action="/work-orders/<?= e($workOrder->id) ?>/technicians/<?= e($m->technicianId) ?>/remove" data-confirm="Remover <?= e($m->name) ?> desta OS? A pessoa será avisada.">
                                <?= $view->csrfField() ?><?= $view->formTag($form) ?>
                                <label class="label" for="<?= e($form) ?>-reason">Motivo da remoção</label>
                                <input class="input" id="<?= e($form) ?>-reason" name="reason" required minlength="<?= Limits::REASON_MIN ?>" maxlength="<?= Limits::REASON_MAX ?>" value="<?= e($view->formOld($form, 'reason')) ?>"<?= $view->formFieldAttrs($form, 'reason') ?>>
                                <?= $view->formFieldError($form, 'reason') ?>
                                <button class="btn btn--danger" type="submit">Remover da OS</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
