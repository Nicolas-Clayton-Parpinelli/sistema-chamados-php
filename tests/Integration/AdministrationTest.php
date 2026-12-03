<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Application;
use App\Database\DemoSeeder;
use App\Domain\Role;
use App\Exception\AuthorizationException;
use App\Exception\BusinessRuleException;
use App\Exception\ValidationException;
use App\Repository\ReportRepository;
use App\Service\CompanyService;
use App\Service\DemoService;
use App\Service\UserService;
use App\Support\Config;

final class AdministrationTest extends IntegrationTestCase
{
    public function testAdminCreatesClientUserLinkedToCompany(): void
    {
        $admin = $this->user(Role::Admin);
        $companyId = $this->company('Ótica Visão', $this->cnpj(321));

        $id = $this->service(UserService::class)->create($admin, [
            'name' => 'Joana Prado', 'email' => 'JOANA@otica.example', 'role' => 'client', 'company_id' => (string) $companyId,
            'password' => 'Segura2026', 'password_confirmation' => 'Segura2026',
        ]);

        $row = $this->db->fetchOne('SELECT email, company_id FROM users WHERE id = ?', [$id]);
        self::assertSame('joana@otica.example', $row['email'] ?? null);
        self::assertSame($companyId, (int) ($row['company_id'] ?? 0));
        self::assertSame(1, $this->countRows('audit_logs', "action = 'user.created'"));
    }

    public function testClientUserRequiresCompanyAndUniqueEmail(): void
    {
        $admin = $this->user(Role::Admin);

        try {
            $this->service(UserService::class)->create($admin, [
                'name' => 'Sem Empresa', 'email' => $admin->email, 'role' => 'client',
                'password' => 'Segura2026', 'password_confirmation' => 'Segura2026',
            ]);
            self::fail('Deveria recusar');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('email', $e->errors);
            self::assertArrayHasKey('company_id', $e->errors);
        }
    }

    public function testNonAdminCannotManageUsers(): void
    {
        $attendant = $this->user(Role::Attendant);

        $this->expectException(AuthorizationException::class);
        $this->service(UserService::class)->create($attendant, []);
    }

    public function testCannotDeactivateTheLastAdminOrYourself(): void
    {
        $admin = $this->user(Role::Admin);

        try {
            $this->service(UserService::class)->setActive($admin, $admin->id, false);
            self::fail('Não pode se desativar');
        } catch (BusinessRuleException $e) {
            self::assertSame('Você não pode desativar a sua própria conta.', $e->getMessage());
            self::assertSame(1, $this->countRows('users', 'is_active'));
        }

        $other = $this->user(Role::Admin);
        $this->service(UserService::class)->setActive($admin, $other->id, false);
        self::assertSame(1, $this->countRows('users', "role = 'admin' AND is_active"));
    }

    public function testChangePasswordChecksCurrentPassword(): void
    {
        $user = $this->user(Role::Technician);
        $service = $this->service(UserService::class);

        try {
            $service->changePassword($user, ['current_password' => 'errada', 'password' => 'Nova12345', 'password_confirmation' => 'Nova12345']);
            self::fail('Senha atual errada');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('current_password', $e->errors);
        }

        $service->changePassword($user, ['current_password' => 'Senha123', 'password' => 'Nova12345', 'password_confirmation' => 'Nova12345']);
        self::assertTrue(password_verify('Nova12345', (string) $this->db->fetchValue('SELECT password_hash FROM users WHERE id = ?', [$user->id])));
    }

    public function testCompanyValidatesCnpjAndDuplicates(): void
    {
        $admin = $this->user(Role::Admin);
        $service = $this->service(CompanyService::class);
        $data = ['name' => 'Farmácia Saúde', 'cnpj' => '11.222.333/0001-81', 'email' => 'contato@farmacia.example', 'state' => 'sp'];

        $service->create($admin, $data);
        self::assertSame('11222333000181', $this->db->fetchValue("SELECT cnpj FROM companies WHERE name = 'Farmácia Saúde'"));

        try {
            $service->create($admin, $data);
            self::fail('CNPJ duplicado');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('cnpj', $e->errors);
        }

        $this->expectException(ValidationException::class);
        $service->create($admin, ['cnpj' => '11.222.333/0001-00'] + $data);
    }

    public function testDemoSeederBuildsConsistentScenarioAndProtectsAccounts(): void
    {
        $config = new Config('testing', true, true, '', 'America/Sao_Paulo', 'Central', 7200, 1048576);
        $container = Application::container($config, $this->db, $this->clock);
        $container->get(DemoService::class)->reset();

        self::assertSame(10, $this->countRows('users'));
        self::assertGreaterThanOrEqual(25, $this->countRows('tickets'));
        foreach (['open', 'assumed', 'awaiting_technician', 'in_progress', 'resolved', 'closed', 'reopened', 'cancelled'] as $status) {
            self::assertGreaterThan(0, $this->countRows('tickets', 'status = ?', [$status]), "falta chamado em {$status}");
        }
        // Coerência: todo chamado em atendimento tem uma OS em andamento com técnico principal.
        self::assertSame(0, $this->countRows(
            'tickets t',
            "t.status = 'in_progress' AND NOT EXISTS (SELECT 1 FROM work_orders w JOIN work_order_technicians m
               ON m.work_order_id = w.id AND m.role = 'primary' WHERE w.ticket_id = t.id AND w.status = 'in_progress')",
        ));

        $admin = $container->get(\App\Repository\UserRepository::class)->find(1);
        self::assertNotNull($admin);
        $client = $container->get(\App\Repository\UserRepository::class)->find(7);
        self::assertNotNull($client);
        self::assertSame(DemoSeeder::ACCOUNTS['client'], $client->email);

        $this->expectException(BusinessRuleException::class);
        $container->get(UserService::class)->setActive($admin, $client->id, false);
    }

    public function testReportSummaryMatchesScenario(): void
    {
        $config = new Config('testing', true, true, '', 'America/Sao_Paulo', 'Central', 7200, 1048576);
        Application::container($config, $this->db, $this->clock)->get(DemoService::class)->reset();
        $reports = $this->service(ReportRepository::class);

        $summary = $reports->summary($this->clock->sql($this->clock->now()->modify('-30 days')));
        self::assertSame($this->countRows('tickets', "status NOT IN ('resolved', 'closed', 'cancelled')"), $summary['active']);
        self::assertNotNull($summary['sla_rate']);
        self::assertGreaterThan(0, $summary['sla_rate']);
        self::assertLessThan(100, $summary['sla_rate'], 'o cenário inclui OS concluídas fora do prazo');

        $daily = $reports->daily(14, 'America/Sao_Paulo');
        self::assertCount(14, $daily);
        self::assertSame(
            $this->countRows(
                'tickets',
                "created_at >= ((CAST(? AS timestamptz) AT TIME ZONE 'America/Sao_Paulo')::date - 13) AT TIME ZONE 'America/Sao_Paulo'",
                [$this->clock->sql()],
            ),
            array_sum(array_column($daily, 'created')),
        );
        self::assertGreaterThan(0, array_sum(array_column($daily, 'created')));
    }
}
