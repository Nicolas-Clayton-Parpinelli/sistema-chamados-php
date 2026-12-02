<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * O que aconteceu com a OS depois que um técnico saiu (ou foi removido) da equipe.
 */
enum DepartureOutcome
{
    /** Ainda há técnicos trabalhando: a OS segue em andamento. */
    case Continues;
    /** Ninguém ficou: a OS volta a ficar disponível para todos os técnicos. */
    case ReturnedToQueue;
    /** Todos os que ficaram já tinham concluído: a OS foi finalizada. */
    case Finished;
}
