<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Situação de um técnico dentro da equipe da OS.
 * Quem sai continua registrado (status "left"), para o histórico e os relatórios.
 */
enum MemberStatus: string
{
    case Working = 'working';
    case Completed = 'completed';
    case Left = 'left';
}
