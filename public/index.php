<?php

declare(strict_types=1);

use function App\handleRequest;

use Slim\Factory\ServerRequestCreatorFactory;
use Slim\ResponseEmitter;

// When running under `php -S` (development), serve existing static files directly.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
    if (is_file($file)) {
        return false;
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';

$request = ServerRequestCreatorFactory::create()->createServerRequestFromGlobals();
(new ResponseEmitter())->emit(handleRequest($request));
