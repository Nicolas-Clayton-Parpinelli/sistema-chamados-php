<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Role;
use App\Security\Auth;
use App\Security\LoginThrottle;
use App\Security\Session;
use App\Service\CompanyService;

final class SecurityTest extends IntegrationTestCase
{
    public function testLoginSucceedsAndIsAudited(): void
    {
        $user = $this->user(Role::Attendant);

        $result = $this->service(Auth::class)->attempt($user->email, 'Senha123', '10.0.0.1');

        self::assertTrue($result->success);
        self::assertSame($user->id, $this->service(Auth::class)->user()?->id);
        self::assertSame(1, $this->countRows('audit_logs', "action = 'login.success' AND user_id = ?", [$user->id]));
    }

    public function testWrongPasswordAndUnknownEmailGiveSameMessage(): void
    {
        $user = $this->user(Role::Attendant);
        $auth = $this->service(Auth::class);

        $wrongPassword = $auth->attempt($user->email, 'errada123', '10.0.0.1');
        $unknownEmail = $auth->attempt('ninguem@teste.example', 'errada123', '10.0.0.1');

        self::assertFalse($wrongPassword->success);
        self::assertSame($wrongPassword->message, $unknownEmail->message);
        self::assertNull($auth->user());
    }

    public function testAccountIsLockedAfterFiveFailures(): void
    {
        $user = $this->user(Role::Attendant);
        $auth = $this->service(Auth::class);
        for ($i = 0; $i < LoginThrottle::MAX_PER_EMAIL; $i++) {
            $auth->attempt($user->email, 'errada' . $i, '10.0.0.2');
        }

        $locked = $auth->attempt($user->email, 'Senha123', '10.0.0.2');
        self::assertFalse($locked->success, 'mesmo com a senha certa, fica bloqueado');
        self::assertGreaterThan(0, $locked->lockedSeconds);

        // Depois de 15 minutos a conta volta a funcionar.
        $this->clock->travel('+16 minutes');
        self::assertTrue($auth->attempt($user->email, 'Senha123', '10.0.0.2')->success);
    }

    public function testInactiveUsersAndUsersOfInactiveCompaniesCannotLogIn(): void
    {
        $inactive = $this->user(Role::Technician);
        $this->db->execute('UPDATE users SET is_active = false WHERE id = ?', [$inactive->id]);
        self::assertFalse($this->service(Auth::class)->attempt($inactive->email, 'Senha123', '10.0.0.3')->success);

        $admin = $this->user(Role::Admin);
        $client = $this->user(Role::Client);
        $this->service(CompanyService::class)->setActive($admin, (int) $client->companyId, false);
        self::assertFalse($this->service(Auth::class)->attempt($client->email, 'Senha123', '10.0.0.3')->success);
    }

    public function testDeactivatedUserLosesAnActiveSession(): void
    {
        $user = $this->user(Role::Attendant);
        $this->service(Session::class)->set('auth.user_id', $user->id);
        $this->db->execute('UPDATE users SET is_active = false WHERE id = ?', [$user->id]);

        self::assertNull($this->service(Auth::class)->user());
    }

    public function testPasswordsAreStoredAsHashes(): void
    {
        $user = $this->user(Role::Attendant);
        $hash = (string) $this->db->fetchValue('SELECT password_hash FROM users WHERE id = ?', [$user->id]);

        self::assertStringStartsWith('$2y$', $hash);
        self::assertStringNotContainsString('Senha123', $hash);
    }

    public function testSqlInjectionInFiltersIsHarmless(): void
    {
        $client = $this->user(Role::Client);
        $repo = $this->service(\App\Repository\TicketRepository::class);

        $results = $repo->list($client, ['search' => "' OR 1=1; DROP TABLE tickets; --", 'status' => "x' OR '1'='1"], 10, 0);

        self::assertSame([], $results);
        self::assertSame(0, $this->countRows('tickets'));
    }
}
