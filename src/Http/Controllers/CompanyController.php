<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\ActivityFilter;
use App\Domain\TicketFilters;
use App\Exception\AuthorizationException;
use App\Exception\NotFoundException;
use App\Http\Request;
use App\Http\Response;
use App\Repository\CompanyRepository;
use App\Security\Auth;
use App\Security\Policy;
use App\Security\Session;
use App\Service\CompanyService;
use App\Support\Paginator;
use App\View\View;

final class CompanyController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly CompanyService $service,
        private readonly CompanyRepository $companies,
        private readonly Policy $policy,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        $this->authorizeAdmin();
        $filters = [
            'search' => mb_substr(trim($request->query('q')), 0, TicketFilters::SEARCH_MAX),
            'status' => ActivityFilter::tryFrom($request->query('status')),
        ];
        $paginator = new Paginator($this->companies->count($filters, Paginator::countLimit(self::PER_PAGE)), $request->queryInt('page', 1), self::PER_PAGE);

        return $this->render('pages/companies/index', [
            'companies' => $this->companies->list($filters, $paginator->perPage, $paginator->offset()),
            'paginator' => $paginator,
            'filters' => $filters,
            'query' => ['q' => $filters['search'], 'status' => $filters['status']->value ?? ''],
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorizeAdmin();
        return $this->render('pages/companies/form', ['company' => null]);
    }

    public function store(Request $request): Response
    {
        $this->service->create($this->user(), $request->all());

        return $this->redirect('/companies', 'Empresa cadastrada.');
    }

    public function edit(Request $request): Response
    {
        $this->authorizeAdmin();
        $company = $this->companies->find($request->paramInt('id')) ?? throw new NotFoundException('Empresa não encontrada.');

        return $this->render('pages/companies/form', ['company' => $company]);
    }

    public function update(Request $request): Response
    {
        $this->service->update($this->user(), $request->paramInt('id'), $request->all());

        return $this->redirect('/companies', 'Empresa atualizada.');
    }

    public function toggle(Request $request): Response
    {
        $activate = $request->boolean('active');
        $this->service->setActive($this->user(), $request->paramInt('id'), $activate);

        return $this->redirect('/companies', $activate ? 'Empresa reativada.' : 'Empresa desativada. Os usuários dela não conseguem mais entrar.');
    }

    private function authorizeAdmin(): void
    {
        if (!$this->policy->manageCompanies($this->user())) {
            throw new AuthorizationException();
        }
    }
}
