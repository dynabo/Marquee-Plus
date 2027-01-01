<?php

declare(strict_types=1);

namespace App\Plex\Import;

use App\Plex\PlexItem;
use App\Poster\PosterCategory;

/**
 * Running tally of an import.
 */
final class ImportResult
{
    private int $imported = 0;
    private int $failed = 0;
    private int $skipped = 0;
    private int $locked = 0;
    private int $unlocked = 0;
    private int $lockFailed = 0;
    private int $unlockFailed = 0;

    /** @var array<string, int> */
    private array $byCategory = [];

    /** @var array<string,int> */
    private array $failedByCategory = [];
    /** @var array<string,int> */
    private array $skippedByCategory = [];

    public function __construct(private readonly ?ImportRun $run = null)
    {
    }

    public function recordImported(PosterCategory $category): void
    {
        $this->imported++;
        $this->run?->progress($this);
        $this->byCategory[$category->value] = ($this->byCategory[$category->value] ?? 0) + 1;
    }

    public function recordFailed(PlexItem $item, string $reason): void
    {
        $this->failed++;
        $category = $item->mediaType->category()->value;
        $this->failedByCategory[$category] = ($this->failedByCategory[$category] ?? 0) + 1;
        $this->run?->detail($item, $reason);
        $this->run?->progress($this);
    }

    public function recordSkipped(PlexItem $item): void
    {
        $this->skipped++;
        $category = $item->mediaType->category()->value;
        $this->skippedByCategory[$category] = ($this->skippedByCategory[$category] ?? 0) + 1;
        $this->run?->detail($item, null);
        $this->run?->progress($this);
    }

    public function recordLocked(): void
    {
        $this->locked++;
    }

    public function recordUnlocked(): void
    {
        $this->unlocked++;
    }

    public function recordLockFailed(): void
    {
        $this->lockFailed++;
    }

    public function recordUnlockFailed(): void
    {
        $this->unlockFailed++;
    }

    public function locked(): int
    {
        return $this->locked;
    }

    public function unlocked(): int
    {
        return $this->unlocked;
    }

    public function lockFailed(): int
    {
        return $this->lockFailed;
    }

    public function unlockFailed(): int
    {
        return $this->unlockFailed;
    }

    public function imported(): int
    {
        return $this->imported;
    }

    public function failed(): int
    {
        return $this->failed;
    }

    public function skipped(): int
    {
        return $this->skipped;
    }

    public function countFor(PosterCategory $category): int
    {
        return $this->byCategory[$category->value] ?? 0;
    }

    public function failuresFor(PosterCategory $category): int
    {
        return $this->failedByCategory[$category->value] ?? 0;
    }

    public function skippedFor(PosterCategory $category): int
    {
        return $this->skippedByCategory[$category->value] ?? 0;
    }

    public function summary(): string
    {
        $summary = sprintf('Imported %d poster%s.', $this->imported, $this->imported === 1 ? '' : 's');
        if ($this->skipped > 0) {
            $summary .= sprintf(' Skipped %d unchanged.', $this->skipped);
        }
        if ($this->failed > 0) {
            $summary .= sprintf(' %d could not be imported.', $this->failed);
        }
        // Each lock sentence appears only when something was asked of Plex, so
        // an import with the lock choice left alone reads exactly as before.
        if ($this->locked > 0) {
            $summary .= sprintf(' Locked %d in Plex.', $this->locked);
        }
        if ($this->unlocked > 0) {
            $summary .= sprintf(' Unlocked %d in Plex.', $this->unlocked);
        }
        if ($this->lockFailed > 0) {
            $summary .= sprintf(' %d could not be locked in Plex.', $this->lockFailed);
        }
        if ($this->unlockFailed > 0) {
            $summary .= sprintf(' %d could not be unlocked in Plex.', $this->unlockFailed);
        }

        return $summary;
    }
}
