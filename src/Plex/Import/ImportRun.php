<?php

declare(strict_types=1);

namespace App\Plex\Import;

use App\Config\AppConfig;
use App\Plex\PlexItem;
use App\Support\Scalar;
use App\Support\Translator;
use RuntimeException;

/** One import per profile. Readers never wait for the worker or a database write. */
final class ImportRun
{
    /** @var resource|null */
    private $lock = null;
    private readonly string $path;
    private float $updated = 0;
    private ManualProgress $manual;
    private string $started = '';
    private bool $scheduled = false;
    private ?ImportReport $report = null;

    public function __construct(AppConfig $app, private readonly Translator $translator)
    {
        $this->path = $app->dataDir . '/import';
    }

    public function start(bool $scheduled): bool
    {
        $lock = fopen($this->path . '.lock', 'c');
        if (!$lock) {
            throw new RuntimeException('Cannot open import lock.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return false;
        }
        $this->lock = $lock;
        // A restart while paused may leave a marker. Only the new lock holder cleans it up.
        foreach (['pause', 'cancel'] as $signal) {
            foreach (glob($this->path . '.*.' . $signal) ?: [] as $marker) {
                @unlink($marker);
            }
        }
        $this->manual = new ManualProgress();
        $this->report = new ImportReport($this->path);
        $this->started = gmdate('Y-m-d H:i') . ' UTC';
        $this->scheduled = $scheduled;
        $this->write('running', 'Importing from Plex…');

        return true;
    }

    public function detail(PlexItem $item, ?string $reason): void
    {
        $this->report?->add($item, $reason);
    }

    /** @return list<array<string,string>>|null */
    public function details(string $id, string $kind, int $page): ?array
    {
        $status = $this->status();
        if ($status['id'] !== $id || !in_array($kind, ['failed', 'skipped'], true)) {
            return null;
        }

        return ImportReport::read($this->path, $id, $kind, $page, $this->translator, $kind === 'failed' ? $status['failed'] : $status['skipped']);
    }

    public function isManual(): bool
    {
        return !$this->scheduled;
    }

    public function discover(string $library, string $title = ''): void
    {
        $this->manual->library = $library;
        $this->manual->title = $title;
        $this->checkpoint($title === '');
    }

    public function found(PlexItem $item): void
    {
        $this->manual->found($item);
        $this->checkpoint();
    }

    public function beginProcessing(): void
    {
        $this->manual->total = $this->manual->found;
        $this->manual->title = '';
        $this->manual->phase = 'processing';
        $this->checkpoint(true);
    }

    public function checking(string $library, string $title = '', int $position = 0, int $count = 0): void
    {
        $this->manual->phase = 'collections';
        $this->manual->library = $library;
        $this->manual->title = $title;
        $this->manual->position = $position;
        $this->manual->collections = $count;
        $this->checkpoint($position <= 1);
    }

    public function processing(PlexItem $item): void
    {
        $first = $this->manual->phase !== 'processing' || $this->manual->type !== $item->mediaType->value
            || $this->manual->library !== $item->libraryTitle;
        $this->manual->phase = 'processing';
        $this->manual->collections = 0;
        $this->manual->type = $item->mediaType->value;
        $this->manual->title = $item->displayTitle();
        $this->manual->library = $item->libraryTitle;
        $this->manual->position = $this->manual->processed + 1;
        $this->checkpoint($first);
    }

    public function processed(PlexItem $item, ImportResult $result): void
    {
        $this->manual->processed($item, $result);
    }

    /** Signals are scoped to a profile and run. A delayed click cannot stop a later job. */
    public function control(string $id, string $action): bool
    {
        $status = $this->status();
        if ($status['scheduled'] || $status['id'] !== $id || !preg_match('/^[a-f0-9]{24}$/D', $id)
            || !in_array($status['state'], ['running', 'paused'], true) || $status['pending'] === 'cancel') {
            return false;
        }
        $prefix = $this->path . '.' . $id;

        return match ($action) {
            'pause' => $status['state'] === 'running' && touch($prefix . '.pause'),
            'resume' => $status['state'] === 'paused' && @unlink($prefix . '.pause'),
            'cancel' => touch($prefix . '.cancel'),
            default => false,
        };
    }

    private function pending(string $id, string $state): string
    {
        $prefix = $this->path . '.' . $id;
        clearstatcache();
        if (is_file($prefix . '.cancel')) {
            return 'cancel';
        }
        $pause = is_file($prefix . '.pause');
        if ($state === 'paused') {
            return $pause ? '' : 'resume';
        }

        return $pause ? 'pause' : '';
    }

    /** Only the background worker waits. Its session was released before the first Plex request. */
    private function checkpoint(bool $force = false): void
    {
        $id = $this->report->id ?? '';
        $action = $this->pending($id, 'running');
        if ($action === 'pause') {
            $this->write('paused', 'Import paused.');
            do {
                usleep(250000);
                $action = $this->pending($id, 'running');
            } while ($action === 'pause');
            $force = true;
        }
        if ($action === 'cancel') {
            throw new ImportCancelled();
        }
        if ($force || microtime(true) - $this->updated >= 0.4) {
            $this->write('running', 'Importing from Plex…');
        }
    }

    public function cancelled(): void
    {
        $this->close('cancelled', 'Import cancelled. Completed changes have been kept.');
    }

    public function progress(ImportResult $result): void
    {
        if ($this->scheduled && microtime(true) - $this->updated >= 1) {
            $this->write('running', $result->summary());
        }
    }

    public function finish(string $message, bool $failed = false): void
    {
        $this->close($failed ? 'failed' : 'complete', $message);
    }

    private function close(string $state, string $message): void
    {
        try {
            $this->report?->close();
            $this->manual->title = $this->manual->type = $this->manual->library = '';
            $this->manual->position = 0;
            $this->write($state, $message);
            if (!$this->scheduled && $this->report) {
                @unlink($this->path . '.' . $this->report->id . '.pause');
                @unlink($this->path . '.' . $this->report->id . '.cancel');
            }
        } finally {
            if ($this->lock !== null) {
                fclose($this->lock);
                $this->lock = null;
            }
        }
    }

    private function write(string $state, string $message): void
    {
        $this->updated = microtime(true);
        $json = json_encode([
            'state' => $state,
            'message' => $message,
            'started' => $this->started,
            'scheduled' => $this->scheduled,
            'id' => $this->report?->id,
            'progress' => $this->scheduled ? null : $this->manual,
            'failed' => $this->report?->failed,
            'skipped' => $this->report?->skipped,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        // A failed status update must not abort an otherwise healthy import.
        if (file_put_contents($this->path . '.tmp', $json) !== false) {
            rename($this->path . '.tmp', $this->path . '.json');
        }
    }

    /** @return array{state:string,message:string,started:string,scheduled:bool,id:string,failed:int,skipped:int,progress:?array<mixed>,pending:string} */
    public function status(): array
    {
        $data = json_decode((string) @file_get_contents($this->path . '.json'), true);
        if (!is_array($data) || !is_string($data['state'] ?? null) || !is_string($data['message'] ?? null)
            || !is_string($data['started'] ?? null) || !is_bool($data['scheduled'] ?? null)) {
            return ['state' => 'idle', 'message' => '', 'started' => '', 'scheduled' => false, 'id' => '', 'failed' => 0, 'skipped' => 0, 'progress' => null, 'pending' => ''];
        }
        $id = Scalar::string($data['id'] ?? null);
        $pending = '';
        if (in_array($data['state'], ['running', 'paused'], true)) {
            $probe = fopen($this->path . '.lock', 'r');
            if ($probe) {
                if (flock($probe, LOCK_SH | LOCK_NB)) {
                    // A worker killed by a restart releases its OS lock automatically.
                    $data['state'] = 'failed';
                    $data['message'] = 'Import interrupted. Start a new import to continue.';
                }
                fclose($probe);
            }
            if (!$data['scheduled'] && $data['state'] !== 'failed' && preg_match('/^[a-f0-9]{24}$/D', $id)) {
                $pending = $this->pending($id, $data['state']);
            }
        }

        return [
            'state' => $data['state'], 'message' => $this->translator->text($data['message']),
            'started' => $data['started'], 'scheduled' => $data['scheduled'],
            'id' => $id,
            'pending' => $pending,
            'progress' => is_array($data['progress'] ?? null) ? $data['progress'] : null,
            'failed' => Scalar::int($data['failed'] ?? null),
            'skipped' => Scalar::int($data['skipped'] ?? null),
        ];
    }
}
