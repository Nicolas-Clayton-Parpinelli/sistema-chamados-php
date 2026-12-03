<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\Database;
use App\Database\Migrator;
use PHPUnit\Framework\TestCase;

/**
 * O caminho que rodou no Supabase: um banco criado pelas migrations antigas, já com dados no
 * formato de antes, recebe as migrations novas. Roda num banco descartável, criado e apagado aqui,
 * porque as funções dos gatilhos usam o schema public.
 */
final class MigrationUpgradeTest extends TestCase
{
    private const FIRST_BATCH = ['001_initial_schema', '002_lock_down_public_api', '003_foreign_key_indexes'];

    private Database $admin;
    private string $name = '';
    private string $dir = '';

    protected function setUp(): void
    {
        $url = (string) getenv('TEST_DATABASE_URL');
        $this->admin = Database::fromUrl($url);
        $this->name = 'chamados_upgrade_' . bin2hex(random_bytes(4));
        $this->admin->pdo()->exec("CREATE DATABASE {$this->name}");
        $this->dir = sys_get_temp_dir() . '/upgrade-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*.sql') ?: []);
        rmdir($this->dir);
        $this->admin->pdo()->exec("DROP DATABASE IF EXISTS {$this->name} WITH (FORCE)");
    }

    private function upgradeUrl(): string
    {
        $url = (string) getenv('TEST_DATABASE_URL');
        $parts = parse_url($url);
        $path = is_array($parts) && isset($parts['path']) ? $parts['path'] : '';

        return str_replace($path, '/' . $this->name, $url);
    }

    private function upgradeDatabase(): Database
    {
        return Database::fromUrl($this->upgradeUrl());
    }

    public function testTwoInstancesBootingTogetherApplyEachMigrationOnce(): void
    {
        // Duas instâncias subindo ao mesmo tempo (deploy com réplica nova): dois processos de verdade.
        $env = ['PATH' => (string) getenv('PATH'), 'APP_ENV' => 'production', 'DEMO_MODE' => 'false', 'DATABASE_URL' => $this->upgradeUrl()];
        $processes = [];
        for ($i = 0; $i < 2; $i++) {
            $process = proc_open([PHP_BINARY, __DIR__ . '/../../bin/console', 'migrate'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            self::assertNotFalse($process);
            $processes[] = [$process, $pipes];
        }
        $outputs = [];
        foreach ($processes as [$process, $pipes]) {
            $outputs[] = trim((string) stream_get_contents($pipes[1]));
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process));
        }

        // Um aplicou tudo; o outro esperou a trava e não achou nada pendente.
        sort($outputs);
        self::assertSame('Nada a migrar.', $outputs[1]);
        self::assertStringStartsWith('Aplicadas: 001_initial_schema', $outputs[0]);
        $db = $this->upgradeDatabase();
        self::assertSame(
            (int) $db->fetchValue('SELECT count(DISTINCT version) FROM schema_migrations'),
            (int) $db->fetchValue('SELECT count(*) FROM schema_migrations'),
        );
        self::assertCount(count(glob(__DIR__ . '/../../database/migrations/*.sql') ?: []), $db->fetchAll('SELECT version FROM schema_migrations'));
        unset($db);
    }

    /**
     * @param list<string> $versions
     */
    private function copyMigrations(array $versions): void
    {
        foreach ($versions as $version) {
            copy(__DIR__ . "/../../database/migrations/{$version}.sql", "{$this->dir}/{$version}.sql");
        }
    }

    public function testOldDataSurvivesTheNewMigrations(): void
    {
        $db = $this->upgradeDatabase();
        $this->copyMigrations(self::FIRST_BATCH);
        self::assertSame(self::FIRST_BATCH, (new Migrator($db, $this->dir))->migrate());

        // Dados como a versão antiga gravava: tipos em MAIÚSCULAS, IP como texto, reaberto com dono.
        $db->pdo()->exec(<<<'SQL'
            INSERT INTO companies (id, name, cnpj, email) VALUES (1, 'Padaria', '11222333000181', 'contato@padaria.example');
            INSERT INTO users (id, company_id, name, email, password_hash, role) VALUES
                (1, NULL, 'Ana', 'ana@x.example', 'x', 'attendant'),
                (2, 1, 'Caio', 'caio@x.example', 'x', 'client'),
                (3, NULL, 'Téo', 'teo@x.example', 'x', 'technician');
            INSERT INTO tickets (id, company_id, opened_by, assigned_to, title, description, category, priority, status, assumed_at, reopen_count, created_at) VALUES
                (1, 1, 2, 1, 'Impressora', 'Não imprime', 'printer', 'high', 'reopened', now() - interval '1 day', 1, now() - interval '2 days'),
                (2, 1, 2, 1, 'Rede lenta', 'Muito lenta', 'network', 'low', 'awaiting_technician', now() - interval '1 hour', 0, now() - interval '3 hours');
            INSERT INTO work_orders (id, ticket_id, created_by, status, priority, deadline_at, created_at) VALUES
                (1, 2, 1, 'available', 'low', now() + interval '2 days', now() - interval '30 minutes');
            INSERT INTO ticket_events (ticket_id, work_order_id, user_id, action, description) VALUES
                (2, NULL, 2, 'CREATED', 'Chamado aberto'),
                (2, 1, 1, 'WO_CREATED', 'OS criada'),
                (1, NULL, 2, 'REOPENED', 'Reaberto pelo cliente');
            INSERT INTO notifications (user_id, ticket_id, type, message) VALUES
                (1, 2, 'ticket_created', 'Novo chamado'),
                (2, 2, 'comment', 'Nova mensagem');
            INSERT INTO audit_logs (user_id, action, ip_address) VALUES (1, 'login.success', '203.0.113.9'), (NULL, 'login.failed', '');
            INSERT INTO app_meta (key, value, updated_at) VALUES ('maintenance.last_run', '2026-01-02T03:04:05+00:00', now());
            SELECT setval('companies_id_seq', 1), setval('users_id_seq', 3), setval('tickets_id_seq', 2), setval('work_orders_id_seq', 1);
            SQL);

        $newer = ['004_hardening', '005_integrity_and_history', '006_team_index_and_owners', '007_remaining_invariants'];
        $this->copyMigrations($newer);
        self::assertSame($newer, (new Migrator($db, $this->dir))->migrate());

        self::assertSame(
            ['ticket.created', 'ticket.reopened', 'work_order.created'],
            array_column($db->fetchAll('SELECT action FROM ticket_events ORDER BY action'), 'action'),
        );
        self::assertSame(
            ['ticket.commented', 'ticket.created'],
            array_column($db->fetchAll('SELECT type FROM notifications ORDER BY type'), 'type'),
        );
        self::assertSame(['203.0.113.9', null], array_column($db->fetchAll('SELECT host(ip_address) AS ip FROM audit_logs ORDER BY id'), 'ip'));
        self::assertSame('2026-01-02 03:04:05+00', $db->fetchValue("SELECT updated_at AT TIME ZONE 'UTC' || '+00' FROM app_meta WHERE key = 'maintenance.last_run'"));
        // OS que já estava na fila passa a contar o escalonamento a partir da criação.
        self::assertTrue((bool) $db->fetchValue('SELECT available_since = created_at FROM work_orders WHERE id = 1'));
        // 006: o reaberto volta para a triagem sem responsável; o em atendimento continua com a Ana.
        self::assertSame(
            [['id' => 1, 'assigned_to' => null, 'assumed_at' => null], ['id' => 2, 'assigned_to' => 1, 'assumed_at' => 'sim']],
            array_map(
                static fn (array $r): array => ['id' => (int) $r['id'], 'assigned_to' => $r['assigned_to'] === null ? null : (int) $r['assigned_to'], 'assumed_at' => $r['assumed_at'] === null ? null : 'sim'],
                $db->fetchAll('SELECT id, assigned_to, assumed_at FROM tickets ORDER BY id'),
            ),
        );

        // E o banco migrado continua com as regras novas valendo para os dados antigos.
        self::assertSame(1, (int) $db->fetchValue("SELECT count(*) FROM pg_trigger WHERE tgname = 'users_check_responsibilities'"));
        unset($db);
    }
}
