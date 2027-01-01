<?php

declare(strict_types=1);

namespace App\Plex\Import;

use App\Plex\PlexItem;
use App\Support\Scalar;
use App\Support\Translator;

/** The latest run for one profile. Never load a whole library into the status response. */
final class ImportReport
{
    public const PAGE_SIZE = 25;

    /** @var array<string,resource> */
    private array $files = [];
    public readonly string $id;
    public int $failed = 0;
    public int $skipped = 0;

    public function __construct(private readonly string $path)
    {
        $this->id = bin2hex(random_bytes(12));
        foreach (['failed', 'skipped'] as $kind) {
            @unlink($path . '.' . $kind . '.jsonl');
        }
    }

    public function add(PlexItem $item, ?string $reason): void
    {
        $kind = $reason === null ? 'skipped' : 'failed';
        if ($reason === null) {
            $this->skipped++;
        } else {
            $this->failed++;
        }

        // A report write failure must never stop an import or change its result.
        if (!isset($this->files[$kind])) {
            $file = @fopen($this->path . '.' . $kind . '.jsonl', 'wb');
            if (!$file) {
                return;
            }
            @chmod($this->path . '.' . $kind . '.jsonl', 0o600);
            $this->files[$kind] = $file;
            @fwrite($file, $this->id . "\n");
        }
        $line = json_encode([
            'title' => $item->displayTitle(),
            'year' => $item->year,
            'type' => $item->mediaType->category()->badgeLabel(),
            'library' => $item->libraryTitle,
            'key' => $item->ratingKey,
            'reason' => $reason,
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        @fwrite($this->files[$kind], $line . "\n");
    }

    public function close(): void
    {
        foreach ($this->files as $file) {
            fclose($file);
        }
        $this->files = [];
    }

    /** @return list<array<string,string>>|null */
    public static function read(string $path, string $id, string $kind, int $page, Translator $translator, int $published): ?array
    {
        if (!in_array($kind, ['failed', 'skipped'], true) || $page < 1 || $id === '') {
            return null;
        }
        $file = @fopen($path . '.' . $kind . '.jsonl', 'rb');
        if (!$file) {
            return null;
        }

        try {
            // A new import can start between reading the status and opening this file.
            if (fgets($file) !== $id . "\n") {
                return null;
            }
            $rows = [];
            $offset = ($page - 1) * self::PAGE_SIZE;
            for ($i = 0; $i < $published && count($rows) < self::PAGE_SIZE && ($line = fgets($file)) !== false; $i++) {
                if ($i < $offset) {
                    continue;
                }
                $row = json_decode($line, true);
                if (!is_array($row)) {
                    return null;
                }
                $rows[] = [
                    'title' => Scalar::string($row['title'] ?? null),
                    'year' => Scalar::string($row['year'] ?? null),
                    'library' => Scalar::string($row['library'] ?? null),
                    'key' => Scalar::string($row['key'] ?? null),
                    'type' => $translator->text(Scalar::string($row['type'] ?? null)),
                    'reason' => $translator->text(Scalar::string($row['reason'] ?? null)),
                ];
            }

            return $rows;
        } finally {
            fclose($file);
        }
    }
}
