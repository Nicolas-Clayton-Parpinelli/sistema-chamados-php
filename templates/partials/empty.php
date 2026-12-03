<?php
/** @var string $title */
/** @var string $text */
/** @var array{href: string, label: string}|null $action */
$iconName = isset($iconName) && is_string($iconName) ? $iconName : 'inbox';
$action = isset($action) && is_array($action) ? $action : null;
?>
<div class="empty">
    <?= icon($iconName) ?>
    <h3><?= e($title) ?></h3>
    <p><?= e($text) ?></p>
    <?php if ($action !== null): ?><a class="btn btn--sm" href="<?= e($action['href']) ?>"><?= e($action['label']) ?></a><?php endif; ?>
</div>
