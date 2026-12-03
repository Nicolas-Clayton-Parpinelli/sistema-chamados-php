<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Database\DemoSeeder;
use App\Domain\Role;
use App\Http\Request;
use App\Http\Response;
use App\Security\Auth;
use App\Security\Csrf;
use App\Security\DemoGuard;
use App\Security\Session;
use App\View\View;

final class AuthController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly Csrf $csrf,
        private readonly DemoGuard $demo,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function showLogin(Request $request): Response
    {
        if ($this->auth->check()) {
            return Response::redirect('/');
        }

        $demoAccounts = [];
        if ($this->demo->isEnabled()) {
            $demoAccounts = [
                ['role' => Role::Admin->label(), 'email' => DemoSeeder::ACCOUNTS['admin'], 'hint' => 'Relatórios, usuários e empresas'],
                ['role' => Role::Attendant->label(), 'email' => DemoSeeder::ACCOUNTS['attendant'], 'hint' => 'Triagem e criação de OS'],
                ['role' => Role::Technician->label(), 'email' => DemoSeeder::ACCOUNTS['technician'], 'hint' => 'Aceitar e concluir OS'],
                ['role' => Role::Client->label(), 'email' => DemoSeeder::ACCOUNTS['client'], 'hint' => 'Abrir e acompanhar chamados'],
            ];
        }

        return Response::html($this->view->render('pages/auth/login', [
            'demoAccounts' => $demoAccounts,
            'demoPassword' => $this->demo->isEnabled() ? DemoSeeder::PASSWORD : null,
            'next' => Request::safeNext($request->query('next')),
        ], 'layouts/guest'));
    }

    public function login(Request $request): Response
    {
        $email = trim($request->input('email'));
        $password = $request->input('password');
        $next = Request::safeNext($request->input('next'));
        $back = $next === '/' ? '/login' : '/login?next=' . rawurlencode($next);
        if ($email === '' || $password === '') {
            $this->session->flash('error', 'Informe e-mail e senha.');
            $this->session->flash('old', ['email' => $email]);

            return Response::redirect($back);
        }

        $result = $this->auth->attempt($email, $password, $request->ip);
        if (!$result->success) {
            $this->session->flash('error', $result->message);
            $this->session->flash('old', ['email' => $email]);

            return Response::redirect($back);
        }

        $this->csrf->rotate();

        return Response::redirect($next);
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout();
        $this->session->flash('success', 'Você saiu do sistema.');

        return Response::redirect('/login');
    }
}
