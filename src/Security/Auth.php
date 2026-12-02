<?php

declare(strict_types=1);

namespace App\Security;

use App\Domain\AuditAction;
use App\Domain\Limits;
use App\Domain\User;
use App\Repository\UserRepository;
use App\Service\AuditLogger;

/**
 * Autenticação por sessão.
 */
final class Auth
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
        private readonly DatabaseSessionHandler $sessions,
    ) {
    }

    /**
     * Usuário da sessão. Conta desativada ou cliente de empresa desativada perde a sessão na hora.
     */
    public function user(): ?User
    {
        if ($this->resolved) {
            return $this->user;
        }
        $this->resolved = true;

        $id = $this->session->get(self::SESSION_KEY);
        $user = is_int($id) ? $this->users->find($id) : null;
        if ($user === null || !$user->canSignIn()) {
            if ($id !== null) {
                $this->session->invalidate();
            }
            $this->sessions->setUserId(null);

            return null;
        }
        $this->sessions->setUserId($user->id);

        return $this->user = $user;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function attempt(string $email, string $password, string $ip): LoginResult
    {
        $email = mb_strtolower(trim($email));
        // Entradas absurdas são recusadas antes de qualquer gravação (nada de lotar o banco pela tela de login).
        if (mb_strlen($email) > Limits::EMAIL_MAX || strlen($password) > Limits::PASSWORD_INPUT_MAX_BYTES) {
            return LoginResult::invalid();
        }

        $locked = $this->throttle->lockedFor($email, $ip);
        if ($locked > 0) {
            return LoginResult::locked($locked);
        }

        $user = $this->users->findByEmail($email);
        // Sempre roda o bcrypt, mesmo sem usuário: o tempo de resposta não revela se o e-mail existe.
        $hash = $user !== null ? (string) $this->users->passwordHash($user->id) : self::DUMMY_HASH;
        $passwordOk = password_verify($password, $hash);

        if ($user === null || !$passwordOk || !$user->canSignIn()) {
            if ($this->throttle->hit($email, $ip)) {
                $this->audit->log($user?->id, AuditAction::LoginBlocked, 'E-mail: ' . self::mask($email));
            }
            $this->audit->log($user?->id, AuditAction::LoginFailed, 'E-mail: ' . self::mask($email));

            // "Desativado" só aparece para quem acertou a senha.
            return $user !== null && $passwordOk ? LoginResult::inactive() : LoginResult::invalid();
        }

        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $this->users->updatePassword($user->id, password_hash($password, PASSWORD_DEFAULT));
        }

        $this->throttle->clear($email, $ip);
        $this->users->touchLastLogin($user->id);
        $this->login($user->id);
        $this->audit->log($user->id, AuditAction::LoginSuccess);

        return LoginResult::success();
    }

    public function login(int $userId): void
    {
        $this->session->regenerate();
        $this->session->set(self::SESSION_KEY, $userId);
        $this->sessions->setUserId($userId);
        $this->resolved = false;
        $this->user = null;
    }

    public function logout(): void
    {
        $user = $this->user();
        if ($user !== null) {
            $this->audit->log($user->id, AuditAction::Logout);
        }
        $this->session->invalidate();
        $this->sessions->setUserId(null);
        $this->user = null;
        $this->resolved = true;
    }

    /**
     * Depois de trocar a senha: novo id para esta sessão e encerramento de todas as outras do usuário.
     */
    public function rotateAfterPasswordChange(int $userId): void
    {
        $this->session->regenerate();
        $this->sessions->destroyOtherSessions($userId, $this->session->id());
    }

    /** Força a releitura do usuário (ex.: depois de editar o próprio perfil). */
    public function refresh(): void
    {
        $this->resolved = false;
        $this->user = null;
    }

    /** "fulano@empresa.com" vira "fu***@empresa.com" na auditoria. */
    private static function mask(string $email): string
    {
        $email = mb_substr($email, 0, Limits::EMAIL_MAX);
        $at = mb_strpos($email, '@');
        if ($at === false) {
            return mb_substr($email, 0, 2) . '***';
        }

        return mb_substr($email, 0, min(2, $at)) . '***' . mb_substr($email, $at);
    }
}
