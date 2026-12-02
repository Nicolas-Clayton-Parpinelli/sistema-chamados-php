<?php

declare(strict_types=1);

namespace App\Domain;

enum Category: string
{
    case Computer = 'computer';
    case Mobile = 'mobile';
    case Server = 'server';
    case Printer = 'printer';
    case Tv = 'tv';
    case Network = 'network';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Computer => 'Computador',
            self::Mobile => 'Celular ou tablet',
            self::Server => 'Servidor',
            self::Printer => 'Impressora',
            self::Tv => 'TV ou monitor',
            self::Network => 'Rede e internet',
            self::Other => 'Outros',
        };
    }

    /** Nome do ícone no sprite SVG. */
    public function icon(): string
    {
        return match ($this) {
            self::Computer => 'monitor',
            self::Mobile => 'smartphone',
            self::Server => 'server',
            self::Printer => 'printer',
            self::Tv => 'tv',
            self::Network => 'wifi',
            self::Other => 'tool',
        };
    }
}
