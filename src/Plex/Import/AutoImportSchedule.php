<?php

declare(strict_types=1);

namespace App\Plex\Import;

use DateTimeImmutable;
use DateTimeZone;

/** Cron wakes each profile on the hour, in UTC. */
final class AutoImportSchedule
{
    public const ABANDONED_AFTER_SECONDS = 21600;

    public function __construct(
        private readonly AutoImportInterval $interval,
        private readonly int $hour = 0,
    ) {
    }

    /**
     * Use the scheduled UTC hour (YYYYMMDDHH), not an interval index.
     * Moving a daily scan from 08:00 to 18:00 gives it a new slot that day.
     */
    public function slotFor(DateTimeImmutable $now): int
    {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $hours = $this->interval->hours();
        $hour = (int) $now->format('G');
        $start = $hour - (($hour + 24 - $this->hour) % $hours);
        if ($start < 0) {
            $now = $now->modify('-1 day');
            $start += 24;
        }

        return ((int) $now->format('Ymd')) * 100 + $start;
    }

    /** Never replay a missed tick on startup or after a failure. */
    public function isDue(DateTimeImmutable $now, ?int $lastCompletedSlot): bool
    {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $slot = $this->slotFor($now);

        return $now->format('i') === '00'
            && $slot === (int) $now->format('YmdH')
            && ($lastCompletedSlot === null || $slot > $lastCompletedSlot);
    }

    public function isAbandoned(DateTimeImmutable $now, int $runningSince): bool
    {
        return ($now->getTimestamp() - $runningSince) >= self::ABANDONED_AFTER_SECONDS;
    }
}
