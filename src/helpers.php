<?php

declare(strict_types=1);

/**
 * Funções auxiliares usadas nos templates e repositórios.
 */

if (!function_exists('e')) {
    /** Escapa texto para HTML (proteção contra XSS). */
    function e(mixed $value): string
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('like_escape')) {
    /** Escapa curingas para uso seguro em LIKE/ILIKE. */
    function like_escape(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}

if (!function_exists('icon')) {
    /**
     * Ícone do sprite SVG (decorativo, escondido de leitores de tela). O sprite leva a versão
     * pelo conteúdo, como os outros arquivos estáticos (cache de 1 ano sem ícone desatualizado).
     */
    function icon(string $name, string $class = ''): string
    {
        static $version = null;
        if ($version === null) {
            $hash = hash_file('xxh3', __DIR__ . '/../public/assets/img/icons.svg');
            $version = $hash !== false ? substr($hash, 0, 10) : '0';
        }

        return sprintf(
            '<svg class="icon %s" aria-hidden="true" focusable="false"><use href="/assets/img/icons.svg?v=%s#%s"></use></svg>',
            e($class),
            $version,
            e($name),
        );
    }
}

if (!function_exists('local_time')) {
    function local_time(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->setTimezone(new DateTimeZone(date_default_timezone_get()));
    }
}

if (!function_exists('format_datetime')) {
    function format_datetime(?DateTimeImmutable $moment, string $format = 'd/m/Y H:i'): string
    {
        return $moment === null ? '—' : local_time($moment)->format($format);
    }
}

if (!function_exists('relative_time')) {
    /** "há 5 min", "em 2 h", "ontem às 14:30"... */
    /** Tempo relativo ("há 5 min", "em 2 h"). $now vem do relógio da aplicação ($view->now()). */
    function relative_time(DateTimeImmutable $moment, DateTimeImmutable $now): string
    {
        $diff = $now->getTimestamp() - $moment->getTimestamp();
        $future = $diff < 0;
        $seconds = abs($diff);

        $text = match (true) {
            $seconds < 60 => 'menos de 1 min',
            $seconds < 3600 => intdiv($seconds, 60) . ' min',
            $seconds < 86400 => intdiv($seconds, 3600) . ' h',
            $seconds < 86400 * 30 => intdiv($seconds, 86400) . (intdiv($seconds, 86400) === 1 ? ' dia' : ' dias'),
            default => '',
        };
        if ($text === '') {
            return format_datetime($moment, 'd/m/Y');
        }

        return $future ? "em {$text}" : "há {$text}";
    }
}

if (!function_exists('plural')) {
    /** "1 chamado" / "3 chamados": número + palavra no singular ou plural. */
    function plural(int $count, string $one, string $many): string
    {
        return $count . ' ' . ($count === 1 ? $one : $many);
    }
}

if (!function_exists('format_bytes')) {
    function format_bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => number_format($bytes / 1048576, 1, ',', '.') . ' MB',
            $bytes >= 1024 => number_format($bytes / 1024, 0, ',', '.') . ' KB',
            default => $bytes . ' B',
        };
    }
}

if (!function_exists('format_hours')) {
    function format_hours(?float $hours): string
    {
        if ($hours === null) {
            return '—';
        }
        if ($hours < 1) {
            return max(1, (int) round($hours * 60)) . ' min';
        }
        if ($hours < 48) {
            return number_format($hours, 1, ',', '.') . ' h';
        }

        return number_format($hours / 24, 1, ',', '.') . ' dias';
    }
}

if (!function_exists('format_number')) {
    function format_number(float|int $value, int $decimals = 0): string
    {
        return number_format($value, $decimals, ',', '.');
    }
}
