<?php
/** @var string $title */
/** @var string $text */
$iconName = isset($iconName) && is_string($iconName) ? $iconName : 'inbox';
?>
<div class="empty">
    <?= icon($iconName) ?>
    <h3><?= e($title) ?></h3>
    <p><?= e($text) ?></p>
</div>
