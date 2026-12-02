<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Limits;
use App\Exception\ValidationException;

/**
 * Validação declarativa dos formulários. Acumula um erro por campo e guarda os valores
 * já normalizados (texto aparado, e-mail em minúsculas, CNPJ só com dígitos).
 *
 * Uso:
 *   $v = new Validator($input);
 *   $v->field('title', 'o título')->required()->length(5, 160);
 *   $v->field('email', 'o e-mail')->required()->email();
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

    /**
     * @param string $label nome do campo com artigo, em minúsculas ("o título", "a descrição")
     */
    public function field(string $name, string $label): Field
    {
        return new Field($this, $name, $label);
    }

    public function fail(string $field, string $message): self
    {
        $this->errors[$field] ??= $message;

        return $this;
    }

    public function hasError(string $field): bool
    {
        return isset($this->errors[$field]);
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

    /** Usado por Field para guardar o valor normalizado. */
    public function replace(string $field, string $value): void
    {
        $this->data[$field] = $value;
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

    /**
     * Valida um texto livre isolado (motivo, solução, comentário) e devolve o valor aparado.
     *
     * @throws ValidationException
     */
    public static function text(string $value, string $label, int $min, int $max = Limits::REASON_MAX, string $field = 'reason'): string
    {
        $v = new self([$field => $value]);
        $v->field($field, $label)->required()->length($min, $max);
        $v->assertValid();

        return $v->get($field);
    }
}
