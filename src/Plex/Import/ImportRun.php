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
    private int $updated = 0;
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
        if ($status['id'] !== $id || $status['state'] === 'running') {
            return null;
        }

        return ImportReport::read($this->path, $id, $kind, $page, $this->translator);
    }

    public function progress(ImportResult $result): void
    {
        if (time() > $this->updated) {
            $this->write('running', $result->summary());
        }
    }

    public function finish(string $message, bool $failed = false): void
    {
        try {
            $this->report?->close();
            $this->write($failed ? 'failed' : 'complete', $message);
        } finally {
            if ($this->lock !== null) {
                fclose($this->lock);
                $this->lock = null;
            }
        }
    }

    private function write(string $state, string $message): void
    {
        $this->updated = time();
        $json = json_encode([
            'state' => $state,
            'message' => $message,
            'started' => $this->started,
            'scheduled' => $this->scheduled,
            'id' => $this->report?->id,
            'failed' => $this->report?->failed,
            'skipped' => $this->report?->skipped,
        ], JSON_THROW_ON_ERROR);
        // A failed status update must not abort an otherwise healthy import.
        if (file_put_contents($this->path . '.tmp', $json) !== false) {
            rename($this->path . '.tmp', $this->path . '.json');
        }
    }

    /** @return array{state:string,message:string,started:string,scheduled:bool,id:string,failed:int,skipped:int} */
    public function status(): array
    {
        $data = json_decode((string) @file_get_contents($this->path . '.json'), true);
        if (!is_array($data) || !is_string($data['state'] ?? null) || !is_string($data['message'] ?? null)
            || !is_string($data['started'] ?? null) || !is_bool($data['scheduled'] ?? null)) {
            return ['state' => 'idle', 'message' => '', 'started' => '', 'scheduled' => false, 'id' => '', 'failed' => 0, 'skipped' => 0];
        }
        if ($data['state'] === 'running') {
            $probe = fopen($this->path . '.lock', 'r');
            if ($probe) {
                if (flock($probe, LOCK_SH | LOCK_NB)) {
                    // A worker killed by a restart releases its OS lock automatically.
                    $data['state'] = 'failed';
                    $data['message'] = 'Import interrupted. Start a new import to continue.';
                }
                fclose($probe);
            }
        }

        return [
            'state' => $data['state'], 'message' => $this->translator->text($data['message']),
            'started' => $data['started'], 'scheduled' => $data['scheduled'],
            'id' => Scalar::string($data['id'] ?? null),
            'failed' => Scalar::int($data['failed'] ?? null),
            'skipped' => Scalar::int($data['skipped'] ?? null),
        ];
    }
}
