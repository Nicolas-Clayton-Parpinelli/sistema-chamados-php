<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Ciclo de vida do chamado. As transições permitidas ficam centralizadas aqui e são
 * impostas por TicketRepository::transition(), que recusa qualquer mudança fora desta tabela.
 */
enum TicketStatus: string
{
    case Open = 'open';
    case Reopened = 'reopened';
    case Assumed = 'assumed';
    case AwaitingTechnician = 'awaiting_technician';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Aberto',
            self::Reopened => 'Reaberto',
            self::Assumed => 'Em triagem',
            self::AwaitingTechnician => 'Aguardando técnico',
            self::InProgress => 'Em atendimento',
            self::Resolved => 'Resolvido',
            self::Closed => 'Encerrado',
            self::Cancelled => 'Cancelado',
        };
    }

    /** Variação visual do selo (classe CSS badge--*). */
    public function tone(): string
    {
        return match ($this) {
            self::Open => 'info',
            self::Reopened => 'rose',
            self::Assumed => 'violet',
            self::AwaitingTechnician => 'warning',
            self::InProgress => 'primary',
            self::Resolved => 'success',
            self::Closed => 'neutral',
            self::Cancelled => 'danger',
        };
    }

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Open, self::Reopened => [self::Assumed, self::Cancelled],
            self::Assumed => [self::AwaitingTechnician, self::Resolved, self::Cancelled],
            self::AwaitingTechnician => [self::InProgress, self::Assumed, self::Cancelled],
            self::InProgress => [self::Resolved, self::AwaitingTechnician, self::Assumed, self::Cancelled],
            self::Resolved => [self::Closed, self::Reopened],
            self::Closed => [self::Reopened],
            self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    /** Chamado ainda em andamento (conta para filas e indicadores). */
    public function isActive(): bool
    {
        return !in_array($this, [self::Resolved, self::Closed, self::Cancelled], true);
    }

    /** O conteúdo do chamado ainda pode ser editado pelo cliente. */
    public function isEditable(): bool
    {
        return in_array($this, [self::Open, self::Reopened, self::Assumed, self::AwaitingTechnician], true);
    }

    /**
     * @return list<self>
     */
    public static function activeCases(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $s): bool => $s->isActive()));
    }

    /**
     * Aguardando triagem (aberto ou reaberto).
     *
     * @return list<self>
     */
    public static function queueCases(): array
    {
        return [self::Open, self::Reopened];
    }

    /**
     * Situações em que o chamado está em atendimento por alguém da equipe (transferência possível).
     *
     * @return list<self>
     */
    public static function inServiceCases(): array
    {
        return [self::Assumed, self::AwaitingTechnician, self::InProgress];
    }

    /**
     * Situações em que o responsável ainda responde pelo chamado: em atendimento ou resolvido
     * esperando o cliente. Quem sai da equipe passa esses chamados adiante (encerrados e cancelados
     * guardam o responsável só como histórico; reabertos voltam para a triagem sem dono).
     *
     * @return list<self>
     */
    public static function ownedCases(): array
    {
        return [...self::inServiceCases(), self::Resolved];
    }
}
