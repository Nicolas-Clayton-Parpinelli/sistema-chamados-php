<?php
/** @var App\View\View $view */
/** @var string $content */
$pageTitle = $view->shared('title');
$title = is_string($pageTitle) ? $pageTitle . ' · ' . $view->appName : $view->appName;
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="description" content="Sistema de chamados de TI e ordens de serviço: abertura de chamados, triagem, equipe técnica e acompanhamento por SLA.">
    <title><?= e($title) ?></title>
    <link rel="icon" href="<?= e($view->asset('img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e($view->asset('css/app.css')) ?>">
    <script type="module" src="<?= e($view->asset('js/app.js')) ?>"></script>
</head>
<body>
<a class="skip-link" href="#conteudo">Pular para o conteúdo</a>
<?= $content ?>
</body>
</html>
