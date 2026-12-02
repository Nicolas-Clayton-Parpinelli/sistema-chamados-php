<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Database;

final class MetaRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $key): ?string
    {
        $value = $this->db->fetchValue('SELECT value FROM app_meta WHERE key = ?', [$key]);

        return is_string($value) ? $value : null;
    }

    public function set(string $key, string $value): void
    {
        $this->db->execute(
            'INSERT INTO app_meta (key, value, updated_at) VALUES (?, ?, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            [$key, $value],
        );
    }

    /**
     * Tenta "reservar" a chave se o valor atual for anterior a $threshold.
     * Operação atômica: só uma requisição ganha, mesmo com várias chegando juntas.
     */
    public function claimIfOlderThan(string $key, string $now, string $threshold): bool
    {
        return $this->db->execute(
            'INSERT INTO app_meta (key, value, updated_at) VALUES (?, ?, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()
             WHERE app_meta.value::timestamptz < ?::timestamptz',
            [$key, $now, $threshold],
        ) > 0;
    }
}
