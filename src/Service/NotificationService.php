<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\NotificationType;
use App\Domain\Role;
use App\Repository\NotificationRepository;
use App\Repository\UserRepository;

/**
 * Notificações dentro do sistema. Centraliza "quem deve saber de quê".
 * Os serviços chamam estes métodos dentro da mesma transação da ação: ou a ação e o aviso
 * acontecem juntos, ou nenhum dos dois.
 */
final class NotificationService
{
    public function __construct(
        private readonly NotificationRepository $notifications,
        private readonly UserRepository $users,
    ) {
    }

    /**
     * @param list<int|null> $userIds ids nulos ou repetidos são ignorados
     */
    public function notify(array $userIds, ?int $ticketId, NotificationType $type, string $message, ?int $exceptUserId = null): void
    {
        $ids = [];
        foreach ($userIds as $id) {
            if ($id !== null && $id !== $exceptUserId) {
                $ids[$id] = $id;
            }
        }
        $this->notifications->createMany(array_values($ids), $ticketId, $type, $message);
    }

    public function notifyCompany(int $companyId, ?int $ticketId, NotificationType $type, string $message, ?int $exceptUserId = null): void
    {
        $this->notify($this->users->activeClientIds($companyId), $ticketId, $type, $message, $exceptUserId);
    }

    /** Atendentes e administradores (quem faz a triagem). */
    public function notifyStaff(?int $ticketId, NotificationType $type, string $message, ?int $exceptUserId = null): void
    {
        $this->notify($this->users->activeIdsByRole(Role::Attendant, Role::Admin), $ticketId, $type, $message, $exceptUserId);
    }

    public function notifyTechnicians(?int $ticketId, NotificationType $type, string $message, ?int $exceptUserId = null): void
    {
        $this->notify($this->users->activeIdsByRole(Role::Technician), $ticketId, $type, $message, $exceptUserId);
    }

    /** Avisa o responsável pelo chamado ou, se ainda não houver, toda a equipe de triagem. */
    public function notifyOwnerOrStaff(?int $ownerId, int $ticketId, NotificationType $type, string $message): void
    {
        if ($ownerId !== null) {
            $this->notify([$ownerId], $ticketId, $type, $message);
        } else {
            $this->notifyStaff($ticketId, $type, $message);
        }
    }
}
