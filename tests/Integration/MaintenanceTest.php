<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Limits;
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
        $otherAttendant = $this->user(Role::Attendant);
        $technician = $this->user(Role::Technician);
        $client = $this->user(Role::Client);
        $ticketId = $this->service(TicketService::class)->open($client, $this->ticketInput(['priority' => 'low']));
        $this->service(TicketService::class)->assume($attendant, $ticketId);
        $this->service(WorkOrderService::class)->create($attendant, $ticketId, null);

        $maintenance = $this->service(MaintenanceService::class);
        self::assertSame(0, $maintenance->run()['escalated'], 'antes de 30 minutos nada acontece');

        $this->clock->travel('+31 minutes');
        self::assertSame(1, $maintenance->run()['escalated']);
        self::assertSame(0, $maintenance->run()['escalated'], 'não repete o alerta');
        // Avisa toda a equipe de atendimento (atendentes e administradores), não os técnicos.
        foreach ([$admin, $attendant, $otherAttendant] as $staff) {
            self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'work_order.escalated'", [$staff->id]), $staff->name);
        }
        self::assertSame(0, $this->countRows('notifications', "user_id = ? AND type = 'work_order.escalated'", [$technician->id]));
    }

    public function testEscalationCountsFromWhenTheWorkOrderReturnedToTheQueue(): void
    {
        $attendant = $this->user(Role::Attendant);
        $technician = $this->user(Role::Technician);
        $ticketId = $this->service(TicketService::class)->open($this->user(Role::Client), $this->ticketInput(['priority' => 'low']));
        $this->service(TicketService::class)->assume($attendant, $ticketId);
        $workOrders = $this->service(WorkOrderService::class);
        $workOrderId = $workOrders->create($attendant, $ticketId, null);
        $workOrders->accept($technician, $workOrderId);

        // Horas depois o técnico sai: a OS volta para a fila agora, não "há horas".
        $this->clock->travel('+3 hours');
        $workOrders->leave($technician, $workOrderId, 'Precisei atender outra emergência');

        $maintenance = $this->service(MaintenanceService::class);
        self::assertSame(0, $maintenance->run()['escalated'], 'acabou de voltar para a fila');
        $this->clock->travel('+31 minutes');
        self::assertSame(1, $maintenance->run()['escalated']);
    }

    public function testResolvedTicketsWithoutAnswerAreClosedAfterTheGracePeriod(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $tickets = $this->service(TicketService::class);
        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($attendant, $ticketId);
        $tickets->resolveRemotely($attendant, $ticketId, 'Senha redefinida por acesso remoto.');

        $maintenance = $this->service(MaintenanceService::class);
        $this->clock->travel('+' . (Limits::AUTO_CLOSE_DAYS - 1) . ' days');
        self::assertSame(0, $maintenance->run()['auto_closed']);
        self::assertSame('resolved', $this->ticketStatus($ticketId));

        $this->clock->travel('+1 day +1 minute');
        self::assertSame(1, $maintenance->run()['auto_closed']);
        self::assertSame('closed', $this->ticketStatus($ticketId));
        self::assertSame(1, $this->countRows('ticket_events', "ticket_id = ? AND action = 'ticket.auto_closed'", [$ticketId]));
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'ticket.auto_closed'", [$client->id]));
        self::assertSame(0, $maintenance->run()['auto_closed'], 'não repete');
    }

    public function testClientReplyRestartsTheAutoCloseCountdown(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $tickets = $this->service(TicketService::class);
        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($attendant, $ticketId);
        $tickets->resolveRemotely($attendant, $ticketId, 'Senha redefinida por acesso remoto.');
        $maintenance = $this->service(MaintenanceService::class);

        // No 5º dia o cliente responde pela conversa em vez de clicar em Reabrir.
        $this->clock->travel('+5 days');
        $tickets->comment($client, $ticketId, 'Ainda não consegui entrar, aparece erro de senha.', false);
        self::assertSame(1, $this->countRows('notifications', "user_id = ? AND type = 'ticket.commented' AND message LIKE '%resolvido%'", [$attendant->id]));

        // Passou o prazo contado da solução, mas não o da mensagem: continua resolvido.
        $this->clock->travel('+' . (Limits::AUTO_CLOSE_DAYS - 2) . ' days');
        self::assertSame(0, $maintenance->run()['auto_closed']);
        self::assertSame('resolved', $this->ticketStatus($ticketId));

        // Sete dias depois da mensagem, sem nova resposta, encerra.
        $this->clock->travel('+3 days');
        self::assertSame(1, $maintenance->run()['auto_closed']);
        self::assertSame('closed', $this->ticketStatus($ticketId));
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
        // Datas pelo relógio do teste (o mesmo que a limpeza usa), nunca pelo now() do banco.
        $now = $this->clock->now();
        $old = $this->clock->sql($now->modify('-' . (Limits::READ_NOTIFICATIONS_RETENTION_DAYS + 1) . ' days'));
        $recent = $this->clock->sql($now->modify('-' . (Limits::READ_NOTIFICATIONS_RETENTION_DAYS - 1) . ' days'));
        $forgotten = $this->clock->sql($now->modify('-' . (Limits::NOTIFICATIONS_RETENTION_DAYS + 1) . ' days'));
        $this->db->execute(
            "INSERT INTO notifications (user_id, type, message, read_at, created_at) VALUES
             (?, 'ticket.commented', 'antiga e lida', ?, ?), (?, 'ticket.commented', 'antiga não lida', NULL, ?),
             (?, 'ticket.commented', 'recente', ?, ?), (?, 'ticket.commented', 'esquecida há mais de um ano', NULL, ?)",
            [$user->id, $old, $old, $user->id, $old, $user->id, $recent, $recent, $user->id, $forgotten],
        );

        $this->service(MaintenanceService::class)->run();

        // Some a antiga já lida e a não lida esquecida há mais de um ano; ficam a recente e a não lida de meses.
        $left = array_column($this->db->fetchAll('SELECT message FROM notifications WHERE user_id = ? ORDER BY message', [$user->id]), 'message');
        self::assertSame(['antiga não lida', 'recente'], $left);

    }
}
