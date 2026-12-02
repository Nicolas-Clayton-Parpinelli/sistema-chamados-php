<?php
/**
 * Barras horizontais proporcionais (largura em passos de 5%, sem style inline).
 *
 * @var list<array{label: string, value: int, tone?: string}> $items
 */
$max = max(1, ...array_map(static fn (array $i): int => $i['value'], $items === [] ? [['value' => 0]] : $items));
$total = array_sum(array_column($items, 'value'));
?>
<?php if ($items === []): ?>
    <p class="muted text-sm mb-0">Sem dados no período.</p>
<?php else: ?>
<ul class="bars">
    <?php foreach ($items as $item):
        $width = (int) (round(($item['value'] / $max) * 20) * 5);
        $percent = $total > 0 ? round(100 * $item['value'] / $total) : 0; ?>
        <li>
            <span><?= e($item['label']) ?></span>
            <span class="bars__track" role="img" aria-label="<?= e($item['label']) ?>: <?= e($item['value']) ?> (<?= e($percent) ?>%)">
                <span class="bars__fill bars__fill--<?= e($item['tone'] ?? 'primary') ?> w-<?= e($width) ?>"></span>
            </span>
            <span class="bars__value"><?= e($item['value']) ?></span>
        </li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>
