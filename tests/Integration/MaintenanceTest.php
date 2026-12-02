<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Role;
use App\Service\MaintenanceService;
use App\Service\TicketService;
use App\Service\WorkOrderService;

final class MaintenanceTest extends IntegrationTestCase
{
    public function testEscalatesUnclaimedWorkOrderOnlyOnce(): void
    {
        $admin = $this->user(Role::Admin);
        $attendant = $this->user(Role::Attendant);
        $client = $this->user(Role::Client);
        $ticketId = $this->service(TicketService::class)->open($client, $this->ticketInput(['priority' => 'low']));
        $this->service(TicketService::class)->assume($attendant, $ticketId);
        $this->service(WorkOrderService::class)->create($attendant, $ticketId, null);

        $maintenance = $this->service(MaintenanceService::class);
        self::assertSame(0, $maintenance->run()['escalated'], 'antes de 30 minutos nada acontece');

        $this->clock->travel('+31 minutes');
        self::assertSame(1, $maintenance->run()['escalated']);
        self::assertSame(0, $maintenance->run()['escalated'], 'não repete o alerta');
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order.escalated'", [$admin->id]));
    }

    public function testWarnsAboutOverdueWorkOrderOnce(): void
    {
        $attendant = $this->user(Role::Attendant);
        $technician = $this->user(Role::Technician);
        $client = $this->user(Role::Client);
        $ticketId = $this->service(TicketService::class)->open($client, $this->ticketInput(['priority' => 'high']));
        $this->service(TicketService::class)->assume($attendant, $ticketId);
        $workOrderId = $this->service(WorkOrderService::class)->create($attendant, $ticketId, null);
        $this->service(WorkOrderService::class)->accept($technician, $workOrderId);

        $maintenance = $this->service(MaintenanceService::class);
        $this->clock->travel('+4 hours +1 minute');
        self::assertSame(1, $maintenance->run()['overdue']);
        self::assertSame(0, $maintenance->run()['overdue']);

        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order.overdue'", [$technician->id]));
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order.overdue'", [$attendant->id]));
        self::assertSame(1, $this->countRows('ticket_events', "action = 'work_order.overdue'"));
    }

    public function testRunIfDueRespectsInterval(): void
    {
        $maintenance = $this->service(MaintenanceService::class);

        self::assertTrue($maintenance->runIfDue());
        self::assertFalse($maintenance->runIfDue());
        $this->clock->travel('+' . (MaintenanceService::INTERVAL_MINUTES + 1) . ' minutes');
        self::assertTrue($maintenance->runIfDue());
    }

    public function testCleansOldReadNotifications(): void
    {
        $user = $this->user(Role::Attendant);
        $this->db->execute(
            "INSERT INTO notifications (user_id, type, message, read_at, created_at) VALUES
             (?, 'x', 'antiga e lida', now(), '2025-01-01'), (?, 'x', 'antiga não lida', NULL, '2025-01-01'), (?, 'x', 'recente', now(), now())",
            [$user->id, $user->id, $user->id],
        );

        $this->service(MaintenanceService::class)->run();

        self::assertSame(2, $this->countRows('notifications', 'user_id = ?', [$user->id]));
    }
}
