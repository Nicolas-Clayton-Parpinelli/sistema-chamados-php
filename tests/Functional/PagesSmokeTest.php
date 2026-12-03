<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Database\DemoSeeder;
use App\Http\Kernel;
use App\Http\Request;
use App\Http\Response;
use App\Security\Auth;
use App\Security\Csrf;
use App\Security\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Integration\IntegrationTestCase;

/**
 * Teste de fumaça: com o cenário de demonstração carregado, cada perfil abre todas as
 * telas que tem direito e recebe 200; as que não tem direito respondem 403/404.
 */
final class PagesSmokeTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Usa o mesmo cenário da demonstração pública.
        (new DemoSeeder($this->db, $this->clock))->run();
    }

    private function get(string $path): Response
    {
        $parts = parse_url($path);
        parse_str($parts['query'] ?? '', $query);
        /** @var array<string, mixed> $query */
        $request = new Request('GET', $parts['path'] ?? '/', $query, [], [], ['user-agent' => 'PHPUnit'], '10.2.2.2', true);

        return $this->service(Kernel::class)->handle($request, nativeSession: false);
    }

    private function login(string $email): void
    {
        $this->service(Session::class)->invalidate();
        $this->service(Auth::class)->refresh();
        $token = $this->service(Csrf::class)->token();
        $request = new Request('POST', '/login', [], ['_token' => $token, 'email' => $email, 'password' => DemoSeeder::PASSWORD], [], [], '10.2.2.2', true);
        $response = $this->service(Kernel::class)->handle($request, nativeSession: false);
        self::assertSame('/', $response->header('Location'), "login de {$email}");
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function pagesByRole(): iterable
    {
        yield 'administrador' => [DemoSeeder::ACCOUNTS['admin'], [
            '/', '/tickets', '/tickets?status=all', '/tickets?status=queue', '/tickets?q=impressora', '/tickets?q=5', '/tickets?scope=mine',
            '/tickets/new', '/tickets/1', '/tickets/5', '/tickets/6', '/tickets/8', '/tickets/9', '/tickets/1/edit',
            '/work-orders', '/work-orders?status=overdue', '/work-orders?status=completed', '/work-orders?status=all',
            '/notifications', '/profile', '/users', '/users?role=technician', '/users/new', '/users/1/edit',
            '/companies', '/companies/new', '/companies/1/edit', '/reports', '/reports?days=7', '/reports?days=90', '/audit',
        ], []];
        yield 'atendente' => [DemoSeeder::ACCOUNTS['attendant'], ['/', '/tickets', '/tickets/3', '/work-orders', '/reports'], ['/users', '/audit', '/companies']];
        yield 'técnico' => [DemoSeeder::ACCOUNTS['technician'], ['/', '/tickets', '/tickets/5', '/tickets/4', '/work-orders', '/work-orders?tab=mine'], ['/reports', '/tickets/1', '/users']];
        yield 'cliente' => [DemoSeeder::ACCOUNTS['client'], ['/', '/tickets', '/tickets/1', '/tickets/7', '/tickets/new', '/notifications', '/profile'], ['/tickets/2', '/work-orders', '/reports']];
    }

    /**
     * @param list<string> $allowed
     * @param list<string> $denied
     */
    #[DataProvider('pagesByRole')]
    public function testRoleNavigatesItsPages(string $email, array $allowed, array $denied): void
    {
        $this->login($email);

        foreach ($allowed as $path) {
            $response = $this->get($path);
            self::assertSame(200, $response->status, "{$email} deveria abrir {$path}");
            self::assertStringNotContainsString('Erro interno', $response->body, $path);
            self::assertSame([], Html::duplicateAttributes($response->body), "{$path}: atributo repetido");
        }
        foreach ($denied as $path) {
            self::assertContains($this->get($path)->status, [403, 404], "{$email} não deveria abrir {$path}");
        }
    }

    public function testAttachmentDownloadHasRestrictiveHeaders(): void
    {
        $this->login(DemoSeeder::ACCOUNTS['client']);

        $response = $this->get('/attachments/1');

        self::assertSame(200, $response->status);
        self::assertSame('text/plain', $response->header('Content-Type'));
        self::assertStringStartsWith('attachment;', (string) $response->header('Content-Disposition'));
        self::assertStringContainsString('sandbox', (string) $response->header('Content-Security-Policy'));
    }
}
