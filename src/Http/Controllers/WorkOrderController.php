<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\DepartureOutcome;
use App\Domain\Role;
use App\Domain\WorkOrder;
use App\Domain\WorkOrderFilters;
use App\Domain\WorkOrderTab;
use App\Exception\AuthorizationException;
use App\Http\Request;
use App\Http\Response;
use App\Repository\WorkOrderRepository;
use App\Security\Auth;
use App\Security\Policy;
use App\Security\Session;
use App\Service\WorkOrderService;
use App\Support\Paginator;
use App\View\View;

final class WorkOrderController extends Controller
{
    private const PER_PAGE = 15;
    private const TECHNICIAN_LIST_LIMIT = 100;

    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly WorkOrderService $service,
        private readonly WorkOrderRepository $workOrders,
        private readonly Policy $policy,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        $user = $this->user();
        if (!$this->policy->listWorkOrders($user)) {
            throw new AuthorizationException();
        }
        if ($user->role === Role::Technician) {
            $tab = WorkOrderTab::fromQuery($request->query('tab'));

            return $this->render('pages/work_orders/technician', [
                'tab' => $tab,
                'workOrders' => $tab === WorkOrderTab::Mine
                    ? $this->workOrders->forTechnician($user->id, activeOnly: false, limit: self::TECHNICIAN_LIST_LIMIT)
                    : $this->workOrders->available(self::TECHNICIAN_LIST_LIMIT),
                'availableCount' => $this->workOrders->countAvailable(),
            ]);
        }

        $filters = WorkOrderFilters::fromQuery($request->queryAll());
        $paginator = new Paginator($this->workOrders->count($filters, Paginator::countLimit(self::PER_PAGE)), $request->queryInt('page', 1), self::PER_PAGE);

        return $this->render('pages/work_orders/index', [
            'workOrders' => $this->workOrders->list($filters, $paginator->perPage, $paginator->offset()),
            'paginator' => $paginator,
            'filters' => $filters,
        ]);
    }

    /** A OS é exibida dentro da página do chamado, junto com a linha do tempo. */
    public function show(Request $request): Response
    {
        $workOrder = $this->service->get($this->user(), $request->paramInt('id'));

        return Response::redirect("/tickets/{$workOrder->ticketId}#os");
    }

    public function store(Request $request): Response
    {
        $ticketId = $request->paramInt('id');
        $id = $this->service->create($this->user(), $ticketId, $request->input('notes'));

        return $this->redirect("/tickets/{$ticketId}#os", WorkOrder::formatCode($id) . ' criada. Todos os técnicos foram avisados.');
    }

    public function accept(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->accept($this->user(), $id);

        return $this->toTicket($id, 'OS aceita! Você é o técnico principal.');
    }

    public function addTechnician(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->addTechnician($this->user(), $id, $request->inputInt('technician_id'));

        return $this->toTicket($id, 'Técnico de apoio adicionado e avisado.');
    }

    public function removeTechnician(Request $request): Response
    {
        $id = $request->paramInt('id');
        $outcome = $this->service->removeTechnician($this->user(), $id, $request->paramInt('technician'), $request->input('reason'));

        return $this->toTicket($id, 'Técnico removido da OS. ' . self::outcomeMessage($outcome));
    }

    public function leave(Request $request): Response
    {
        $outcome = $this->service->leave($this->user(), $request->paramInt('id'), $request->input('reason'));

        return $this->redirect(WorkOrderTab::Mine->url(), 'Você saiu da OS e o atendente foi avisado. ' . self::outcomeMessage($outcome));
    }

    public function complete(Request $request): Response
    {
        $id = $request->paramInt('id');
        $finished = $this->service->completePart($this->user(), $id, $request->input('notes'), $request->input('delay_reason'));

        return $this->toTicket($id, $finished
            ? 'OS concluída! O chamado foi marcado como resolvido e o cliente foi avisado.'
            : 'Sua parte foi registrada. A OS fecha quando toda a equipe concluir.');
    }

    public function finish(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->finishByStaff($this->user(), $id, $request->input('justification'));

        return $this->toTicket($id, 'OS concluída pela equipe de atendimento. O cliente foi avisado.');
    }

    public function cancel(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->cancel($this->user(), $id, $request->input('reason'));

        return $this->toTicket($id, 'OS cancelada. O chamado voltou para a triagem.');
    }

    private function toTicket(int $workOrderId, string $message): Response
    {
        $ticketId = $this->workOrders->ticketIdOf($workOrderId);

        return $this->redirect($ticketId !== null ? "/tickets/{$ticketId}#os" : '/work-orders', $message);
    }

    private static function outcomeMessage(DepartureOutcome $outcome): string
    {
        return match ($outcome) {
            DepartureOutcome::Continues => 'A OS segue com o restante da equipe.',
            DepartureOutcome::ReturnedToQueue => 'Ninguém ficou na equipe: a OS voltou a ficar disponível para os técnicos.',
            DepartureOutcome::AwaitingDecision => 'Quem ficou já tinha concluído: chame um substituto ou conclua a OS com justificativa.',
        };
    }
}
