<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Category;
use App\Domain\MemberStatus;
use App\Domain\Priority;
use App\Domain\Role;
use App\Domain\TechnicianRole;
use App\Domain\Ticket;
use App\Domain\TicketStatus;
use App\Domain\User;
use App\Domain\WorkOrder;
use App\Domain\WorkOrderMember;
use App\Domain\WorkOrderStatus;
use App\Exception\AuthorizationException;
use App\Exception\BusinessRuleException;
use App\Security\Decision;
use App\Security\Policy;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Matriz da Policy: perfil × situação × ação. Para cada decisão confere se ela permite e, quando
 * recusa, se é "seu perfil não pode" (403, auditado) ou "a situação não permite" (422, com motivo).
 * Os objetos são montados em memória; só a Policy vem do contêiner.
 */
final class PolicyTest extends IntegrationTestCase
{
    private const COMPANY = 10;
    private const OTHER_COMPANY = 20;
    private const TECHNICIAN = 31;
    private const OTHER_TECHNICIAN = 32;

    private static function person(string $who): User
    {
        return match ($who) {
            'admin' => new User(1, 'Ana Admin', 'admin@x.test', Role::Admin, null, true),
            'atendente' => new User(2, 'Ari Atendente', 'atendente@x.test', Role::Attendant, null, true),
            'técnico' => new User(self::TECHNICIAN, 'Téo Técnico', 'tecnico@x.test', Role::Technician, null, true),
            'cliente' => new User(4, 'Clara Cliente', 'cliente@x.test', Role::Client, self::COMPANY, true),
            'cliente de outra empresa' => new User(5, 'Otto Outro', 'outro@x.test', Role::Client, self::OTHER_COMPANY, true),
            default => throw new LogicException($who),
        };
    }

    private static function ticket(TicketStatus $status, ?int $activeWorkOrder = null, ?string $closedAt = null): Ticket
    {
        $now = new DateTimeImmutable('2026-06-01 10:00:00');

        return new Ticket(
            id: 7,
            companyId: self::COMPANY,
            companyName: 'Empresa',
            openedBy: 4,
            openedByName: 'Clara Cliente',
            assignedTo: in_array($status, TicketStatus::queueCases(), true) ? null : 2,
            assignedToName: in_array($status, TicketStatus::queueCases(), true) ? null : 'Ari Atendente',
            title: 'Impressora parada',
            description: 'Não imprime desde ontem.',
            category: Category::Computer,
            priority: Priority::Medium,
            status: $status,
            address: null,
            resolution: null,
            cancelReason: null,
            reopenCount: 0,
            createdAt: $now,
            updatedAt: $now,
            resolvedAt: null,
            closedAt: $closedAt !== null ? new DateTimeImmutable($closedAt) : null,
            activeWorkOrderId: $activeWorkOrder,
        );
    }

    /**
     * @param list<array{int, TechnicianRole, MemberStatus}> $team
     */
    private static function workOrder(WorkOrderStatus $status, array $team = []): WorkOrder
    {
        $now = new DateTimeImmutable('2026-06-01 10:00:00');

        return new WorkOrder(
            id: 3,
            ticketId: 7,
            ticketTitle: 'Impressora parada',
            companyName: 'Empresa',
            category: Category::Computer,
            address: null,
            createdBy: 2,
            createdByName: 'Ari Atendente',
            status: $status,
            priority: Priority::Medium,
            deadlineAt: $now->modify('+1 day'),
            notes: null,
            cancelReason: null,
            createdAt: $now,
            acceptedAt: $team === [] ? null : $now,
            completedAt: null,
            team: array_map(static fn (array $m): WorkOrderMember => new WorkOrderMember(
                technicianId: $m[0],
                name: 'Técnico ' . $m[0],
                phone: null,
                role: $m[1],
                status: $m[2],
                notes: null,
                joinedAt: $now,
                completedAt: $m[2] === MemberStatus::Completed ? $now : null,
                leftAt: $m[2] === MemberStatus::Left ? $now : null,
            ), $team),
        );
    }

    /** "allow", "forbid" (403) ou "invalid" (422), lido pelo efeito de authorize(). */
    private static function outcome(Decision $decision): string
    {
        try {
            $decision->authorize();

            return 'allow';
        } catch (AuthorizationException) {
            return 'forbid';
        } catch (BusinessRuleException) {
            return 'invalid';
        }
    }

    private function policy(): Policy
    {
        return $this->service(Policy::class);
    }

    /**
     * @return iterable<string, array{string, string, TicketStatus, string}>
     */
    public static function ticketActions(): iterable
    {
        // ação, quem, situação do chamado, resultado esperado
        yield 'técnico não abre chamado' => ['createTicket', 'técnico', TicketStatus::Open, 'forbid'];
        yield 'cliente abre chamado' => ['createTicket', 'cliente', TicketStatus::Open, 'allow'];

        yield 'cliente edita o próprio aberto' => ['editTicket', 'cliente', TicketStatus::Open, 'allow'];
        yield 'cliente não edita com o técnico em campo' => ['editTicket', 'cliente', TicketStatus::InProgress, 'invalid'];
        yield 'cliente não edita chamado de outra empresa' => ['editTicket', 'cliente de outra empresa', TicketStatus::Open, 'forbid'];
        yield 'atendente corrige com a OS em andamento' => ['editTicket', 'atendente', TicketStatus::InProgress, 'allow'];
        yield 'atendente não edita encerrado' => ['editTicket', 'atendente', TicketStatus::Closed, 'invalid'];
        yield 'técnico não edita chamado' => ['editTicket', 'técnico', TicketStatus::Open, 'forbid'];

        yield 'prioridade muda em atendimento' => ['changePriority', 'admin', TicketStatus::InProgress, 'allow'];
        yield 'prioridade não muda resolvido' => ['changePriority', 'atendente', TicketStatus::Resolved, 'invalid'];
        yield 'cliente não muda prioridade' => ['changePriority', 'cliente', TicketStatus::Open, 'forbid'];

        yield 'atendente assume da fila' => ['assumeTicket', 'atendente', TicketStatus::Open, 'allow'];
        yield 'reaberto volta a ser assumível' => ['assumeTicket', 'admin', TicketStatus::Reopened, 'allow'];
        yield 'já assumido por outro' => ['assumeTicket', 'atendente', TicketStatus::Assumed, 'invalid'];
        yield 'encerrado não é assumido' => ['assumeTicket', 'atendente', TicketStatus::Closed, 'invalid'];
        yield 'técnico não assume chamado' => ['assumeTicket', 'técnico', TicketStatus::Open, 'forbid'];
        yield 'cliente não assume chamado' => ['assumeTicket', 'cliente', TicketStatus::Open, 'forbid'];

        yield 'transfere em atendimento' => ['transferTicket', 'atendente', TicketStatus::AwaitingTechnician, 'allow'];
        yield 'não transfere da fila' => ['transferTicket', 'atendente', TicketStatus::Open, 'invalid'];
        yield 'técnico não transfere' => ['transferTicket', 'técnico', TicketStatus::Assumed, 'forbid'];

        yield 'cria OS em triagem' => ['createWorkOrder', 'atendente', TicketStatus::Assumed, 'allow'];
        yield 'OS só depois de assumir' => ['createWorkOrder', 'atendente', TicketStatus::Open, 'invalid'];
        yield 'técnico não cria OS' => ['createWorkOrder', 'técnico', TicketStatus::Assumed, 'forbid'];

        yield 'resolve sem visita em triagem' => ['resolveRemotely', 'atendente', TicketStatus::Assumed, 'allow'];
        yield 'não resolve sem visita com OS' => ['resolveRemotely', 'atendente', TicketStatus::InProgress, 'invalid'];
        yield 'cliente não resolve' => ['resolveRemotely', 'cliente', TicketStatus::Assumed, 'forbid'];

        yield 'cliente cancela o próprio' => ['cancelTicket', 'cliente', TicketStatus::Open, 'allow'];
        yield 'não cancela encerrado' => ['cancelTicket', 'atendente', TicketStatus::Closed, 'invalid'];
        yield 'não cancela de outra empresa' => ['cancelTicket', 'cliente de outra empresa', TicketStatus::Open, 'forbid'];
        yield 'técnico não cancela chamado' => ['cancelTicket', 'técnico', TicketStatus::Open, 'forbid'];

        yield 'cliente confirma resolvido' => ['closeTicket', 'cliente', TicketStatus::Resolved, 'allow'];
        yield 'não encerra em atendimento' => ['closeTicket', 'cliente', TicketStatus::InProgress, 'invalid'];
        yield 'técnico não encerra' => ['closeTicket', 'técnico', TicketStatus::Resolved, 'forbid'];

        yield 'cliente reabre resolvido' => ['reopenTicket', 'cliente', TicketStatus::Resolved, 'allow'];
        yield 'não reabre em atendimento' => ['reopenTicket', 'cliente', TicketStatus::InProgress, 'invalid'];
        yield 'atendente não reabre' => ['reopenTicket', 'atendente', TicketStatus::Resolved, 'forbid'];
        yield 'outra empresa não reabre' => ['reopenTicket', 'cliente de outra empresa', TicketStatus::Resolved, 'forbid'];

        yield 'conversa em atendimento' => ['comment', 'cliente', TicketStatus::InProgress, 'allow'];
        yield 'conversa em resolvido' => ['comment', 'cliente', TicketStatus::Resolved, 'allow'];
        yield 'cancelado não recebe comentário' => ['comment', 'atendente', TicketStatus::Cancelled, 'invalid'];

        yield 'anexo em atendimento' => ['uploadAttachment', 'técnico', TicketStatus::InProgress, 'allow'];
        yield 'encerrado não recebe anexo' => ['uploadAttachment', 'cliente', TicketStatus::Closed, 'invalid'];
        yield 'cancelado não recebe anexo' => ['uploadAttachment', 'atendente', TicketStatus::Cancelled, 'invalid'];
    }

    #[DataProvider('ticketActions')]
    public function testTicketActions(string $action, string $who, TicketStatus $status, string $expected): void
    {
        $user = self::person($who);
        $ticket = self::ticket($status);
        $decision = $action === 'createTicket' ? $this->policy()->createTicket($user) : $this->policy()->{$action}($user, $ticket);
        self::assertInstanceOf(Decision::class, $decision);

        self::assertSame($expected, self::outcome($decision), "{$action} por {$who} com o chamado \"{$status->label()}\"");
    }

    public function testWorkOrderCannotBeCreatedTwice(): void
    {
        $decision = $this->policy()->createWorkOrder(self::person('atendente'), self::ticket(TicketStatus::Assumed, activeWorkOrder: 3));

        self::assertSame('invalid', self::outcome($decision));
        self::assertSame('Este chamado já tem uma OS ativa.', $decision->reason);
    }

    public function testClosedTicketReopensOnlyWithinThirtyDays(): void
    {
        $now = $this->clock->now();
        $client = self::person('cliente');

        $day29 = self::ticket(TicketStatus::Closed, closedAt: $now->modify('-29 days')->format('Y-m-d H:i:s'));
        $day31 = self::ticket(TicketStatus::Closed, closedAt: $now->modify('-31 days')->format('Y-m-d H:i:s'));

        self::assertSame('allow', self::outcome($this->policy()->reopenTicket($client, $day29)));
        $late = $this->policy()->reopenTicket($client, $day31);
        self::assertSame('invalid', self::outcome($late));
        self::assertStringContainsString('mais de 30 dias', $late->reason);
    }

    /**
     * @return iterable<string, array{string, string, WorkOrderStatus, list<array{int, TechnicianRole, MemberStatus}>, string}>
     */
    public static function workOrderActions(): iterable
    {
        $primary = [self::TECHNICIAN, TechnicianRole::Primary, MemberStatus::Working];
        $support = [self::TECHNICIAN, TechnicianRole::Support, MemberStatus::Working];
        $otherPrimary = [self::OTHER_TECHNICIAN, TechnicianRole::Primary, MemberStatus::Working];
        $done = [self::TECHNICIAN, TechnicianRole::Primary, MemberStatus::Completed];
        $left = [self::OTHER_TECHNICIAN, TechnicianRole::Support, MemberStatus::Left];
        $full = array_map(static fn (int $id): array => [$id, $id === 40 ? TechnicianRole::Primary : TechnicianRole::Support, MemberStatus::Working], range(40, 44));

        yield 'técnico aceita disponível' => ['acceptWorkOrder', 'técnico', WorkOrderStatus::Available, [], 'allow'];
        yield 'atendente não aceita OS' => ['acceptWorkOrder', 'atendente', WorkOrderStatus::Available, [], 'forbid'];
        yield 'admin não aceita OS' => ['acceptWorkOrder', 'admin', WorkOrderStatus::Available, [], 'forbid'];
        yield 'cliente não aceita OS' => ['acceptWorkOrder', 'cliente', WorkOrderStatus::Available, [], 'forbid'];
        yield 'outro técnico aceitou primeiro' => ['acceptWorkOrder', 'técnico', WorkOrderStatus::InProgress, [$otherPrimary], 'invalid'];
        yield 'já está na OS' => ['acceptWorkOrder', 'técnico', WorkOrderStatus::InProgress, [$primary], 'invalid'];
        yield 'concluída não é aceita' => ['acceptWorkOrder', 'técnico', WorkOrderStatus::Completed, [], 'invalid'];

        yield 'principal chama apoio' => ['addTechnician', 'técnico', WorkOrderStatus::InProgress, [$primary], 'allow'];
        yield 'apoio não chama apoio' => ['addTechnician', 'técnico', WorkOrderStatus::InProgress, [$otherPrimary, $support], 'forbid'];
        yield 'atendente chama apoio' => ['addTechnician', 'atendente', WorkOrderStatus::InProgress, [$otherPrimary], 'allow'];
        yield 'limite de 5 técnicos' => ['addTechnician', 'atendente', WorkOrderStatus::InProgress, $full, 'invalid'];
        yield 'apoio só com OS em andamento' => ['addTechnician', 'atendente', WorkOrderStatus::Available, [], 'invalid'];
        yield 'cliente não chama apoio' => ['addTechnician', 'cliente', WorkOrderStatus::InProgress, [$otherPrimary], 'forbid'];

        yield 'atendente remove técnico' => ['removeTechnician', 'atendente', WorkOrderStatus::InProgress, [$primary], 'allow'];
        yield 'técnico não remove colega' => ['removeTechnician', 'técnico', WorkOrderStatus::InProgress, [$primary, $left], 'forbid'];
        yield 'equipe fixa depois de concluída' => ['removeTechnician', 'admin', WorkOrderStatus::Completed, [$done], 'invalid'];

        yield 'membro sai da OS' => ['leaveWorkOrder', 'técnico', WorkOrderStatus::InProgress, [$primary], 'allow'];
        yield 'quem não está na equipe não sai' => ['leaveWorkOrder', 'técnico', WorkOrderStatus::InProgress, [$otherPrimary], 'forbid'];
        yield 'quem concluiu não sai' => ['leaveWorkOrder', 'técnico', WorkOrderStatus::InProgress, [$done, $otherPrimary], 'invalid'];

        yield 'membro conclui a parte' => ['completeWorkOrderPart', 'técnico', WorkOrderStatus::InProgress, [$support, $otherPrimary], 'allow'];
        yield 'não conclui duas vezes' => ['completeWorkOrderPart', 'técnico', WorkOrderStatus::InProgress, [$done, $otherPrimary], 'invalid'];
        yield 'não conclui OS cancelada' => ['completeWorkOrderPart', 'técnico', WorkOrderStatus::Cancelled, [$primary], 'invalid'];

        yield 'equipe conclui quando só falta decidir' => ['finishWorkOrder', 'atendente', WorkOrderStatus::InProgress, [$done, $left], 'allow'];
        yield 'equipe não conclui com alguém trabalhando' => ['finishWorkOrder', 'atendente', WorkOrderStatus::InProgress, [$primary], 'invalid'];
        yield 'técnico não conclui pela equipe' => ['finishWorkOrder', 'técnico', WorkOrderStatus::InProgress, [$done, $left], 'forbid'];

        yield 'atendente cancela OS ativa' => ['cancelWorkOrder', 'atendente', WorkOrderStatus::Available, [], 'allow'];
        yield 'não cancela OS concluída' => ['cancelWorkOrder', 'admin', WorkOrderStatus::Completed, [$done], 'invalid'];
        yield 'técnico não cancela OS' => ['cancelWorkOrder', 'técnico', WorkOrderStatus::InProgress, [$primary], 'forbid'];
    }

    /**
     * @param list<array{int, TechnicianRole, MemberStatus}> $team
     */
    #[DataProvider('workOrderActions')]
    public function testWorkOrderActions(string $action, string $who, WorkOrderStatus $status, array $team, string $expected): void
    {
        $decision = $this->policy()->{$action}(self::person($who), self::workOrder($status, $team));
        self::assertInstanceOf(Decision::class, $decision);

        self::assertSame($expected, self::outcome($decision), "{$action} por {$who} com a OS \"{$status->label()}\"");
    }

    public function testRefusalsExplainTheReason(): void
    {
        $technician = self::person('técnico');
        $taken = $this->policy()->acceptWorkOrder($technician, self::workOrder(WorkOrderStatus::InProgress, [[self::OTHER_TECHNICIAN, TechnicianRole::Primary, MemberStatus::Working]]));
        $full = $this->policy()->addTechnician(self::person('admin'), self::workOrder(WorkOrderStatus::InProgress, array_map(
            static fn (int $id): array => [$id, TechnicianRole::Support, MemberStatus::Working],
            range(40, 44),
        )));

        self::assertSame('Esta OS já foi aceita por outro técnico.', $taken->reason);
        self::assertSame('Limite de 5 técnicos por OS atingido.', $full->reason);
        self::assertSame('Este chamado já está com Ari Atendente.', $this->policy()->assumeTicket(self::person('atendente'), self::ticket(TicketStatus::Assumed))->reason);
    }
}
