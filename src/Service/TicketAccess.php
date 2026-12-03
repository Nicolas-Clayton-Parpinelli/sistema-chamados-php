<?php

declare(strict_types=1);

namespace App\Service;

use App\Domain\Ticket;
use App\Domain\User;
use App\Exception\NotFoundException;
use App\Repository\TicketRepository;
use App\Security\Policy;

/**
 * Único ponto que decide se um chamado existe para alguém. Quem não pode vê-lo recebe 404: a
 * resposta não confirma que o número existe, e um cliente não descobre chamados de outra empresa
 * trocando o número na URL. Leituras, casos de uso, OS e anexos passam todos por aqui.
 */
final class TicketAccess
{
    public function __construct(
        private readonly TicketRepository $tickets,
        private readonly Policy $policy,
    ) {
    }

    /** Chamado visível para $user, sem trava (telas e downloads). */
    public function visible(User $user, int $ticketId, string $notFound = 'Chamado não encontrado.'): Ticket
    {
        $ticket = $this->tickets->find($ticketId);
        if ($ticket === null || !$this->policy->viewTicket($user, $ticket)) {
            throw new NotFoundException($notFound);
        }

        return $ticket;
    }

    /**
     * Trava a linha do chamado, relê e confere a visibilidade. Dentro de uma transação, é o
     * primeiro passo da ordem de travas (chamado → OS → usuário): quem chega depois espera aqui.
     */
    public function lockVisible(User $user, int $ticketId): Ticket
    {
        $this->tickets->lock($ticketId) ?? throw new NotFoundException('Chamado não encontrado.');

        return $this->visible($user, $ticketId);
    }
}
