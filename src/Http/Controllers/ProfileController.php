<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Request;
use App\Http\Response;
use App\Security\Auth;
use App\Security\Session;
use App\Service\UserService;
use App\View\View;

final class ProfileController extends Controller
{
    public function __construct(View $view, Session $session, Auth $auth, private readonly UserService $users)
    {
        parent::__construct($view, $session, $auth);
    }

    public function show(Request $request): Response
    {
        return $this->render('pages/profile', ['protected' => $this->users->isProtected($this->user())]);
    }

    public function update(Request $request): Response
    {
        $this->users->updateProfile($this->user(), $request->all());
        $this->auth->refresh();

        return $this->redirect('/profile', 'Perfil atualizado.');
    }

    public function password(Request $request): Response
    {
        $this->users->changePassword($this->user(), $request->all());

        return $this->redirect('/profile', 'Senha alterada com sucesso.');
    }
}
