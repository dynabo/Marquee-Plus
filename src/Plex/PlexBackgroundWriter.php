<?php

declare(strict_types=1);

namespace App\Plex;

interface PlexBackgroundWriter
{
    public function uploadBackground(string $ratingKey, string $imageBytes): void;

    /** A validated Plex art key lets the source select the existing image directly. */
    public function applyEpisodeBackground(string $ratingKey, string $imageBytes, ?string $existing = null): bool;

    public function lockBackground(string $ratingKey): void;
}
