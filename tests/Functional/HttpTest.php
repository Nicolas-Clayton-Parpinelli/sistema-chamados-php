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

    public function testGuestsAreRedirectedToLogin(): void
    {
        $response = $this->request('GET', '/tickets');

        self::assertSame(303, $response->status);
        self::assertSame('/login', $response->header('Location'));
        self::assertSame('/tickets', $this->service(Session::class)->get('auth.intended'));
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

    public function testEachRoleSeesItsOwnDashboard(): void
    {
        $expectations = [
            [Role::Admin, 'Fila de triagem'],
            [Role::Technician, 'Minhas OS em andamento'],
            [Role::Client, 'Chamados recentes'],
        ];
        foreach ($expectations as [$role, $text]) {
            $this->setUp();
            $this->loginAs($role);
            $response = $this->request('GET', '/');
            self::assertSame(200, $response->status);
            self::assertStringContainsString($text, $response->body);
        }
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

        self::assertSame(303, $response->status);
        self::assertSame('/tickets/1', $response->header('Location'));
        $page = $this->request('GET', '/tickets/1');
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

    public function testUserContentIsEscapedInPages(): void
    {
        $this->loginAs(Role::Client);
        $this->post('/tickets', $this->ticketInput(['title' => '<script>alert(1)</script> título']));

        $page = $this->request('GET', '/tickets/1');

        self::assertStringNotContainsString('<script>alert(1)</script>', $page->body);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page->body);
    }

    public function testUnknownRouteAndForeignTicketReturn404(): void
    {
        $owner = $this->user(Role::Client);
        $this->service(\App\Service\TicketService::class)->open($owner, $this->ticketInput());
        $this->loginAs(Role::Client);

        self::assertSame(404, $this->request('GET', '/nao-existe')->status);
        self::assertSame(404, $this->request('GET', '/tickets/1')->status);
        self::assertSame(405, $this->request('GET', '/tickets/1/assume')->status);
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
        $this->service(\App\Service\TicketService::class)->open($client, $this->ticketInput());
        $this->loginAs(Role::Attendant);

        $page = $this->request('GET', '/tickets/1')->body;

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
}
