<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Cnpj;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CnpjTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function cnpjs(): iterable
    {
        yield 'válido com máscara' => ['11.222.333/0001-81', true];
        yield 'válido só dígitos' => ['11222333000181', true];
        yield 'dígito verificador errado' => ['11.222.333/0001-82', false];
        yield 'todos os dígitos iguais' => ['11.111.111/1111-11', false];
        yield 'curto demais' => ['1122233300018', false];
        yield 'vazio' => ['', false];
    }

    #[DataProvider('cnpjs')]
    public function testValidatesCheckDigits(string $cnpj, bool $expected): void
    {
        self::assertSame($expected, Cnpj::isValid($cnpj));
    }

    public function testFormatsDigits(): void
    {
        self::assertSame('11.222.333/0001-81', Cnpj::format('11222333000181'));
        self::assertSame('11222333000181', Cnpj::digits('11.222.333/0001-81'));
    }
}
