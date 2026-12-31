<?php

declare(strict_types=1);

namespace App\Plex\Import;

use App\Config\AutoImportConfig;
use App\Database\AutoImportScheduleRepository;
use App\Plex\PlexClient;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs one unattended import of the configured media types across every Plex
 * library the client reports — excluded libraries are already filtered out
 * there.
 *
 * Scheduling is decided here rather than by the container. The crontab is a
 * fixed hourly tick that knows nothing about the settings; this asks
 * {@see AutoImportSchedule} whether the tick that woke it is due, and most ticks
 * are not. A tick that does nothing is the design working, not a failure, so it
 * returns quietly rather than warning.
 *
 * The schedule check sits in *front* of the enabled / configured / media-type
 * checks rather than replacing any of them. Being due is about the clock; those
 * are about whether there is anything to do, and a due tick still has to pass
 * all of them.
 */
final class AutoImportService
{
    public function __construct(
        private readonly PlexClient $plex,
        private readonly ImportService $import,
        private readonly AutoImportConfig $config,
        private readonly AutoImportScheduleRepository $schedule,
        private readonly LoggerInterface $logger,
    ) {
    }

    private string $reason = '';

    public function skipReason(): string
    {
        return $this->reason;
    }

    public function run(?DateTimeImmutable $now = null, ?ImportRun $run = null): ?ImportResult
    {
        $now ??= new DateTimeImmutable();
        $schedule = new AutoImportSchedule($this->config->interval, $this->config->hour);

        if (!$this->config->enabled) {
            $this->reason = 'Auto-import is disabled.';
            $this->logger->info($this->reason);

            return null;
        }
        if (!$schedule->isDue($now, $this->schedule->lastCompletedSlot())) {
            $this->reason = sprintf('Outside the scheduled UTC slot or already complete (%02d:00, %s).', $this->config->hour, $this->config->interval->value);
            $this->logger->debug($this->reason);

            return null;
        }
        if (!$this->plex->isConfigured()) {
            $this->reason = 'Auto-import skipped: Plex is not configured.';
            $this->logger->warning($this->reason);

            return null;
        }
        $mediaTypes = $this->config->mediaTypes();
        if ($mediaTypes === []) {
            $this->reason = 'Auto-import skipped: no media types are enabled.';
            $this->logger->info($this->reason);

            return null;
        }

        // A live OS lock is authoritative, even after a crash left a database
        // timestamp behind. Keep the time-based guard for standalone callers.
        $runningSince = $this->schedule->runningSince();
        $busy = $run !== null
            ? !$run->start(true)
            : $runningSince !== null && !$schedule->isAbandoned($now, $runningSince);
        if ($busy) {
            $this->reason = 'Auto-import skipped: another import is running.';
            $this->logger->info($this->reason);

            return null;
        }

        try {
            $this->schedule->markRunning($now->getTimestamp());
            try {
                // Use the same filtered snapshot for selection and import.
                $libraries = $this->plex->libraries();
                if ($libraries === []) {
                    $this->reason = 'Auto-import skipped: no libraries to import.';
                    $this->logger->info($this->reason);
                    $run?->finish($this->reason);

                    return null;
                }
                $result = $this->import->importLibraries($libraries, $mediaTypes, false, $this->config->importLock(), $run);
                $this->schedule->recordCompleted($schedule->slotFor($now));
            } finally {
                $this->schedule->clearRunning();
            }
        } catch (Throwable $e) {
            $run?->finish('Import failed. Please try again.', true);

            throw $e;
        }

        $run?->finish($result->summary(), $result->failed() > 0);
        $this->logger->info('Auto-import complete. ' . $result->summary());

        return $result;
    }
}
