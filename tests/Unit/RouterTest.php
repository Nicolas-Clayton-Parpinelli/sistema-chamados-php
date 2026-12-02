<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Role;
use App\Exception\MethodNotAllowedException;
use App\Http\Controllers\TicketController;
use App\Http\Router;
use App\Http\Routes;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
        Routes::register($this->router);
    }

    public function testMatchesStaticAndParameterizedRoutes(): void
    {
        $match = $this->router->match('GET', '/tickets/42');
        self::assertNotNull($match);
        [$route, $params] = $match;
        self::assertSame([TicketController::class, 'show'], $route->handler);
        self::assertSame(['id' => '42'], $params);

        $new = $this->router->match('GET', '/tickets/new');
        self::assertNotNull($new);
        self::assertSame('create', $new[0]->handler[1]);
    }

    public function testParametersOnlyAcceptDigits(): void
    {
        self::assertNull($this->router->match('GET', '/tickets/abc'));
        self::assertNull($this->router->match('GET', '/tickets/1;DROP'));
    }

    public function testWrongMethodRaisesMethodNotAllowed(): void
    {
        $this->expectException(MethodNotAllowedException::class);
        $this->router->match('GET', '/tickets/1/assume');
    }

    public function testHeadIsTreatedAsGet(): void
    {
        self::assertNotNull($this->router->match('HEAD', '/login'));
    }

    public function testRolesAreDeclaredPerRoute(): void
    {
        $users = $this->router->match('GET', '/users');
        self::assertNotNull($users);
        self::assertTrue($users[0]->allows(Role::Admin));
        self::assertFalse($users[0]->allows(Role::Attendant));

        $accept = $this->router->match('POST', '/work-orders/3/accept');
        self::assertNotNull($accept);
        self::assertTrue($accept[0]->allows(Role::Technician));
        self::assertFalse($accept[0]->allows(Role::Client));
    }

    public function testEveryRouteExceptLoginRequiresAuthentication(): void
    {
        foreach ($this->router->routes() as $route) {
            if ($route->pattern === '/login') {
                self::assertFalse($route->auth);
                continue;
            }
            self::assertTrue($route->auth, "{$route->method} {$route->pattern} deveria exigir login");
        }
    }
}
