<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Application;
use App\Container;
use App\Database\Database;
use App\Database\Migrator;
use App\Domain\Role;
use App\Domain\User;
use App\Repository\UserRepository;
use App\Support\Clock;
use App\Support\Config;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Base dos testes que usam o PostgreSQL de verdade. Cada teste começa com o banco vazio
 * e com o relógio congelado, para que prazos e atrasos sejam determinísticos.
 */
abstract class IntegrationTestCase extends TestCase
{
    private static ?Database $database = null;

    protected Container $container;
    protected Database $db;
    protected Clock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = self::database();
        $this->db->pdo()->exec(
            'TRUNCATE notifications, ticket_events, attachments, ticket_comments, work_order_technicians, work_orders,
                      tickets, users, companies, audit_logs, login_throttle, sessions, app_meta RESTART IDENTITY CASCADE',
        );
        $this->clock = new Clock();
        $this->clock->freeze(new DateTimeImmutable('2026-03-10 13:00:00 UTC'));
        $this->container = Application::container($this->config(), $this->db, $this->clock);
    }

    protected function config(): Config
    {
        return new Config(
            environment: 'testing',
            debug: true,
            demoMode: false,
            databaseUrl: (string) getenv('TEST_DATABASE_URL'),
            timezone: 'America/Sao_Paulo',
            appName: 'Central de Chamados',
            sessionLifetime: 7200,
            maxUploadBytes: 1024 * 1024,
        );
    }

    private static function database(): Database
    {
        if (self::$database === null) {
            self::$database = Database::fromUrl((string) getenv('TEST_DATABASE_URL'));
            (new Migrator(self::$database, __DIR__ . '/../../database/migrations'))->migrate();
        }

        return self::$database;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function service(string $class): object
    {
        return $this->container->get($class);
    }

    protected function company(string $name = 'Empresa Teste', string $cnpj = '11222333000181'): int
    {
        return $this->db->insert(
            'INSERT INTO companies (name, cnpj, email) VALUES (?, ?, ?)',
            [$name, $cnpj, strtolower(str_replace(' ', '', $name)) . '@teste.example'],
        );
    }

    protected function user(Role $role, ?int $companyId = null, string $name = '', string $password = 'Senha123'): User
    {
        static $sequence = 0;
        $sequence++;
        $id = $this->service(UserRepository::class)->create([
            'name' => $name !== '' ? $name : $role->label() . " {$sequence}",
            'email' => "{$role->value}{$sequence}@teste.example",
            'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]),
            'role' => $role->value,
            'company_id' => $role === Role::Client ? ($companyId ?? $this->company('Cliente ' . $sequence, $this->cnpj($sequence))) : null,
            'phone' => null,
        ]);

        return $this->service(UserRepository::class)->find($id) ?? throw new \RuntimeException('Usuário não criado');
    }

    /** CNPJ válido diferente a cada chamada. */
    protected function cnpj(int $seed): string
    {
        $base = str_pad((string) (10000000 + $seed), 8, '0', STR_PAD_LEFT) . '0001';
        foreach ([[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]] as $weights) {
            $sum = 0;
            foreach ($weights as $i => $w) {
                $sum += (int) $base[$i] * $w;
            }
            $rest = $sum % 11;
            $base .= (string) ($rest < 2 ? 0 : 11 - $rest);
        }

        return $base;
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    protected function ticketInput(array $overrides = []): array
    {
        return $overrides + [
            'title' => 'Impressora não imprime',
            'description' => 'A impressora do caixa parou de imprimir desde hoje de manhã.',
            'category' => 'printer',
            'priority' => 'high',
            'address' => 'Rua Teste, 123',
        ];
    }

    /**
     * @param list<mixed> $params
     */
    protected function countRows(string $table, string $where = 'TRUE', array $params = []): int
    {
        return $this->db->fetchInt("SELECT COUNT(*) FROM {$table} WHERE {$where}", $params);
    }

    protected function ticketStatus(int $ticketId): string
    {
        return (string) $this->db->fetchValue('SELECT status FROM tickets WHERE id = ?', [$ticketId]);
    }

    protected function workOrderStatus(int $workOrderId): string
    {
        return (string) $this->db->fetchValue('SELECT status FROM work_orders WHERE id = ?', [$workOrderId]);
    }
}
