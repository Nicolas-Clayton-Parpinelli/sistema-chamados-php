<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;
use App\Support\Clock;

/**
 * Marcas de controle interno (última manutenção, último reset da demonstração).
 */
final class MetaRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Reserva a tarefa se a última execução tiver mais de $minutes minutos. É atômico: com várias
     * requisições chegando juntas, só uma ganha (as outras esperam a trava da linha e desistem).
     */
    public function claim(string $key, int $minutes): bool
    {
        if (!$this->isDue($key, $minutes)) {
            return false;
        }
        $now = $this->clock->now();
        $threshold = $this->clock->sql($now->modify("-{$minutes} minutes"));

        return $this->db->fetchValue(
            "INSERT INTO app_meta (key, value, updated_at) VALUES (?, 'ok', ?)
             ON CONFLICT (key) DO UPDATE SET updated_at = EXCLUDED.updated_at
             WHERE app_meta.updated_at < ?
             RETURNING key",
            [$key, $this->clock->sql($now), $threshold],
        ) !== null;
    }

    /**
     * Leitura barata, sem transação nem trava: na imensa maioria das requisições a tarefa não
     * está vencida e não há mais nada a fazer.
     */
    public function isDue(string $key, int $minutes): bool
    {
        $threshold = $this->clock->sql($this->clock->now()->modify("-{$minutes} minutes"));

        return $this->db->fetchValue('SELECT 1 FROM app_meta WHERE key = ? AND updated_at >= ?', [$key, $threshold]) === null;
    }

    /** Registra agora como a última execução (ex.: depois de um reset manual da demonstração). */
    public function touch(string $key): void
    {
        $this->db->execute(
            "INSERT INTO app_meta (key, value, updated_at) VALUES (?, 'ok', ?)
             ON CONFLICT (key) DO UPDATE SET updated_at = EXCLUDED.updated_at",
            [$key, $this->clock->sql()],
        );
    }
}
