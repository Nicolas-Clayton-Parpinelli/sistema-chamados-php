<?php

declare(strict_types=1);

namespace App\Security;

use App\Domain\Role;
use App\Domain\User;
use App\Repository\UserRepository;
use App\Service\AuditLogger;

/**
 * Autenticação por sessão.
 */
class Auth
{
    private const SESSION_KEY = 'auth.user_id';

    /** Hash usado quando o e-mail não existe, para o tempo de resposta não revelar se a conta existe. */
    private const DUMMY_HASH = '$2y$10$tGus.PD5f0.tZK/.eQt5A.jwpaC13ir.Xbh9Y9Z0y6QGWXcrxlWMe';

    private ?User $user = null;
    private bool $resolved = false;

    public function __construct(
        private readonly Session $session,
        private readonly UserRepository $users,
        private readonly LoginThrottle $throttle,
        private readonly AuditLogger $audit,
    ) {
    }

    public function user(): ?User
    {
        if ($this->resolved) {
            return $this->user;
        }
        $this->resolved = true;

        $id = $this->session->get(self::SESSION_KEY);
        if (!is_int($id)) {
            return null;
        }
        $user = $this->users->find($id);
        if ($user === null || !$user->isActive) {
            $this->session->forget(self::SESSION_KEY);

            return null;
        }

        return $this->user = $user;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function attempt(string $email, string $password, string $ip): LoginResult
    {
        $email = mb_strtolower(trim($email));
        $locked = $this->throttle->lockedFor($email, $ip);
        if ($locked > 0) {
            $this->audit->log(null, 'login.blocked', "E-mail: {$email}");

            return LoginResult::locked($locked);
        }

        $row = $this->users->findCredentialsByEmail($email);
        $hash = is_array($row) ? (string) $row['password_hash'] : self::DUMMY_HASH;
        $valid = password_verify($password, $hash) && is_array($row);

        if (!$valid || !(bool) $row['is_active'] || ($row['role'] === Role::Client->value && !(bool) $row['company_active'])) {
            $this->throttle->hit($email, $ip);
            $this->audit->log(is_array($row) ? (int) $row['id'] : null, 'login.failed', "E-mail: {$email}");

            return $valid ? LoginResult::inactive() : LoginResult::invalid();
        }

        $userId = (int) $row['id'];
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $this->users->updatePassword($userId, password_hash($password, PASSWORD_DEFAULT));
        }

        $this->throttle->clear($email, $ip);
        $this->users->touchLastLogin($userId);
        $this->login($userId);
        $this->audit->log($userId, 'login.success');

        return LoginResult::success();
    }

    public function login(int $userId): void
    {
        $this->session->regenerate();
        $this->session->set(self::SESSION_KEY, $userId);
        $this->resolved = false;
        $this->user = null;
    }

    public function logout(): void
    {
        $user = $this->user();
        if ($user !== null) {
            $this->audit->log($user->id, 'logout');
        }
        $this->session->invalidate();
        $this->user = null;
        $this->resolved = true;
    }

    /** Força a releitura do usuário (ex.: depois de editar o próprio perfil). */
    public function refresh(): void
    {
        $this->resolved = false;
        $this->user = null;
    }
}
