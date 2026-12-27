<?php

declare(strict_types=1);

namespace App\Plex;

use App\Plex\Poster\PlexPosterList;

interface PlexArtworkReader
{
    /** @return list<array{key:string,number:int,title:string}> */
    public function episodes(string $season): array;

    public function itemArt(string $key): PlexPosterList;
}
