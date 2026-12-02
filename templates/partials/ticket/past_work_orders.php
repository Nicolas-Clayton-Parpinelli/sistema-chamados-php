<?php
/** @var App\View\View $view */
/** @var list<App\Domain\WorkOrder> $workOrders */
?>
<section class="card" aria-labelledby="os-anteriores">
    <header class="card__header"><h2 id="os-anteriores"><?= icon('layers') ?> Ordens de serviço anteriores</h2></header>
    <ul class="list">
        <?php foreach ($workOrders as $past): ?>
            <li class="list__item">
                <div class="list__main">
                    <span class="list__title code"><?= e($past->code()) ?></span>
                    <div class="list__meta">
                        <?php if ($past->team !== []): ?><span><?= e(implode(', ', array_map(static fn (App\Domain\WorkOrderMember $m): string => $m->name, $past->team))) ?></span><?php endif; ?>
                        <span><?= e(format_datetime($past->completedAt ?? $past->createdAt, 'd/m/Y')) ?></span>
                    </div>
                    <?php if ($past->cancelReason !== null): ?><p class="text-sm muted mb-0"><?= e($past->cancelReason) ?></p><?php endif; ?>
                </div>
                <span class="badge badge--<?= e($past->status->tone()) ?>"><?= e($past->status->label()) ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
