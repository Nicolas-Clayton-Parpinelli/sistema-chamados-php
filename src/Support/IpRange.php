<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Faixas de IP (v4 e v6): reconhecer proxies confiáveis e agrupar endereços de uma mesma rede.
 */
final class IpRange
{
    /**
     * A rede que identifica um cliente para limites e auditoria, em notação CIDR: o próprio IPv4
     * (/32) ou o prefixo /64 do IPv6, porque um provedor entrega um /64 inteiro a cada cliente e
     * trocar de endereço dentro dele não pode zerar contadores. Texto que não é IP volta como está.
     */
    public static function network(string $ip): string
    {
        $binary = @inet_pton($ip);
        if ($binary === false) {
            return $ip;
        }
        if (strlen($binary) === 4) {
            return $ip . '/32';
        }
        $prefix = inet_ntop(substr($binary, 0, 8) . str_repeat("\0", 8));

        return ($prefix === false ? $ip : $prefix) . '/64';
    }

    /**
     * @param list<string> $ranges
     */
    public static function containsAny(array $ranges, string $ip): bool
    {
        foreach ($ranges as $range) {
            if (self::contains($range, $ip)) {
                return true;
            }
        }

        return false;
    }

    public static function contains(string $range, string $ip): bool
    {
        $slash = strpos($range, '/');
        $subnet = $slash === false ? $range : substr($range, 0, $slash);
        $bits = $slash === false ? null : substr($range, $slash + 1);
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        if ($bits !== null && !ctype_digit($bits)) {
            return false; // "10.0.0.0/abc" viraria /0 (todos os IPs) com um cast ingênuo
        }
        $bits = $bits === null ? $maxBits : (int) $bits;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }
        $remainder = $bits % 8;
        if ($remainder === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }
}
