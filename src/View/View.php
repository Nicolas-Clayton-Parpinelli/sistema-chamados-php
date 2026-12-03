<?php

declare(strict_types=1);

namespace App\View;

use App\Domain\User;
use App\Security\Csrf;
use App\Security\Policy;
use App\Security\Session;
use App\Support\Clock;
use DateTimeImmutable;
use RuntimeException;

/**
 * Renderização de templates PHP puros com layout. Todo texto vindo do usuário é escapado
 * com e() nos templates; o objeto $view fica disponível dentro de cada template.
 */
final class View
{
    public ?User $user = null;
    public string $currentPath = '/';
    /** @var (\Closure(): int)|null contagem sob demanda: só é consultada se a página mostrar */
    private ?\Closure $unreadLoader = null;
    private ?int $unread = null;

    /** @var array<string, string> */
    private array $assetVersions = [];

    /** @var array<string, mixed> */
    private array $shared = [];

    public function __construct(
        private readonly string $templatesPath,
        private readonly string $publicPath,
        private readonly Session $session,
        private readonly Csrf $csrf,
        public readonly Policy $policy,
        public readonly string $appName,
        public readonly bool $demoMode,
        private readonly Clock $clock,
    ) {
    }

    /** "Agora" da aplicação, para datas relativas ("há 5 minutos") nas telas. */
    public function now(): DateTimeImmutable
    {
        return $this->clock->now();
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

    /**
     * @param \Closure(): int $loader
     */
    public function setUnreadLoader(\Closure $loader): void
    {
        $this->unreadLoader = $loader;
        $this->unread = null;
    }

    public function unreadNotifications(): int
    {
        return $this->unread ??= $this->unreadLoader !== null ? ($this->unreadLoader)() : 0;
    }

    /**
     * Atributos de acessibilidade para um campo: liga a dica (se houver) e o erro ao campo num
     * único aria-describedby, para o leitor de tela anunciar os dois.
     */
    public function fieldAttrs(string $field, ?string $hintId = null): string
    {
        $error = $this->error($field);
        $described = array_filter([$hintId, $error !== null ? $field . '-error' : null]);
        $attrs = $described !== [] ? ' aria-describedby="' . e(implode(' ', $described)) . '"' : '';

        return ($error !== null ? ' aria-invalid="true"' : '') . $attrs;
    }

    /**
     * Formulários de ação da mesma página (cancelar, reabrir, sair da OS...) repetem nomes de
     * campo como "reason". O campo oculto _form identifica qual deles voltou com erro: só ele
     * reabre, recebe o texto digitado de volta e mostra a mensagem.
     */
    public function formTag(string $form): string
    {
        return '<input type="hidden" name="_form" value="' . e($form) . '">';
    }

    public function failedForm(string $form): bool
    {
        return $this->old('_form') === $form;
    }

    public function formOld(string $form, string $field): string
    {
        return $this->failedForm($form) ? $this->old($field) : '';
    }

    public function formFieldAttrs(string $form, string $field, ?string $hintId = null): string
    {
        return $this->failedForm($form) ? $this->fieldAttrs($field, $hintId) : ($hintId !== null ? ' aria-describedby="' . e($hintId) . '"' : '');
    }

    public function formFieldError(string $form, string $field): string
    {
        return $this->failedForm($form) ? $this->fieldError($field) : '';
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

    /**
     * URL de arquivo estático com versão pelo conteúdo: cache de 1 ano no navegador e troca
     * automática só quando o arquivo muda de verdade (um deploy sem mudança não invalida nada).
     */
    public function asset(string $path): string
    {
        $path = ltrim($path, '/');

        return '/assets/' . $path . '?v=' . ($this->assetVersions[$path] ??= self::fileVersion($this->publicPath . '/assets/' . $path));
    }

    private static function fileVersion(string $file): string
    {
        $hash = is_file($file) ? hash_file('xxh3', $file) : false;

        return $hash !== false ? substr($hash, 0, 10) : '0';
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
