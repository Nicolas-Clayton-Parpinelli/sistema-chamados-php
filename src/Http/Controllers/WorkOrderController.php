<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Role;
use App\Http\Request;
use App\Http\Response;
use App\Repository\WorkOrderRepository;
use App\Security\Auth;
use App\Security\Session;
use App\Service\WorkOrderService;
use App\Support\Clock;
use App\Support\Paginator;
use App\View\View;

final class WorkOrderController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly WorkOrderService $service,
        private readonly WorkOrderRepository $workOrders,
        private readonly Clock $clock,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        $user = $this->user();
        if ($user->role === Role::Technician) {
            $tab = $request->query('tab', 'available') === 'mine' ? 'mine' : 'available';

            return $this->render('pages/work_orders/technician', [
                'tab' => $tab,
                'workOrders' => $tab === 'mine'
                    ? $this->workOrders->forTechnician($user->id, activeOnly: false, limit: 100)
                    : $this->workOrders->available(100),
                'availableCount' => count($this->workOrders->available(100)),
                'now' => $this->clock->now(),
            ]);
        }

        $filters = ['status' => $request->query('status', 'active'), 'search' => mb_substr($request->query('q'), 0, 100)];
        $paginator = new Paginator($this->workOrders->count($filters), $request->queryInt('page', 1), 15);

        return $this->render('pages/work_orders/index', [
            'workOrders' => $this->workOrders->list($filters, $paginator->perPage, $paginator->offset()),
            'paginator' => $paginator,
            'filters' => $filters,
            'query' => ['status' => $filters['status'], 'q' => $filters['search']],
            'now' => $this->clock->now(),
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

        return $this->redirect("/tickets/{$ticketId}#os", sprintf('OS-%05d criada. Todos os técnicos foram avisados.', $id));
    }

    public function accept(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->accept($this->user(), $id);
        $workOrder = $this->service->get($this->user(), $id);

        return $this->redirect("/tickets/{$workOrder->ticketId}#os", 'OS aceita! Você é o técnico principal.');
    }

    public function addTechnician(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->addTechnician($this->user(), $id, $request->inputInt('technician_id'));

        return $this->toWorkOrder($id, 'Técnico de apoio adicionado e avisado.');
    }

    public function removeTechnician(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->removeTechnician($this->user(), $id, $request->paramInt('technician'), $request->input('reason'));

        return $this->toWorkOrder($id, 'Técnico removido da OS.');
    }

    public function leave(Request $request): Response
    {
        $id = $request->paramInt('id');
        $ticketId = $this->service->get($this->user(), $id)->ticketId;
        $this->service->leave($this->user(), $id, $request->input('reason'));

        return $this->redirect('/work-orders?tab=mine', "Você saiu da OS do chamado CH-" . sprintf('%05d', $ticketId) . '. O atendente foi avisado.');
    }

    public function complete(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->completePart($this->user(), $id, $request->input('notes'));

        return $this->toWorkOrder($id, 'Sua parte foi registrada como concluída.');
    }

    public function cancel(Request $request): Response
    {
        $id = $request->paramInt('id');
        $this->service->cancel($this->user(), $id, $request->input('reason'));

        return $this->toWorkOrder($id, 'OS cancelada. O chamado voltou para a triagem.');
    }

    private function toWorkOrder(int $id, string $message): Response
    {
        $workOrder = $this->workOrders->find($id);

        return $this->redirect($workOrder !== null ? "/tickets/{$workOrder->ticketId}#os" : '/work-orders', $message);
    }
}
