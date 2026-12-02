<?php

declare(strict_types=1);

namespace App\Database;

/**
 * Aplica, em ordem, os arquivos .sql de database/migrations que ainda não rodaram.
 * Usa um advisory lock para que duas instâncias subindo ao mesmo tempo não migrem juntas.
 */
final class Migrator
{
    private const LOCK_ID = 727001;

    public function __construct(
        private readonly Database $db,
        private readonly string $directory,
    ) {
    }

    /**
     * @return list<string> migrations aplicadas nesta execução
     */
    public function migrate(): array
    {
        $this->db->execute('SELECT pg_advisory_lock(?)', [self::LOCK_ID]);
        try {
            $this->db->execute(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    version VARCHAR(255) PRIMARY KEY,
                    applied_at TIMESTAMPTZ NOT NULL DEFAULT now()
                )',
            );

            $applied = array_column($this->db->fetchAll('SELECT version FROM schema_migrations'), 'version');
            $ran = [];
            foreach ($this->pending($applied) as $version => $file) {
                $sql = (string) file_get_contents($file);
                $this->db->transaction(function (Database $db) use ($sql, $version): void {
                    $db->pdo()->exec($sql);
                    $db->execute('INSERT INTO schema_migrations (version) VALUES (?)', [$version]);
                });
                $ran[] = $version;
            }

            return $ran;
        } finally {
            $this->db->execute('SELECT pg_advisory_unlock(?)', [self::LOCK_ID]);
        }
    }

    /**
     * @param list<mixed> $applied
     * @return array<string, string>
     */
    private function pending(array $applied): array
    {
        $files = glob(rtrim($this->directory, '/') . '/*.sql') ?: [];
        sort($files);
        $pending = [];
        foreach ($files as $file) {
            $version = basename($file, '.sql');
            if (!in_array($version, $applied, true)) {
                $pending[$version] = $file;
            }
        }

        return $pending;
    }
}
