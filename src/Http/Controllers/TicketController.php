<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Role;
use App\Domain\TicketFilters;
use App\Domain\TicketListView;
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
        $filters = TicketFilters::fromQuery(
            $request->queryAll(),
            $user->role === Role::Client ? TicketListView::All : TicketListView::Active,
            allowCompany: $user->role->isStaff(),
        );

        return $this->render('pages/tickets/index', [
            'list' => $this->queries->list($user, $filters, $request->queryInt('page', 1)),
            'filters' => $filters,
            'companies' => $user->role->isStaff() ? $this->companies->allActive() : [],
        ]);
    }

    public function create(Request $request): Response
    {
        $user = $this->user();
        $this->policy->createTicket($user)->authorize();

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
        $this->policy->editTicket($user, $ticket)->authorize();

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

    public function transfer(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->transfer($this->user(), $id, $request->inputInt('owner_id'));

        return $this->redirect("/tickets/{$id}", 'Chamado transferido. A nova pessoa responsável foi avisada.');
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
