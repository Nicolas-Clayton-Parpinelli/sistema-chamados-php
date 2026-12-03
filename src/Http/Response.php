<?php

declare(strict_types=1);

namespace App\Http;

final class Response
{
    private const GZIP_MIN_BYTES = 1024;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $body = '',
        public readonly int $status = 200,
        private array $headers = [],
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function redirect(string $location, int $status = 303): self
    {
        // Só redireciona para caminhos internos (evita open redirect, inclusive "//site" e "/\\site").
        if (!str_starts_with($location, '/') || str_starts_with($location, '//') || str_starts_with($location, '/\\')) {
            $location = '/';
        }

        return new self('', $status, ['Location' => $location]);
    }

    /**
     * @param array<mixed> $data
     */
    public static function json(array $data, int $status = 200): self
    {
        return new self(
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
        );
    }

    public static function download(string $content, string $filename, string $mime, bool $inline = false): self
    {
        $ascii = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);

        return new self($content, 200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($content),
            'Content-Disposition' => sprintf(
                '%s; filename="%s"; filename*=UTF-8\'\'%s',
                $inline ? 'inline' : 'attachment',
                $ascii,
                rawurlencode($filename),
            ),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;

        return $clone;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Corpo e cabeçalhos finais: páginas e JSON a partir de 1 KB saem comprimidos (gzip) quando o
     * navegador aceita. Separado de send() para ser testável sem enviar nada.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public function encoded(bool $acceptsGzip): array
    {
        $headers = $this->headers;
        $compressible = preg_match('#^(text/html|application/json)#', (string) $this->header('Content-Type')) === 1;
        if ($compressible && $this->header('Vary') === null) {
            // A mesma URL pode sair comprimida ou não: um cache no caminho precisa separar as duas.
            $headers['Vary'] = 'Accept-Encoding';
        }
        if (!$acceptsGzip || !$compressible || strlen($this->body) < self::GZIP_MIN_BYTES || $this->header('Content-Encoding') !== null) {
            return [$this->body, $headers + ['Content-Length' => (string) strlen($this->body)]];
        }
        $compressed = gzencode($this->body, 6);
        if ($compressed === false) {
            return [$this->body, $headers + ['Content-Length' => (string) strlen($this->body)]];
        }

        return [$compressed, $headers + ['Content-Encoding' => 'gzip', 'Content-Length' => (string) strlen($compressed)]];
    }

    /**
     * Envia a resposta inteira, com o tamanho exato. Páginas e JSON são comprimidos aqui e não pelo
     * Apache: assim o navegador recebe tudo e mostra a página mesmo que o PHP continue rodando as
     * tarefas de fundo (Kernel::terminate). Com PHP-FPM, fastcgi_finish_request() fecha a conexão.
     */
    public function send(bool $acceptsGzip = false): void
    {
        [$body, $headers] = $this->encoded($acceptsGzip);
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($headers as $name => $value) {
                header("{$name}: {$value}");
            }
        }
        echo $body;
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
        }
    }
}
