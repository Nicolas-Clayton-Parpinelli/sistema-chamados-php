<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Filtros da listagem de chamados, já validados e tipados (nada de string solta até o SQL).
 */
final class TicketFilters
{
    /** Valor de ?scope= que limita a lista aos chamados do próprio usuário. */
    public const SCOPE_MINE = 'mine';

    public function __construct(
        public readonly TicketListView|TicketStatus $status = TicketListView::Active,
        public readonly ?Priority $priority = null,
        public readonly ?Category $category = null,
        public readonly string $search = '',
        public readonly bool $mine = false,
        public readonly ?int $companyId = null,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query, TicketListView $default, bool $allowCompany): self
    {
        $status = (string) ($query['status'] ?? '');
        $company = (int) ($query['company'] ?? 0);

        return new self(
            status: TicketListView::tryFrom($status) ?? TicketStatus::tryFrom($status) ?? $default,
            priority: Priority::tryFrom((string) ($query['priority'] ?? '')),
            category: Category::tryFrom((string) ($query['category'] ?? '')),
            search: mb_substr(trim((string) ($query['q'] ?? '')), 0, Limits::SEARCH_MAX),
            mine: ($query['scope'] ?? '') === self::SCOPE_MINE,
            companyId: $allowCompany && $company > 0 ? $company : null,
        );
    }

    /**
     * Situações a filtrar (null = todas).
     *
     * @return list<TicketStatus>|null
     */
    public function statuses(): ?array
    {
        return $this->status instanceof TicketStatus ? [$this->status] : $this->status->statuses();
    }

    /**
     * Parâmetros da URL equivalentes (para paginação e links das abas).
     *
     * @return array<string, string|int>
     */
    public function toQuery(): array
    {
        return array_filter([
            'status' => $this->status->value,
            'priority' => $this->priority->value ?? '',
            'category' => $this->category->value ?? '',
            'q' => $this->search,
            'scope' => $this->mine ? self::SCOPE_MINE : '',
            'company' => $this->companyId ?? 0,
        ], static fn (string|int $v): bool => $v !== '' && $v !== 0);
    }
}
