<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Role;
use App\Exception\AuthorizationException;
use App\Exception\BusinessRuleException;
use App\Http\Request;
use App\Http\Response;
use App\Repository\CompanyRepository;
use App\Security\Auth;
use App\Security\Policy;
use App\Security\Session;
use App\Service\TicketQueryService;
use App\Service\TicketService;
use App\View\View;

final class TicketController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly TicketService $service,
        private readonly TicketQueryService $queries,
        private readonly CompanyRepository $companies,
        private readonly Policy $policy,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        $user = $this->user();
        $filters = [
            'status' => $request->query('status', $user->role === Role::Client ? '' : 'active'),
            'priority' => $request->query('priority'),
            'category' => $request->query('category'),
            'search' => mb_substr($request->query('q'), 0, 100),
            'scope' => $request->query('scope'),
            'company_id' => $user->role->isStaff() ? $request->queryInt('company') : 0,
        ];

        return $this->render('pages/tickets/index', $this->queries->list($user, $filters, $request->queryInt('page', 1)) + [
            'filters' => $filters,
            'query' => ['status' => $filters['status'], 'priority' => $filters['priority'], 'category' => $filters['category'],
                'q' => $filters['search'], 'scope' => $filters['scope'], 'company' => $filters['company_id']],
            'companies' => $user->role->isStaff() ? $this->companies->allActive() : [],
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $this->user();
        if (!$this->policy->createTicket($user)) {
            throw new AuthorizationException();
        }

        return $this->render('pages/tickets/form', [
            'ticket' => null,
            'companies' => $user->role->isStaff() ? $this->companies->allActive() : [],
        ]);
    }

    public function store(Request $request): Response
    {
        $id = $this->service->open($this->user(), $request->all(), $request->files('attachments'));

        return $this->redirect("/tickets/{$id}", 'Chamado aberto. A equipe de suporte já foi avisada.');
    }

    public function show(Request $request): Response
    {
        return $this->render('pages/tickets/show', [
            'details' => $this->queries->details($this->user(), $request->paramInt('id')),
        ]);
    }

    public function edit(Request $request): Response
    {
        $user = $this->user();
        $ticket = $this->service->get($user, $request->paramInt('id'));
        if (!$this->policy->editTicket($user, $ticket)) {
            throw new BusinessRuleException('Este chamado não pode mais ser editado.');
        }

        return $this->render('pages/tickets/form', ['ticket' => $ticket, 'companies' => []]);
    }

    public function update(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->update($this->user(), $id, $request->all());

        return $this->redirect("/tickets/{$id}", 'Chamado atualizado.');
    }

    public function assume(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->assume($this->user(), $id);

        return $this->redirect("/tickets/{$id}", 'Chamado assumido. Agora ele está com você.');
    }

    public function resolve(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->resolveRemotely($this->user(), $id, $request->input('resolution'));

        return $this->redirect("/tickets/{$id}", 'Chamado marcado como resolvido. O cliente foi avisado.');
    }

    public function cancel(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->cancel($this->user(), $id, $request->input('reason'));

        return $this->redirect("/tickets/{$id}", 'Chamado cancelado.');
    }

    public function close(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->close($this->user(), $id);

        return $this->redirect("/tickets/{$id}", 'Chamado encerrado. Obrigado pela confirmação!');
    }

    public function reopen(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->reopen($this->user(), $id, $request->input('reason'));

        return $this->redirect("/tickets/{$id}", 'Chamado reaberto. A equipe vai analisar novamente.');
    }

    public function comment(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->comment($this->user(), $id, $request->input('body'), $request->boolean('internal'));

        return $this->redirect("/tickets/{$id}#comentarios", 'Comentário publicado.');
    }
}
