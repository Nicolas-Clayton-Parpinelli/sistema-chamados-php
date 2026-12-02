<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Fonte única do "agora" (sempre em UTC). Nos testes, o relógio pode ser congelado.
 */
class Clock
{
    private ?DateTimeImmutable $frozen = null;

    public function now(): DateTimeImmutable
    {
        return $this->frozen ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function freeze(DateTimeImmutable $moment): void
    {
        $this->frozen = $moment->setTimezone(new DateTimeZone('UTC'));
    }

    public function travel(string $modifier): void
    {
        $this->freeze($this->now()->modify($modifier));
    }

    /** Formato aceito pelo PostgreSQL para timestamptz. */
    public function sql(?DateTimeImmutable $moment = null): string
    {
        return ($moment ?? $this->now())->format('Y-m-d H:i:sP');
    }
}
