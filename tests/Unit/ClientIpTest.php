<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Request;
use App\Support\IpRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * IP do cliente atrás de proxy: o limite de login e a auditoria dependem dele, então um
 * cabeçalho forjado pelo próprio cliente não pode trocar o IP.
 */
final class ClientIpTest extends TestCase
{
    private const PROXIES = ['10.0.0.0/8', '127.0.0.1', '::1'];

    /** @var array<mixed> */
    private array $server = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: bool}>
     */
    public static function ranges(): iterable
    {
        yield 'IPv4 dentro' => ['10.0.0.0/8', '10.20.30.40', true];
        yield 'IPv4 fora' => ['10.0.0.0/8', '11.0.0.1', false];
        yield 'máscara quebrada no meio do byte' => ['192.168.0.0/23', '192.168.1.200', true];
        yield 'fora da máscara /23' => ['192.168.0.0/23', '192.168.2.1', false];
        yield 'IP exato sem máscara' => ['127.0.0.1', '127.0.0.1', true];
        yield 'IPv6 dentro' => ['fd00::/8', 'fd12:3456::1', true];
        yield 'IPv4 contra faixa IPv6' => ['fd00::/8', '10.0.0.1', false];
        yield 'máscara inválida' => ['10.0.0.0/40', '10.0.0.1', false];
        yield 'máscara que não é número' => ['10.0.0.0/abc', '8.8.8.8', false];
        yield 'máscara vazia' => ['10.0.0.0/', '8.8.8.8', false];
        yield 'texto qualquer' => ['10.0.0.0/8', 'não é ip', false];
    }

    #[DataProvider('ranges')]
    public function testCidrMatching(string $range, string $ip, bool $expected): void
    {
        self::assertSame($expected, IpRange::contains($range, $ip));
    }

    /**
     * @param array<string, string> $server
     */
    private function requestFrom(array $server, string $clientIpHeader = ''): Request
    {
        $_SERVER = $server + ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'];

        return Request::fromGlobals(true, self::PROXIES, $clientIpHeader);
    }

    public function testForwardedHeaderIsIgnoredWhenTheConnectionIsNotFromAProxy(): void
    {
        $request = $this->requestFrom(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4']);

        self::assertSame('203.0.113.9', $request->ip);
    }

    public function testRightmostUntrustedAddressWins(): void
    {
        // O cliente tentou se passar por 1.2.3.4; o proxy confiável acrescentou o IP real no fim.
        $request = $this->requestFrom(['REMOTE_ADDR' => '10.1.1.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7, 10.2.2.2']);

        self::assertSame('198.51.100.7', $request->ip);
    }

    public function testEdgeHeaderIsUsedWhenConfigured(): void
    {
        $request = $this->requestFrom(
            ['REMOTE_ADDR' => '10.1.1.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 10.9.9.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.20'],
            'CF-Connecting-IP',
        );

        self::assertSame('198.51.100.20', $request->ip);
    }

    public function testForwardedProtoOnlyCountsBehindTrustedProxy(): void
    {
        self::assertTrue($this->requestFrom(['REMOTE_ADDR' => '10.1.1.1', 'HTTP_X_FORWARDED_PROTO' => 'https'])->secure);
        self::assertFalse($this->requestFrom(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'])->secure);
    }

    public function testClientsAreGroupedByNetwork(): void
    {
        self::assertSame('203.0.113.9/32', IpRange::network('203.0.113.9'));
        self::assertSame('2001:db8:1:2::/64', IpRange::network('2001:db8:1:2:aaaa::1'));
        self::assertSame(IpRange::network('2001:db8:1:2::1'), IpRange::network('2001:db8:1:2:ffff:ffff:ffff:ffff'));
        self::assertNotSame(IpRange::network('2001:db8:1:2::1'), IpRange::network('2001:db8:1:3::1'));
        self::assertSame('sem-ip', IpRange::network('sem-ip'));
    }
}
