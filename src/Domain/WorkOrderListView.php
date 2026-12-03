<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Agrupamentos usados na listagem de OS (além das situações individuais).
 */
enum WorkOrderListView: string
{
    case Active = 'active';
    /** Ativas com o prazo vencido. */
    case Overdue = 'overdue';
    case All = 'all';
}
