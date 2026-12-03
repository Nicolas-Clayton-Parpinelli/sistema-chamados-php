<?php
/**
 * Gráfico de barras (abertos × resolvidos por dia), sem biblioteca externa e dentro da política de
 * segurança de conteúdo (CSP, sem estilo inline).
 *
 * Só as barras ficam no SVG, que estica para a largura do cartão (preserveAspectRatio="none").
 * Os números do eixo e as datas são HTML: o tamanho da letra é o do CSS em qualquer tela, em vez de
 * encolher junto com o desenho como acontecia com texto dentro do SVG. Uma tabela com os mesmos
 * números fica logo abaixo, recolhida, para quem usa leitor de tela ou quer conferir os valores.
 *
 * @var list<array{day: string, created: int, resolved: int}> $daily
 * @var bool|null $large mais alto (página de relatórios)
 */
$count = max(1, count($daily));
$max = max(1, ...array_map(static fn (array $d): int => max($d['created'], $d['resolved']), $daily));
$max = (int) (ceil($max / 2) * 2);
// Unidades do desenho: 10 por dia na horizontal, 100 de altura. Cada barra ocupa 35% do dia,
// com um vão entre as duas do mesmo dia e entre um dia e outro.
$slot = 10;
$barW = 3.5;
$step = $count > 16 ? (int) ceil($count / 10) : 1;
$totalCreated = array_sum(array_column($daily, 'created'));
$totalResolved = array_sum(array_column($daily, 'resolved'));
$labels = array_map(static fn (array $d): string => (new DateTimeImmutable($d['day']))->format('d/m'), $daily);
$chartId = 'grafico-' . $count;
?>
<figure class="chart-figure">
    <div class="chart<?= ($large ?? false) === true ? ' chart--lg' : '' ?>" role="img" aria-labelledby="<?= e($chartId) ?>-desc">
        <div class="chart__y" aria-hidden="true">
            <span><?= e($max) ?></span><span><?= e($max / 2) ?></span><span>0</span>
        </div>
        <svg class="chart__plot" viewBox="0 0 <?= $count * $slot ?> 100" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            <line class="chart__grid" x1="0" x2="<?= $count * $slot ?>" y1="0.5" y2="0.5"/>
            <line class="chart__grid" x1="0" x2="<?= $count * $slot ?>" y1="50" y2="50"/>
            <line class="chart__grid chart__grid--base" x1="0" x2="<?= $count * $slot ?>" y1="99.5" y2="99.5"/>
            <?php foreach ($daily as $i => $day):
                $x = $slot * $i + $slot / 2;
                $hc = 100 * $day['created'] / $max;
                $hr = 100 * $day['resolved'] / $max; ?>
                <g class="chart__day">
                    <title><?= e($labels[$i]) ?>: <?= e(plural($day['created'], 'aberto', 'abertos')) ?>, <?= e(plural($day['resolved'], 'resolvido', 'resolvidos')) ?></title>
                    <rect class="chart__hit" x="<?= $slot * $i ?>" y="0" width="<?= $slot ?>" height="100"/>
                    <rect class="chart__bar--created" x="<?= round($x - $barW - 0.5, 2) ?>" y="<?= round(100 - $hc, 2) ?>" width="<?= $barW ?>" height="<?= round($hc, 2) ?>"/>
                    <rect class="chart__bar--resolved" x="<?= round($x + 0.5, 2) ?>" y="<?= round(100 - $hr, 2) ?>" width="<?= $barW ?>" height="<?= round($hr, 2) ?>"/>
                </g>
            <?php endforeach; ?>
        </svg>
        <div class="chart__x" aria-hidden="true">
            <?php foreach ($labels as $i => $label): ?>
                <?php /* Cada dia tem a sua fatia; só alguns mostram a data. No celular, metade delas. */ ?>
                <span<?= $i % $step !== 0 ? '' : (($i / $step) % 2 === 1 ? ' class="chart__date chart__date--minor"' : ' class="chart__date"') ?>><?= $i % $step === 0 ? e($label) : '' ?></span>
            <?php endforeach; ?>
        </div>
    </div>
    <figcaption class="legend">
        <span id="<?= e($chartId) ?>-desc" class="sr-only">Chamados por dia nos últimos <?= e($count) ?> dias: <?= e($totalCreated) ?> abertos e <?= e($totalResolved) ?> resolvidos. A tabela a seguir traz os números de cada dia.</span>
        <span><i class="created" aria-hidden="true"></i> Abertos (<?= e($totalCreated) ?>)</span>
        <span><i class="resolved" aria-hidden="true"></i> Resolvidos (<?= e($totalResolved) ?>)</span>
    </figcaption>
    <details class="chart-table">
        <summary>Ver os números de cada dia</summary>
        <div class="table-wrap">
            <table class="table table--compact">
                <thead><tr><th scope="col">Dia</th><th scope="col" class="num">Abertos</th><th scope="col" class="num">Resolvidos</th></tr></thead>
                <tbody>
                    <?php foreach ($daily as $i => $day): ?>
                        <tr><th scope="row"><?= e($labels[$i]) ?></th><td class="num"><?= e($day['created']) ?></td><td class="num"><?= e($day['resolved']) ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </details>
</figure>
