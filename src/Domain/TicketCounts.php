<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Quantos chamados há em cada situação (para as abas e os indicadores). A soma por agrupamento,
 * como a fila de triagem (aberto + reaberto), vem de TicketListView: a regra fica num lugar só.
 */
final class TicketCounts
{
    /**
     * @param array<string, int> $byStatus chave = TicketStatus->value; situação ausente conta 0
     */
    public function __construct(private readonly array $byStatus)
    {
    }

    public function of(TicketStatus $status): int
    {
        return $this->byStatus[$status->value] ?? 0;
    }

    public function inView(TicketListView $view): int
    {
        return array_sum(array_map($this->of(...), $view->statuses() ?? TicketStatus::cases()));
    }

    /** Aguardando triagem: abertos e reabertos. */
    public function queue(): int
    {
        return $this->inView(TicketListView::Queue);
    }
}
