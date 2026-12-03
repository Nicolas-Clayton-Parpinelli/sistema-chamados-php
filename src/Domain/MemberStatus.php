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

    public function label(): string
    {
        return match ($this) {
            self::Working => 'Em atendimento',
            self::Completed => 'Concluiu',
            self::Left => 'Saiu',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Working => 'neutral',
            self::Completed => 'success',
            self::Left => 'outline',
        };
    }
}
