<?php

declare(strict_types=1);

namespace App\Security;

final class LoginResult
{
    private function __construct(
        public readonly bool $success,
        public readonly string $message,
        public readonly int $lockedSeconds = 0,
    ) {
    }

    public static function success(): self
    {
        return new self(true, '');
    }

    public static function invalid(): self
    {
        return new self(false, 'E-mail ou senha incorretos.');
    }

    public static function inactive(): self
    {
        return new self(false, 'Este acesso está desativado. Fale com o administrador.');
    }

    public static function locked(int $seconds): self
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return new self(false, "Muitas tentativas sem sucesso. Tente novamente em {$minutes} min.", $seconds);
    }
}
