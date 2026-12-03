<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Attachment;
use App\Domain\Comment;
use App\Domain\Ticket;
use App\Domain\TicketEvent;
use App\Domain\User;
use App\Domain\WorkOrder;

/**
 * Tudo o que a página do chamado mostra, já filtrado para quem está vendo
 * (notas internas e eventos de bastidor só aparecem para a equipe interna).
 */
final class TicketDetails
{
    /**
     * @param list<WorkOrder> $workOrders histórico de OS do chamado (a ativa, se houver, inclusa)
     * @param list<Comment> $comments
     * @param list<Attachment> $attachments
     * @param list<TicketEvent> $events
     * @param list<User> $technicians técnicos ativos que podem ser chamados como apoio
     * @param list<User> $staff pessoas da equipe para quem o chamado pode ser transferido
     */
    public function __construct(
        public readonly Ticket $ticket,
        public readonly array $workOrders,
        public readonly ?WorkOrder $activeWorkOrder,
        public readonly array $comments,
        public readonly array $attachments,
        public readonly array $events,
        public readonly array $technicians,
        public readonly array $staff = [],
    ) {
    }
}
