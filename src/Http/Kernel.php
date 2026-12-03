<?php

declare(strict_types=1);

namespace App\Http;

use App\Container;
use App\Database\Database;
use App\Domain\AuditAction;
use App\Domain\Limits;
use App\Exception\AppException;
use App\Exception\AuthorizationException;
use App\Exception\BusinessRuleException;
use App\Exception\NotFoundException;
use App\Exception\ValidationException;
use App\Security\Auth;
use App\Security\Csrf;
use App\Security\DatabaseSessionHandler;
use App\Security\Session;
use App\Service\AuditLogger;
use App\Service\DemoService;
use App\Service\MaintenanceService;
use App\Support\Config;
use App\View\View;
use App\View\ViewComposer;
use PDOException;
use Throwable;

/**
 * Ciclo de uma requisição: sessão → rota → CSRF → autenticação/perfil → controller → cabeçalhos de segurança.
 * Converte exceções em respostas (HTML ou JSON, conforme o que o cliente pediu) e, depois que a resposta
 * foi enviada, roda as tarefas de segundo plano em terminate().
 */
final class Kernel
{
    private const SENSITIVE_FIELDS = ['password', 'password_confirmation', 'current_password', '_token'];
    private const UNIQUE_VIOLATION = '23505';
    private const CHECK_VIOLATION = '23514';
    private const LOCK_NOT_AVAILABLE = '55P03';
    private const SERIALIZATION_FAILURE = '40001';
    private const DEADLOCK_DETECTED = '40P01';
    private const OLD_INPUT_MAX_FIELDS = 30;

    public function __construct(
        private readonly Container $container,
        private readonly Config $config,
    ) {
    }

    public function handle(Request $request, bool $nativeSession = true): Response
    {
        $requestId = bin2hex(random_bytes(8));
        try {
            $response = $this->dispatch($request, $nativeSession);
        } catch (Throwable $e) {
            $response = $this->handleException($e, $request, $requestId);
        }
        // A sessão é gravada antes de a resposta sair: se o navegador seguir um redirecionamento
        // na mesma hora, a próxima requisição já encontra os dados (ex.: login recém-feito).
        $this->container->get(Session::class)->close();

        return $this->secure($response, $request, $requestId);
    }

    /**
     * Depois de enviar a resposta: manutenção periódica e reset diário da demonstração.
     * O visitante não espera por isso, e uma falha aqui nunca afeta a resposta que ele já recebeu.
     */
    public function terminate(): void
    {
        // Tarefas independentes: uma falha no reset da demonstração não impede a manutenção.
        $tasks = [
            'demo' => fn (): bool => $this->container->get(DemoService::class)->resetIfDue(),
            'manutencao' => fn (): bool => $this->container->get(MaintenanceService::class)->runIfDue(),
        ];
        foreach ($tasks as $name => $task) {
            try {
                $task();
            } catch (Throwable $e) {
                error_log("[{$name}] " . $e::class . ': ' . $e->getMessage());
            }
        }
    }

    private function dispatch(Request $request, bool $nativeSession): Response
    {
        if ($request->path === '/health') {
            return $this->health();
        }

        $session = $this->container->get(Session::class);
        if ($nativeSession) {
            $session->start($this->container->get(DatabaseSessionHandler::class), $request->secure, $this->config->sessionLifetime);
        }
        $this->container->get(AuditLogger::class)->setContext($request->ip, $request->header('user-agent'));

        [$route, $params] = $this->container->get(Router::class)->match($request->method, $request->path)
            ?? throw new NotFoundException('Página não encontrada.');
        $request = $request->withRouteParams($params);

        $auth = $this->container->get(Auth::class);
        if ($request->isPost() && !$this->container->get(Csrf::class)->isValid($request->input('_token'))) {
            $this->container->get(AuditLogger::class)->logThrottled($auth->user()?->id, AuditAction::CsrfFailed, "{$request->method} {$request->path}");

            return $request->wantsJson()
                ? Response::json(['error' => 'Sessão expirada. Atualize a página.'], 419)
                : $this->error(419, 'Sessão expirada', 'O formulário ficou aberto por muito tempo ou a sessão terminou. Volte, atualize a página e tente de novo.', $request);
        }

        $user = $auth->user();
        if ($route->auth && $user === null) {
            if ($request->wantsJson()) {
                return Response::json(['error' => 'Não autenticado.'], 401);
            }
            // O destino vai na URL do login (?next=), não na sessão: um visitante anônimo que só abriu
            // uma página protegida não grava nada no banco.
            $next = $request->method === 'GET' ? Request::safeNext($request->fullPath()) : '/';

            return Response::redirect($next === '/' ? '/login' : '/login?next=' . rawurlencode($next));
        }
        if ($user !== null && !$route->allows($user->role)) {
            throw new AuthorizationException('Esta área não está disponível para o seu perfil.');
        }

        $this->container->get(ViewComposer::class)->compose($user, $request->path);

        [$class, $method] = $route->handler;

        return $this->container->get($class)->{$method}($request);
    }

    private function health(): Response
    {
        try {
            $this->container->get(Database::class)->fetchValue('SELECT 1');

            return Response::json(['status' => 'ok']);
        } catch (Throwable $e) {
            error_log('[health] ' . $e->getMessage());

            return Response::json(['status' => 'error'], 503);
        }
    }

    private function handleException(Throwable $e, Request $request, string $requestId): Response
    {
        if ($e instanceof PDOException) {
            $e = self::concurrencyError($e) ?? $e;
        }
        if (!$e instanceof AppException) {
            return $this->serverError($e, $request, $requestId);
        }

        if ($e instanceof AuthorizationException) {
            $this->auditDenied($request, $e);
        }
        if ($request->wantsJson()) {
            $body = ['error' => $e->getMessage()];
            if ($e instanceof ValidationException) {
                $body['errors'] = $e->errors;
            }

            return Response::json($body, $e->httpStatus());
        }

        $session = $this->container->get(Session::class);

        // Em GET não há formulário para onde voltar: mostra a página de aviso (nunca redireciona
        // para a própria URL, o que viraria um laço).
        if (!$request->isPost() || !($e instanceof ValidationException || $e instanceof BusinessRuleException)) {
            return $this->error($e->httpStatus(), self::title($e->httpStatus()), $e->getMessage(), $request);
        }

        return $this->back($request, function () use ($session, $e, $request): void {
            if ($e instanceof ValidationException) {
                $session->flash('errors', $e->errors);
            }
            // O texto digitado volta para o formulário também quando a regra de negócio recusa.
            $session->flash('old', self::oldInput($request));
            $session->flash('error', $e->getMessage());
        });
    }

    /**
     * O que o usuário digitou, para refazer o formulário. Só textos, sem senhas e cortados no tamanho
     * máximo aceito: um POST gigante não vira uma sessão gigante no banco.
     *
     * @return array<string, string>
     */
    private static function oldInput(Request $request): array
    {
        $old = [];
        foreach (array_diff_key($request->all(), array_flip(self::SENSITIVE_FIELDS)) as $key => $value) {
            if (is_string($value) && count($old) < self::OLD_INPUT_MAX_FIELDS) {
                $old[(string) $key] = mb_substr($value, 0, Limits::TEXT_MAX);
            }
        }

        return $old;
    }

    private function auditDenied(Request $request, AuthorizationException $e): void
    {
        try {
            $user = $this->container->get(Auth::class)->user();
            $this->container->get(AuditLogger::class)->logThrottled($user?->id, AuditAction::AccessDenied, "{$request->method} {$request->path}");
        } catch (Throwable) {
            // Falha ao auditar não pode esconder a resposta 403.
        }
    }

    private function serverError(Throwable $e, Request $request, string $requestId): Response
    {
        error_log(sprintf('[erro %s] %s: %s em %s:%d', $requestId, $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
        $detail = $this->config->debug
            ? $e::class . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'
            : "Algo deu errado do nosso lado. Tente novamente em instantes. Código do erro: {$requestId}.";

        return $request->wantsJson()
            ? Response::json(['error' => $detail, 'request_id' => $requestId], 500)
            : $this->error(500, 'Erro interno', $detail, $request);
    }

    /**
     * Erros do PostgreSQL que nascem de duas pessoas agindo ao mesmo tempo viram uma mensagem de
     * negócio (422) em vez de "erro interno". O erro original continua no log.
     * - 23505: alguém gravou o mesmo registro antes (ex.: segunda OS ativa para o chamado);
     * - 23514: um gatilho de regra recusou a mudança (ex.: o técnico foi desativado no meio do aceite).
     *   As mensagens dos gatilhos já são frases para o usuário; as de CHECK comuns, não;
     * - 55P03, 40001 e 40P01: trava ocupada ou impasse que continuou depois das novas tentativas.
     */
    private static function concurrencyError(PDOException $e): ?BusinessRuleException
    {
        $state = (string) $e->getCode();
        if (!in_array($state, [self::UNIQUE_VIOLATION, self::CHECK_VIOLATION, self::LOCK_NOT_AVAILABLE, self::SERIALIZATION_FAILURE, self::DEADLOCK_DETECTED], true)) {
            return null;
        }
        error_log('[concorrencia] ' . $state . ' ' . $e->getMessage());

        return new BusinessRuleException(match ($state) {
            self::UNIQUE_VIOLATION => 'Esta ação acabou de ser feita por outra pessoa. Atualize a página e confira.',
            self::CHECK_VIOLATION => self::triggerMessage($e->getMessage())
                ?? 'Os dados mudaram enquanto a ação era feita e ela não pôde ser concluída. Atualize a página e tente de novo.',
            default => 'Outra pessoa está alterando estes dados agora. Tente de novo em alguns segundos.',
        });
    }

    /** Texto de um RAISE EXCEPTION dos gatilhos ("ERROR:  <frase>"), ou null se for um CHECK comum. */
    private static function triggerMessage(string $driverMessage): ?string
    {
        if (preg_match('/ERROR:\s+(.+?)(?:\n|$)/', $driverMessage, $m) !== 1 || str_contains($m[1], 'violates check constraint')) {
            return null;
        }

        return rtrim($m[1], '.') . '.';
    }

    /**
     * Erro numa ação de um chamado (/tickets/5/reopen...): a página oferece voltar ao chamado, que
     * é de onde a pessoa veio. No 404 não: o próprio chamado pode ser o que não existe.
     */
    private static function ticketUrl(int $status, string $path): ?string
    {
        return $status !== 404 && preg_match('#^/tickets/(\d+)/#', $path, $m) === 1 ? '/tickets/' . $m[1] : null;
    }

    private static function title(int $status): string
    {
        return match ($status) {
            403 => 'Acesso negado',
            404 => 'Não encontrado',
            405 => 'Método não permitido',
            default => 'Não foi possível concluir',
        };
    }

    private function error(int $status, string $title, string $message, Request $request): Response
    {
        try {
            $view = $this->container->get(View::class);
            $layout = $view->user !== null ? 'layouts/app' : 'layouts/guest';
            $ticketUrl = self::ticketUrl($status, $request->path);

            return Response::html($view->render('pages/error', compact('status', 'title', 'message', 'ticketUrl'), $layout), $status);
        } catch (Throwable) {
            return Response::html('<!doctype html><meta charset="utf-8"><title>' . e($title) . '</title><h1>' . e($title) . '</h1><p>' . e($message) . '</p>', $status);
        }
    }

    /**
     * Volta para a página anterior (somente caminhos do próprio site).
     */
    private function back(Request $request, callable $before): Response
    {
        $before();
        $referer = $request->header('referer');
        $path = $referer !== '' ? parse_url($referer, PHP_URL_PATH) : null;
        $query = $referer !== '' ? parse_url($referer, PHP_URL_QUERY) : null;
        $target = is_string($path) && str_starts_with($path, '/') ? $path . (is_string($query) ? '?' . $query : '') : $request->path;

        return Response::redirect($target);
    }

    private function secure(Response $response, Request $request, string $requestId): Response
    {
        $headers = [
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'X-Request-Id' => $requestId,
        ];
        if ($request->secure) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        if ($response->header('Cache-Control') === null) {
            $headers['Cache-Control'] = 'no-store, private';
        }
        foreach ($headers as $name => $value) {
            // Respeita cabeçalhos definidos pela própria resposta (ex.: CSP mais restrita nos anexos).
            if ($response->header($name) === null) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response;
    }
}
