<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\TicketStatus;
use App\Domain\WorkOrderStatus;
use PHPUnit\Framework\TestCase;

/**
 * Os diagramas de estado de docs/arquitetura.md precisam bater com as máquinas de estado do código:
 * cada seta do Mermaid é uma transição permitida, e cada transição permitida tem a sua seta.
 */
final class DocsTest extends TestCase
{
    /**
     * Setas "origem --> destino" do bloco Mermaid que vem logo depois do título dado.
     *
     * @return list<string> "origem>destino"
     */
    private static function arrows(string $heading): array
    {
        $doc = (string) file_get_contents(__DIR__ . '/../../docs/arquitetura.md');
        $start = strpos($doc, $heading);
        if ($start === false) {
            self::fail("Seção {$heading} não encontrada em docs/arquitetura.md");
        }
        $block = substr($doc, $start);
        $block = substr($block, (int) strpos($block, '```mermaid'));
        $block = substr($block, 0, (int) strpos($block, '```', 10));
        preg_match_all('/^\s*([a-z_]+)\s*-->\s*([a-z_]+)/m', $block, $matches, PREG_SET_ORDER);

        return array_map(static fn (array $m): string => "{$m[1]}>{$m[2]}", $matches);
    }

    /**
     * @param list<TicketStatus>|list<WorkOrderStatus> $cases
     * @return list<string>
     */
    private static function transitions(array $cases): array
    {
        $pairs = [];
        foreach ($cases as $from) {
            foreach ($from->allowedTransitions() as $to) {
                $pairs[] = "{$from->value}>{$to->value}";
            }
        }

        return $pairs;
    }

    public function testTicketDiagramMatchesTheStateMachine(): void
    {
        self::assertEqualsCanonicalizing(self::transitions(TicketStatus::cases()), self::arrows('## Ciclo de vida do chamado'));
    }

    public function testWorkOrderDiagramMatchesTheStateMachine(): void
    {
        self::assertEqualsCanonicalizing(self::transitions(WorkOrderStatus::cases()), self::arrows('## Ciclo de vida da OS'));
    }
}
