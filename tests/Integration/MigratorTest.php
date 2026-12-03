<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\Database;
use App\Database\Migrator;
use RuntimeException;

/**
 * O migrador roda num schema próprio e descartável, com arquivos .sql temporários.
 */
final class MigratorTest extends IntegrationTestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/migrations-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->db->pdo()->exec('DROP SCHEMA IF EXISTS migrator_test CASCADE; CREATE SCHEMA migrator_test; SET search_path = migrator_test');
    }

    protected function tearDown(): void
    {
        $this->db->pdo()->exec('SET search_path = public; DROP SCHEMA IF EXISTS migrator_test CASCADE');
        array_map('unlink', glob($this->dir . '/*.sql') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    private function file(string $name, string $sql): void
    {
        file_put_contents("{$this->dir}/{$name}.sql", $sql);
    }

    private function migrator(): Migrator
    {
        return new Migrator($this->db, $this->dir);
    }

    public function testAppliesPendingFilesInOrderOnlyOnce(): void
    {
        $this->file('001_a', 'CREATE TABLE a (id INT);');
        $this->file('002_b', 'CREATE TABLE b (id INT);');

        self::assertSame(['001_a', '002_b'], $this->migrator()->migrate());
        self::assertSame([], $this->migrator()->migrate());
        self::assertSame('15s', $this->db->fetchValue('SHOW statement_timeout'), 'os limites da conexão voltam ao normal');
    }

    public function testFailedMigrationLeavesNothingBehind(): void
    {
        $this->file('001_ok', 'CREATE TABLE ok (id INT);');
        $this->file('002_broken', 'CREATE TABLE half (id INT); SELECT * FROM nao_existe;');

        try {
            $this->migrator()->migrate();
            self::fail('A migration quebrada deveria falhar');
        } catch (\PDOException $e) {
            self::assertSame('42P01', (string) $e->getCode(), 'tabela inexistente');
        }

        self::assertSame(['001_ok'], array_column($this->db->fetchAll('SELECT version FROM schema_migrations ORDER BY version'), 'version'));
        self::assertNull($this->db->fetchValue("SELECT to_regclass('migrator_test.half')"));
    }

    public function testBusyTableMakesTheMigrationGiveUpQuicklyAndTryAgainLater(): void
    {
        $this->file('001_busy', 'CREATE TABLE busy (id INT);');
        $this->migrator()->migrate();
        $this->file('002_alter', 'ALTER TABLE busy ADD COLUMN name TEXT;');

        // Outra transação lendo a tabela: o ALTER TABLE não consegue a trava exclusiva.
        $other = Database::fromUrl((string) getenv('TEST_DATABASE_URL'));
        $other->pdo()->beginTransaction();
        $other->fetchAll('SELECT * FROM migrator_test.busy');
        $impatient = new Migrator($this->db, $this->dir, lockTimeout: '100ms', lockAttempts: 2, retryDelayMs: 10);

        try {
            $impatient->migrate();
            self::fail('Com a tabela ocupada a migration deveria desistir');
        } catch (\PDOException $e) {
            self::assertSame('55P03', (string) $e->getCode());
        }
        self::assertSame(['001_busy'], array_column($this->db->fetchAll('SELECT version FROM schema_migrations ORDER BY version'), 'version'));

        // Liberada a tabela, a próxima tentativa (o próximo deploy ou o entrypoint) aplica normalmente.
        $other->pdo()->rollBack();
        self::assertSame(['002_alter'], $impatient->migrate());
    }

    public function testEditedMigrationStopsTheBoot(): void
    {
        $this->file('001_a', 'CREATE TABLE a (id INT);');
        $this->migrator()->migrate();
        $this->file('001_a', 'CREATE TABLE a (id BIGINT);');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('foi alterada');
        $this->migrator()->migrate();
    }

    public function testMigrationNumberedBeforeTheLatestIsRefused(): void
    {
        $this->file('002_b', 'CREATE TABLE b (id INT);');
        $this->migrator()->migrate();
        $this->file('001_a', 'CREATE TABLE a (id INT);');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('anterior à última aplicada');
        $this->migrator()->migrate();
    }
}
