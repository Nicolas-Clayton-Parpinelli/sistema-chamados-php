<?php
/**
 * Gráfico de barras (abertos × resolvidos por dia) desenhado em SVG no servidor:
 * sem biblioteca externa e compatível com a política de segurança de conteúdo (CSP).
 *
 * @var list<array{day: string, created: int, resolved: int}> $daily
 */
$width = isset($width) && is_int($width) ? $width : 640;
$height = isset($height) && is_int($height) ? $height : 200;
$padLeft = 34;
$padBottom = 24;
$plotH = $height - $padBottom - 8;
$max = max(1, ...array_map(static fn (array $d): int => max($d['created'], $d['resolved']), $daily));
$max = (int) (ceil($max / 2) * 2);
$count = max(1, count($daily));
$slot = ($width - $padLeft) / $count;
$barW = max(3, min(14, $slot / 2 - 3));
$step = $count > 16 ? (int) ceil($count / 10) : 1;
$totalCreated = array_sum(array_column($daily, 'created'));
$totalResolved = array_sum(array_column($daily, 'resolved'));
?>
<figure class="mt-0 mb-0">
    <svg class="chart" viewBox="0 0 <?= $width ?> <?= $height ?>" role="img" aria-labelledby="chart-title chart-desc">
        <title id="chart-title">Chamados abertos e resolvidos por dia</title>
        <desc id="chart-desc">Nos últimos <?= e($count) ?> dias: <?= e($totalCreated) ?> chamados abertos e <?= e($totalResolved) ?> resolvidos.</desc>
        <?php foreach ([0, 0.5, 1] as $fraction):
            $y = 8 + $plotH - $plotH * $fraction; ?>
            <line class="chart__grid" x1="<?= $padLeft ?>" x2="<?= $width ?>" y1="<?= round($y, 1) ?>" y2="<?= round($y, 1) ?>"/>
            <text class="chart__label" x="<?= $padLeft - 6 ?>" y="<?= round($y + 4, 1) ?>" text-anchor="end"><?= e((int) round($max * $fraction)) ?></text>
        <?php endforeach; ?>
        <?php foreach ($daily as $i => $day):
            $x = $padLeft + $slot * $i + $slot / 2;
            $hc = $plotH * $day['created'] / $max;
            $hr = $plotH * $day['resolved'] / $max;
            $label = (new DateTimeImmutable($day['day']))->format('d/m'); ?>
            <g>
                <title><?= e($label) ?>: <?= e($day['created']) ?> abertos, <?= e($day['resolved']) ?> resolvidos</title>
                <rect class="chart__bar--created" x="<?= round($x - $barW - 1, 1) ?>" y="<?= round(8 + $plotH - $hc, 1) ?>" width="<?= round($barW, 1) ?>" height="<?= round(max($hc, 0), 1) ?>" rx="2"/>
                <rect class="chart__bar--resolved" x="<?= round($x + 1, 1) ?>" y="<?= round(8 + $plotH - $hr, 1) ?>" width="<?= round($barW, 1) ?>" height="<?= round(max($hr, 0), 1) ?>" rx="2"/>
            </g>
            <?php if ($i % $step === 0): ?>
                <?php /* No celular só metade das datas aparece (rótulos maiores, sem sobreposição). */ ?>
                <text class="chart__label<?= ($i / $step) % 2 === 1 ? ' chart__label--minor' : '' ?>" x="<?= round($x, 1) ?>" y="<?= $height - 6 ?>" text-anchor="middle"><?= e($label) ?></text>
            <?php endif; ?>
        <?php endforeach; ?>
    </svg>
    <figcaption class="legend mt-1"><span><i class="created"></i> Abertos (<?= e($totalCreated) ?>)</span><span><i class="resolved"></i> Resolvidos (<?= e($totalResolved) ?>)</span></figcaption>
</figure>
