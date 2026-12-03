<?php
/** @var App\View\View $view */
/** @var string $tab */
/** @var list<App\Domain\WorkOrder> $workOrders */
/** @var int $availableCount */
$view->share('title', 'Ordens de serviço');
?>
<div class="page-header">
    <div>
        <h1>Ordens de serviço</h1>
        <p>O primeiro técnico a aceitar uma OS vira o técnico principal e pode chamar apoio.</p>
    </div>
</div>

<section class="card">
    <nav class="tabs" aria-label="Ordens de serviço">
        <a class="tab" href="/work-orders"<?= $tab === 'available' ? ' aria-current="page"' : '' ?>>Disponíveis <?php if ($availableCount > 0): ?><span class="tab__count"><?= e($availableCount) ?></span><?php endif; ?></a>
        <a class="tab" href="/work-orders?tab=mine"<?= $tab === 'mine' ? ' aria-current="page"' : '' ?>>Minhas OS</a>
    </nav>

    <?php if ($workOrders === []): ?>
        <?= $tab === 'available'
            ? $view->partial('empty', ['iconName' => 'check-circle', 'title' => 'Nenhuma OS disponível', 'text' => 'Quando uma nova OS for criada você recebe uma notificação.'])
            : $view->partial('empty', ['iconName' => 'clipboard', 'title' => 'Você ainda não participou de nenhuma OS', 'text' => 'Aceite uma OS na aba Disponíveis.']) ?>
    <?php elseif ($tab === 'available'): ?>
        <ul class="list">
            <?php foreach ($workOrders as $wo): ?>
                <li class="list__item">
                    <span class="category-icon"><?= icon($wo->category->icon()) ?></span>
                    <div class="list__main">
                        <a class="list__title" href="/tickets/<?= e($wo->ticketId) ?>#os"><?= e($wo->ticketTitle) ?></a>
                        <div class="list__meta">
                            <span class="code"><?= e($wo->code()) ?></span>
                            <span><?= icon('building') ?><?= e($wo->companyName) ?></span>
                            <?php if ($wo->address !== null): ?><span><?= icon('map-pin') ?><?= e($wo->address) ?></span><?php endif; ?>
                            <?php $late = $wo->isOverdue($view->now()); ?><span class="<?= $late ? 'text-danger' : '' ?>"><?= icon('clock') ?><?= $late ? 'venceu ' : 'prazo ' ?><?= e(relative_time($wo->deadlineAt, $view->now())) ?></span>
                        </div>
                    </div>
                    <div class="list__aside">
                        <?= $view->partial('priority', ['priority' => $wo->priority]) ?>
                        <form method="post" action="/work-orders/<?= e($wo->id) ?>/accept">
                            <?= $view->csrfField() ?>
                            <button class="btn btn--primary btn--sm" type="submit"><?= icon('check') ?> Aceitar</button>
                        </form>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <?= $view->partial('work_order_list', ['workOrders' => $workOrders]) ?>
    <?php endif; ?>
</section>
