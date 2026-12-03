<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\ActivityFilter;
use App\Domain\Limits;
use App\Domain\Role;
use App\Domain\User;
use App\Exception\AuthorizationException;
use App\Exception\NotFoundException;
use App\Http\Request;
use App\Http\Response;
use App\Repository\CompanyRepository;
use App\Repository\UserRepository;
use App\Security\Auth;
use App\Security\Policy;
use App\Security\Session;
use App\Service\UserService;
use App\Support\Paginator;
use App\View\View;

final class UserController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly UserService $service,
        private readonly UserRepository $users,
        private readonly CompanyRepository $companies,
        private readonly Policy $policy,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        $this->authorizeAdmin();
        $filters = [
            'search' => mb_substr(trim($request->query('q')), 0, Limits::SEARCH_MAX),
            'role' => Role::tryFrom($request->query('role')),
            'status' => ActivityFilter::tryFrom($request->query('status')),
        ];
        $paginator = new Paginator($this->users->count($filters, Paginator::countLimit(self::PER_PAGE)), $request->queryInt('page', 1), self::PER_PAGE);

        $users = $this->users->list($filters, $paginator->perPage, $paginator->offset());

        return $this->render('pages/users/index', [
            'users' => $users,
            'lockedIds' => $this->service->lockedLogins($users),
            'protectedIds' => array_map(static fn (User $u): int => $u->id, array_values(array_filter($users, $this->service->isProtected(...)))),
            'paginator' => $paginator,
            'filters' => $filters,
            'query' => ['q' => $filters['search'], 'role' => $filters['role']->value ?? '', 'status' => $filters['status']->value ?? ''],
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorizeAdmin();
        return $this->render('pages/users/form', ['editing' => null, 'companies' => $this->companies->allActive(), 'protected' => false]);
    }

    public function store(Request $request): Response
    {
        $this->service->create($this->user(), $request->all());

        return $this->redirect('/users', 'Usuário cadastrado.');
    }

    public function edit(Request $request): Response
    {
        $this->authorizeAdmin();
        $editing = $this->users->find($request->paramInt('id')) ?? throw new NotFoundException('Usuário não encontrado.');

        return $this->render('pages/users/form', [
            'editing' => $editing,
            'companies' => $this->companies->allActive(),
            'protected' => $this->service->isProtected($editing),
        ]);
    }

    public function update(Request $request): Response
    {
        $this->service->update($this->user(), $request->paramInt('id'), $request->all());

        return $this->redirect('/users', 'Usuário atualizado.');
    }

    public function toggle(Request $request): Response
    {
        $activate = $request->boolean('active');
        $this->service->setActive($this->user(), $request->paramInt('id'), $activate);

        return $this->redirect('/users', $activate ? 'Usuário reativado.' : 'Usuário desativado. Ele não consegue mais entrar no sistema.');
    }

    public function unlock(Request $request): Response
    {
        $this->service->unlockLogin($this->user(), $request->paramInt('id'));

        return $this->redirect('/users', 'Login desbloqueado. A pessoa já pode entrar de novo.');
    }

    private function authorizeAdmin(): void
    {
        if (!$this->policy->manageUsers($this->user())) {
            throw new AuthorizationException();
        }
    }
}
