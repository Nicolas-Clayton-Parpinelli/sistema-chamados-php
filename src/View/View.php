<?php

declare(strict_types=1);

namespace App\View;

use App\Domain\User;
use App\Security\Csrf;
use App\Security\Policy;
use App\Security\Session;
use RuntimeException;

/**
 * Renderização de templates PHP puros com layout. Todo texto vindo do usuário é escapado
 * com e() nos templates; o objeto $view fica disponível dentro de cada template.
 */
final class View
{
    public ?User $user = null;
    public string $currentPath = '/';
    public int $unreadNotifications = 0;

    /** @var array<string, mixed> */
    private array $shared = [];

    /** @var array<string, string> */
    private array $sections = [];

    public function __construct(
        private readonly string $templatesPath,
        private readonly string $publicPath,
        private readonly Session $session,
        private readonly Csrf $csrf,
        public readonly Policy $policy,
        public readonly string $appName,
        public readonly bool $demoMode,
    ) {
    }

    public function share(string $key, mixed $value): void
    {
        $this->shared[$key] = $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], ?string $layout = 'layouts/app'): string
    {
        $content = $this->renderFile($template, $data);
        if ($layout === null) {
            return $content;
        }

        return $this->renderFile($layout, $data + ['content' => $content]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function partial(string $template, array $data = []): string
    {
        return $this->renderFile('partials/' . $template, $data);
    }

    public function csrfToken(): string
    {
        return $this->csrf->token();
    }

    public function csrfField(): string
    {
        return '<input type="hidden" name="_token" value="' . e($this->csrf->token()) . '">';
    }

    /** Valor enviado anteriormente (quando o formulário volta com erro). */
    public function old(string $field, string $default = ''): string
    {
        $old = $this->session->getFlash('old', []);

        return is_array($old) && isset($old[$field]) && is_string($old[$field]) ? $old[$field] : $default;
    }

    public function error(string $field): ?string
    {
        $errors = $this->session->getFlash('errors', []);

        return is_array($errors) && isset($errors[$field]) && is_string($errors[$field]) ? $errors[$field] : null;
    }

    public function hasErrors(): bool
    {
        $errors = $this->session->getFlash('errors', []);

        return is_array($errors) && $errors !== [];
    }

    /**
     * Atributos de acessibilidade para um campo com possível erro.
     */
    public function fieldAttrs(string $field): string
    {
        $error = $this->error($field);

        return $error === null ? '' : ' aria-invalid="true" aria-describedby="' . e($field) . '-error"';
    }

    public function fieldError(string $field): string
    {
        $error = $this->error($field);

        return $error === null ? '' : '<p class="field__error" id="' . e($field) . '-error">' . e($error) . '</p>';
    }

    /**
     * @return list<array{type: string, message: string}>
     */
    public function flashes(): array
    {
        $messages = [];
        foreach (['success', 'error', 'info'] as $type) {
            $message = $this->session->getFlash($type);
            if (is_string($message) && $message !== '') {
                $messages[] = ['type' => $type, 'message' => $message];
            }
        }

        return $messages;
    }

    /** URL de arquivo estático com versão (cache longo e invalidação a cada alteração). */
    public function asset(string $path): string
    {
        $file = $this->publicPath . '/assets/' . ltrim($path, '/');
        $version = is_file($file) ? substr(md5((string) filemtime($file) . filesize($file)), 0, 8) : '0';

        return '/assets/' . ltrim($path, '/') . '?v=' . $version;
    }

    public function isActive(string $prefix): bool
    {
        return $prefix === '/' ? $this->currentPath === '/' : str_starts_with($this->currentPath, $prefix);
    }

    /** Atributo aria-current para o item de menu da página atual. */
    public function current(string $prefix): string
    {
        return $this->isActive($prefix) ? ' aria-current="page"' : '';
    }

    public function shared(string $key, mixed $default = null): mixed
    {
        return $this->shared[$key] ?? $default;
    }

    /**
     * Monta uma URL mantendo os filtros atuais e trocando alguns parâmetros.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $changes
     */
    public function url(string $path, array $current, array $changes = []): string
    {
        $params = array_filter(
            array_merge($current, $changes),
            static fn (mixed $v): bool => $v !== '' && $v !== null && $v !== 0 && $v !== '0',
        );
        $query = http_build_query($params);

        return $path . ($query !== '' ? '?' . $query : '');
    }

    public function startSection(string $name): void
    {
        $this->sections[$name] = '';
        ob_start();
    }

    public function endSection(string $name): void
    {
        $this->sections[$name] = (string) ob_get_clean();
    }

    public function section(string $name): string
    {
        return $this->sections[$name] ?? '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderFile(string $template, array $data): string
    {
        $file = $this->templatesPath . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new RuntimeException("Template não encontrado: {$template}");
        }

        $view = $this;
        $render = static function (string $__file, array $__data) use ($view): string {
            extract($__data, EXTR_SKIP);
            ob_start();
            try {
                include $__file;
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }

            return (string) ob_get_clean();
        };

        return $render($file, $data);
    }
}
