<?php

declare(strict_types=1);

namespace App\Service;

use App\Database\Database;
use App\Database\DemoSeeder;
use App\Repository\MetaRepository;

/**
 * Modo demonstração: os dados voltam ao cenário inicial uma vez por dia, para que todo
 * visitante encontre o sistema no mesmo estado. A reserva da tarefa e a recriação dos dados
 * ficam na mesma transação: se o seed falhar, a marca de "último reset" também é desfeita.
 */
final class DemoService
{
    public const RESET_INTERVAL_HOURS = 24;
    private const KEY = 'demo.last_reset';

    public function __construct(
        private readonly Database $db,
        private readonly DemoSeeder $seeder,
        private readonly MetaRepository $meta,
        private readonly bool $enabled,
    ) {
    }

    public function reset(): void
    {
        $this->db->transaction(function (): void {
            $this->seeder->run();
            $this->meta->touch(self::KEY);
        });
    }

    public function resetIfDue(): bool
    {
        // A conferência fica fora da transação: na requisição comum ela é uma leitura só (sem BEGIN).
        if (!$this->enabled || !$this->meta->isDue(self::KEY, self::RESET_INTERVAL_HOURS * 60)) {
            return false;
        }

        return $this->db->transaction(function (): bool {
            if (!$this->meta->claim(self::KEY, self::RESET_INTERVAL_HOURS * 60)) {
                return false;
            }
            $this->seeder->run();

            return true;
        });
    }
}
