<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Limits;
use App\Domain\Priority;
use App\Exception\ValidationException;
use App\Support\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    public function testCollectsOneErrorPerField(): void
    {
        $v = new Validator(['title' => '  ', 'email' => 'nao-e-email', 'priority' => 'urgentissima']);
        $v->field('title', 'o título')->required()->length(5);
        $v->field('email', 'o e-mail')->email();
        $v->field('priority', 'a prioridade')->oneOf(Priority::class);

        self::assertFalse($v->passes());
        self::assertSame('Preencha o título.', $v->errors()['title']);
        self::assertArrayHasKey('email', $v->errors());
        self::assertArrayHasKey('priority', $v->errors());
    }

    public function testFirstFailingRuleWins(): void
    {
        $v = new Validator(['title' => 'abc']);
        $v->field('title', 'o título')->required()->length(Limits::TITLE_MIN, Limits::TITLE_MAX);

        self::assertSame('O título precisa ter pelo menos ' . Limits::TITLE_MIN . ' caracteres.', $v->errors()['title']);
    }

    public function testNormalizesValues(): void
    {
        $v = new Validator(['email' => '  Fulano@Exemplo.COM ', 'cnpj' => '11.222.333/0001-81', 'state' => 'sp']);
        $v->field('email', 'o e-mail')->email();
        $v->field('cnpj', 'o CNPJ')->cnpj();
        $v->field('state', 'o estado')->state();

        self::assertTrue($v->passes());
        self::assertSame('fulano@exemplo.com', $v->get('email'));
        self::assertSame('11222333000181', $v->get('cnpj'));
        self::assertSame('SP', $v->get('state'));
    }

    public function testRejectsOversizedEmail(): void
    {
        $v = new Validator(['email' => str_repeat('a', Limits::EMAIL_MAX) . '@exemplo.com']);
        $v->field('email', 'o e-mail')->email();

        self::assertArrayHasKey('email', $v->errors());
    }

    public function testPasswordPolicyAndConfirmation(): void
    {
        $weak = new Validator(['password' => 'abcdefgh', 'password_confirmation' => 'abcdefgh']);
        $weak->field('password', 'a senha')->password('password_confirmation');
        self::assertArrayHasKey('password', $weak->errors());

        $tooLong = new Validator(['password' => str_repeat('a1', 40)]);
        $tooLong->field('password', 'a senha')->password();
        self::assertArrayHasKey('password', $tooLong->errors(), 'acima de 72 bytes o bcrypt ignoraria o resto');

        $mismatch = new Validator(['password' => 'Senha1234', 'password_confirmation' => 'Senha12345']);
        $mismatch->field('password', 'a senha')->password('password_confirmation');
        self::assertArrayHasKey('password_confirmation', $mismatch->errors());

        $ok = new Validator(['password' => 'Senha1234', 'password_confirmation' => 'Senha1234']);
        $ok->field('password', 'a senha')->password('password_confirmation');
        self::assertTrue($ok->passes());
    }

    public function testAssertValidThrowsWithAllErrors(): void
    {
        $v = new Validator([]);
        $v->field('a', 'o campo A')->required();
        $v->field('b', 'o campo B')->required();

        try {
            $v->assertValid();
            self::fail('Deveria lançar ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(['a', 'b'], array_keys($e->errors));
        }
    }

    public function testTextHelperTrimsAndValidates(): void
    {
        self::assertSame('Motivo válido', Validator::text('  Motivo válido  ', 'o motivo', Limits::REASON_MIN));

        $this->expectException(ValidationException::class);
        Validator::text('abc', 'o motivo', Limits::REASON_MIN);
    }

    public function testNullableReturnsNullForEmptyStrings(): void
    {
        $v = new Validator(['address' => '   ', 'phone' => '(18) 99999-0000']);
        self::assertNull($v->nullable('address'));
        self::assertSame('(18) 99999-0000', $v->nullable('phone'));
    }
}
