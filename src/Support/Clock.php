<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;

/**
 * Fonte única do "agora" (sempre em UTC). Toda gravação de data passa por aqui,
 * então os testes podem congelar e avançar o tempo (ver tests/Support/FrozenClock).
 */
abstract class Clock
{
    abstract public function now(): DateTimeImmutable;

    /** Formato aceito pelo PostgreSQL para timestamptz. */
    final public function sql(?DateTimeImmutable $moment = null): string
    {
        return ($moment ?? $this->now())->format('Y-m-d H:i:s.uP');
    }
}
