<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Priority;
use App\Domain\TicketStatus;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class TicketStatusTest extends TestCase
{
    public function testMainFlowTransitionsAreAllowed(): void
    {
        $flow = [
            TicketStatus::Open, TicketStatus::Assumed, TicketStatus::AwaitingTechnician,
            TicketStatus::InProgress, TicketStatus::Resolved, TicketStatus::Closed, TicketStatus::Reopened,
        ];
        for ($i = 0; $i < count($flow) - 1; $i++) {
            self::assertTrue(
                $flow[$i]->canTransitionTo($flow[$i + 1]),
                "{$flow[$i]->value} → {$flow[$i + 1]->value} deveria ser permitido",
            );
        }
    }

    public function testInvalidTransitionsAreBlocked(): void
    {
        self::assertFalse(TicketStatus::Open->canTransitionTo(TicketStatus::Resolved));
        self::assertFalse(TicketStatus::Closed->canTransitionTo(TicketStatus::Cancelled));
        self::assertFalse(TicketStatus::Resolved->canTransitionTo(TicketStatus::Cancelled));
        self::assertSame([], TicketStatus::Cancelled->allowedTransitions());
    }

    public function testActiveAndEditableStates(): void
    {
        self::assertTrue(TicketStatus::InProgress->isActive());
        self::assertFalse(TicketStatus::Closed->isActive());
        self::assertTrue(TicketStatus::Open->isEditable());
        self::assertFalse(TicketStatus::InProgress->isEditable());
        self::assertNotContains(TicketStatus::Resolved, TicketStatus::activeCases());
    }

    public function testEveryStatusHasLabelAndTone(): void
    {
        foreach (TicketStatus::cases() as $status) {
            self::assertNotSame('', $status->label());
            self::assertNotSame('', $status->tone());
        }
    }

    public function testPriorityDeadlines(): void
    {
        $start = new DateTimeImmutable('2026-01-01 08:00:00 UTC');
        self::assertSame('2026-01-01 12:00', Priority::High->deadlineFrom($start)->format('Y-m-d H:i'));
        self::assertSame('2026-01-02 08:00', Priority::Medium->deadlineFrom($start)->format('Y-m-d H:i'));
        self::assertSame('2026-01-04 08:00', Priority::Low->deadlineFrom($start)->format('Y-m-d H:i'));
        self::assertLessThan(Priority::Low->weight(), Priority::High->weight());
    }
}
