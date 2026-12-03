<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Paginação com profundidade máxima: a contagem para em countLimit() e as listas mostram no
 * máximo MAX_PAGES páginas ("mais de N" resultados). Página 1.000 de uma lista enorme custaria
 * um OFFSET enorme no banco; com filtros, ninguém precisa navegar tão fundo.
 */
final class Paginator
{
    public const MAX_PAGES = 100;

    public readonly int $page;
    public readonly int $pages;
    /** A lista tem mais resultados do que as páginas mostradas. */
    public readonly bool $capped;

    public function __construct(
        public readonly int $total,
        int $page,
        public readonly int $perPage = 15,
    ) {
        $perPage = max(1, $perPage);
        $this->capped = $total > self::MAX_PAGES * $perPage;
        $this->pages = min(self::MAX_PAGES, max(1, (int) ceil($total / $perPage)));
        $this->page = min(max(1, $page), $this->pages);
    }

    /** Até quanto contar: uma linha além do que as páginas mostram, para saber que há mais. */
    public static function countLimit(int $perPage): int
    {
        return self::MAX_PAGES * max(1, $perPage) + 1;
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    public function hasPrevious(): bool
    {
        return $this->page > 1;
    }

    public function hasNext(): bool
    {
        return $this->page < $this->pages;
    }

    public function from(): int
    {
        return $this->total === 0 ? 0 : $this->offset() + 1;
    }

    public function to(): int
    {
        return min($this->total, $this->offset() + $this->perPage);
    }

    /** Quantidade para mostrar: exata, ou "mais de N" quando a contagem parou no limite. */
    public function totalLabel(): string
    {
        $shown = number_format(min($this->total, self::MAX_PAGES * $this->perPage), 0, ',', '.');

        return $this->capped ? 'mais de ' . $shown : $shown;
    }
}
