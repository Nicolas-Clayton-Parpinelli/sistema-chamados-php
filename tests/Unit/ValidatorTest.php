<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Priority;
use App\Support\ValidationException;
use App\Support\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    public function testCollectsOneErrorPerField(): void
    {
        $v = new Validator(['title' => '  ', 'email' => 'nao-e-email', 'priority' => 'urgentissima']);
        $v->required('title', 'O título')->minLength('title', 5)
            ->email('email')
            ->in('priority', Priority::class);

        self::assertFalse($v->passes());
        self::assertSame('O título é obrigatório.', $v->errors()['title']);
        self::assertArrayHasKey('email', $v->errors());
        self::assertArrayHasKey('priority', $v->errors());
    }

    public function testNormalizesValues(): void
    {
        $v = new Validator(['email' => '  Fulano@Exemplo.COM ', 'cnpj' => '11.222.333/0001-81', 'state' => 'sp']);
        $v->email('email')->cnpj('cnpj')->state('state');

        self::assertTrue($v->passes());
        self::assertSame('fulano@exemplo.com', $v->get('email'));
        self::assertSame('11222333000181', $v->get('cnpj'));
        self::assertSame('SP', $v->get('state'));
    }

    public function testPasswordPolicyAndConfirmation(): void
    {
        $weak = new Validator(['password' => 'abcdefgh', 'password_confirmation' => 'abcdefgh']);
        $weak->password('password', 'password_confirmation');
        self::assertArrayHasKey('password', $weak->errors());

        $mismatch = new Validator(['password' => 'Senha1234', 'password_confirmation' => 'Senha12345']);
        $mismatch->password('password', 'password_confirmation');
        self::assertArrayHasKey('password_confirmation', $mismatch->errors());

        $ok = new Validator(['password' => 'Senha1234', 'password_confirmation' => 'Senha1234']);
        $ok->password('password', 'password_confirmation');
        self::assertTrue($ok->passes());
    }

    public function testAssertValidThrowsWithAllErrors(): void
    {
        $v = new Validator([]);
        $v->required('a')->required('b');

        try {
            $v->assertValid();
            self::fail('Deveria lançar ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(['a', 'b'], array_keys($e->errors));
        }
    }

    public function testNullableReturnsNullForEmptyStrings(): void
    {
        $v = new Validator(['address' => '   ', 'phone' => '(18) 99999-0000']);
        self::assertNull($v->nullable('address'));
        self::assertSame('(18) 99999-0000', $v->nullable('phone'));
    }
}
