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
use App\Support\Clock;
use App\View\View;

/**
 * Painel inicial, diferente para cada perfil.
 */
final class DashboardController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly TicketRepository $tickets,
        private readonly WorkOrderRepository $workOrders,
        private readonly ReportRepository $reports,
        private readonly NotificationRepository $notifications,
        private readonly Clock $clock,
    ) {
        parent::__construct($view, $session, $auth);
    }

    public function index(Request $request): Response
    {
        $user = $this->user();
        $since = $this->clock->sql($this->clock->now()->modify('-30 days'));
        $data = [
            'counts' => $this->tickets->countByStatus($user),
            'notifications' => $this->notifications->forUser($user->id, 5),
            'now' => $this->clock->now(),
        ];

        return match ($user->role) {
            Role::Admin, Role::Attendant => $this->render('pages/dashboard/staff', $data + [
                'queue' => $this->tickets->list($user, ['status' => 'queue'], 6, 0),
                'mine' => $this->tickets->list($user, ['scope' => 'mine', 'status' => 'active'], 6, 0),
                'awaiting' => $this->workOrders->list(['status' => 'available'], 5, 0),
                'overdue' => $this->workOrders->list(['status' => 'overdue'], 5, 0),
                'summary' => $this->reports->summary($since),
                'daily' => $this->reports->daily(14, date_default_timezone_get()),
            ]),
            Role::Technician => $this->render('pages/dashboard/technician', $data + [
                'mine' => $this->workOrders->forTechnician($user->id, activeOnly: true),
                'available' => $this->workOrders->available(6),
                'performance' => array_values(array_filter(
                    $this->reports->technicianPerformance($since),
                    static fn (array $row): bool => $row['id'] === $user->id,
                ))[0] ?? null,
            ]),
            Role::Client => $this->render('pages/dashboard/client', $data + [
                'recent' => $this->tickets->list($user, [], 8, 0),
                'summary' => $this->reports->summary($since, $user->companyId),
            ]),
        };
    }
}
