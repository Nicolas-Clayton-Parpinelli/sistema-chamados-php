<?php

declare(strict_types=1);

namespace App\Domain;

use DateInterval;
use DateTimeImmutable;

enum Priority: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    public function label(): string
    {
        return match ($this) {
            self::Low => 'Baixa',
            self::Medium => 'Média',
            self::High => 'Alta',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Low => 'neutral',
            self::Medium => 'warning',
            self::High => 'danger',
        };
    }

    /** Prazo de atendimento (SLA) da ordem de serviço, em horas. */
    public function slaHours(): int
    {
        return match ($this) {
            self::High => 4,
            self::Medium => 24,
            self::Low => 72,
        };
    }

    public function deadlineFrom(DateTimeImmutable $start): DateTimeImmutable
    {
        return $start->add(new DateInterval('PT' . $this->slaHours() . 'H'));
    }

    /** Peso para ordenação: alta primeiro. */
    public function weight(): int
    {
        return match ($this) {
            self::High => 1,
            self::Medium => 2,
            self::Low => 3,
        };
    }
}
