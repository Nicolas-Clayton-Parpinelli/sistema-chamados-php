<?php
/** @var App\View\View $view */
/** @var App\Domain\WorkOrder $workOrder */
use App\Domain\Limits;

$user = $view->user;
assert($user !== null);
$internal = $view->policy->seeInternalDetails($user);
// O cliente vê só quem está na equipe agora; a equipe interna vê também quem saiu e o motivo.
$members = $internal ? $workOrder->team : $workOrder->currentTeam();
?>
<div>
    <p class="label">Equipe técnica</p>
    <?php if ($members === []): ?>
        <p class="muted text-sm mb-0">Nenhum técnico aceitou esta OS ainda. Todos os técnicos foram avisados.</p>
    <?php else: ?>
        <ul class="team">
            <?php foreach ($members as $m): ?>
                <li class="team__member<?= $m->isCurrent() ? '' : ' team__member--left' ?>">
                    <span class="avatar avatar--sm" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($m->name, 0, 1))) ?></span>
                    <div class="team__info">
                        <strong><?= e($m->name) ?><?= $m->technicianId === $user->id ? ' (você)' : '' ?></strong>
                        <span>
                            <?= e($m->isCurrent() ? $m->role->label() : 'Saiu da OS') ?> · entrou <?= e(relative_time($m->joinedAt, $view->now())) ?>
                            <?= $m->phone !== null && $internal ? ' · ' . e($m->phone) : '' ?>
                        </span>
                        <?php if (!$m->isCurrent() && $m->leaveReason !== null): ?>
                            <span class="text-sm muted">Motivo: <?= e($m->leaveReason) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($m->isCompleted()): ?>
                        <span class="badge badge--success">Concluiu</span>
                    <?php elseif (!$m->isCurrent()): ?>
                        <span class="badge badge--neutral">Saiu</span>
                    <?php else: ?>
                        <span class="badge badge--primary">Em atendimento</span>
                        <?php if ($view->policy->removeTechnician($user, $workOrder)): ?>
                            <details class="action action--danger">
                                <summary aria-label="Remover <?= e($m->name) ?> da OS"><?= icon('x') ?> Remover</summary>
                                <form class="action__body" method="post" action="/work-orders/<?= e($workOrder->id) ?>/technicians/<?= e($m->technicianId) ?>/remove">
                                    <?= $view->csrfField() ?>
                                    <label class="label" for="remove-<?= e($m->technicianId) ?>">Motivo da remoção</label>
                                    <input class="input input--sm" id="remove-<?= e($m->technicianId) ?>" name="reason" required minlength="<?= Limits::REASON_MIN ?>" maxlength="<?= Limits::REASON_MAX ?>">
                                    <button class="btn btn--sm btn--danger" type="submit">Remover da OS</button>
                                </form>
                            </details>
                        <?php endif; ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
