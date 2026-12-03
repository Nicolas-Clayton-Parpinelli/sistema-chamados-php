<?php

declare(strict_types=1);

/**
 * Falha o CI se a cobertura de linhas (relatório Clover do PHPUnit) ficar abaixo do mínimo.
 * Uso: php scripts/coverage-check.php build/clover.xml 85
 */
[$script, $file, $minimum] = $argv + [null, 'build/clover.xml', '85'];

$xml = @simplexml_load_file((string) $file);
if ($xml === false) {
    fwrite(STDERR, "Relatório de cobertura não encontrado: {$file}\n");
    exit(1);
}
$metrics = $xml->project->metrics;
$total = (int) $metrics['statements'];
$covered = (int) $metrics['coveredstatements'];
$percent = $total > 0 ? 100 * $covered / $total : 0.0;

printf("Cobertura de linhas: %.2f%% (%d de %d), mínimo %s%%\n", $percent, $covered, $total, $minimum);
exit($percent + 1e-9 >= (float) $minimum ? 0 : 1);
