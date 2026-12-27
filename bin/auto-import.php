<?php

declare(strict_types=1);

use App\Config\ServerProfile;
use App\Plex\Import\AutoImportService;
use App\Plex\PlexFailureMessage;

use function App\buildContainer;

require dirname(__DIR__) . '/vendor/autoload.php';

$primary = ServerProfile::primary();
$failed = false;
foreach ($primary->dual ? [$primary, $primary->other()] : [$primary] as $server) {
    $prefix = $server->dual ? '[' . $server->label . '] ' : '';
    $container = buildContainer(server: $server);
    try {
        $result = $container->get(AutoImportService::class)->run();
        fwrite(STDOUT, $prefix . ($result?->summary() ?? 'Auto-import skipped.') . PHP_EOL);
    } catch (Throwable $e) {
        $failed = true;
        $message = $container->get(PlexFailureMessage::class);
        fwrite(STDERR, $prefix . 'Auto-import failed: ' . $message->for($e) . PHP_EOL);
    }
}
exit($failed ? 1 : 0);
