<?php
/**
 * Trilha de navegação. O último item é a página atual (sem link).
 *
 * @var list<array{0: string, 1?: string}> $items rótulo e, se houver, o link
 */
$last = count($items) - 1;
?>
<nav class="breadcrumb" aria-label="Você está em">
    <ol>
        <?php foreach ($items as $i => $item): ?>
            <li><?php if ($i < $last && isset($item[1])): ?><a href="<?= e($item[1]) ?>"><?= e($item[0]) ?></a><?php else: ?><span aria-current="page"><?= e($item[0]) ?></span><?php endif; ?></li>
        <?php endforeach; ?>
    </ol>
</nav>
