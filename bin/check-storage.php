<?php

declare(strict_types=1);

use App\Config\AppConfig;
use App\Config\ServerProfile;
use App\Plex\Connection\PlexConnectionStore;
use App\Poster\PosterCategory;

require dirname(__DIR__) . '/vendor/autoload.php';

// Run before the application, as the same user. Never bootstrap the settings
// store or open SQLite in create mode while checking a mount.
$primary = ServerProfile::primary();
$valid = true;
foreach ($primary->dual ? [$primary, $primary->other()] : [$primary] as $profile) {
    if (trim((string) getenv($profile->urlKey)) === '') {
        fwrite(STDERR, "Missing {$profile->urlKey}. Keep the original Plex server addresses.\n");
        $valid = false;
    }
    $data = AppConfig::dataDir($profile);
    $posters = AppConfig::postersDir($profile);
    $database = $data . '/marquee.sqlite';
    $connection = new PlexConnectionStore($data);
    $linked = $connection->token() !== null;
    $count = null;
    $found = false;

    if (is_file($database) && is_readable($database)) {
        try {
            $db = new SQLite3($database, SQLITE3_OPEN_READONLY);
            $db->enableExceptions(true);
            $db->busyTimeout(5000);
            $count = $db->querySingle('SELECT COUNT(*) FROM plex_items');
            $rows = $db->query('SELECT category, filename FROM plex_items');
            while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
                $category = PosterCategory::fromSlug($row['category']);
                $file = $row['filename'];
                if ($category && basename($file) === $file && is_file($posters . '/' . $category->directory() . '/' . $file)) {
                    $found = true;
                    break;
                }
            }
            $rows->finalize();
            $db->close();
        } catch (Throwable) {
            $count = null;
        }
    }

    $writable = is_writable($data) && is_writable($database) && is_writable($posters);
    printf(
        "Server %d | %s | Plex credential %s | indexed posters %s | poster files %s | writable %s\n",
        $profile->second ? 2 : 1,
        $data,
        $linked ? 'present' : 'missing',
        $count ?? 'unavailable',
        $found ? 'found' : 'not found',
        $writable ? 'yes' : 'no',
    );
    if (!$linked || !$found || !$writable || !$count) {
        $valid = false;
    }
}

if (!$valid) {
    fwrite(STDERR, "Existing installation check failed. Verify the original /config mount, both server addresses and PUID/PGID. No import was started.\n");
    exit(1);
}
