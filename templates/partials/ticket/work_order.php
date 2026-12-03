<?php
/** @var App\View\View $view */
/** @var App\Domain\WorkOrder $workOrder */
/** @var list<App\Domain\User> $technicians */
$user = $view->user;
assert($user !== null);
$wo = $workOrder;
$overdue = $wo->isOverdue($view->now());
?>
<section class="card" id="os" aria-labelledby="os-title">
    <header class="card__header">
        <h2 id="os-title"><?= icon('clipboard') ?> Ordem de serviço <span class="code"><?= e($wo->code()) ?></span></h2>
        <span class="badge badge--<?= e($overdue ? 'danger' : $wo->status->tone()) ?>"><?= e($overdue ? 'Atrasada' : $wo->status->label()) ?></span>
    </header>
    <div class="card__body stack">
        <div class="sla <?= $overdue ? 'sla--late' : 'sla--ok' ?>">
            <?= icon($overdue ? 'alert' : 'clock') ?>
            <span>
                <?php if ($overdue): ?>
                    Prazo estourado: venceu <?= e(relative_time($wo->deadlineAt, $view->now())) ?> (<?= e(format_datetime($wo->deadlineAt)) ?>)
                <?php else: ?>
                    Prazo: <?= e(format_datetime($wo->deadlineAt)) ?> (<?= e(relative_time($wo->deadlineAt, $view->now())) ?>) · SLA de <?= e($wo->priority->slaHours()) ?> h
                <?php endif; ?>
            </span>
        </div>

        <?php if ($wo->notes !== null && $view->policy->seeInternalDetails($user)): ?>
            <div>
                <p class="label mb-0">Orientações da triagem</p>
                <p class="prose text-sm mb-0"><?= e($wo->notes) ?></p>
            </div>
        <?php endif; ?>

        <?php if ($wo->awaitingDecision() && $view->policy->seeInternalDetails($user)): ?>
            <div class="alert alert--warning" role="status">
                <?= icon('alert') ?>
                <p><strong>Aguardando decisão da equipe.</strong> Quem ficou na OS já concluiu, mas um técnico saiu sem terminar a parte dele. Conclua a OS ou chame um técnico de apoio.</p>
            </div>
        <?php endif; ?>

        <?= $view->partial('ticket/team', ['workOrder' => $wo]) ?>

        <?php if ($view->policy->seeInternalDetails($user)): ?>
            <?= $view->partial('ticket/work_order_actions', ['workOrder' => $wo, 'technicians' => $technicians, 'overdue' => $overdue]) ?>
        <?php endif; ?>
    </div>
</section>
