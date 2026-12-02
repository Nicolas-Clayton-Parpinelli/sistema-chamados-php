<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Database;
use SessionHandlerInterface;

/**
 * Guarda as sessões no PostgreSQL. No plano gratuito do Render o disco é apagado a cada
 * reinício; com as sessões no banco, ninguém é deslogado por causa disso.
 */
final class DatabaseSessionHandler implements SessionHandlerInterface
{
    public function __construct(
        private readonly Database $db,
        private readonly int $lifetime,
    ) {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        $payload = $this->db->fetchValue(
            "SELECT payload FROM sessions WHERE id = ? AND last_activity > now() - make_interval(secs => ?)",
            [$id, $this->lifetime],
        );

        return is_string($payload) ? $payload : '';
    }

    public function write(string $id, string $data): bool
    {
        $this->db->execute(
            'INSERT INTO sessions (id, payload, last_activity) VALUES (?, ?, now())
             ON CONFLICT (id) DO UPDATE SET payload = EXCLUDED.payload, last_activity = now()',
            [$id, $data],
        );

        return true;
    }

    public function destroy(string $id): bool
    {
        $this->db->execute('DELETE FROM sessions WHERE id = ?', [$id]);

        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        return $this->db->execute(
            'DELETE FROM sessions WHERE last_activity < now() - make_interval(secs => ?)',
            [max($max_lifetime, $this->lifetime)],
        );
    }
}
