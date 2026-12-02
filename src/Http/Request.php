<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Requisição HTTP imutável. Criada a partir das superglobais apenas no front controller;
 * o restante da aplicação (e os testes) trabalham só com este objeto.
 */
final class Request
{
    /** @var array<string, string> */
    private array $routeParams = [];

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, list<UploadedFile>> $files
     * @param array<string, string> $headers chaves em minúsculas
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        private readonly array $query = [],
        private readonly array $body = [],
        private readonly array $files = [],
        private readonly array $headers = [],
        public readonly string $ip = '127.0.0.1',
        public readonly bool $secure = false,
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($value) && str_starts_with((string) $key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string) $key, 5)))] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        $files = [];
        foreach ($_FILES as $field => $spec) {
            if (is_array($spec)) {
                /** @var array<string, mixed> $spec */
                $files[(string) $field] = UploadedFile::listFromSpec($spec);
            }
        }

        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';
        $path = '/' . trim((string) preg_replace('#/+#', '/', rawurldecode($path)), '/');

        // Atrás de proxy (Render/Cloudflare), o IP real e o protocolo chegam por cabeçalhos.
        // Eles só são considerados com TRUST_PROXY=true, porque fora de um proxy o cliente poderia forjá-los.
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '';
        if (\App\Support\Config::env('TRUST_PROXY') === 'true') {
            $forwardedFor = $headers['x-forwarded-for'] ?? '';
            $ip = $headers['cf-connecting-ip'] ?? ($forwardedFor !== '' ? trim(explode(',', $forwardedFor)[0]) : $ip);
            $secure = $secure || ($headers['x-forwarded-proto'] ?? '') === 'https';
        }

        /** @var array<string, mixed> $query */
        $query = $_GET;
        /** @var array<string, mixed> $body */
        $body = $_POST;

        return new self(
            method: strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            path: $path,
            query: $query,
            body: $body,
            files: $files,
            headers: $headers,
            ip: filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '0.0.0.0',
            secure: $secure,
        );
    }

    public function query(string $key, string $default = ''): string
    {
        $value = $this->query[$key] ?? $default;

        return is_string($value) ? trim($value) : $default;
    }

    public function queryInt(string $key, int $default = 0): int
    {
        $value = $this->query($key);

        return ctype_digit($value) ? (int) $value : $default;
    }

    public function input(string $key, string $default = ''): string
    {
        $value = $this->body[$key] ?? $default;

        return is_string($value) ? $value : $default;
    }

    public function inputInt(string $key, int $default = 0): int
    {
        $value = trim($this->input($key));

        return ctype_digit($value) ? (int) $value : $default;
    }

    public function boolean(string $key): bool
    {
        return in_array($this->input($key), ['1', 'on', 'true', 'yes'], true);
    }

    /**
     * Campos do formulário (somente strings), sem o token CSRF.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        $data = [];
        foreach ($this->body as $key => $value) {
            if (is_string($value) && $key !== '_token') {
                $data[$key] = $value;
            }
        }

        return $data;
    }

    /**
     * @return list<UploadedFile>
     */
    public function files(string $field): array
    {
        return $this->files[$field] ?? [];
    }

    public function header(string $name, string $default = ''): string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function wantsJson(): bool
    {
        return str_contains($this->header('accept'), 'application/json');
    }

    /**
     * @param array<string, string> $params
     */
    public function withRouteParams(array $params): self
    {
        $clone = clone $this;
        $clone->routeParams = $params;

        return $clone;
    }

    public function param(string $name): string
    {
        return $this->routeParams[$name] ?? '';
    }

    public function paramInt(string $name): int
    {
        return (int) $this->param($name);
    }

    /** URL atual com a query string (para voltar depois do login). */
    public function fullPath(): string
    {
        $query = http_build_query($this->query);

        return $this->path . ($query !== '' ? '?' . $query : '');
    }

    /**
     * @return array<string, mixed>
     */
    public function queryAll(): array
    {
        return $this->query;
    }
}
