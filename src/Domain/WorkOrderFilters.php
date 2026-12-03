<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Filtros da listagem de OS, já validados e tipados.
 */
final class WorkOrderFilters
{
    public function __construct(
        public readonly WorkOrderListView|WorkOrderStatus $status = WorkOrderListView::Active,
        public readonly string $search = '',
    ) {
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query): self
    {
        $status = (string) ($query['status'] ?? '');

        return new self(
            status: WorkOrderListView::tryFrom($status) ?? WorkOrderStatus::tryFrom($status) ?? WorkOrderListView::Active,
            search: mb_substr(trim((string) ($query['q'] ?? '')), 0, TicketFilters::SEARCH_MAX),
        );
    }

    /**
     * @return array<string, string>
     */
    public function toQuery(): array
    {
        return array_filter(['status' => $this->status->value, 'q' => $this->search], static fn (string $v): bool => $v !== '');
    }
}
