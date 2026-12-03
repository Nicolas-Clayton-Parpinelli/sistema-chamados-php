<?php

declare(strict_types=1);

namespace Tests\Functional;

use PHPUnit\Framework\TestCase;

/**
 * O bin/console de verdade, em outro processo: códigos de saída que o entrypoint do container usa
 * e as travas dos comandos perigosos.
 */
final class ConsoleTest extends TestCase
{
    /**
     * @param array<string, string> $env
     * @return array{int, string} código de saída e saída de erro
     */
    private function console(array $env, string ...$args): array
    {
        $command = array_merge([PHP_BINARY, __DIR__ . '/../../bin/console'], array_values($args));
        $base = ['PATH' => (string) getenv('PATH'), 'APP_ENV' => 'production', 'DEMO_MODE' => 'false'];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + $base);
        self::assertNotFalse($process);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stderr];
    }

    public function testUnreachableDatabaseExitsWithTemporaryFailure(): void
    {
        // Porta 1 do localhost: nada escuta ali, a conexão é recusada na hora.
        [$code, $stderr] = $this->console(['DATABASE_URL' => 'postgres://app:x@127.0.0.1:1/chamados'], 'migrate');

        self::assertSame(75, $code, 'O entrypoint só tenta de novo com 75.');
        self::assertStringContainsString('[banco indisponível]', $stderr);
    }

    public function testInvalidConfigurationFailsAtOnce(): void
    {
        [$code, $stderr] = $this->console(['DATABASE_URL' => 'postgres://app:x@127.0.0.1:1/chamados', 'SESSION_LIFETIME' => 'abc'], 'migrate');

        self::assertSame(1, $code);
        self::assertStringContainsString('SESSION_LIFETIME', $stderr);
    }

    public function testDemoSeedRefusesOutsideDemoMode(): void
    {
        // Mesmo com --force: em produção, apagar todos os dados nunca é permitido.
        [$code, $stderr] = $this->console(['DATABASE_URL' => 'postgres://app:x@127.0.0.1:1/chamados'], 'demo:seed', '--force');

        self::assertSame(1, $code);
        self::assertStringContainsString('demo:seed apaga todos os dados', $stderr);
    }

    public function testUnknownCommandIsAnError(): void
    {
        [$code, $stderr] = $this->console(['DATABASE_URL' => 'postgres://app:x@127.0.0.1:1/chamados'], 'nao-existe');

        self::assertSame(1, $code);
        self::assertStringContainsString('Comando desconhecido', $stderr);
    }
}
