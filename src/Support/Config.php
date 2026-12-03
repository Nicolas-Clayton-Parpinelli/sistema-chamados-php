<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * Configuração da aplicação lida de variáveis de ambiente (12-factor).
 * Em desenvolvimento, um arquivo .env na raiz é carregado se existir.
 */
final class Config
{
    /** Rede local e loopback: de onde vêm os proxies da própria hospedagem (Render, Docker, nginx). */
    public const DEFAULT_TRUSTED_PROXIES = ['127.0.0.0/8', '::1/128', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'];

    /**
     * @param list<string> $trustedProxies
     */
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
        public readonly array $trustedProxies = self::DEFAULT_TRUSTED_PROXIES,
        public readonly string $clientIpHeader = '',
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
            // Em produção o erro detalhado nunca aparece, mesmo com APP_DEBUG=true esquecido.
            debug: $environment !== 'production' && self::bool(self::env('APP_DEBUG', 'true')),
            demoMode: $demoMode,
            databaseUrl: self::env('DATABASE_URL', ''),
            timezone: self::env('APP_TIMEZONE', 'America/Sao_Paulo'),
            appName: self::env('APP_NAME', 'Central de Chamados'),
            sessionLifetime: self::int('SESSION_LIFETIME', 7200, 300),
            // Na demonstração pública os anexos são menores, para ninguém lotar o banco gratuito.
            maxUploadBytes: self::int('MAX_UPLOAD_BYTES', $demoMode ? 1024 * 1024 : 5 * 1024 * 1024, 1024),
            trustProxy: self::bool(self::env('TRUST_PROXY', 'false')),
            sessionAbsoluteLifetime: self::int('SESSION_ABSOLUTE_LIFETIME', 43200, 600),
            ticketsPerHour: self::int('TICKETS_PER_HOUR', $demoMode ? 10 : 30, 1),
            trustedProxies: array_values(array_filter(array_map('trim', explode(',', self::env('TRUSTED_PROXIES', implode(',', self::DEFAULT_TRUSTED_PROXIES)))))),
            clientIpHeader: self::env('CLIENT_IP_HEADER', ''),
        );
    }

    public static function env(string $key, string $default = ''): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * Inteiro de configuração: valor inválido ou abaixo do mínimo derruba a aplicação na subida,
     * em vez de virar 0 em silêncio.
     */
    private static function int(string $key, int $default, int $min): int
    {
        $raw = self::env($key, (string) $default);
        if (filter_var($raw, FILTER_VALIDATE_INT) === false || (int) $raw < $min) {
            throw new InvalidArgumentException("Configuração inválida: {$key} precisa ser um número inteiro maior ou igual a {$min}.");
        }

        return (int) $raw;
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
