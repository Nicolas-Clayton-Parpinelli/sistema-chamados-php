<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Arquivo enviado em um formulário multipart.
 */
final class UploadedFile
{
    public function __construct(
        public readonly string $clientName,
        public readonly string $tmpPath,
        public readonly int $size,
        public readonly int $error,
        private readonly bool $requireHttpUpload = true,
    ) {
    }

    public function isValidUpload(): bool
    {
        if ($this->error !== UPLOAD_ERR_OK || $this->size <= 0) {
            return false;
        }

        return !$this->requireHttpUpload || is_uploaded_file($this->tmpPath);
    }

    public function contents(): string
    {
        return (string) file_get_contents($this->tmpPath);
    }

    public function errorMessage(): string
    {
        return match ($this->error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'O arquivo é maior que o permitido.',
            UPLOAD_ERR_PARTIAL => 'O envio foi interrompido. Tente de novo.',
            UPLOAD_ERR_NO_FILE => 'Nenhum arquivo foi enviado.',
            default => 'Não foi possível receber o arquivo.',
        };
    }

    /**
     * Normaliza $_FILES['campo'] (simples ou múltiplo) em uma lista.
     *
     * @param array<string, mixed> $spec
     * @return list<self>
     */
    public static function listFromSpec(array $spec): array
    {
        $names = $spec['name'] ?? null;
        if (!is_array($names)) {
            $file = new self(
                (string) ($spec['name'] ?? ''),
                (string) ($spec['tmp_name'] ?? ''),
                (int) ($spec['size'] ?? 0),
                (int) ($spec['error'] ?? UPLOAD_ERR_NO_FILE),
            );

            return $file->error === UPLOAD_ERR_NO_FILE ? [] : [$file];
        }

        $files = [];
        foreach (array_keys($names) as $index) {
            $error = (int) (is_array($spec['error'] ?? null) ? $spec['error'][$index] : UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $files[] = new self(
                (string) $names[$index],
                (string) (is_array($spec['tmp_name'] ?? null) ? $spec['tmp_name'][$index] : ''),
                (int) (is_array($spec['size'] ?? null) ? $spec['size'][$index] : 0),
                $error,
            );
        }

        return $files;
    }
}
