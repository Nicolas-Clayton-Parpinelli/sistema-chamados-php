<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Database;
use App\Support\Clock;

/**
 * Limita tentativas de login: 5 erros seguidos por e-mail ou 20 por IP, numa janela de 15 minutos,
 * bloqueiam novas tentativas por 15 minutos. Protege contra força bruta sem travar o sistema todo.
 */
final class LoginThrottle
{
    public const MAX_PER_EMAIL = 5;
    public const MAX_PER_IP = 20;
    public const WINDOW_SECONDS = 900;
    public const LOCK_SECONDS = 900;

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Segundos restantes de bloqueio (0 = liberado).
     */
    public function lockedFor(string $email, string $ip): int
    {
        $now = $this->clock->now()->getTimestamp();
        $remaining = 0;
        foreach ($this->keys($email, $ip) as $key => $_) {
            $until = $this->db->fetchValue('SELECT locked_until FROM login_throttle WHERE throttle_key = ?', [$key]);
            if (is_string($until)) {
                $remaining = max($remaining, strtotime($until) - $now);
            }
        }

        return max(0, $remaining);
    }

    public function hit(string $email, string $ip): void
    {
        $now = $this->clock->sql();
        $windowStart = $this->clock->sql($this->clock->now()->modify('-' . self::WINDOW_SECONDS . ' seconds'));
        $lockUntil = $this->clock->sql($this->clock->now()->modify('+' . self::LOCK_SECONDS . ' seconds'));

        foreach ($this->keys($email, $ip) as $key => $max) {
            $this->db->execute(
                'INSERT INTO login_throttle (throttle_key, attempts, window_start) VALUES (:key, 1, :now)
                 ON CONFLICT (throttle_key) DO UPDATE SET
                    attempts = CASE WHEN login_throttle.window_start < :window THEN 1 ELSE login_throttle.attempts + 1 END,
                    window_start = CASE WHEN login_throttle.window_start < :window THEN :now ELSE login_throttle.window_start END',
                ['key' => $key, 'now' => $now, 'window' => $windowStart],
            );
            $this->db->execute(
                'UPDATE login_throttle SET locked_until = ?, attempts = 0 WHERE throttle_key = ? AND attempts >= ?',
                [$lockUntil, $key, $max],
            );
        }
    }

    public function clear(string $email, string $ip): void
    {
        $this->db->execute('DELETE FROM login_throttle WHERE throttle_key = ?', ['email:' . $this->hashEmail($email)]);
    }

    public function purgeExpired(): int
    {
        return $this->db->execute(
            'DELETE FROM login_throttle WHERE (locked_until IS NULL OR locked_until < ?) AND window_start < ?',
            [$this->clock->sql(), $this->clock->sql($this->clock->now()->modify('-1 day'))],
        );
    }

    /**
     * @return array<string, int> chave => limite
     */
    private function keys(string $email, string $ip): array
    {
        return [
            'email:' . $this->hashEmail($email) => self::MAX_PER_EMAIL,
            'ip:' . $ip => self::MAX_PER_IP,
        ];
    }

    /** O e-mail não é guardado em texto puro na tabela de controle. */
    private function hashEmail(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }
}
