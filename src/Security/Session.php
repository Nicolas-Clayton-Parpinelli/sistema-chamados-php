<?php

declare(strict_types=1);

namespace App\Security;

use SessionHandlerInterface;

/**
 * Acesso à sessão com mensagens "flash" (valem só para a próxima requisição).
 * Os dados ficam num array: depois de start() ele passa a apontar para $_SESSION.
 * Sem start() (testes e linha de comando), funciona só em memória pelo mesmo caminho de código.
 */
final class Session
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function start(SessionHandlerInterface $handler, bool $secure, int $idleLifetime): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_set_save_handler($handler, true);
        // Em HTTPS o prefixo __Host- obriga o navegador a exigir Secure, Path=/ e nenhum Domain.
        session_name($secure ? '__Host-chamados_sid' : 'chamados_sid');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '6');
        ini_set('session.gc_maxlifetime', (string) $idleLifetime);
        // A limpeza de sessões vencidas fica com a rotina de manutenção, fora do caminho da requisição.
        ini_set('session.gc_probability', '0');
        session_start();
        /** @var array<string, mixed> $_SESSION */
        $this->data = &$_SESSION;
        $this->ageFlash();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function forget(string $key): void
    {
        unset($this->data[$key]);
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
        foreach (['_flash.new', '_flash.old'] as $bucket) {
            $values = $this->get($bucket, []);
            if (is_array($values) && array_key_exists($key, $values)) {
                return $values[$key];
            }
        }

        return $default;
    }

    /** Troca o id da sessão (contra fixação de sessão) mantendo os dados. */
    public function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public function id(): string
    {
        return session_status() === PHP_SESSION_ACTIVE ? (string) session_id() : '';
    }

    public function invalidate(): void
    {
        $this->data = [];
        $this->regenerate();
    }

    private function ageFlash(): void
    {
        $this->set('_flash.old', $this->get('_flash.new', []));
        $this->set('_flash.new', []);
    }

    /**
     * Grava a sessão e libera a linha. Sessão sem nada útil (visitante anônimo que só abriu uma
     * página, sem formulário nem aviso) é descartada. O destino depois do login vai na URL
     * (?next=), então abrir páginas protegidas sem login também não grava nada; só a tela de
     * login, que precisa do token do formulário, cria sessão para quem não entrou.
     */
    public function close(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        if ($this->isDisposable()) {
            session_abort();

            return;
        }
        session_write_close();
    }

    /** Sessão sem nada que valha gravar (só avisos vazios): close() a descarta em vez de gravar. */
    public function isDisposable(): bool
    {
        $meaningful = array_diff_key($this->data, ['_flash.old' => true, '_flash.new' => true]);

        return $meaningful === [] && ($this->data['_flash.new'] ?? []) === [];
    }
}
