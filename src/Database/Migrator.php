<?php

declare(strict_types=1);

namespace App\Database;

use PDOException;
use RuntimeException;

/**
 * Aplica, em ordem, os arquivos .sql de database/migrations que ainda não rodaram.
 * - Advisory lock: duas instâncias subindo ao mesmo tempo não migram juntas (a segunda espera).
 * - Uma transação por arquivo: ou a migration entra inteira, ou nada muda.
 * - Checksum: uma migration já aplicada que for editada depois interrompe a inicialização.
 * - Ordem: uma migration nova com número menor que a última aplicada é recusada (renomeie).
 * - Tempo: sem o limite de 15 s das requisições. Cada arquivo espera pouco por travas de tabela
 *   ($lockTimeout) e tenta de novo algumas vezes: um ALTER TABLE parado na fila da trava segura
 *   todas as consultas que chegam depois dele, então é melhor desistir rápido e voltar do que
 *   deixar o site parado esperando uma transação longa.
 */
final class Migrator
{
    private const LOCK_ID = 727001;
    private const LOCK_NOT_AVAILABLE = '55P03';

    public function __construct(
        private readonly Database $db,
        private readonly string $directory,
        private readonly string $lockTimeout = '3s',
        private readonly int $lockAttempts = 5,
        private readonly int $retryDelayMs = 2000,
    ) {
    }

    /**
     * @return list<string> migrations aplicadas nesta execução
     */
    public function migrate(): array
    {
        // A conexão da aplicação tem limites curtos; aqui a segunda instância deve esperar a primeira.
        $previous = [
            'lock_timeout' => (string) $this->db->fetchValue('SHOW lock_timeout'),
            'statement_timeout' => (string) $this->db->fetchValue('SHOW statement_timeout'),
        ];
        $this->db->pdo()->exec('SET lock_timeout = 0; SET statement_timeout = 0');
        $this->db->execute('SELECT pg_advisory_lock(?)', [self::LOCK_ID]);
        try {
            $this->db->execute(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    version VARCHAR(255) PRIMARY KEY,
                    applied_at TIMESTAMPTZ NOT NULL DEFAULT now()
                )',
            );
            $this->db->execute('ALTER TABLE schema_migrations ADD COLUMN IF NOT EXISTS checksum CHAR(64)');

            $files = $this->files();
            $applied = [];
            foreach ($this->db->fetchAll('SELECT version, checksum FROM schema_migrations') as $row) {
                $version = (string) $row['version'];
                $applied[$version] = true;
                if (!isset($files[$version])) {
                    continue;
                }
                $checksum = hash_file('sha256', $files[$version]);
                if ($row['checksum'] === null) {
                    $this->db->execute('UPDATE schema_migrations SET checksum = ? WHERE version = ?', [$checksum, $version]);
                } elseif ($row['checksum'] !== $checksum) {
                    throw new RuntimeException("A migration {$version} foi alterada depois de aplicada. Crie uma nova migration em vez de editar a antiga.");
                }
            }

            $pending = array_diff_key($files, $applied);
            $latest = $applied === [] ? null : max(array_keys($applied));
            foreach (array_keys($pending) as $version) {
                if ($latest !== null && strcmp((string) $version, (string) $latest) < 0) {
                    throw new RuntimeException("A migration {$version} é anterior à última aplicada ({$latest}). Renomeie-a com um número maior.");
                }
            }

            $ran = [];
            foreach ($pending as $version => $file) {
                $this->apply((string) $version, $file);
                $ran[] = (string) $version;
            }

            return $ran;
        } finally {
            $this->db->execute('SELECT pg_advisory_unlock(?)', [self::LOCK_ID]);
            foreach ($previous as $setting => $value) {
                $this->db->fetchValue('SELECT set_config(?, ?, false)', [$setting, $value]);
            }
        }
    }

    /** Um arquivo numa transação; se uma trava de tabela não sai a tempo, espera e tenta de novo. */
    private function apply(string $version, string $file): void
    {
        $sql = (string) file_get_contents($file);
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->db->transaction(function (Database $db) use ($sql, $version, $file): void {
                    $db->fetchValue("SELECT set_config('lock_timeout', ?, true)", [$this->lockTimeout]);
                    $db->pdo()->exec($sql);
                    $db->execute(
                        'INSERT INTO schema_migrations (version, checksum) VALUES (?, ?)',
                        [$version, hash_file('sha256', $file)],
                    );
                });

                return;
            } catch (PDOException $e) {
                if ((string) $e->getCode() !== self::LOCK_NOT_AVAILABLE || $attempt >= $this->lockAttempts) {
                    throw $e;
                }
                error_log("[migrate] {$version}: tabela ocupada, nova tentativa {$attempt} de " . ($this->lockAttempts - 1));
                usleep($this->retryDelayMs * 1000 * $attempt);
            }
        }
    }

    /**
     * @return array<string, string> versão => caminho, em ordem
     */
    private function files(): array
    {
        $files = glob(rtrim($this->directory, '/') . '/*.sql') ?: [];
        sort($files);
        $result = [];
        foreach ($files as $file) {
            $result[basename($file, '.sql')] = $file;
        }

        return $result;
    }
}
