<?php

declare(strict_types=1);

namespace App;

use App\Database\Database;
use App\Database\DemoSeeder;
use App\Database\Migrator;
use App\Http\Kernel;
use App\Http\Router;
use App\Http\Routes;
use App\Repository\AttachmentRepository;
use App\Repository\CompanyRepository;
use App\Repository\MetaRepository;
use App\Repository\TicketEventRepository;
use App\Repository\TicketRepository;
use App\Repository\UserRepository;
use App\Security\Csrf;
use App\Security\DatabaseSessionHandler;
use App\Security\Policy;
use App\Security\Session;
use App\Service\AttachmentService;
use App\Service\AuditLogger;
use App\Service\DemoService;
use App\Service\UserService;
use App\Support\Clock;
use App\Support\Config;
use App\View\View;

/**
 * Composição da aplicação: registra no contêiner o que não pode ser descoberto por autowiring.
 */
final class Application
{
    public const ROOT = __DIR__ . '/..';

    public static function container(Config $config, ?Database $database = null, ?Clock $clock = null): Container
    {
        date_default_timezone_set($config->timezone);

        $c = new Container();
        $c->instance(Config::class, $config);
        $c->instance(Clock::class, $clock ?? new Clock());
        $c->set(Database::class, static fn (): Database => $database ?? Database::fromUrl($config->databaseUrl));
        $c->set(Migrator::class, static fn (Container $c): Migrator => new Migrator(
            $c->get(Database::class),
            self::ROOT . '/database/migrations',
        ));
        $c->set(Router::class, static function (): Router {
            $router = new Router();
            Routes::register($router);

            return $router;
        });
        $c->set(View::class, static fn (Container $c): View => new View(
            self::ROOT . '/templates',
            self::ROOT . '/public',
            $c->get(Session::class),
            $c->get(Csrf::class),
            $c->get(Policy::class),
            $config->appName,
            $config->demoMode,
        ));
        $c->set(AttachmentService::class, static fn (Container $c): AttachmentService => new AttachmentService(
            $c->get(AttachmentRepository::class),
            $c->get(TicketRepository::class),
            $c->get(TicketEventRepository::class),
            $c->get(Policy::class),
            $config->maxUploadBytes,
        ));
        $c->set(UserService::class, static fn (Container $c): UserService => new UserService(
            $c->get(UserRepository::class),
            $c->get(CompanyRepository::class),
            $c->get(Policy::class),
            $c->get(AuditLogger::class),
            $config->demoMode ? array_values(DemoSeeder::ACCOUNTS) : [],
        ));
        $c->set(DemoService::class, static fn (Container $c): DemoService => new DemoService(
            $c->get(DemoSeeder::class),
            $c->get(MetaRepository::class),
            $c->get(Clock::class),
            $config->demoMode,
        ));
        $c->set(DatabaseSessionHandler::class, static fn (Container $c): DatabaseSessionHandler => new DatabaseSessionHandler(
            $c->get(Database::class),
            $config->sessionLifetime,
        ));
        $c->set(Kernel::class, static fn (Container $c): Kernel => new Kernel($c, $config));

        return $c;
    }
}
