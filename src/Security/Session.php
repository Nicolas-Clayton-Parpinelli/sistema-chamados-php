<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Acesso à sessão com mensagens "flash" (valem para a próxima requisição apenas).
 * Em testes, a sessão funciona só em memória (sem session_start).
 */
class Session
{
    /** @var array<string, mixed> */
    private array $memory = [];
    private bool $native = false;

    public function start(\SessionHandlerInterface $handler, bool $secure, int $lifetime): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_set_save_handler($handler, true);
        session_name('chamados_sid');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) $lifetime);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        session_start();
        $this->native = true;
        $this->ageFlash();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store()[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        if ($this->native) {
            $_SESSION[$key] = $value;
        } else {
            $this->memory[$key] = $value;
        }
    }

    public function forget(string $key): void
    {
        if ($this->native) {
            unset($_SESSION[$key]);
        } else {
            unset($this->memory[$key]);
        }
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->forget($key);

        return $value;
    }

    /** Grava um valor disponível somente na próxima requisição. */
    public function flash(string $key, mixed $value): void
    {
        $flash = $this->get('_flash.new', []);
        $flash = is_array($flash) ? $flash : [];
        $flash[$key] = $value;
        $this->set('_flash.new', $flash);
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        $old = $this->get('_flash.old', []);
        $new = $this->get('_flash.new', []);

        return (is_array($new) && array_key_exists($key, $new) ? $new[$key] : null)
            ?? (is_array($old) && array_key_exists($key, $old) ? $old[$key] : $default);
    }

    /** Troca o id da sessão (contra fixação de sessão) mantendo os dados. */
    public function regenerate(): void
    {
        if ($this->native) {
            session_regenerate_id(true);
        }
    }

    public function invalidate(): void
    {
        if ($this->native) {
            $_SESSION = [];
            session_regenerate_id(true);
        } else {
            $this->memory = [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function store(): array
    {
        /** @var array<string, mixed> $session */
        $session = $this->native ? ($_SESSION ?? []) : $this->memory;

        return $session;
    }

    private function ageFlash(): void
    {
        $this->set('_flash.old', $this->get('_flash.new', []));
        $this->set('_flash.new', []);
    }
}
