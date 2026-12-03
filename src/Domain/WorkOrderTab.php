<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Abas da tela de OS do técnico.
 */
enum WorkOrderTab: string
{
    /** OS esperando um técnico aceitar. */
    case Available = 'available';
    /** OS de que o técnico participa ou participou. */
    case Mine = 'mine';

    public static function fromQuery(string $value): self
    {
        return self::tryFrom($value) ?? self::Available;
    }

    /** Endereço da aba (a primeira é a página sem parâmetro). */
    public function url(): string
    {
        return $this === self::Available ? '/work-orders' : '/work-orders?tab=' . $this->value;
    }
}
