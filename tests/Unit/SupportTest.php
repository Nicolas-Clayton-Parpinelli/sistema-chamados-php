<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Container;
use App\Http\Request;
use App\Http\Response;
use App\Support\Paginator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SupportTest extends TestCase
{
    public function testEscapeHelperNeutralizesHtml(): void
    {
        self::assertSame('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', e('<script>alert("x")</script>'));
        self::assertSame('&#039;', e("'"));
        self::assertSame('', e(null));
    }

    public function testLikeEscape(): void
    {
        self::assertSame('100\\% \\_ok', like_escape('100% _ok'));
    }

    public function testRelativeTime(): void
    {
        $now = new DateTimeImmutable('2026-03-10 12:00:00 UTC');
        self::assertSame('há 5 min', relative_time($now->modify('-5 minutes'), $now));
        self::assertSame('há 3 h', relative_time($now->modify('-3 hours'), $now));
        self::assertSame('há 1 dia', relative_time($now->modify('-1 day'), $now));
        self::assertSame('em 2 h', relative_time($now->modify('+2 hours'), $now));
    }

    public function testFormatHelpers(): void
    {
        self::assertSame('1,5 MB', format_bytes(1572864));
        self::assertSame('30 min', format_hours(0.5));
        self::assertSame('3,5 h', format_hours(3.5));
        self::assertSame('2,0 dias', format_hours(48.0));
        self::assertSame('—', format_hours(null));
    }

    public function testPaginatorBounds(): void
    {
        $p = new Paginator(total: 45, page: 99, perPage: 20);
        self::assertSame(3, $p->page);
        self::assertSame(40, $p->offset());
        self::assertSame(41, $p->from());
        self::assertSame(45, $p->to());
        self::assertFalse($p->hasNext());

        $empty = new Paginator(0, 1, 10);
        self::assertSame(0, $empty->from());
        self::assertSame(1, $empty->pages);
    }

    public function testRedirectNeverLeavesTheSite(): void
    {
        self::assertSame('/', Response::redirect('https://malicioso.example')->header('Location'));
        self::assertSame('/', Response::redirect('//malicioso.example')->header('Location'));
        self::assertSame('/tickets/1', Response::redirect('/tickets/1')->header('Location'));
    }

    public function testDownloadHeadersAreSafe(): void
    {
        $response = Response::download('conteúdo', 'relatório "final".pdf', 'application/pdf');
        self::assertStringStartsWith('attachment;', (string) $response->header('Content-Disposition'));
        self::assertStringNotContainsString('"final"', (string) $response->header('Content-Disposition'));
    }

    public function testContainerAutowiresAndSharesInstances(): void
    {
        $container = new Container();
        $a = $container->get(Fixtures\ServiceB::class);
        $b = $container->get(Fixtures\ServiceB::class);
        self::assertSame($a, $b);
        self::assertSame($a->dependency, $container->get(Fixtures\ServiceA::class));
    }

    public function testLargePagesAreGzippedWithExactLength(): void
    {
        $html = '<!doctype html>' . str_repeat('<p>Chamado</p>', 500);
        $response = Response::html($html);

        [$body, $headers] = $response->encoded(acceptsGzip: true);
        self::assertSame('gzip', $headers['Content-Encoding'] ?? null);
        self::assertSame((string) strlen($body), $headers['Content-Length']);
        self::assertSame($html, gzdecode($body));

        [$plain, $plainHeaders] = $response->encoded(acceptsGzip: false);
        self::assertSame($html, $plain);
        self::assertArrayNotHasKey('Content-Encoding', $plainHeaders);
        self::assertSame('Accept-Encoding', $plainHeaders['Vary'] ?? null, 'Sem gzip a resposta também avisa que varia.');

        // Downloads e respostas pequenas saem como estão.
        [, $fileHeaders] = (new Response(str_repeat('x', 5000), 200, ['Content-Type' => 'application/pdf']))->encoded(true);
        self::assertArrayNotHasKey('Content-Encoding', $fileHeaders);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function acceptEncodingProvider(): iterable
    {
        yield 'gzip simples' => ['gzip, deflate, br', true];
        yield 'com peso' => ['br;q=1.0, gzip;q=0.8', true];
        yield 'recusa explícita' => ['gzip;q=0, deflate', false];
        yield 'recusa com espaços' => ['GZIP ; q=0.0', false];
        yield 'curinga' => ['*', true];
        yield 'curinga recusado' => ['br, *;q=0', false];
        yield 'nome vence o curinga' => ['gzip;q=0, *', false];
        yield 'ausente' => ['', false];
        yield 'identity' => ['identity', false];
    }

    #[DataProvider('acceptEncodingProvider')]
    public function testAcceptEncodingRespectsWeights(string $header, bool $expected): void
    {
        $request = new Request('GET', '/', headers: ['accept-encoding' => $header]);
        self::assertSame($expected, $request->acceptsGzip());
    }
}
