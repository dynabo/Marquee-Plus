<?php

declare(strict_types=1);

namespace App\Plex;

interface PlexBackgroundWriter
{
    public function uploadBackground(string $ratingKey, string $imageBytes): void;

    public function lockBackground(string $ratingKey): void;
}
