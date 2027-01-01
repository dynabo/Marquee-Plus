<?php

declare(strict_types=1);

namespace App\Plex\Import;

use App\Plex\PlexItem;

/** Small, JSON-ready snapshot. No Plex URLs, file paths or full item lists. */
final class ManualProgress
{
    public string $phase = 'discovery';
    public string $library = '';
    public string $title = '';
    public string $type = '';
    public int $position = 0;
    public int $collections = 0;
    public int $found = 0;
    public ?int $total = null;
    public int $processed = 0;
    public int $imported = 0;
    public int $locked = 0;
    public int $unlocked = 0;
    public int $lockFailed = 0;
    public int $unlockFailed = 0;

    /** @var array<string,array{total:int,imported:int,failed:int,skipped:int}> */
    public array $categories = [];

    public function found(PlexItem $item): void
    {
        ++$this->found;
        $type = $item->mediaType->value;
        $this->categories[$type] ??= ['total' => 0, 'imported' => 0, 'failed' => 0, 'skipped' => 0];
        ++$this->categories[$type]['total'];
    }

    public function processed(PlexItem $item, ImportResult $result): void
    {
        $counts = &$this->categories[$item->mediaType->value];
        $category = $item->mediaType->category();
        $counts['imported'] = $result->countFor($category);
        $counts['failed'] = $result->failuresFor($category);
        $counts['skipped'] = $result->skippedFor($category);
        $this->imported = $result->imported();
        $this->processed = $this->imported + $result->failed() + $result->skipped();
        $this->locked = $result->locked();
        $this->unlocked = $result->unlocked();
        $this->lockFailed = $result->lockFailed();
        $this->unlockFailed = $result->unlockFailed();
    }
}
