<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\DemoSeeder;
use App\Repository\MetaRepository;
use App\Support\Clock;

/**
 * Modo demonstração: os dados voltam ao cenário inicial uma vez por dia,
 * para que todo visitante encontre o sistema no mesmo estado.
 */
class DemoService
{
    public function __construct(
        private readonly DemoSeeder $seeder,
        private readonly MetaRepository $meta,
        private readonly Clock $clock,
        private readonly bool $enabled,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function reset(): void
    {
        $this->seeder->run();
        $this->meta->set('demo.last_reset', $this->clock->sql());
    }

    public function resetIfDue(int $hours = 24): bool
    {
        if (!$this->enabled) {
            return false;
        }
        $now = $this->clock->now();
        $claimed = $this->meta->claimIfOlderThan(
            'demo.last_reset',
            $this->clock->sql($now),
            $this->clock->sql($now->modify("-{$hours} hours")),
        );
        if ($claimed) {
            $this->seeder->run();
        }

        return $claimed;
    }

    public function lastReset(): ?string
    {
        return $this->meta->get('demo.last_reset');
    }
}
