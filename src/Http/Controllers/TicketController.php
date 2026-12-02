<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\AuthorizationException;
use App\Domain\Role;
use App\Http\Request;
use App\Http\Response;
use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;
use App\Repository\CompanyRepository;
use App\Repository\TicketEventRepository;
use App\Repository\TicketRepository;
use App\Repository\UserRepository;
use App\Repository\WorkOrderRepository;
use App\Security\Auth;
use App\Security\Policy;
use App\Security\Session;
use App\Service\TicketService;
use App\Support\Clock;
use App\Support\Paginator;
use App\View\View;

final class TicketController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly TicketService $service,
        private readonly TicketRepository $tickets,
        private readonly WorkOrderRepository $workOrders,
        private readonly CommentRepository $comments,
        private readonly AttachmentRepository $attachments,
        private readonly TicketEventRepository $events,
        private readonly CompanyRepository $companies,
        private readonly UserRepository $users,
        private readonly Policy $policy,
        private readonly Clock $clock,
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
        $paginator = new Paginator($this->tickets->count($user, $filters), $request->queryInt('page', 1), 15);

        return $this->render('pages/tickets/index', [
            'tickets' => $this->tickets->list($user, $filters, $paginator->perPage, $paginator->offset()),
            'paginator' => $paginator,
            'filters' => $filters,
            'query' => ['status' => $filters['status'], 'priority' => $filters['priority'], 'category' => $filters['category'],
                'q' => $filters['search'], 'scope' => $filters['scope'], 'company' => $filters['company_id']],
            'companies' => $user->role->isStaff() ? $this->companies->allActive() : [],
            'counts' => $this->tickets->countByStatus($user),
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
        $user = $this->user();
        $ticket = $this->service->get($user, $request->paramInt('id'));
        $workOrders = $this->policy->viewWorkOrders($user) || $user->role === Role::Client
            ? $this->workOrders->forTicket($ticket->id)
            : [];
        $active = null;
        foreach ($workOrders as $workOrder) {
            if ($workOrder->status->isActive()) {
                $active = $workOrder;
            }
        }

        return $this->render('pages/tickets/show', [
            'ticket' => $ticket,
            'workOrders' => $workOrders,
            'activeWorkOrder' => $active,
            'comments' => $this->comments->forTicket($ticket->id, $this->policy->viewInternalNotes($user)),
            'attachments' => $this->attachments->forTicket($ticket->id),
            'events' => $this->events->forTicket($ticket->id),
            'technicians' => $user->role->isInternal() ? $this->users->activeByRole(Role::Technician) : [],
            'now' => $this->clock->now(),
        ]);
    }

    public function edit(Request $request): Response
    {
        $user = $this->user();
        $ticket = $this->service->get($user, $request->paramInt('id'));
        if (!$this->policy->editTicket($user, $ticket)) {
            throw new AuthorizationException('Este chamado não pode mais ser editado.');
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
