<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Clock;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Relógio parado para os testes: prazos e atrasos são verificados sem esperar o tempo passar.
 */
final class FrozenClock extends Clock
{
    private DateTimeImmutable $moment;

    public function __construct(string $moment = '2026-03-10 13:00:00 UTC')
    {
        $this->moment = (new DateTimeImmutable($moment))->setTimezone(new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->moment;
    }

    public function travel(string $modifier): void
    {
        $this->moment = $this->moment->modify($modifier);
    }
}
