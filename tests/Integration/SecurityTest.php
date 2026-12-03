<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Application;
use App\Database\DemoSeeder;
use App\Domain\Limits;
use App\Domain\Role;
use App\Exception\BusinessRuleException;
use App\Repository\UserRepository;
use App\Security\Auth;
use App\Security\DatabaseSessionHandler;
use App\Security\LoginThrottle;
use App\Security\Session;
use App\Service\CompanyService;
use App\Service\UserService;
use App\Support\Config;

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
        for ($i = 0; $i < LoginThrottle::MAX_PER_PAIR; $i++) {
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
        $stranger = $this->user(Role::Client);
        $repo = $this->service(\App\Repository\TicketRepository::class);
        $tickets = $this->service(\App\Service\TicketService::class);
        $own = $tickets->open($client, $this->ticketInput(['title' => 'Impressora do caixa']));
        $tickets->open($stranger, $this->ticketInput(['title' => 'Chamado de outra empresa']));

        $filters = \App\Domain\TicketFilters::fromQuery(
            ['q' => "' OR 1=1; DROP TABLE tickets; --", 'status' => "x' OR '1'='1", 'priority' => "high' --", 'company' => '1 OR 1=1'],
            \App\Domain\TicketListView::All,
            allowCompany: false,
        );
        // Valores desconhecidos viram "sem filtro" no próprio objeto: nada de texto solto chega ao SQL.
        self::assertSame(\App\Domain\TicketListView::All, $filters->status);
        self::assertNull($filters->priority);
        self::assertNull($filters->companyId);

        // A busca com aspas é só texto: não encontra nada, não vaza o chamado da outra empresa e
        // não apaga nada. Sem a busca, o cliente continua vendo só o dele.
        self::assertSame([], $repo->list($client, $filters, 10, 0));
        self::assertSame(2, $this->countRows('tickets'));
        $visible = $repo->list($client, new \App\Domain\TicketFilters(\App\Domain\TicketListView::All), 10, 0);
        self::assertSame([$own], array_map(static fn (\App\Domain\Ticket $t): int => $t->id, $visible));
    }

    public function testOneIpTryingManyAccountsIsBlocked(): void
    {
        $auth = $this->service(Auth::class);
        for ($i = 0; $i < LoginThrottle::MAX_PER_IP; $i++) {
            $auth->attempt("vitima{$i}@teste.example", 'errada123', '10.9.9.9');
        }
        $user = $this->user(Role::Attendant);

        self::assertFalse($auth->attempt($user->email, 'Senha123', '10.9.9.9')->success, 'IP bloqueado');
        self::assertTrue($auth->attempt($user->email, 'Senha123', '10.9.9.10')->success, 'outro IP segue normal');
    }

    public function testDistributedAttackLocksTheAccountButNotTheDemoAccounts(): void
    {
        // Contêiner em modo demonstração, como no Render.
        $this->container = Application::container($this->demoConfig(), $this->db, $this->clock);
        $users = $this->service(UserRepository::class);
        $demoId = $users->create([
            'name' => 'Admin Demo', 'email' => DemoSeeder::ACCOUNTS['admin'], 'role' => Role::Admin,
            'password_hash' => password_hash('Senha123', PASSWORD_BCRYPT, ['cost' => 4]), 'company_id' => null, 'phone' => null,
        ]);
        $regular = $this->user(Role::Attendant);
        $auth = $this->service(Auth::class);

        // Cada tentativa vem de um IP diferente: só o limite por e-mail pode pegar.
        for ($i = 0; $i < LoginThrottle::MAX_PER_EMAIL; $i++) {
            $auth->attempt(DemoSeeder::ACCOUNTS['admin'], 'errada123', "172.16.0.{$i}");
            $auth->attempt($regular->email, 'errada123', "172.17.0.{$i}");
        }

        self::assertTrue($auth->attempt(DemoSeeder::ACCOUNTS['admin'], 'Senha123', '192.168.0.1')->success, 'conta pública da demonstração nunca é trancada por terceiros');
        self::assertSame($demoId, $auth->user()?->id);
        self::assertFalse($auth->attempt($regular->email, 'Senha123', '192.168.0.2')->success, 'conta comum fica protegida contra força bruta distribuída');

        // O administrador vê o bloqueio na lista e libera depois de falar com a pessoa.
        $admin = $this->user(Role::Admin);
        $userService = $this->service(UserService::class);
        self::assertSame([$regular->id], $userService->lockedLogins([$regular, $admin]));
        $userService->unlockLogin($admin, $regular->id);
        self::assertSame(1, $this->countRows('audit_logs', "action = 'user.login_unlocked' AND user_id = ?", [$admin->id]));
        self::assertSame([], $userService->lockedLogins([$regular]));
        self::assertTrue($auth->attempt($regular->email, 'Senha123', '192.168.0.2')->success, 'liberado, o dono entra');

        $this->expectException(\App\Exception\BusinessRuleException::class);
        $this->expectExceptionMessage('não está bloqueado');
        $userService->unlockLogin($admin, $regular->id);
    }

    public function testDemoCompaniesAndAccountsCannotBeDisabled(): void
    {
        $this->container = Application::container($this->demoConfig(), $this->db, $this->clock);
        $admin = $this->user(Role::Admin);
        $companyId = $this->company('Demo Ltda', $this->cnpj(77));
        $clientId = $this->service(UserRepository::class)->create([
            'name' => 'Cliente Demo', 'email' => DemoSeeder::ACCOUNTS['client'], 'role' => Role::Client,
            'password_hash' => 'x', 'company_id' => $companyId, 'phone' => null,
        ]);

        try {
            $this->service(CompanyService::class)->setActive($admin, $companyId, false);
            self::fail('Empresa da conta de demonstração não pode ser desativada');
        } catch (BusinessRuleException $e) {
            self::assertSame('As empresas usadas pelas contas de demonstração não podem ser desativadas.', $e->getMessage());
        }
        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionMessage('As contas de demonstração não podem ser desativadas.');
        $this->service(UserService::class)->setActive($admin, $clientId, false);
    }

    public function testOversizedLoginInputIsRejectedWithoutWritingAnything(): void
    {
        $result = $this->service(Auth::class)->attempt(str_repeat('a', Limits::EMAIL_MAX + 1) . '@x.com', 'qualquer', '10.0.0.4');
        $huge = $this->service(Auth::class)->attempt('alguem@teste.example', str_repeat('x', Limits::PASSWORD_INPUT_MAX_BYTES + 1), '10.0.0.4');

        self::assertFalse($result->success);
        self::assertFalse($huge->success);
        self::assertSame(0, $this->countRows('login_throttle'));
        self::assertSame(0, $this->countRows('audit_logs'));
    }

    public function testFailedLoginAuditMasksTheEmail(): void
    {
        $this->service(Auth::class)->attempt('fulano@empresa.example', 'errada123', '10.0.0.5');

        $details = (string) $this->db->fetchValue("SELECT details FROM audit_logs WHERE action = 'login.failed'");
        self::assertStringContainsString('fu***@empresa.example', $details);
        self::assertStringNotContainsString('fulano@', $details);
    }

    public function testDeactivationAndPasswordResetEndOpenSessions(): void
    {
        $admin = $this->user(Role::Admin);
        $target = $this->user(Role::Attendant);
        $client = $this->user(Role::Client);
        $this->openSession('sessao-atendente', $target->id);
        $this->openSession('sessao-cliente', $client->id);

        $this->service(UserService::class)->update($admin, $target->id, [
            'name' => $target->name, 'email' => $target->email, 'role' => 'attendant', 'password' => 'NovaSenha123', 'password_confirmation' => 'NovaSenha123',
        ]);
        self::assertSame(0, $this->countRows('sessions', 'user_id = ?', [$target->id]), 'senha redefinida derruba as sessões');

        $this->service(CompanyService::class)->setActive($admin, (int) $client->companyId, false);
        self::assertSame(0, $this->countRows('sessions', 'user_id = ?', [$client->id]), 'empresa desativada derruba as sessões dos clientes');
    }

    public function testChangingOwnPasswordEndsTheOtherSessions(): void
    {
        $user = $this->user(Role::Technician);
        $this->openSession('celular', $user->id);
        $this->openSession('notebook', $user->id);

        $this->service(UserService::class)->changePassword($user, [
            'current_password' => 'Senha123', 'password' => 'OutraSenha456', 'password_confirmation' => 'OutraSenha456',
        ]);

        self::assertSame(0, $this->countRows('sessions', 'user_id = ?', [$user->id]));
        self::assertTrue($this->service(Auth::class)->attempt($user->email, 'OutraSenha456', '10.0.0.6')->success);
    }

    public function testGuessingTheCurrentPasswordIsThrottled(): void
    {
        $user = $this->user(Role::Attendant);
        $users = $this->service(UserService::class);
        $wrong = ['current_password' => 'chute-errado', 'password' => 'NovaSenha789', 'password_confirmation' => 'NovaSenha789'];

        for ($i = 0; $i < LoginThrottle::MAX_PER_PAIR; $i++) {
            try {
                $users->changePassword($user, $wrong);
                self::fail('Senha atual errada deveria falhar');
            } catch (\App\Exception\ValidationException $e) {
                self::assertArrayHasKey('current_password', $e->errors);
            }
        }

        // Quem pegou uma sessão aberta não testa senhas à vontade: nem a senha certa passa durante o bloqueio.
        try {
            $users->changePassword($user, ['current_password' => 'Senha123'] + $wrong);
            self::fail('Conta deveria estar bloqueada para troca de senha');
        } catch (BusinessRuleException $e) {
            self::assertStringContainsString('Muitas tentativas', $e->getMessage());
        }

        $this->clock->travel('+' . (LoginThrottle::LOCK_SECONDS + 1) . ' seconds');
        $users->changePassword($user, ['current_password' => 'Senha123'] + $wrong);
        self::assertTrue($this->service(Auth::class)->attempt($user->email, 'NovaSenha789', '10.0.0.7')->success);
    }

    public function testSessionsExpireByIdleAndAbsoluteTime(): void
    {
        $handler = $this->service(DatabaseSessionHandler::class);
        $handler->write('sessao-longa', 'dados');
        self::assertTrue($handler->validateId('sessao-longa'));

        $this->clock->travel('+3 hours');
        self::assertFalse($handler->validateId('sessao-longa'), 'inatividade maior que o limite');
        self::assertSame('', $handler->read('sessao-longa'));
        self::assertSame(1, $handler->gc(0));
    }

    private function openSession(string $id, int $userId): void
    {
        $handler = $this->service(DatabaseSessionHandler::class);
        $handler->setUserId($userId);
        $handler->write($id, 'auth.user_id|i:' . $userId . ';');
        $handler->setUserId(null);
    }

    private function demoConfig(): Config
    {
        $base = $this->config();

        return new Config(
            environment: 'testing',
            debug: true,
            demoMode: true,
            databaseUrl: $base->databaseUrl,
            timezone: $base->timezone,
            appName: $base->appName,
            sessionLifetime: $base->sessionLifetime,
            maxUploadBytes: $base->maxUploadBytes,
        );
    }
}
