<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Database;
use App\Support\Clock;
use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;

/**
 * Sessões guardadas no PostgreSQL (o disco do plano gratuito do Render é apagado a cada reinício).
 *
 * - O banco guarda só o SHA-256 do id: quem ler a tabela não consegue usar as sessões.
 * - validateId() faz o "strict mode" do PHP funcionar: um id inventado pelo cliente é trocado por um novo.
 * - Expiração por inatividade e também por tempo máximo total desde o login.
 * - A sessão sabe de qual usuário é, para encerrar as sessões dele quando a senha muda ou a conta é desativada.
 * - As datas vêm do Clock da aplicação (mesma fonte de tempo do resto do sistema e dos testes).
 */
final class DatabaseSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private const ALIVE = 'last_activity > ? AND created_at > ?';

    /** Atividade só é regravada se a anterior tiver mais que isto: evita um UPDATE por requisição. */
    private const TOUCH_INTERVAL_SECONDS = 60;

    private ?int $userId = null;
    private bool $skipActivity = false;

    /** @var array<string, string> payload lido no validateId, reaproveitado pelo read (uma consulta só) */
    private array $loaded = [];

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly int $idleLifetime,
        private readonly int $absoluteLifetime,
    ) {
    }

    /** Dono da sessão atual (gravado junto com os dados no fim da requisição). */
    public function setUserId(?int $userId): void
    {
        $this->userId = $userId;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    /** Requisições automáticas (contador de notificações) não renovam a inatividade. */
    public function skipActivityUpdate(): void
    {
        $this->skipActivity = true;
    }

    public function validateId(string $id): bool
    {
        $payload = $this->db->fetchValue(
            'SELECT payload FROM sessions WHERE id_hash = ? AND ' . self::ALIVE,
            [self::hash($id), ...$this->limits()],
        );
        if (!is_string($payload)) {
            unset($this->loaded[$id]);

            return false;
        }
        $this->loaded[$id] = $payload;

        return true;
    }

    public function read(string $id): string
    {
        if (isset($this->loaded[$id])) {
            $payload = $this->loaded[$id];
            unset($this->loaded[$id]);

            return $payload;
        }
        $payload = $this->db->fetchValue(
            'SELECT payload FROM sessions WHERE id_hash = ? AND ' . self::ALIVE,
            [self::hash($id), ...$this->limits()],
        );

        return is_string($payload) ? $payload : '';
    }

    public function write(string $id, string $data): bool
    {
        $now = $this->clock->sql();
        $this->db->execute(
            'INSERT INTO sessions (id_hash, user_id, payload, created_at, last_activity) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (id_hash) DO UPDATE SET payload = EXCLUDED.payload, user_id = EXCLUDED.user_id, last_activity = EXCLUDED.last_activity',
            [self::hash($id), $this->userId, $data, $now, $now],
        );

        return true;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        if ($this->skipActivity) {
            return true;
        }
        $now = $this->clock->now();
        $this->db->execute(
            'UPDATE sessions SET last_activity = ? WHERE id_hash = ? AND last_activity < ?',
            [$this->clock->sql($now), self::hash($id), $this->clock->sql($now->modify('-' . self::TOUCH_INTERVAL_SECONDS . ' seconds'))],
        );

        return true;
    }

    public function destroy(string $id): bool
    {
        $this->db->execute('DELETE FROM sessions WHERE id_hash = ?', [self::hash($id)]);

        return true;
    }

    public function gc(int $max_lifetime): int
    {
        $now = $this->clock->now();

        return $this->db->execute(
            'DELETE FROM sessions WHERE last_activity < ? OR created_at < ?',
            [
                $this->clock->sql($now->modify('-' . max($max_lifetime, $this->idleLifetime) . ' seconds')),
                $this->clock->sql($now->modify('-' . $this->absoluteLifetime . ' seconds')),
            ],
        );
    }

    /** Encerra as outras sessões do usuário (ex.: depois de trocar a senha). */
    public function destroyOtherSessions(int $userId, string $currentId): int
    {
        return $this->db->execute('DELETE FROM sessions WHERE user_id = ? AND id_hash <> ?', [$userId, self::hash($currentId)]);
    }

    /** Encerra todas as sessões de um usuário (conta desativada ou senha redefinida pelo admin). */
    public function destroyUserSessions(int $userId): int
    {
        return $this->db->execute('DELETE FROM sessions WHERE user_id = ?', [$userId]);
    }

    /** Encerra as sessões de todos os usuários de uma empresa desativada. */
    public function destroyCompanySessions(int $companyId): int
    {
        return $this->db->execute('DELETE FROM sessions WHERE user_id IN (SELECT id FROM users WHERE company_id = ?)', [$companyId]);
    }

    /**
     * @return array{0: string, 1: string} limites de última atividade e de criação
     */
    private function limits(): array
    {
        $now = $this->clock->now();

        return [
            $this->clock->sql($now->modify("-{$this->idleLifetime} seconds")),
            $this->clock->sql($now->modify("-{$this->absoluteLifetime} seconds")),
        ];
    }

    private static function hash(string $id): string
    {
        return hash('sha256', $id);
    }
}
