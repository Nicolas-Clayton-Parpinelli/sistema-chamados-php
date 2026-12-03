<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Domain\Limits;
use App\Domain\Role;
use App\Http\Kernel;
use App\Http\Request;
use App\Http\Response;
use App\Security\Csrf;
use App\Security\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Integration\IntegrationTestCase;

/**
 * Requisições completas passando pelo Kernel: rotas, CSRF, autenticação, cabeçalhos e telas.
 */
final class HttpTest extends IntegrationTestCase
{
    /**
     * @param array<string, string> $body
     * @param array<string, string> $headers
     */
    private function request(string $method, string $path, array $body = [], array $headers = []): Response
    {
        $parts = parse_url($path);
        parse_str($parts['query'] ?? '', $query);
        /** @var array<string, mixed> $query */
        $request = new Request($method, $parts['path'] ?? '/', $query, $body, [], $headers + ['user-agent' => 'PHPUnit'], '10.1.1.1', true);

        return $this->service(Kernel::class)->handle($request, nativeSession: false);
    }

    /**
     * @param array<string, string> $body
     */
    private function post(string $path, array $body = []): Response
    {
        return $this->request('POST', $path, $body + ['_token' => $this->service(Csrf::class)->token()]);
    }

    private function loginAs(Role $role): \App\Domain\User
    {
        $user = $this->user($role);
        $response = $this->post('/login', ['email' => $user->email, 'password' => 'Senha123']);
        self::assertSame(303, $response->status);
        self::assertSame('/', $response->header('Location'));

        return $user;
    }

    public function testSecurityHeadersAreAlwaysSent(): void
    {
        $response = $this->request('GET', '/login');

        self::assertSame(200, $response->status);
        self::assertStringContainsString("default-src 'self'", (string) $response->header('Content-Security-Policy'));
        self::assertStringContainsString("frame-ancestors 'none'", (string) $response->header('Content-Security-Policy'));
        self::assertSame('nosniff', $response->header('X-Content-Type-Options'));
        self::assertSame('DENY', $response->header('X-Frame-Options'));
        self::assertNotNull($response->header('Strict-Transport-Security'));
        self::assertSame('no-store, private', $response->header('Cache-Control'));
    }

    public function testGuestsAreRedirectedToLoginAndComeBackAfterIt(): void
    {
        $response = $this->request('GET', '/tickets?status=all');

        self::assertSame(303, $response->status);
        self::assertSame('/login?next=' . rawurlencode('/tickets?status=all'), $response->header('Location'));

        $user = $this->user(Role::Attendant);
        $this->request('GET', '/login?next=' . rawurlencode('/tickets?status=all'));
        $login = $this->post('/login', ['email' => $user->email, 'password' => 'Senha123', 'next' => '/tickets?status=all']);
        self::assertSame('/tickets?status=all', $login->header('Location'));
    }

    public function testNextNeverLeavesTheSite(): void
    {
        $user = $this->user(Role::Attendant);
        $this->request('GET', '/login');
        $login = $this->post('/login', ['email' => $user->email, 'password' => 'Senha123', 'next' => '//evil.example/x']);

        self::assertSame('/', $login->header('Location'));
    }

    public function testAnonymousVisitsToProtectedPagesDoNotCreateSessions(): void
    {
        foreach (['/', '/tickets/1', '/tickets?q=' . str_repeat('x', 7000), '/work-orders', '/nao-existe'] as $path) {
            $this->request('GET', $path);
            // Nada útil na sessão = nada gravado no banco (robô abrindo páginas não enche a tabela).
            self::assertTrue($this->service(Session::class)->isDisposable(), $path);
        }
    }

    public function testPostWithoutCsrfTokenIsRejected(): void
    {
        $user = $this->user(Role::Attendant);
        $response = $this->request('POST', '/login', ['email' => $user->email, 'password' => 'Senha123']);

        self::assertSame(419, $response->status);
        self::assertNull($this->service(Session::class)->get('auth.user_id'));
    }

    public function testLoginWithWrongPasswordReturnsToForm(): void
    {
        $user = $this->user(Role::Attendant);
        $response = $this->post('/login', ['email' => $user->email, 'password' => 'errada']);

        self::assertSame('/login', $response->header('Location'));
        self::assertSame('E-mail ou senha incorretos.', $this->service(Session::class)->getFlash('error'));
    }

    /**
     * @return iterable<string, array{Role, string}>
     */
    public static function dashboards(): iterable
    {
        yield 'administrador' => [Role::Admin, 'Fila de triagem'];
        yield 'técnico' => [Role::Technician, 'Minhas OS em andamento'];
        yield 'cliente' => [Role::Client, 'Chamados recentes'];
    }

    #[DataProvider('dashboards')]
    public function testEachRoleSeesItsOwnDashboard(Role $role, string $text): void
    {
        $this->loginAs($role);
        $response = $this->request('GET', '/');

        self::assertSame(200, $response->status);
        self::assertStringContainsString($text, $response->body);
    }

    public function testRoleRestrictedPagesReturn403(): void
    {
        $this->loginAs(Role::Attendant);

        self::assertSame(403, $this->request('GET', '/users')->status);
        self::assertSame(403, $this->request('GET', '/audit')->status);
        self::assertSame(200, $this->request('GET', '/reports')->status);
    }

    public function testClientOpensTicketThroughTheForm(): void
    {
        $this->loginAs(Role::Client);

        $response = $this->post('/tickets', $this->ticketInput());

        $id = $this->db->fetchInt('SELECT max(id) FROM tickets');
        self::assertSame(303, $response->status);
        self::assertSame("/tickets/{$id}", $response->header('Location'));
        $page = $this->request('GET', "/tickets/{$id}");
        self::assertSame(200, $page->status);
        self::assertStringContainsString('Impressora não imprime', $page->body);
    }

    public function testValidationErrorsGoBackToTheFormWithOldInput(): void
    {
        $this->loginAs(Role::Client);

        $response = $this->request('POST', '/tickets', ['_token' => $this->service(Csrf::class)->token(), 'title' => 'Oi'], ['referer' => 'https://app.example/tickets/new']);

        self::assertSame('/tickets/new', $response->header('Location'));
        $session = $this->service(Session::class);
        self::assertArrayHasKey('description', (array) $session->getFlash('errors'));
        self::assertSame('Oi', ((array) $session->getFlash('old'))['title'] ?? null);
    }

    public function testFieldWithHintAndErrorAnnouncesBothInOneAttribute(): void
    {
        $this->loginAs(Role::Admin);

        $this->request('POST', '/users', ['_token' => $this->service(Csrf::class)->token(), 'name' => 'Novo', 'email' => 'novo@example.com', 'role' => 'attendant', 'password' => '123'], ['referer' => 'https://app.example/users/new']);
        $page = $this->request('GET', '/users/new');

        if (preg_match('/<input[^>]*id="password"[^>]*>/', $page->body, $match) !== 1) {
            self::fail('Campo de senha não encontrado.');
        }
        $input = $match[0];
        self::assertSame(1, substr_count($input, 'aria-describedby='), 'Atributo repetido: o leitor de tela anunciaria só um deles.');
        self::assertStringContainsString('aria-describedby="pw-hint password-error"', $input);
        self::assertStringContainsString('aria-invalid="true"', $input);
        self::assertSame([], Html::duplicateAttributes($page->body));
    }

    public function testUserContentIsEscapedInPages(): void
    {
        $this->loginAs(Role::Client);
        $this->post('/tickets', $this->ticketInput(['title' => '<script>alert(1)</script> título']));

        $page = $this->request('GET', '/tickets/' . $this->db->fetchInt('SELECT max(id) FROM tickets'));

        self::assertStringNotContainsString('<script>alert(1)</script>', $page->body);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page->body);
    }

    public function testUnknownRouteAndForeignTicketReturn404(): void
    {
        $owner = $this->user(Role::Client);
        $foreign = $this->service(\App\Service\TicketService::class)->open($owner, $this->ticketInput());
        $this->loginAs(Role::Client);

        self::assertSame(404, $this->request('GET', '/nao-existe')->status);
        self::assertSame(404, $this->request('GET', "/tickets/{$foreign}")->status, 'chamado de outra empresa "não existe"');
        self::assertSame(405, $this->request('GET', "/tickets/{$foreign}/assume")->status);
    }

    public function testNotificationSummaryIsJson(): void
    {
        $this->loginAs(Role::Attendant);

        $response = $this->request('GET', '/notifications/summary', [], ['accept' => 'application/json']);

        self::assertSame(200, $response->status);
        self::assertSame(['unread' => 0], json_decode($response->body, true));
    }

    public function testHealthEndpoint(): void
    {
        $response = $this->request('GET', '/health');

        self::assertSame(200, $response->status);
        self::assertSame(['status' => 'ok'], json_decode($response->body, true));
    }

    public function testLogoutEndsSession(): void
    {
        $this->loginAs(Role::Technician);
        $this->post('/logout');

        self::assertSame(303, $this->request('GET', '/')->status);
    }

    public function testForgedFormsAndForbiddenPagesAreAudited(): void
    {
        $client = $this->loginAs(Role::Client);

        self::assertSame(419, $this->request('POST', '/tickets', $this->ticketInput())->status);
        self::assertSame(403, $this->request('GET', '/users')->status);

        self::assertSame(1, $this->countRows('audit_logs', "action = 'csrf.failed' AND user_id = ?", [$client->id]));
        self::assertSame(1, $this->countRows('audit_logs', "action = 'access.denied' AND details = 'GET /users'"));
    }

    public function testJsonClientsReceiveJsonErrors(): void
    {
        $json = ['accept' => 'application/json'];

        $guest = $this->request('GET', '/notifications/summary', [], $json);
        self::assertSame(401, $guest->status);
        self::assertSame('application/json; charset=utf-8', $guest->header('Content-Type'));

        $this->loginAs(Role::Client);
        $forbidden = $this->request('GET', '/users', [], $json);
        self::assertSame(403, $forbidden->status);
        self::assertArrayHasKey('error', (array) json_decode($forbidden->body, true));

        $invalid = $this->request('POST', '/tickets', ['_token' => $this->service(Csrf::class)->token(), 'title' => 'Oi'], $json);
        self::assertSame(422, $invalid->status);
        self::assertArrayHasKey('description', (array) (json_decode($invalid->body, true)['errors'] ?? []));
    }

    public function testBackRedirectIgnoresForeignReferer(): void
    {
        $this->loginAs(Role::Client);

        $response = $this->request('POST', '/tickets', ['_token' => $this->service(Csrf::class)->token()], ['referer' => 'https://evil.example//phishing']);

        self::assertSame('/', $response->header('Location'));
    }

    public function testTicketPageShowsOnlyAllowedActions(): void
    {
        $client = $this->user(Role::Client);
        $ticketId = $this->service(\App\Service\TicketService::class)->open($client, $this->ticketInput());
        $this->loginAs(Role::Attendant);

        $page = $this->request('GET', "/tickets/{$ticketId}")->body;

        self::assertStringContainsString('Assumir chamado', $page);
        self::assertStringNotContainsString('Criar ordem de serviço', $page, 'só depois de assumir');
        self::assertStringContainsString('Nota interna', $page);
    }

    public function testOversizedInputIsNotStoredInTheSession(): void
    {
        $this->loginAs(Role::Client);

        $this->request('POST', '/tickets', ['_token' => $this->service(Csrf::class)->token(), 'title' => str_repeat('x', 200_000)]);

        $old = (array) $this->service(Session::class)->getFlash('old');
        self::assertSame(Limits::TEXT_MAX, mb_strlen((string) ($old['title'] ?? '')));
        self::assertArrayNotHasKey('_token', $old);
    }

    public function testForbiddenActionIs403ButInvalidStateExplainsWhy(): void
    {
        $client = $this->user(Role::Client);
        $ticketId = $this->service(\App\Service\TicketService::class)->open($client, $this->ticketInput());
        $owner = $this->user(Role::Attendant, name: 'Marina Souza');
        $this->service(\App\Service\TicketService::class)->assume($owner, $ticketId);

        // Atendente: pode assumir chamados, mas este já tem dono → volta com o motivo (não é 403).
        $this->loginAs(Role::Attendant);
        $response = $this->post("/tickets/{$ticketId}/assume");
        self::assertSame(303, $response->status);
        self::assertSame('Este chamado já está com Marina Souza.', $this->service(Session::class)->getFlash('error'));
        self::assertSame(0, $this->countRows('audit_logs', "action = 'access.denied'"));

        // Cliente: assumir não é ação do perfil dele → 403 auditado.
        $this->post('/logout');
        $this->post('/login', ['email' => $client->email, 'password' => 'Senha123']);
        self::assertSame(403, $this->post("/tickets/{$ticketId}/assume")->status);
        self::assertSame(1, $this->countRows('audit_logs', "action = 'access.denied'"));
    }

    public function testBusinessRuleOnGetShowsAPageInsteadOfRedirectingToItself(): void
    {
        $client = $this->user(Role::Client);
        $tickets = $this->service(\App\Service\TicketService::class);
        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->cancel($client, $ticketId, 'Resolvemos por conta própria');
        $this->loginAs(Role::Attendant);

        $response = $this->request('GET', "/tickets/{$ticketId}/edit");

        self::assertSame(422, $response->status);
        self::assertNull($response->header('Location'));
        self::assertStringContainsString('não pode', $response->body);
        self::assertStringContainsString('href="/tickets/' . $ticketId . '"', $response->body, 'A página de aviso leva de volta ao chamado.');
        self::assertStringNotContainsString('Voltar ao chamado', $this->request('GET', '/tickets/999999/edit')->body, 'No 404 o próprio chamado pode não existir.');
    }

    public function testRejectedActionFormKeepsTheTypedTextAndReopens(): void
    {
        $client = $this->user(Role::Client);
        $attendant = $this->user(Role::Attendant);
        $tickets = $this->service(\App\Service\TicketService::class);
        $ticketId = $tickets->open($client, $this->ticketInput());
        $tickets->assume($attendant, $ticketId);
        $tickets->resolveRemotely($attendant, $ticketId, 'Senha redefinida por acesso remoto.');
        $this->post('/login', ['email' => $client->email, 'password' => 'Senha123']);

        // Só espaços passam no minlength do navegador, mas o servidor recusa.
        $this->post("/tickets/{$ticketId}/reopen", ['_form' => 'reopen', 'reason' => str_repeat(' ', 30)]);
        $page = $this->request('GET', "/tickets/{$ticketId}")->body;

        self::assertMatchesRegularExpression('#<details class="action" open>\s*<summary>.{0,300}?Reabrir chamado#s', $page);
        self::assertStringContainsString('id="reason-error"', $page);
        self::assertStringContainsString('aria-describedby="reopen-hint reason-error"', $page);
    }

    public function testAttachmentRevalidationAnswers304WithoutTheContent(): void
    {
        $client = $this->user(Role::Client);
        $ticketId = $this->service(\App\Service\TicketService::class)->open($client, $this->ticketInput());
        $this->db->execute(
            "INSERT INTO attachments (ticket_id, uploaded_by, original_name, mime_type, size_bytes, sha256, content, created_at)
             VALUES (?, ?, 'log.txt', 'text/plain', 3, encode(sha256('abc'::bytea), 'hex'), 'abc'::bytea, now())",
            [$ticketId, $client->id],
        );
        $attachmentId = $this->db->fetchInt('SELECT id FROM attachments WHERE ticket_id = ?', [$ticketId]);
        $this->post('/login', ['email' => $client->email, 'password' => 'Senha123']);

        $first = $this->request('GET', "/attachments/{$attachmentId}");
        $etag = (string) $first->header('ETag');
        self::assertSame(200, $first->status);
        self::assertSame('abc', $first->body);
        self::assertSame('private, max-age=3600', $first->header('Cache-Control'));

        $again = $this->request('GET', "/attachments/{$attachmentId}", [], ['if-none-match' => $etag]);
        self::assertSame(304, $again->status);
        self::assertSame('', $again->body);
        self::assertSame($etag, $again->header('ETag'));

        // A permissão é conferida a cada revalidação: quem não vê o chamado não recebe nem o 304.
        $this->post('/logout');
        $this->loginAs(Role::Client);
        self::assertSame(404, $this->request('GET', "/attachments/{$attachmentId}", [], ['if-none-match' => $etag])->status);
    }

    public function testDeniedAccessIsAuditedOncePerPersonEvenBehindTheSameIp(): void
    {
        // Duas pessoas da mesma empresa (mesmo IP) batendo em página proibida: cada uma tem o seu registro.
        $statuses = [];
        $this->loginAs(Role::Attendant);
        $statuses[] = $this->request('GET', '/users')->status;
        $statuses[] = $this->request('GET', '/users')->status;
        $this->post('/logout');
        $this->loginAs(Role::Attendant);
        $statuses[] = $this->request('GET', '/users')->status;

        self::assertSame([403, 403, 403], $statuses);

        self::assertSame(2, $this->countRows('audit_logs', "action = 'access.denied'"));
        self::assertSame(2, $this->countRows('audit_logs', "action = 'access.denied' AND user_id IS NOT NULL"));
    }

    public function testAnonymousNoiseIsAuditedOncePerWindow(): void
    {
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(419, $this->request('POST', '/login', ['email' => 'x@y.example', 'password' => 'z'])->status);
        }

        self::assertSame(1, $this->countRows('audit_logs', "action = 'csrf.failed'"));
        $this->clock->travel('+11 minutes');
        $this->request('POST', '/login', ['email' => 'x@y.example', 'password' => 'z']);
        self::assertSame(2, $this->countRows('audit_logs', "action = 'csrf.failed'"));
    }
}
