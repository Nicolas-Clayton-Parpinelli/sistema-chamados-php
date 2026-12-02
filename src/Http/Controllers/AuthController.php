<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Database\DemoSeeder;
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
                ['role' => 'Administrador', 'email' => DemoSeeder::ACCOUNTS['admin'], 'hint' => 'Relatórios, usuários e empresas'],
                ['role' => 'Atendente', 'email' => DemoSeeder::ACCOUNTS['attendant'], 'hint' => 'Triagem e criação de OS'],
                ['role' => 'Técnico', 'email' => DemoSeeder::ACCOUNTS['technician'], 'hint' => 'Aceitar e concluir OS'],
                ['role' => 'Cliente', 'email' => DemoSeeder::ACCOUNTS['client'], 'hint' => 'Abrir e acompanhar chamados'],
            ];
        }

        return Response::html($this->view->render('pages/auth/login', [
            'demoAccounts' => $demoAccounts,
            'demoPassword' => $this->demo->isEnabled() ? DemoSeeder::PASSWORD : null,
        ], 'layouts/guest'));
    }

    public function login(Request $request): Response
    {
        $email = trim($request->input('email'));
        $password = $request->input('password');
        if ($email === '' || $password === '') {
            $this->session->flash('error', 'Informe e-mail e senha.');
            $this->session->flash('old', ['email' => $email]);

            return Response::redirect('/login');
        }

        $result = $this->auth->attempt($email, $password, $request->ip);
        if (!$result->success) {
            $this->session->flash('error', $result->message);
            $this->session->flash('old', ['email' => $email]);

            return Response::redirect('/login');
        }

        $this->csrf->rotate();
        $intended = $this->session->pull('auth.intended', '/');

        return Response::redirect(is_string($intended) ? $intended : '/');
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout();
        $this->session->flash('success', 'Você saiu do sistema.');

        return Response::redirect('/login');
    }
}
