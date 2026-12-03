<?php

declare(strict_types=1);

use App\Application;
use App\Http\Kernel;
use App\Http\Request;
use App\Support\Config;

/*
 * Front controller: toda requisição dinâmica passa por aqui.
 */

// Servidor embutido do PHP (desenvolvimento): entrega os arquivos estáticos diretamente.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (is_file($file)) {
        return false;
    }
}

require __DIR__ . '/../vendor/autoload.php';

$config = Config::fromEnvironment(__DIR__ . '/../.env');
ini_set('display_errors', $config->debug ? '1' : '0');
error_reporting(E_ALL);

$kernel = Application::container($config)->get(Kernel::class);
$request = Request::fromGlobals($config->trustProxy, $config->trustedProxies, $config->clientIpHeader);
$kernel->handle($request)->send(str_contains($request->header('accept-encoding'), 'gzip'));
$kernel->terminate();
