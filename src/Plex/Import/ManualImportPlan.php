<?php

declare(strict_types=1);

namespace App\Plex\Import;

use App\Plex\PlexItem;
use App\Plex\PlexMediaType;
use RuntimeException;
use SplTempFileObject;

/**
 * Count exactly the items that will be processed, including individual seasons.
 * Keep only metadata and spill to a private temporary file after 2 MiB. No
 * second Plex traversal and no library-sized array of hydrated items.
 */
final class ManualImportPlan
{
    private readonly SplTempFileObject $file;
    private int $count = 0;

    public function __construct()
    {
        $this->file = new SplTempFileObject();
    }

    public function add(int $library, PlexItem $item, ?string $set): void
    {
        $line = json_encode([$library, $item, $set], JSON_THROW_ON_ERROR) . "\n";
        if ($this->file->fwrite($line) !== strlen($line)) {
            throw new RuntimeException('Cannot write the manual import plan.');
        }
        ++$this->count;
    }

    /** @return iterable<array{int,PlexItem,?string}> */
    public function items(): iterable
    {
        $this->file->rewind();
        for ($i = 0; $i < $this->count; ++$i) {
            /** @var array{int,array{ratingKey:string,mediaType:string,title:string,year:?int,thumb:?string,libraryTitle:string,parentTitle:?string,sectionKey:string,addedAt:?int,seasonNumber:?int,tmdbId:?string},?string} $row */
            $row = json_decode($this->file->fgets(), true, flags: JSON_THROW_ON_ERROR);
            [$library, $fields, $set] = $row;
            $fields['mediaType'] = PlexMediaType::from($fields['mediaType']);
            yield [$library, new PlexItem(...$fields), $set];
        }
    }
}
