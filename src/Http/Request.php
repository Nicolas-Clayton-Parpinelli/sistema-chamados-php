<?php

declare(strict_types=1);

namespace App\Http;

use App\Support\IpRange;
use App\Support\UploadedFile;

/**
 * Requisição HTTP imutável. Criada a partir das superglobais apenas no front controller;
 * o restante da aplicação (e os testes) trabalham só com este objeto.
 */
final class Request
{
    public const NEXT_MAX = 512;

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

    /**
     * @param bool $trustProxy true só atrás de um proxy confiável (Render, nginx...)
     * @param list<string> $trustedProxies faixas CIDR de onde os cabeçalhos de encaminhamento são aceitos
     * @param string $clientIpHeader cabeçalho com o IP do cliente que a borda sempre sobrescreve (ex.: CF-Connecting-IP)
     */
    public static function fromGlobals(bool $trustProxy = false, array $trustedProxies = [], string $clientIpHeader = ''): self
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

        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '';
        $ip = $remote;
        // Cabeçalhos de encaminhamento só valem se a conexão veio de um proxy confiável;
        // vindos direto do cliente, seriam forjáveis.
        if ($trustProxy && IpRange::containsAny($trustedProxies, $remote)) {
            $ip = self::clientIp($headers, $trustedProxies, $clientIpHeader) ?? $remote;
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

    /**
     * @return array<string, mixed>
     */
    public function queryAll(): array
    {
        return $this->query;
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

    /**
     * O navegador aceita gzip? Lê o Accept-Encoding com os pesos: "gzip;q=0" é recusa explícita,
     * e o curinga "*" vale para o gzip quando ele não aparece pelo nome.
     */
    public function acceptsGzip(): bool
    {
        $weights = [];
        foreach (explode(',', strtolower($this->header('accept-encoding'))) as $part) {
            $params = array_map('trim', explode(';', $part));
            $coding = array_shift($params);
            if ($coding === null || $coding === '') {
                continue;
            }
            $weight = 1.0;
            foreach ($params as $param) {
                if (str_starts_with($param, 'q=')) {
                    $weight = (float) substr($param, 2);
                }
            }
            $weights[$coding] = $weight;
        }

        return ($weights['gzip'] ?? $weights['x-gzip'] ?? $weights['*'] ?? 0.0) > 0;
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
    /**
     * Caminho interno seguro para voltar depois do login: começa com uma barra só, sem esquema nem
     * host ("//site", "/\\site"), sem caracteres de controle e com no máximo NEXT_MAX caracteres.
     * Qualquer outra coisa vira "/".
     */
    public static function safeNext(mixed $path): string
    {
        if (!is_string($path) || $path === '' || strlen($path) > self::NEXT_MAX || $path[0] !== '/'
            || str_starts_with($path, '//') || str_starts_with($path, '/\\') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return '/';
        }

        return $path;
    }

    public function fullPath(): string
    {
        $query = http_build_query($this->query);

        return $this->path . ($query !== '' ? '?' . $query : '');
    }

    /**
     * IP do cliente atrás de proxies confiáveis: o cabeçalho da borda, se configurado, ou o
     * primeiro endereço do X-Forwarded-For que não seja um dos nossos proxies (lido da direita).
     *
     * @param array<string, string> $headers
     * @param list<string> $trustedProxies
     */
    private static function clientIp(array $headers, array $trustedProxies, string $clientIpHeader): ?string
    {
        $edge = $clientIpHeader !== '' ? trim($headers[strtolower($clientIpHeader)] ?? '') : '';
        if ($edge !== '' && filter_var($edge, FILTER_VALIDATE_IP) !== false) {
            return $edge;
        }
        foreach (array_reverse(array_map('trim', explode(',', $headers['x-forwarded-for'] ?? ''))) as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false && !IpRange::containsAny($trustedProxies, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
