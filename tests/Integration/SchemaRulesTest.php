<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\ConflictError;
use App\Domain\Role;
use App\Service\TicketService;
use App\Service\WorkOrderService;
use PDOException;

/**
 * Regras que o banco garante sozinho (índices únicos, CHECKs e gatilhos das migrations 004 a 006),
 * testadas com SQL direto, como se algum código esquecesse a regra. Cada caso confere o SQLSTATE e,
 * quando a aplicação mostra o motivo ao usuário, a mensagem que vira 422.
 */
final class SchemaRulesTest extends IntegrationTestCase
{
    /** @var array{ticket: int, workOrder: int, attendant: int, technician: int, client: int} */
    private array $case;

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $technician = $this->user(Role::Technician);
        $tickets = $this->service(TicketService::class);
        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($attendant, $ticketId);
        $workOrderId = $this->service(WorkOrderService::class)->create($attendant, $ticketId, null);
        $this->service(WorkOrderService::class)->accept($technician, $workOrderId);
        $this->case = ['ticket' => $ticketId, 'workOrder' => $workOrderId, 'attendant' => $attendant->id, 'technician' => $technician->id, 'client' => $client->id];
    }

    /**
     * @param list<mixed> $params
     */
    private function refused(string $sql, array $params = []): PDOException
    {
        try {
            $this->db->execute($sql, $params);
        } catch (PDOException $e) {
            return $e;
        }
        self::fail("O banco deveria recusar: {$sql}");
    }

    private function joinTeam(int $technicianId, string $role = 'support'): void
    {
        $this->db->execute(
            "INSERT INTO work_order_technicians (work_order_id, technician_id, role, status, joined_at) VALUES (?, ?, ?, 'working', now())",
            [$this->case['workOrder'], $technicianId, $role],
        );
    }

    public function testOnlyOnePrimaryTechnicianPerWorkOrder(): void
    {
        $other = $this->user(Role::Technician);

        $e = $this->refused(
            "INSERT INTO work_order_technicians (work_order_id, technician_id, role, status, joined_at) VALUES (?, ?, 'primary', 'working', now())",
            [$this->case['workOrder'], $other->id],
        );

        self::assertSame(ConflictError::UNIQUE_VIOLATION, (string) $e->getCode());
        self::assertStringContainsString('work_order_one_primary', $e->getMessage());
    }

    public function testTechnicianIsOnTheCurrentTeamOnlyOnceButMayReturnAfterLeaving(): void
    {
        $support = $this->user(Role::Technician);
        $this->joinTeam($support->id);

        $e = $this->refused(
            "INSERT INTO work_order_technicians (work_order_id, technician_id, role, status, joined_at) VALUES (?, ?, 'support', 'working', now())",
            [$this->case['workOrder'], $support->id],
        );
        self::assertSame(ConflictError::UNIQUE_VIOLATION, (string) $e->getCode());
        self::assertStringContainsString('work_order_technicians_current', $e->getMessage());

        // Saiu: a passagem antiga fica no histórico e ele pode voltar com uma nova.
        $this->db->execute(
            "UPDATE work_order_technicians SET status = 'left', left_at = now(), leave_reason = 'outro chamado' WHERE work_order_id = ? AND technician_id = ?",
            [$this->case['workOrder'], $support->id],
        );
        $this->joinTeam($support->id);
        self::assertSame(2, $this->countRows('work_order_technicians', 'technician_id = ?', [$support->id]));
    }

    public function testClientOpensTicketsOnlyForTheirOwnCompany(): void
    {
        $otherCompany = $this->company('Outra Empresa', $this->cnpj(77));

        $e = $this->refused('UPDATE tickets SET company_id = ? WHERE id = ?', [$otherCompany, $this->case['ticket']]);

        self::assertSame(ConflictError::CHECK_VIOLATION, (string) $e->getCode());
        self::assertSame('Cliente só pode abrir chamado para a própria empresa.', ConflictError::toBusinessRule($e)?->getMessage());
    }

    public function testOnlyServiceDeskCreatesWorkOrders(): void
    {
        $e = $this->refused('UPDATE work_orders SET created_by = ? WHERE id = ?', [$this->case['technician'], $this->case['workOrder']]);

        self::assertSame(ConflictError::CHECK_VIOLATION, (string) $e->getCode());
        self::assertStringStartsWith('Quem cria a OS precisa ser uma pessoa ativa com perfil de', (string) ConflictError::toBusinessRule($e)?->getMessage());
    }

    public function testTechnicianWithPendingPartCannotBeDeactivated(): void
    {
        $e = $this->refused('UPDATE users SET is_active = false WHERE id = ?', [$this->case['technician']]);

        self::assertSame(ConflictError::CHECK_VIOLATION, (string) $e->getCode());
        self::assertStringStartsWith('Este técnico ainda tem parte pendente', (string) ConflictError::toBusinessRule($e)?->getMessage());

        // Depois de concluir a parte, pode.
        $this->db->execute(
            "UPDATE work_order_technicians SET status = 'completed', completed_at = now() WHERE technician_id = ?",
            [$this->case['technician']],
        );
        $this->db->execute('UPDATE users SET is_active = false WHERE id = ?', [$this->case['technician']]);
        self::assertFalse((bool) $this->db->fetchValue('SELECT is_active FROM users WHERE id = ?', [$this->case['technician']]));
    }

    public function testOwnerOfATicketInServiceCannotLeaveTheServiceDesk(): void
    {
        $e = $this->refused("UPDATE users SET role = 'technician' WHERE id = ?", [$this->case['attendant']]);

        self::assertSame(ConflictError::CHECK_VIOLATION, (string) $e->getCode());
        self::assertStringStartsWith('Esta pessoa ainda responde por chamados em andamento', (string) ConflictError::toBusinessRule($e)?->getMessage());
    }

    /**
     * Datas fora de ordem são recusadas por CHECK; a mensagem genérica (e não o nome da regra) é a
     * que chega ao usuário.
     */
    public function testDatesMustFollowTheLifecycleOrder(): void
    {
        $cases = [
            'tickets_dates_in_order' => ["UPDATE tickets SET assumed_at = created_at - interval '1 hour' WHERE id = ?", $this->case['ticket']],
            'work_orders_dates_in_order' => ["UPDATE work_orders SET accepted_at = created_at - interval '1 hour' WHERE id = ?", $this->case['workOrder']],
            'work_order_technicians_dates_in_order' => ["UPDATE work_order_technicians SET completed_at = joined_at - interval '1 hour' WHERE work_order_id = ?", $this->case['workOrder']],
            'work_orders_deadline_after_creation' => ['UPDATE work_orders SET deadline_at = created_at WHERE id = ?', $this->case['workOrder']],
            'tickets_finished_has_resolution' => ["UPDATE tickets SET status = 'resolved', resolved_at = now(), resolution = NULL WHERE id = ?", $this->case['ticket']],
        ];

        foreach ($cases as $constraint => [$sql, $id]) {
            $e = $this->refused($sql, [$id]);
            self::assertSame(ConflictError::CHECK_VIOLATION, (string) $e->getCode(), $constraint);
            self::assertStringContainsString($constraint, $e->getMessage());
            self::assertStringStartsWith('Os dados mudaram', (string) ConflictError::toBusinessRule($e)?->getMessage(), $constraint);
        }
    }

    public function testOpenTicketHasNoOwner(): void
    {
        $other = $this->service(TicketService::class)->open($this->user(Role::Client), $this->ticketInput());

        $e = $this->refused('UPDATE tickets SET assigned_to = ?, assumed_at = now() WHERE id = ?', [$this->case['attendant'], $other]);

        self::assertSame(ConflictError::CHECK_VIOLATION, (string) $e->getCode());
        self::assertStringContainsString('tickets_open_has_no_owner', $e->getMessage());
    }

    public function testWorkOrderInProgressKeepsSomeoneOnTheTeam(): void
    {
        // Conferido no fim da transação: tirar o último técnico só passa se a OS voltar para a fila junto.
        $e = $this->refused(
            "UPDATE work_order_technicians SET status = 'left', left_at = now(), leave_reason = 'teste' WHERE work_order_id = ?",
            [$this->case['workOrder']],
        );
        self::assertSame(ConflictError::CHECK_VIOLATION, (string) $e->getCode());
        self::assertStringStartsWith('Uma OS em andamento precisa ter pelo menos um técnico', (string) ConflictError::toBusinessRule($e)?->getMessage());

        $this->db->transaction(function (): void {
            $this->db->execute("UPDATE work_order_technicians SET status = 'left', left_at = now(), leave_reason = 'teste' WHERE work_order_id = ?", [$this->case['workOrder']]);
            $this->db->execute("UPDATE work_orders SET status = 'available', accepted_at = NULL, available_since = now() WHERE id = ?", [$this->case['workOrder']]);
        });
        self::assertSame('available', $this->db->fetchValue('SELECT status FROM work_orders WHERE id = ?', [$this->case['workOrder']]));
    }

    public function testClientWithActiveTicketsDoesNotChangeCompany(): void
    {
        $otherCompany = $this->company('Outra Empresa', $this->cnpj(78));

        $e = $this->refused('UPDATE users SET company_id = ? WHERE id = ?', [$otherCompany, $this->case['client']]);
        self::assertSame(ConflictError::CHECK_VIOLATION, (string) $e->getCode());
        self::assertStringStartsWith('Este cliente tem chamados em andamento na empresa atual', (string) ConflictError::toBusinessRule($e)?->getMessage());

        // Com os chamados encerrados, pode (os antigos continuam com a empresa de antes).
        $this->db->execute("UPDATE tickets SET status = 'cancelled', cancelled_at = now(), cancel_reason = 'teste' WHERE id = ?", [$this->case['ticket']]);
        $this->db->execute("UPDATE work_orders SET status = 'cancelled', cancelled_at = now(), cancel_reason = 'teste' WHERE id = ?", [$this->case['workOrder']]);
        $this->db->execute('UPDATE users SET company_id = ? WHERE id = ?', [$otherCompany, $this->case['client']]);
        self::assertSame($otherCompany, $this->db->fetchInt('SELECT company_id FROM users WHERE id = ?', [$this->case['client']]));
    }

    public function testOtherDatabaseErrorsAreNotTranslated(): void
    {
        $e = $this->refused('SELECT * FROM tabela_que_nao_existe');

        self::assertNull(ConflictError::toBusinessRule($e), 'Erro de programação continua sendo 500.');
    }
}
