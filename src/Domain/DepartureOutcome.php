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
    /**
     * Todos os que ficaram já tinham concluído a parte deles. A OS não é finalizada sozinha:
     * o atendente decide se chama um substituto ou conclui a OS com uma justificativa.
     */
    case AwaitingDecision;

    /** Frase curta para avisos ("a OS voltou para a fila"). */
    public function summary(): string
    {
        return match ($this) {
            self::Continues => 'o restante da equipe continua o atendimento.',
            self::ReturnedToQueue => 'ninguém ficou na equipe e a OS voltou para a fila dos técnicos.',
            self::AwaitingDecision => 'quem ficou já concluiu; a OS aguarda a sua decisão.',
        };
    }
}
