<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Configuração da aplicação lida de variáveis de ambiente (12-factor).
 * Em desenvolvimento, um arquivo .env na raiz é carregado se existir.
 */
final class Config
{
    public function __construct(
        public readonly string $environment,
        public readonly bool $debug,
        public readonly bool $demoMode,
        public readonly string $databaseUrl,
        public readonly string $timezone,
        public readonly string $appName,
        public readonly int $sessionLifetime,
        public readonly int $maxUploadBytes,
        public readonly bool $trustProxy = false,
        public readonly int $sessionAbsoluteLifetime = 43200,
        public readonly int $ticketsPerHour = 30,
    ) {
    }

    public static function fromEnvironment(?string $envFile = null): self
    {
        if ($envFile !== null && is_file($envFile)) {
            self::loadEnvFile($envFile);
        }

        $environment = self::env('APP_ENV', 'production');
        $demoMode = self::bool(self::env('DEMO_MODE', 'false'));

        return new self(
            environment: $environment,
            debug: self::bool(self::env('APP_DEBUG', $environment === 'production' ? 'false' : 'true')),
            demoMode: $demoMode,
            databaseUrl: self::env('DATABASE_URL', ''),
            timezone: self::env('APP_TIMEZONE', 'America/Sao_Paulo'),
            appName: self::env('APP_NAME', 'Central de Chamados'),
            sessionLifetime: (int) self::env('SESSION_LIFETIME', '7200'),
            // Na demonstração pública os anexos são menores, para ninguém lotar o banco gratuito.
            maxUploadBytes: (int) self::env('MAX_UPLOAD_BYTES', (string) ($demoMode ? 1024 * 1024 : 5 * 1024 * 1024)),
            trustProxy: self::bool(self::env('TRUST_PROXY', 'false')),
            sessionAbsoluteLifetime: (int) self::env('SESSION_ABSOLUTE_LIFETIME', '43200'),
            ticketsPerHour: (int) self::env('TICKETS_PER_HOUR', $demoMode ? '10' : '30'),
        );
    }

    public static function env(string $key, string $default = ''): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private static function bool(string $value): bool
    {
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Leitor mínimo de .env (CHAVE=valor). Não sobrescreve variáveis já definidas no ambiente.
     */
    private static function loadEnvFile(string $path): void
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            $value = trim($value, "\"'");
            if (getenv($key) === false && !isset($_ENV[$key])) {
                $_ENV[$key] = $value;
                putenv("{$key}={$value}");
            }
        }
    }
}
