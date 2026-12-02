<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Limits;
use BackedEnum;

/**
 * Regras encadeadas de um campo. Cada regra só roda se o campo ainda não tiver erro,
 * então a mensagem mostrada é sempre a primeira que falhou.
 */
final class Field
{
    public function __construct(
        private readonly Validator $validator,
        private readonly string $name,
        private readonly string $label,
    ) {
    }

    public function required(): self
    {
        if ($this->value() === '') {
            $this->fail("Preencha {$this->label}.");
        }

        return $this;
    }

    public function length(int $min = 0, ?int $max = null): self
    {
        $length = mb_strlen($this->value());
        if ($length === 0 || $this->hasError()) {
            return $this;
        }
        if ($length < $min) {
            $this->fail(ucfirst($this->label) . " precisa ter pelo menos {$min} caracteres.");
        } elseif ($max !== null && $length > $max) {
            $this->fail(ucfirst($this->label) . " pode ter no máximo {$max} caracteres.");
        }

        return $this;
    }

    public function email(): self
    {
        $value = $this->value();
        if ($value === '' || $this->hasError()) {
            return $this;
        }
        if (mb_strlen($value) > Limits::EMAIL_MAX || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->fail('Informe um e-mail válido.');
        } else {
            $this->validator->replace($this->name, mb_strtolower($value));
        }

        return $this;
    }

    /**
     * @param class-string<BackedEnum> $enum
     */
    public function oneOf(string $enum): self
    {
        $value = $this->value();
        if ($value !== '' && !$this->hasError() && $enum::tryFrom($value) === null) {
            $this->fail('Selecione uma opção válida para ' . $this->label . '.');
        }

        return $this;
    }

    public function cnpj(): self
    {
        $value = $this->value();
        if ($value === '' || $this->hasError()) {
            return $this;
        }
        if (!Cnpj::isValid($value)) {
            $this->fail('CNPJ inválido. Confira os dígitos.');
        } else {
            $this->validator->replace($this->name, Cnpj::digits($value));
        }

        return $this;
    }

    public function phone(): self
    {
        $value = $this->value();
        if ($value !== '' && preg_match('/^[\d\s()+-]{8,20}$/', $value) !== 1) {
            $this->fail('Telefone inválido. Use só números, espaços, parênteses e hífen.');
        }

        return $this;
    }

    public function state(): self
    {
        $value = strtoupper($this->value());
        if ($value !== '' && !array_key_exists($value, BrazilianStates::ALL)) {
            $this->fail('Selecione um estado válido.');
        }
        $this->validator->replace($this->name, $value);

        return $this;
    }

    /**
     * Senha com 8 a 72 bytes (limite do bcrypt), com letras e números.
     */
    public function password(?string $confirmationField = null): self
    {
        $value = $this->value();
        if ($value === '' || $this->hasError()) {
            return $this;
        }
        if (mb_strlen($value) < Limits::PASSWORD_MIN || preg_match('/[\pL]/u', $value) !== 1 || preg_match('/\d/', $value) !== 1) {
            $this->fail('A senha precisa ter pelo menos ' . Limits::PASSWORD_MIN . ' caracteres, com letras e números.');
        } elseif (strlen($value) > Limits::PASSWORD_MAX_BYTES) {
            $this->fail('A senha pode ter no máximo ' . Limits::PASSWORD_MAX_BYTES . ' caracteres.');
        } elseif ($confirmationField !== null && $value !== $this->validator->get($confirmationField)) {
            $this->validator->fail($confirmationField, 'A confirmação não confere com a senha.');
        }

        return $this;
    }

    private function value(): string
    {
        return $this->validator->get($this->name);
    }

    private function hasError(): bool
    {
        return $this->validator->hasError($this->name);
    }

    private function fail(string $message): void
    {
        $this->validator->fail($this->name, $message);
    }
}
