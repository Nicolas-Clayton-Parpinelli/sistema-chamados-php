<?php
/** @var App\View\View $view */
/** @var int $status */
/** @var string $title */
/** @var string $message */
$view->share('title', $title);
?>
<?php if ($view->user === null): ?><main class="guest-shell" id="conteudo"><?php endif; ?>
<section class="error-page">
    <div>
        <p class="error-page__code"><?= e($status) ?></p>
        <h1><?= e($title) ?></h1>
        <p><?= e($message) ?></p>
        <div class="flex flex-center mt-2">
            <a class="btn btn--primary" href="/"><?= icon('home') ?> Ir para o início</a>
        </div>
    </div>
</section>
<?php if ($view->user === null): ?></main><?php endif; ?>
