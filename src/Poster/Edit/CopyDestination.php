<?php

declare(strict_types=1);

namespace App\Poster\Edit;

use App\Auth\SessionAuthenticator;
use App\Config\AuthConfig;
use App\Config\LibraryExclusions;
use App\Config\PlexConfig;
use App\Database\PlexItemRecord;
use App\Database\PlexItemRepository;
use App\Plex\Connection\ServerBadge;
use App\Plex\PlexArtworkReader;
use App\Plex\PlexBackgroundWriter;
use App\Plex\PlexPosterWriter;
use App\Poster\PosterStorage;

/** All dependencies here belong to the receiving server. */
final readonly class CopyDestination
{
    public function __construct(
        public ServerBadge $badge,
        public PlexArtworkReader $artwork,
        public PlexBackgroundWriter $backgrounds,
        public PlexPosterWriter $thumbs,
        public PlexConfig $plex,
        public PosterStorage $storage,
        public ChangePosterService $change,
        private AuthConfig $auth,
        private SessionAuthenticator $session,
        private PlexItemRepository $items,
        private LibraryExclusions $exclusions,
    ) {
    }

    public function accessible(): bool
    {
        return (!$this->auth->plexLoginRequired || $this->session->isAuthenticated()) && $this->plex->isConfigured();
    }

    public function match(PlexItemRecord $source): ?PlexItemRecord
    {
        $item = $this->items->counterpart($source);
        if ($item === null || $item->category !== $source->category || $this->exclusions->isExcluded($item->libraryTitle)) {
            return null;
        }

        // Export resolves by filename. Refuse an inconsistent index.
        $linked = $this->items->findByFilename($item->category, $item->filename);

        return $linked?->ratingKey === $item->ratingKey ? $item : null;
    }
}
