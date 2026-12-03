<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Domain\Role;
use App\Domain\User;
use App\Http\Kernel;
use App\Http\Request;
use App\Http\Response;
use App\Security\Csrf;
use App\Security\Session;
use App\Service\TicketService;
use App\Service\WorkOrderService;
use App\Support\UploadedFile;
use Tests\Integration\IntegrationTestCase;

/**
 * Cada ação de formulário (POST) de ponta a ponta: rota, CSRF, controller lendo os campos certos,
 * serviço e efeito no banco. Um nome de campo trocado no controller ("motivo" em vez de "reason")
 * passa nos testes de serviço, mas falha aqui.
 */
final class ActionsTest extends IntegrationTestCase
{
    private ?User $current = null;

    /**
     * @param array<string, string> $body
     * @param array<string, list<UploadedFile>> $files
     */
    private function post(string $path, array $body = [], array $files = []): Response
    {
        $body += ['_token' => $this->service(Csrf::class)->token()];
        $request = new Request('POST', $path, [], $body, $files, ['user-agent' => 'PHPUnit', 'referer' => 'https://app.example' . $path], '10.3.3.3', true);

        return $this->service(Kernel::class)->handle($request, nativeSession: false);
    }

    private function get(string $path): Response
    {
        return $this->service(Kernel::class)->handle(new Request('GET', $path, [], [], [], ['user-agent' => 'PHPUnit'], '10.3.3.3', true), nativeSession: false);
    }

    private function actAs(User $user): void
    {
        if ($this->current !== null) {
            $this->post('/logout');
        }
        $response = $this->post('/login', ['email' => $user->email, 'password' => 'Senha123']);
        self::assertSame('/', $response->header('Location'), "login de {$user->name}");
        $this->current = $user;
    }

    /** Redirecionou de volta com aviso de sucesso (e não com erro). */
    private function assertDone(Response $response, string $location): void
    {
        $session = $this->service(Session::class);
        $error = $session->getFlash('error');
        self::assertNull($error, 'Erro inesperado: ' . (is_string($error) ? $error : json_encode($session->getFlash('errors'))));
        self::assertSame(303, $response->status);
        self::assertSame($location, $response->header('Location'));
    }

    private function column(string $sql, int $id): mixed
    {
        return $this->db->fetchValue($sql, [$id]);
    }

    /** @return array{int, User, User} chamado, cliente e atendente responsável */
    private function assumedTicket(): array
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $tickets = $this->service(TicketService::class);
        $id = $tickets->open($client, $this->ticketInput());
        $tickets->assume($attendant, $id);

        return [$id, $client, $attendant];
    }

    /** @return array{int, int, User, User} chamado, OS em andamento, atendente e técnico principal */
    private function workOrderInProgress(): array
    {
        [$ticketId, , $attendant] = $this->assumedTicket();
        $technician = $this->user(Role::Technician);
        $workOrders = $this->service(WorkOrderService::class);
        $workOrderId = $workOrders->create($attendant, $ticketId, null);
        $workOrders->accept($technician, $workOrderId);

        return [$ticketId, $workOrderId, $attendant, $technician];
    }

    // ---- Chamado -----------------------------------------------------------

    public function testClientEditsTheTicket(): void
    {
        $client = $this->user(Role::Client);
        $id = $this->service(TicketService::class)->open($client, $this->ticketInput());
        $this->actAs($client);

        $response = $this->post("/tickets/{$id}", $this->ticketInput(['title' => 'Impressora fiscal travada']));

        $this->assertDone($response, "/tickets/{$id}");
        self::assertSame('Impressora fiscal travada', $this->column('SELECT title FROM tickets WHERE id = ?', $id));
    }

    public function testAttendantAssumesFromTheQueue(): void
    {
        $id = $this->service(TicketService::class)->open($this->user(Role::Client), $this->ticketInput());
        $attendant = $this->user(Role::Attendant);
        $this->actAs($attendant);

        $this->assertDone($this->post("/tickets/{$id}/assume"), "/tickets/{$id}");
        self::assertSame($attendant->id, $this->column('SELECT assigned_to FROM tickets WHERE id = ?', $id));
    }

    public function testTicketIsTransferredToTheChosenAttendant(): void
    {
        [$id, , $attendant] = $this->assumedTicket();
        $colleague = $this->user(Role::Attendant);
        $this->actAs($attendant);

        $this->assertDone($this->post("/tickets/{$id}/transfer", ['owner_id' => (string) $colleague->id]), "/tickets/{$id}");
        self::assertSame($colleague->id, $this->column('SELECT assigned_to FROM tickets WHERE id = ?', $id));
    }

    public function testRemoteResolutionKeepsTheTypedSolution(): void
    {
        [$id, , $attendant] = $this->assumedTicket();
        $this->actAs($attendant);

        $this->assertDone($this->post("/tickets/{$id}/resolve", ['resolution' => 'Driver reinstalado por acesso remoto.']), "/tickets/{$id}");
        self::assertSame('Driver reinstalado por acesso remoto.', $this->column('SELECT resolution FROM tickets WHERE id = ?', $id));
        self::assertSame('resolved', $this->ticketStatus($id));
    }

    public function testClientCancelsWithAReason(): void
    {
        $client = $this->user(Role::Client);
        $id = $this->service(TicketService::class)->open($client, $this->ticketInput());
        $this->actAs($client);

        $this->assertDone($this->post("/tickets/{$id}/cancel", ['reason' => 'Resolvemos por conta própria']), "/tickets/{$id}");
        self::assertSame('Resolvemos por conta própria', $this->column('SELECT cancel_reason FROM tickets WHERE id = ?', $id));
    }

    public function testClientConfirmsTheSolutionAndThenReopensIt(): void
    {
        [$id, $client, $attendant] = $this->assumedTicket();
        $this->service(TicketService::class)->resolveRemotely($attendant, $id, 'Senha redefinida por acesso remoto.');
        $this->actAs($client);

        $this->assertDone($this->post("/tickets/{$id}/close"), "/tickets/{$id}");
        self::assertSame('closed', $this->ticketStatus($id));

        $this->assertDone($this->post("/tickets/{$id}/reopen", ['reason' => 'A impressora voltou a travar hoje cedo.']), "/tickets/{$id}");
        self::assertSame('reopened', $this->ticketStatus($id));
        self::assertSame(1, $this->countRows('ticket_events', "ticket_id = ? AND action = 'ticket.reopened' AND description LIKE '%voltou a travar%'", [$id]));
    }

    public function testInternalNoteFromTheTeamStaysInternal(): void
    {
        [$id, , $attendant] = $this->assumedTicket();
        $this->actAs($attendant);

        $this->assertDone($this->post("/tickets/{$id}/comments", ['body' => 'Cliente com contrato vencido.', 'internal' => '1']), "/tickets/{$id}#comentarios");
        $this->assertDone($this->post("/tickets/{$id}/comments", ['body' => 'Já estamos verificando.']), "/tickets/{$id}#comentarios");

        self::assertSame(
            [['body' => 'Cliente com contrato vencido.', 'is_internal' => true], ['body' => 'Já estamos verificando.', 'is_internal' => false]],
            $this->db->fetchAll('SELECT body, is_internal FROM ticket_comments WHERE ticket_id = ? ORDER BY id', [$id]),
        );
    }

    public function testAttachmentIsUploadedThroughTheForm(): void
    {
        [$id, $client] = $this->assumedTicket();
        $path = (string) tempnam(sys_get_temp_dir(), 'anexo');
        file_put_contents($path, "log da impressora\n");
        $this->actAs($client);

        $response = $this->post("/tickets/{$id}/attachments", [], ['attachments' => [new UploadedFile('erro.txt', $path, (int) filesize($path), UPLOAD_ERR_OK, requireHttpUpload: false)]]);
        unlink($path);

        $this->assertDone($response, "/tickets/{$id}#anexos");
        self::assertSame('erro.txt', $this->db->fetchValue('SELECT original_name FROM attachments WHERE ticket_id = ?', [$id]));
    }

    // ---- Ordem de serviço --------------------------------------------------

    public function testAttendantCreatesWorkOrderWithInstructions(): void
    {
        [$id, , $attendant] = $this->assumedTicket();
        $this->actAs($attendant);

        $this->assertDone($this->post("/tickets/{$id}/work-orders", ['notes' => 'Levar cabo USB reserva.']), "/tickets/{$id}#os");
        self::assertSame('Levar cabo USB reserva.', $this->db->fetchValue('SELECT notes FROM work_orders WHERE ticket_id = ?', [$id]));
    }

    public function testTechnicianAcceptsAndOpensTheWorkOrderLink(): void
    {
        [$ticketId, , $attendant] = $this->assumedTicket();
        $workOrderId = $this->service(WorkOrderService::class)->create($attendant, $ticketId, null);
        $technician = $this->user(Role::Technician);
        $this->actAs($technician);

        $this->assertDone($this->post("/work-orders/{$workOrderId}/accept"), "/tickets/{$ticketId}#os");
        self::assertSame('in_progress', $this->column('SELECT status FROM work_orders WHERE id = ?', $workOrderId));
        // O link curto da OS (notificações, e-mail) leva ao chamado.
        self::assertSame("/tickets/{$ticketId}#os", $this->get("/work-orders/{$workOrderId}")->header('Location'));
    }

    public function testPrimaryCallsSupportAndStaffRemovesHimWithAReason(): void
    {
        [$ticketId, $workOrderId, $attendant, $primary] = $this->workOrderInProgress();
        $support = $this->user(Role::Technician);
        $this->actAs($primary);

        $this->assertDone($this->post("/work-orders/{$workOrderId}/technicians", ['technician_id' => (string) $support->id]), "/tickets/{$ticketId}#os");
        self::assertSame(2, $this->countRows('work_order_technicians', "work_order_id = ? AND status = 'working'", [$workOrderId]));

        $this->actAs($attendant);
        $this->assertDone($this->post("/work-orders/{$workOrderId}/technicians/{$support->id}/remove", ['reason' => 'Não foi mais necessário']), "/tickets/{$ticketId}#os");
        self::assertSame('Não foi mais necessário', $this->db->fetchValue('SELECT leave_reason FROM work_order_technicians WHERE technician_id = ?', [$support->id]));
    }

    public function testTechnicianLeavesWithAReason(): void
    {
        [$ticketId, $workOrderId, , $technician] = $this->workOrderInProgress();
        $this->actAs($technician);

        $this->assertDone($this->post("/work-orders/{$workOrderId}/leave", ['reason' => 'Emergência em outro cliente']), '/work-orders?tab=mine');
        self::assertSame('Emergência em outro cliente', $this->db->fetchValue('SELECT leave_reason FROM work_order_technicians WHERE technician_id = ?', [$technician->id]));
        self::assertSame('available', $this->column('SELECT status FROM work_orders WHERE id = ?', $workOrderId));
        self::assertSame('awaiting_technician', $this->ticketStatus($ticketId));
    }

    public function testTechnicianCompletesHisPart(): void
    {
        [$ticketId, $workOrderId, , $technician] = $this->workOrderInProgress();
        $this->actAs($technician);

        $this->assertDone($this->post("/work-orders/{$workOrderId}/complete", ['notes' => 'Troquei o cabo e testei a impressão.']), "/tickets/{$ticketId}#os");
        self::assertSame('Troquei o cabo e testei a impressão.', $this->db->fetchValue('SELECT notes FROM work_order_technicians WHERE technician_id = ?', [$technician->id]));
        self::assertSame('resolved', $this->ticketStatus($ticketId));
    }

    public function testLateCompletionSendsTheDelayReasonInItsOwnField(): void
    {
        [$ticketId, $workOrderId, , $technician] = $this->workOrderInProgress();
        $this->clock->travel('+5 hours');
        $this->actAs($technician);

        $response = $this->post("/work-orders/{$workOrderId}/complete", ['notes' => 'Placa trocada e testada.', 'delay_reason' => 'A placa chegou do fornecedor só hoje cedo.']);

        $this->assertDone($response, "/tickets/{$ticketId}#os");
        self::assertSame('A placa chegou do fornecedor só hoje cedo.', $this->db->fetchValue('SELECT delay_reason FROM work_order_technicians WHERE technician_id = ?', [$technician->id]));
    }

    public function testStaffFinishesWhenOnlyTheDecisionIsLeft(): void
    {
        [$ticketId, $workOrderId, $attendant, $primary] = $this->workOrderInProgress();
        $support = $this->user(Role::Technician);
        $workOrders = $this->service(WorkOrderService::class);
        $workOrders->addTechnician($primary, $workOrderId, $support->id);
        $workOrders->completePart($primary, $workOrderId, 'Parte principal feita e testada.');
        $workOrders->leave($support, $workOrderId, 'Chamado para outra urgência');
        $this->actAs($attendant);

        $this->assertDone($this->post("/work-orders/{$workOrderId}/finish", ['justification' => 'O apoio não era necessário, tudo testado com o cliente.']), "/tickets/{$ticketId}#os");
        self::assertSame('completed', $this->column('SELECT status FROM work_orders WHERE id = ?', $workOrderId));
    }

    public function testStaffCancelsTheWorkOrderWithAReason(): void
    {
        [$ticketId, $workOrderId, $attendant] = $this->workOrderInProgress();
        $this->actAs($attendant);

        $this->assertDone($this->post("/work-orders/{$workOrderId}/cancel", ['reason' => 'Cliente pediu para remarcar']), "/tickets/{$ticketId}#os");
        self::assertSame('Cliente pediu para remarcar', $this->column('SELECT cancel_reason FROM work_orders WHERE id = ?', $workOrderId));
    }

    // ---- Notificações e perfil ---------------------------------------------

    public function testOpeningANotificationMarksItReadAndGoesToTheTicket(): void
    {
        [$ticketId, $client, $attendant] = $this->assumedTicket();
        $this->service(TicketService::class)->comment($attendant, $ticketId, 'Pode reiniciar a impressora?', false);
        $notification = $this->db->fetchInt('SELECT id FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$client->id]);
        $this->actAs($client);

        self::assertSame("/tickets/{$ticketId}", $this->post("/notifications/{$notification}/open")->header('Location'));
        self::assertNotNull($this->column('SELECT read_at FROM notifications WHERE id = ?', $notification));

        $this->post('/notifications/read-all');
        self::assertSame(0, $this->countRows('notifications', 'user_id = ? AND read_at IS NULL', [$client->id]));
    }

    public function testProfileAndPasswordAreChangedThroughTheForms(): void
    {
        $user = $this->user(Role::Attendant);
        $this->actAs($user);

        $this->assertDone($this->post('/profile', ['name' => 'Ana Paula Souza', 'phone' => '(18) 99999-0000']), '/profile');
        self::assertSame('Ana Paula Souza', $this->column('SELECT name FROM users WHERE id = ?', $user->id));

        $this->post('/profile/password', ['current_password' => 'Senha123', 'password' => 'NovaSenha456', 'password_confirmation' => 'NovaSenha456']);
        $hash = (string) $this->column('SELECT password_hash FROM users WHERE id = ?', $user->id);
        self::assertTrue(password_verify('NovaSenha456', $hash));
    }

    // ---- Administração -----------------------------------------------------

    public function testAdminCreatesEditsAndDeactivatesAUser(): void
    {
        $admin = $this->user(Role::Admin);
        $this->actAs($admin);

        $this->assertDone($this->post('/users', ['name' => 'Bruno Lima', 'email' => 'bruno@empresa.example', 'role' => 'technician', 'password' => 'Senha123', 'password_confirmation' => 'Senha123']), '/users');
        $id = $this->db->fetchInt("SELECT id FROM users WHERE email = 'bruno@empresa.example'");

        $this->assertDone($this->post("/users/{$id}", ['name' => 'Bruno Lima Santos', 'email' => 'bruno@empresa.example', 'role' => 'attendant']), '/users');
        self::assertSame(['name' => 'Bruno Lima Santos', 'role' => 'attendant'], $this->db->fetchOne('SELECT name, role FROM users WHERE id = ?', [$id]));

        $this->assertDone($this->post("/users/{$id}/toggle", ['active' => '0']), '/users');
        self::assertFalse((bool) $this->column('SELECT is_active FROM users WHERE id = ?', $id));
    }

    public function testAdminSeesALockedLoginAndUnlocksIt(): void
    {
        $locked = $this->user(Role::Attendant);
        $throttle = $this->service(\App\Security\LoginThrottle::class);
        for ($i = 0; $i < \App\Security\LoginThrottle::MAX_PER_EMAIL; $i++) {
            $throttle->hit($locked->email, "172.20.0.{$i}");
        }
        $this->actAs($this->user(Role::Admin));

        self::assertStringContainsString('Login bloqueado', $this->get('/users')->body);
        $this->assertDone($this->post("/users/{$locked->id}/unlock"), '/users');
        self::assertStringNotContainsString('Login bloqueado', $this->get('/users')->body);
    }

    public function testAdminCreatesEditsAndDeactivatesACompany(): void
    {
        $admin = $this->user(Role::Admin);
        $this->actAs($admin);

        $this->assertDone($this->post('/companies', ['name' => 'Mercado Bom Preço', 'cnpj' => '11.444.777/0001-61', 'email' => 'contato@bompreco.example', 'state' => 'SP']), '/companies');
        $id = $this->db->fetchInt("SELECT id FROM companies WHERE cnpj = '11444777000161'");

        $this->assertDone($this->post("/companies/{$id}", ['name' => 'Mercado Bom Preço Ltda', 'cnpj' => '11444777000161', 'email' => 'contato@bompreco.example', 'city' => 'Araçatuba', 'state' => 'SP']), '/companies');
        self::assertSame(['name' => 'Mercado Bom Preço Ltda', 'city' => 'Araçatuba'], $this->db->fetchOne('SELECT name, city FROM companies WHERE id = ?', [$id]));

        $this->assertDone($this->post("/companies/{$id}/toggle", ['active' => '0']), '/companies');
        self::assertFalse((bool) $this->column('SELECT is_active FROM companies WHERE id = ?', $id));
    }
}
