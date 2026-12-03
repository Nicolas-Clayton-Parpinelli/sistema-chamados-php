<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\User;
use App\Http\Response;
use App\Security\Auth;
use App\Security\Session;
use App\View\View;
use LogicException;

/**
 * Base dos controllers: renderização, redirecionamento e mensagens flash.
 * Os controllers são finos: toda gravação passa por um serviço (validação, Policy e travas ficam lá).
 * Leituras simples, sem regra além do filtro por perfil, podem ir direto ao repositório.
 */
abstract class Controller
{
    public function __construct(
        protected readonly View $view,
        protected readonly Session $session,
        protected readonly Auth $auth,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function render(string $template, array $data = [], int $status = 200): Response
    {
        return Response::html($this->view->render($template, $data), $status);
    }

    protected function redirect(string $path, ?string $success = null): Response
    {
        if ($success !== null) {
            $this->session->flash('success', $success);
        }

        return Response::redirect($path);
    }

    protected function user(): User
    {
        return $this->auth->user() ?? throw new LogicException('Rota protegida chamada sem usuário autenticado.');
    }
}
