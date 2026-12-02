<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Role;
use App\Repository\NotificationRepository;
use App\Repository\UserRepository;

/**
 * Notificações dentro do sistema. Centraliza "quem deve saber de quê".
 */
class NotificationService
{
    public function __construct(
        private readonly NotificationRepository $notifications,
        private readonly UserRepository $users,
    ) {
    }

    /**
     * @param list<int|null> $userIds ids nulos ou repetidos são ignorados
     */
    public function notify(array $userIds, ?int $ticketId, string $type, string $message, ?int $exceptUserId = null): void
    {
        $ids = array_values(array_unique(array_filter(
            $userIds,
            static fn (?int $id): bool => $id !== null && $id !== $exceptUserId,
        )));
        if ($ids !== []) {
            $this->notifications->createMany($ids, $ticketId, $type, $message);
        }
    }

    public function notifyCompany(int $companyId, ?int $ticketId, string $type, string $message, ?int $exceptUserId = null): void
    {
        $this->notify($this->users->activeClientIds($companyId), $ticketId, $type, $message, $exceptUserId);
    }

    /** Atendentes e administradores (quem faz a triagem). */
    public function notifyStaff(?int $ticketId, string $type, string $message, ?int $exceptUserId = null): void
    {
        $this->notify($this->users->activeIdsByRole(Role::Attendant, Role::Admin), $ticketId, $type, $message, $exceptUserId);
    }

    public function notifyTechnicians(?int $ticketId, string $type, string $message, ?int $exceptUserId = null): void
    {
        $this->notify($this->users->activeIdsByRole(Role::Technician), $ticketId, $type, $message, $exceptUserId);
    }
}
