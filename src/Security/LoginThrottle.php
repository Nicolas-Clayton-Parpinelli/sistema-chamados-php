<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Database;
use App\Support\Clock;
use App\Support\IpRange;
use DateTimeImmutable;

/**
 * Limita tentativas de login erradas numa janela de 15 minutos, com bloqueio de 15 minutos:
 * - 5 por par e-mail + IP (quem erra a senha da própria conta);
 * - 20 por IP (alguém testando várias contas);
 * - 50 por e-mail vindas de qualquer IP (força bruta distribuída). Este último não vale para as
 *   contas públicas da demonstração, para ninguém conseguir trancá-las para os outros visitantes.
 * O e-mail nunca é guardado em texto: as chaves usam SHA-256.
 *
 * O bloqueio por e-mail tranca a conta mesmo para o dono (é o que segura o ataque distribuído).
 * Por isso a tela de usuários mostra quem está com o login bloqueado e o administrador pode
 * liberar na hora (unlockEmail), depois de falar com a pessoa.
 */
final class LoginThrottle
{
    public const MAX_PER_PAIR = 5;
    public const MAX_PER_IP = 20;
    public const MAX_PER_EMAIL = 50;
    public const WINDOW_SECONDS = 900;
    public const LOCK_SECONDS = 900;

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly DemoGuard $demo,
    ) {
    }

    /**
     * Segundos restantes de bloqueio (0 = liberado).
     */
    public function lockedFor(string $email, string $ip): int
    {
        return $this->lockedForKeys(array_keys($this->keys($email, $ip)));
    }

    /**
     * Mesmo controle para uma ação sensível de uma conta já logada (ex.: conferir a senha atual
     * na troca de senha), para quem pegar uma sessão aberta não testar senhas à vontade.
     */
    public function lockedForAccount(string $action, int $userId): int
    {
        return $this->lockedForKeys([self::accountKey($action, $userId)]);
    }

    public function hitAccount(string $action, int $userId): bool
    {
        return $this->hitKeys([self::accountKey($action, $userId) => self::MAX_PER_PAIR]);
    }

    public function clearAccount(string $action, int $userId): void
    {
        $this->db->execute('DELETE FROM login_throttle WHERE throttle_key = ?', [self::accountKey($action, $userId)]);
    }

    /**
     * @param list<string> $keys
     */
    private function lockedForKeys(array $keys): int
    {
        $until = $this->db->fetchValue(
            'SELECT max(locked_until) FROM login_throttle WHERE throttle_key = ANY (?::text[]) AND locked_until > ?',
            ['{' . implode(',', $keys) . '}', $this->clock->sql()],
        );

        if (!is_string($until)) {
            return 0;
        }

        return max(0, (new DateTimeImmutable($until))->getTimestamp() - $this->clock->now()->getTimestamp());
    }

    /**
     * Conta uma tentativa errada. Devolve true quando esta tentativa acabou de causar um bloqueio.
     */
    public function hit(string $email, string $ip): bool
    {
        return $this->hitKeys($this->keys($email, $ip));
    }

    /**
     * @param array<string, int> $keys chave => limite
     */
    private function hitKeys(array $keys): bool
    {
        $now = $this->clock->now();
        $windowStart = $this->clock->sql($now->modify('-' . self::WINDOW_SECONDS . ' seconds'));
        $lockUntil = $this->clock->sql($now->modify('+' . self::LOCK_SECONDS . ' seconds'));
        $locked = false;

        foreach ($keys as $key => $max) {
            $attempts = (int) $this->db->fetchValue(
                'INSERT INTO login_throttle (throttle_key, attempts, window_start) VALUES (:key, 1, :now)
                 ON CONFLICT (throttle_key) DO UPDATE SET
                    attempts = CASE WHEN login_throttle.window_start < :window THEN 1 ELSE login_throttle.attempts + 1 END,
                    window_start = CASE WHEN login_throttle.window_start < :window THEN :now ELSE login_throttle.window_start END
                 RETURNING attempts',
                ['key' => $key, 'now' => $this->clock->sql($now), 'window' => $windowStart],
            );
            if ($attempts >= $max) {
                $this->db->execute('UPDATE login_throttle SET locked_until = ?, attempts = 0 WHERE throttle_key = ?', [$lockUntil, $key]);
                $locked = true;
            }
        }

        return $locked;
    }

    /** Login certo zera o contador do par e-mail + IP. */
    public function clear(string $email, string $ip): void
    {
        $this->db->execute('DELETE FROM login_throttle WHERE throttle_key = ?', ['pair:' . hash('sha256', self::normalize($email) . '|' . $ip)]);
    }

    /**
     * Quais destes e-mails estão com o login bloqueado pela tentativa distribuída (chave por e-mail).
     *
     * @param list<string> $emails
     * @return list<string> os bloqueados, como vieram
     */
    public function lockedEmails(array $emails): array
    {
        if ($emails === []) {
            return [];
        }
        $byKey = [];
        foreach ($emails as $email) {
            $byKey[self::emailKey($email)] = $email;
        }
        $rows = $this->db->fetchAll(
            'SELECT throttle_key FROM login_throttle WHERE throttle_key = ANY (?::text[]) AND locked_until > ?',
            ['{' . implode(',', array_keys($byKey)) . '}', $this->clock->sql()],
        );

        return array_values(array_map(static fn (array $r): string => $byKey[(string) $r['throttle_key']], $rows));
    }

    /** Libera o bloqueio por e-mail (o administrador desbloqueia a conta pela tela de usuários). */
    public function unlockEmail(string $email): bool
    {
        return $this->db->execute('DELETE FROM login_throttle WHERE throttle_key = ?', [self::emailKey($email)]) > 0;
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
        $email = self::normalize($email);
        $keys = [
            // IPv6 conta pelo /64 (quem tem uma faixa inteira não troca de contador a cada tentativa).
            'pair:' . hash('sha256', $email . '|' . IpRange::network($ip)) => self::MAX_PER_PAIR,
            'ip:' . hash('sha256', IpRange::network($ip)) => self::MAX_PER_IP,
        ];
        if (!$this->demo->protectsEmail($email)) {
            $keys[self::emailKey($email)] = self::MAX_PER_EMAIL;
        }

        return $keys;
    }

    private static function emailKey(string $email): string
    {
        return 'email:' . hash('sha256', self::normalize($email));
    }

    private static function accountKey(string $action, int $userId): string
    {
        return "account:{$action}:{$userId}";
    }

    private static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
