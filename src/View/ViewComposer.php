<?php

declare(strict_types=1);

namespace App\View;

use App\Domain\User;
use App\Repository\NotificationRepository;

/**
 * Prepara os dados comuns a todas as páginas (usuário, menu ativo e contador de notificações).
 */
final class ViewComposer
{
    public function __construct(
        private readonly View $view,
        private readonly NotificationRepository $notifications,
    ) {
    }

    public function compose(?User $user, string $path): void
    {
        $this->view->user = $user;
        $this->view->currentPath = $path;
        if ($user !== null) {
            // Só consulta o banco se a página renderizada mostrar o contador (POST, JSON e downloads não pagam).
            $this->view->setUnreadLoader(fn (): int => $this->notifications->countUnread($user->id));
        }
    }
}
