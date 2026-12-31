<?php

declare(strict_types=1);

use App\Config\ServerProfile;
use App\Plex\Import\AutoImportService;
use App\Plex\Import\ImportRun;
use App\Plex\PlexFailureMessage;

use function App\buildContainer;

require dirname(__DIR__) . '/vendor/autoload.php';

$primary = ServerProfile::primary();
$failed = false;
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
foreach ($primary->dual ? [$primary, $primary->other()] : [$primary] as $server) {
    $id = $server->second ? '2' : '1';
    if (isset($argv[1]) && $argv[1] !== $id) {
        continue;
    }
    $prefix = $now->format('Y-m-d H:i:s T') . " [$id · $server->label] ";
    try {
        $container = buildContainer(server: $server);
        $service = $container->get(AutoImportService::class);
        $result = $service->run($now, $container->get(ImportRun::class));
        fwrite(STDOUT, $prefix . ($result?->summary() ?? $service->skipReason()) . PHP_EOL);
    } catch (Throwable $e) {
        $failed = true;
        fwrite(STDERR, $prefix . 'Auto-import failed: ' . (new PlexFailureMessage($server))->for($e) . PHP_EOL);
    }
}
exit($failed ? 1 : 0);
