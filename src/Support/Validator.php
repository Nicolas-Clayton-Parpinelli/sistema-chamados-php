<?php

declare(strict_types=1);

namespace App\Support;

use BackedEnum;

/**
 * Validação declarativa dos formulários. Acumula erros por campo e devolve
 * os dados já normalizados (strings aparadas).
 *
 * Uso:
 *   $v = new Validator($input);
 *   $v->required('title')->maxLength('title', 160);
 *   $v->assertValid(); // lança ValidationException com todos os erros
 */
final class Validator
{
    /** @var array<string, string> */
    private array $errors = [];

    /** @var array<string, string> */
    private array $data = [];

    /**
     * @param array<string, mixed> $input
     */
    public function __construct(array $input)
    {
        foreach ($input as $key => $value) {
            if (is_string($value)) {
                $this->data[$key] = trim($value);
            } elseif (is_int($value) || is_float($value)) {
                $this->data[$key] = (string) $value;
            }
        }
    }

    public function required(string $field, string $label = 'Este campo'): self
    {
        if (($this->data[$field] ?? '') === '') {
            $this->fail($field, "{$label} é obrigatório.");
        }

        return $this;
    }

    public function minLength(string $field, int $min, string $label = 'Este campo'): self
    {
        $value = $this->data[$field] ?? '';
        if ($value !== '' && mb_strlen($value) < $min) {
            $this->fail($field, "{$label} precisa ter pelo menos {$min} caracteres.");
        }

        return $this;
    }

    public function maxLength(string $field, int $max, string $label = 'Este campo'): self
    {
        if (mb_strlen($this->data[$field] ?? '') > $max) {
            $this->fail($field, "{$label} pode ter no máximo {$max} caracteres.");
        }

        return $this;
    }

    public function email(string $field): self
    {
        $value = $this->data[$field] ?? '';
        if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->fail($field, 'Informe um e-mail válido.');
        } elseif ($value !== '') {
            $this->data[$field] = mb_strtolower($value);
        }

        return $this;
    }

    /**
     * @param class-string<BackedEnum> $enum
     */
    public function in(string $field, string $enum, string $message = 'Selecione uma opção válida.'): self
    {
        $value = $this->data[$field] ?? '';
        if ($value !== '' && $enum::tryFrom($value) === null) {
            $this->fail($field, $message);
        }

        return $this;
    }

    public function cnpj(string $field): self
    {
        $value = $this->data[$field] ?? '';
        if ($value !== '' && !Cnpj::isValid($value)) {
            $this->fail($field, 'CNPJ inválido. Confira os dígitos.');
        } elseif ($value !== '') {
            $this->data[$field] = Cnpj::digits($value);
        }

        return $this;
    }

    public function phone(string $field): self
    {
        $value = $this->data[$field] ?? '';
        if ($value !== '' && preg_match('/^[\d\s()+-]{8,20}$/', $value) !== 1) {
            $this->fail($field, 'Telefone inválido.');
        }

        return $this;
    }

    public function state(string $field): self
    {
        $value = strtoupper($this->data[$field] ?? '');
        if ($value !== '' && !array_key_exists($value, BrazilianStates::ALL)) {
            $this->fail($field, 'Selecione um estado válido.');
        }
        $this->data[$field] = $value;

        return $this;
    }

    /**
     * Senha com no mínimo 8 caracteres, ao menos uma letra e um número.
     */
    public function password(string $field, ?string $confirmationField = null): self
    {
        $value = $this->data[$field] ?? '';
        if ($value === '') {
            return $this;
        }
        if (mb_strlen($value) < 8 || preg_match('/[A-Za-z]/', $value) !== 1 || preg_match('/\d/', $value) !== 1) {
            $this->fail($field, 'A senha precisa ter pelo menos 8 caracteres, com letras e números.');
        }
        if ($confirmationField !== null && $value !== ($this->data[$confirmationField] ?? '')) {
            $this->fail($confirmationField, 'A confirmação não confere com a senha.');
        }

        return $this;
    }

    public function fail(string $field, string $message): self
    {
        $this->errors[$field] ??= $message;

        return $this;
    }

    public function passes(): bool
    {
        return $this->errors === [];
    }

    /**
     * @return array<string, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    public function get(string $field, string $default = ''): string
    {
        return $this->data[$field] ?? $default;
    }

    public function nullable(string $field): ?string
    {
        $value = $this->data[$field] ?? '';

        return $value === '' ? null : $value;
    }

    /**
     * @throws ValidationException
     */
    public function assertValid(): void
    {
        if (!$this->passes()) {
            throw new ValidationException($this->errors);
        }
    }
}
