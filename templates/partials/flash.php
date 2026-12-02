<?php
/** @var App\View\View $view */
$icons = ['success' => 'check-circle', 'error' => 'alert', 'info' => 'info'];
foreach ($view->flashes() as $flash): ?>
    <div class="alert alert--<?= e($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>">
        <?= icon($icons[$flash['type']] ?? 'info') ?>
        <p><?= e($flash['message']) ?></p>
    </div>
<?php endforeach; ?>
