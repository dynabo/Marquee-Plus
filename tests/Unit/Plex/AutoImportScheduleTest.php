<?php

declare(strict_types=1);

namespace App\Tests\Unit\Plex;

use App\Plex\Import\AutoImportInterval;
use App\Plex\Import\AutoImportSchedule;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Slot arithmetic — the thing that replaced five cron expressions.
 *
 * The firing times asserted here are the ones those expressions produced:
 * midnight, and every 12, 6, 3, or 1 hours from midnight. An install upgrading
 * into this change keeps the schedule it already had, and these are what
 * "keeps" means.
 *
 * (The expressions themselves are not quoted in this docblock: they contain the
 * character pair that ends a block comment.)
 */
final class AutoImportScheduleTest extends TestCase
{
    private function at(string $time, string $zone = 'UTC'): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone($zone));
    }

    public function testDailyRunsAtMidnight(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::Daily);

        $midnight = $schedule->slotFor($this->at('2026-08-18 00:00:00'));

        // Every hour of the day belongs to the midnight slot, so the first tick
        // of the day is the one that runs and the other twenty-three do not.
        self::assertSame($midnight, $schedule->slotFor($this->at('2026-08-18 13:00:00')));
        self::assertSame($midnight, $schedule->slotFor($this->at('2026-08-18 23:00:00')));
        self::assertNotSame($midnight, $schedule->slotFor($this->at('2026-08-19 00:00:00')));
    }

    public function testSixHourlyKeepsItsCronBoundaries(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::EverySixHours);

        // 00:00, 06:00, 12:00, 18:00 — the boundaries of `0 */6 * * *`.
        $slots = [];
        foreach (['00', '06', '12', '18'] as $hour) {
            $slots[] = $schedule->slotFor($this->at("2026-08-18 {$hour}:00:00"));
        }

        self::assertSame($slots, array_values(array_unique($slots)));
        // An hour inside a slot belongs to that slot's start, not its own.
        self::assertSame($slots[1], $schedule->slotFor($this->at('2026-08-18 07:00:00')));
        self::assertSame($slots[1], $schedule->slotFor($this->at('2026-08-18 11:00:00')));
    }

    public function testHourlyGivesEveryHourItsOwnSlot(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::Hourly);

        $slots = [];
        for ($hour = 0; $hour < 24; ++$hour) {
            $slots[] = $schedule->slotFor($this->at(sprintf('2026-08-18 %02d:00:00', $hour)));
        }

        self::assertCount(24, array_unique($slots));
    }

    public function testSlotsIncreaseAcrossADaylightSavingChange(): void
    {
        // 2026-03-29 is a 23-hour day in London: the clocks go forward at 01:00.
        // A slot computed as "local midnight plus N hours" would make that day's
        // last hourly slot collide with the next day's first, and one run would
        // be silently skipped.
        $schedule = new AutoImportSchedule(AutoImportInterval::Hourly);

        $lastOfShortDay = $schedule->slotFor($this->at('2026-03-29 23:00:00', 'Europe/London'));
        $firstOfNextDay = $schedule->slotFor($this->at('2026-03-30 00:00:00', 'Europe/London'));

        self::assertGreaterThan($lastOfShortDay, $firstOfNextDay);
    }

    public function testScheduleUsesOnlyUtcIncludingSummerAndFractionalOffsets(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::Daily, 19);
        foreach ([
            ['2026-01-05 20:00', 'Europe/Paris'],
            ['2026-07-05 21:00', 'Europe/Paris'],
            ['2026-01-06 00:45', 'Asia/Kathmandu'],
        ] as [$time, $zone]) {
            $tick = $this->at($time, $zone);
            self::assertTrue($schedule->isDue($tick, null));
            self::assertFalse($schedule->isDue($tick->modify('-1 hour'), null));
            self::assertFalse($schedule->isDue($tick, $schedule->slotFor($tick)));
        }
    }

    public function testAFreshInstallIsDue(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::Daily);

        self::assertTrue($schedule->isDue($this->at('2026-08-18 00:00:00'), null));
    }

    public function testACompletedSlotIsNotDueAgainWithinIt(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::Daily);
        $now = $this->at('2026-08-18 00:00:00');

        $completed = $schedule->slotFor($now);

        self::assertFalse($schedule->isDue($this->at('2026-08-18 13:00:00'), $completed));
        self::assertFalse($schedule->isDue($this->at('2026-08-18 23:00:00'), $completed));
    }

    public function testTheNextSlotIsDue(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::Daily);

        $completed = $schedule->slotFor($this->at('2026-08-18 00:00:00'));

        self::assertTrue($schedule->isDue($this->at('2026-08-19 00:00:00'), $completed));
    }

    public function testMissedTicksAreNeverReplayed(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::Daily, 9);
        $previous = $schedule->slotFor($this->at('2026-08-17 09:00:00'));
        foreach ([null, $previous] as $last) {
            self::assertFalse($schedule->isDue($this->at('2026-08-19 08:00:00'), $last));
            self::assertTrue($schedule->isDue($this->at('2026-08-19 09:00:04'), $last));
            self::assertFalse($schedule->isDue($this->at('2026-08-19 09:20:00'), $last));
            self::assertFalse($schedule->isDue($this->at('2026-08-19 10:00:00'), $last));
        }
    }

    public function testMovingTheHourDoesNotSuppressTheNewTime(): void
    {
        $first = new AutoImportSchedule(AutoImportInterval::Daily, 8);
        $last = $first->slotFor($this->at('2026-08-18 08:00'));
        $later = new AutoImportSchedule(AutoImportInterval::Daily, 18);
        self::assertTrue($later->isDue($this->at('2026-08-18 18:00'), $last));
    }

    /**
     * A clock that moved backwards settles by itself rather than raising.
     */
    public function testASlotFromTheFutureIsNotDue(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::Daily);

        $future = $schedule->slotFor($this->at('2026-09-01 00:00:00'));

        self::assertFalse($schedule->isDue($this->at('2026-08-18 00:00:00'), $future));
    }

    public function testARunIsAbandonedOnlyAfterTheBound(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::Hourly);
        $now = $this->at('2026-08-18 12:00:00');

        $justStarted = $now->getTimestamp() - 60;
        $ancient = $now->getTimestamp() - AutoImportSchedule::ABANDONED_AFTER_SECONDS;

        self::assertFalse($schedule->isAbandoned($now, $justStarted));
        self::assertTrue($schedule->isAbandoned($now, $ancient));
    }

    public function testDailyScanRunsOnlyAtChosenHour(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::Daily, 19);
        $before = $this->at('2026-08-18 18:59');
        self::assertFalse($schedule->isDue($before, null));
        self::assertTrue($schedule->isDue($this->at('2026-08-18 19:00'), null));
        $slot = $schedule->slotFor($this->at('2026-08-18 20:30'));
        self::assertFalse($schedule->isDue($this->at('2026-08-19 18:00'), $slot));
        self::assertFalse($schedule->isDue($this->at('2026-08-19 20:00'), $slot));
    }

    public function testSixHourlyScanCrossesMidnight(): void
    {
        $schedule = new AutoImportSchedule(AutoImportInterval::EverySixHours, 20);
        $slot = $schedule->slotFor($this->at('2026-08-18 20:00'));
        self::assertFalse($schedule->isDue($this->at('2026-08-19 01:59'), $slot));
        self::assertTrue($schedule->isDue($this->at('2026-08-19 02:00'), $slot));
    }
}
