<?php

declare(strict_types=1);

namespace App\Http;

use App\Container;
use App\Domain\AuthorizationException;
use App\Domain\DomainException;
use App\Domain\NotFoundException;
use App\Repository\NotificationRepository;
use App\Security\Auth;
use App\Security\Csrf;
use App\Security\DatabaseSessionHandler;
use App\Security\Session;
use App\Service\AuditLogger;
use App\Service\DemoService;
use App\Service\MaintenanceService;
use App\Support\Config;
use App\Support\ValidationException;
use App\View\View;
use Throwable;

/**
 * Ciclo de uma requisição: sessão → rota → CSRF → autenticação/perfil → controller → cabeçalhos de segurança.
 * Também converte exceções em respostas (validação volta ao formulário, regra de negócio vira aviso, etc.).
 */
final class Kernel
{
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

        return $this->secure($response, $request, $requestId);
    }

    private function dispatch(Request $request, bool $nativeSession): Response
    {
        if ($request->path === '/health') {
            return $this->health();
        }

        $session = $this->container->get(Session::class);
        if ($nativeSession) {
            $session->start(
                $this->container->get(DatabaseSessionHandler::class),
                $request->secure,
                $this->config->sessionLifetime,
            );
        }
        $this->container->get(AuditLogger::class)->setContext($request->ip, $request->header('user-agent'));
        $this->runBackgroundTasks();

        $match = $this->container->get(Router::class)->match($request->method, $request->path);
        if ($match === null) {
            throw new NotFoundException('Página não encontrada.');
        }
        [$route, $params] = $match;
        $request = $request->withRouteParams($params);

        if ($request->isPost() && !$this->container->get(Csrf::class)->isValid($request->input('_token'))) {
            return $this->error(419, 'Sessão expirada', 'O formulário ficou aberto por muito tempo ou a sessão terminou. Volte, atualize a página e tente de novo.');
        }

        $auth = $this->container->get(Auth::class);
        $user = $auth->user();
        if ($route->auth && $user === null) {
            if ($request->wantsJson()) {
                return Response::json(['error' => 'Não autenticado'], 401);
            }
            if ($request->method === 'GET') {
                $session->set('auth.intended', $request->fullPath());
            }

            return Response::redirect('/login');
        }
        if ($user !== null && !$route->allows($user->role)) {
            throw new AuthorizationException('Esta área não está disponível para o seu perfil.');
        }

        $view = $this->container->get(View::class);
        $view->user = $user;
        $view->currentPath = $request->path;
        if ($user !== null) {
            $view->unreadNotifications = $this->container->get(NotificationRepository::class)->countUnread($user->id);
        }

        [$class, $method] = $route->handler;
        $controller = $this->container->get($class);

        return $controller->{$method}($request);
    }

    /**
     * Manutenção periódica e reset diário da demonstração, sem depender de cron.
     * Falhas aqui nunca derrubam a requisição do usuário.
     */
    private function runBackgroundTasks(): void
    {
        try {
            $this->container->get(DemoService::class)->resetIfDue();
            $this->container->get(MaintenanceService::class)->runIfDue();
        } catch (Throwable $e) {
            error_log('[manutencao] ' . $e->getMessage());
        }
    }

    private function health(): Response
    {
        try {
            $this->container->get(\App\Database\Database::class)->fetchValue('SELECT 1');

            return Response::json(['status' => 'ok']);
        } catch (Throwable $e) {
            error_log('[health] ' . $e->getMessage());

            return Response::json(['status' => 'error'], 503);
        }
    }

    private function handleException(Throwable $e, Request $request, string $requestId): Response
    {
        $session = $this->container->get(Session::class);

        return match (true) {
            $e instanceof ValidationException => $this->back($request, function () use ($session, $e, $request): void {
                $session->flash('errors', $e->errors);
                $session->flash('old', array_diff_key($request->all(), array_flip(['password', 'password_confirmation', 'current_password'])));
                $session->flash('error', $e->getMessage());
            }),
            $e instanceof DomainException => $this->back($request, static fn () => $session->flash('error', $e->getMessage())),
            $e instanceof AuthorizationException => $this->error(403, 'Acesso negado', $e->getMessage()),
            $e instanceof NotFoundException => $this->error(404, 'Não encontrado', $e->getMessage()),
            $e instanceof MethodNotAllowed => $this->error(405, 'Método não permitido', 'Esta ação não aceita esse tipo de requisição.'),
            default => $this->serverError($e, $requestId),
        };
    }

    private function serverError(Throwable $e, string $requestId): Response
    {
        error_log(sprintf('[erro %s] %s: %s em %s:%d', $requestId, $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
        $detail = $this->config->debug
            ? $e::class . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'
            : "Algo deu errado do nosso lado. Tente novamente em instantes. Código do erro: {$requestId}.";

        return $this->error(500, 'Erro interno', $detail);
    }

    private function error(int $status, string $title, string $message): Response
    {
        try {
            $view = $this->container->get(View::class);
            $layout = $view->user !== null ? 'layouts/app' : 'layouts/guest';

            return Response::html($view->render('pages/error', compact('status', 'title', 'message'), $layout), $status);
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
        $target = is_string($path) ? $path . (is_string($query) ? '?' . $query : '') : $request->path;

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
