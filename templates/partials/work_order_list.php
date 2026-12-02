<?php
/** @var App\View\View $view */
/** @var list<App\Domain\WorkOrder> $workOrders */
/** @var DateTimeImmutable $now */
?>
<ul class="list">
    <?php foreach ($workOrders as $wo):
        $overdue = $wo->isOverdue($now);
        $primary = $wo->primary(); ?>
        <li class="list__item">
            <span class="category-icon" title="<?= e($wo->category->label()) ?>"><?= icon($wo->category->icon()) ?></span>
            <div class="list__main">
                <a class="list__title" href="/tickets/<?= e($wo->ticketId) ?>#os"><?= e($wo->ticketTitle) ?></a>
                <div class="list__meta">
                    <span class="code"><?= e($wo->code()) ?></span>
                    <span><?= icon('building') ?><?= e($wo->companyName) ?></span>
                    <?php if ($primary !== null): ?><span><?= icon('user') ?><?= e($primary->name) ?><?= count($wo->team) > 1 ? ' +' . e(count($wo->team) - 1) : '' ?></span><?php endif; ?>
                    <?php if ($wo->status->isActive()): ?>
                        <span class="<?= $overdue ? 'text-danger' : '' ?>"><?= icon('clock') ?><?= $overdue ? 'venceu ' : 'prazo ' ?><?= e(relative_time($wo->deadlineAt, $now)) ?></span>
                    <?php elseif ($wo->completedAt !== null): ?>
                        <span><?= icon('check') ?>concluída <?= e(relative_time($wo->completedAt, $now)) ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="list__aside">
                <span class="badge badge--<?= e($overdue ? 'danger' : $wo->status->tone()) ?>"><?= e($overdue ? 'Atrasada' : $wo->status->label()) ?></span>
                <?= $view->partial('priority', ['priority' => $wo->priority]) ?>
            </div>
        </li>
    <?php endforeach; ?>
</ul>
