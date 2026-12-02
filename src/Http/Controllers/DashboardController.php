<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Role;
use App\Http\Request;
use App\Http\Response;
use App\Repository\NotificationRepository;
use App\Repository\ReportRepository;
use App\Repository\TicketRepository;
use App\Repository\WorkOrderRepository;
use App\Security\Auth;
use App\Security\Session;
use App\Support\Config;
use App\View\View;

/**
 * Painel inicial, diferente para cada perfil.
 */
final class DashboardController extends Controller
{
    private const PERIOD_DAYS = 30;
    private const CHART_DAYS = 14;
    private const LIST_SIZE = 6;

    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly TicketRepository $tickets,
        private readonly WorkOrderRepository $workOrders,
        private readonly ReportRepository $reports,
        private readonly NotificationRepository $notifications,
        private readonly Config $config,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        $user = $this->user();
        $since = $this->reports->periodStart(self::PERIOD_DAYS, $this->config->timezone);
        $data = [
            'counts' => $this->tickets->countByStatus($user),
            'notifications' => $this->notifications->forUser($user->id, 5),
        ];

        return match ($user->role) {
            Role::Admin, Role::Attendant => $this->render('pages/dashboard/staff', $data + [
                'queue' => $this->tickets->list($user, ['status' => 'queue'], self::LIST_SIZE, 0),
                'mine' => $this->tickets->list($user, ['scope' => 'mine', 'status' => 'active'], self::LIST_SIZE, 0),
                'awaiting' => $this->workOrders->list(['status' => 'available'], 5, 0),
                'overdue' => $this->workOrders->list(['status' => 'overdue'], 5, 0),
                'summary' => $this->reports->summary($since),
                'daily' => $this->reports->daily(self::CHART_DAYS, $this->config->timezone),
            ]),
            Role::Technician => $this->render('pages/dashboard/technician', $data + [
                'mine' => $this->workOrders->forTechnician($user->id, activeOnly: true),
                'available' => $this->workOrders->available(self::LIST_SIZE),
                'performance' => $this->reports->technicianPerformance($since, $user->id)[0] ?? null,
            ]),
            Role::Client => $this->render('pages/dashboard/client', $data + [
                'recent' => $this->tickets->list($user, [], 8, 0),
                'summary' => $this->reports->summary($since, $user->companyId),
            ]),
        };
    }
}
