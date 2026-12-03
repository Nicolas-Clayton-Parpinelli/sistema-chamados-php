<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Config;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private const KEYS = ['SESSION_LIFETIME', 'MAX_UPLOAD_BYTES', 'APP_ENV', 'APP_DEBUG', 'DEMO_MODE'];

    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $key) {
            $this->saved[$key] = getenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
            unset($_ENV[$key]);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLifetimes(): iterable
    {
        yield 'texto' => ['abc'];
        yield 'decimal' => ['7200.5'];
        yield 'abaixo do mínimo' => ['60'];
        yield 'negativo' => ['-1'];
    }

    #[DataProvider('invalidLifetimes')]
    public function testInvalidIntegerStopsTheApplicationAtStartup(string $value): void
    {
        putenv("SESSION_LIFETIME={$value}");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SESSION_LIFETIME precisa ser um número inteiro maior ou igual a 300');
        Config::fromEnvironment();
    }

    public function testValidIntegerAndDefaultsAreRead(): void
    {
        putenv('SESSION_LIFETIME=900');
        putenv('MAX_UPLOAD_BYTES');
        putenv('DEMO_MODE=true');

        $config = Config::fromEnvironment();

        self::assertSame(900, $config->sessionLifetime);
        self::assertSame(1024 * 1024, $config->maxUploadBytes, 'Na demonstração o limite de anexo é menor.');
    }

    public function testProductionNeverShowsErrorDetails(): void
    {
        putenv('APP_ENV=production');
        putenv('APP_DEBUG=true');

        self::assertFalse(Config::fromEnvironment()->debug);
    }
}
