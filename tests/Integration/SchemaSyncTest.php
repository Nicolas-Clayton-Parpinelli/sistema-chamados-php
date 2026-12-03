<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Category;
use App\Domain\MemberStatus;
use App\Domain\NotificationType;
use App\Domain\Priority;
use App\Domain\Role;
use App\Domain\TechnicianRole;
use App\Domain\TicketEventType;
use App\Domain\TicketStatus;
use App\Domain\WorkOrderStatus;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Os enums do PHP e as listas de valores aceitos pelo banco (CHECK) precisam andar juntos:
 * um caso novo no PHP sem migração quebraria em produção na primeira gravação.
 */
final class SchemaSyncTest extends IntegrationTestCase
{
    /**
     * @return iterable<string, array{0: string, 1: class-string<\BackedEnum>}>
     */
    public static function constraints(): iterable
    {
        yield 'perfil do usuário' => ['users_role_check', Role::class];
        yield 'situação do chamado' => ['tickets_status_check', TicketStatus::class];
        yield 'situação nos eventos' => ['ticket_events_status_known', TicketStatus::class];
        yield 'prioridade do chamado' => ['tickets_priority_check', Priority::class];
        yield 'prioridade da OS' => ['work_orders_priority_check', Priority::class];
        yield 'categoria' => ['tickets_category_check', Category::class];
        yield 'situação da OS' => ['work_orders_status_check', WorkOrderStatus::class];
        yield 'papel na equipe' => ['work_order_technicians_role_check', TechnicianRole::class];
        yield 'situação na equipe' => ['work_order_technicians_status_check', MemberStatus::class];
        yield 'tipo de evento' => ['ticket_events_action_known', TicketEventType::class];
        yield 'tipo de notificação' => ['notifications_type_known', NotificationType::class];
    }

    /**
     * @param class-string<\BackedEnum> $enum
     */
    #[DataProvider('constraints')]
    public function testDatabaseAcceptsExactlyTheEnumValues(string $constraint, string $enum): void
    {
        $definition = (string) $this->db->fetchValue(
            "SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = ? AND connamespace = 'public'::regnamespace",
            [$constraint],
        );
        self::assertNotSame('', $definition, "Restrição {$constraint} não existe");
        preg_match_all("/'([^']+)'::/", $definition, $matches);

        $inDatabase = array_values(array_unique($matches[1]));
        $inPhp = array_map(static fn (\BackedEnum $case): string => (string) $case->value, $enum::cases());

        self::assertEqualsCanonicalizing($inPhp, $inDatabase, "{$enum} × {$constraint}");
    }
}
