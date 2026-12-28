<?php

declare(strict_types=1);

namespace App\Poster\Edit;

use App\Config\PlexConfig;
use App\Database\PlexItemRecord;
use App\Plex\Connection\ServerBadge;
use App\Plex\PlexException;
use App\Support\Session\SessionInterface;

/** A short-lived offer binds consent to a pair of accounts and Plex items. */
final readonly class BackgroundSync
{
    private const PENDING = 'background_offer';

    public function __construct(
        private ServerBadge $badge,
        private PlexConfig $plex,
        private SessionInterface $session,
        private ?CopyDestination $target,
    ) {
    }

    /**
     * @param array{key:string,number:?int,season:?int,thumbnail:bool} $art
     * @return array<string,string>|null
     */
    public function resolve(PlexItemRecord $source, array $art, ?string $confirmation = null): ?array
    {
        $pending = $this->session->get(self::PENDING);
        $this->session->set(self::PENDING, null);
        $target = $this->target;
        if (!$target || !$target->accessible() || $this->plex->serverUrl === $target->plex->serverUrl || $art['thumbnail']) {
            return null;
        }
        $match = $target->match($source);
        if (!$match) {
            return null;
        }
        $key = $match->ratingKey;
        $title = $match->mediaType === 'season' ? $match->parentTitle . ' · S' . $match->seasonNumber : $match->title;
        if ($art['number'] !== null) {
            $episodes = $match->mediaType === 'show'
                ? $target->artwork->showEpisodes($key) : $target->artwork->episodes($key);
            $matches = [];
            foreach ($episodes as $episode) {
                if ($episode['number'] === $art['number'] && ($episode['season'] ?? $match->seasonNumber) === $art['season']) {
                    $matches[] = $episode;
                }
            }
            if (count($matches) !== 1) {
                return null;
            }
            $key = $matches[0]['key'];
            $title = ($match->mediaType === 'season' ? $match->parentTitle : $match->title)
                . ' · S' . $art['season'] . 'E' . $art['number'] . ' · ' . $matches[0]['title'];
        }

        $fingerprint = hash('sha256', serialize([
            $source, $art, $this->plex->serverUrl, $this->plex->token,
            $match, $key, $title, $target->plex->serverUrl, $target->plex->token,
        ]));
        if ($confirmation !== null) {
            if (!is_array($pending) || !is_string($pending['token'] ?? null)
                || !hash_equals($pending['token'], $confirmation)
                || ($pending['fingerprint'] ?? null) !== $fingerprint || ($pending['expires'] ?? 0) < time()) {
                return null;
            }

            return ['key' => $key];
        }
        $token = bin2hex(random_bytes(24));
        $this->session->set(self::PENDING, ['token' => $token, 'fingerprint' => $fingerprint, 'expires' => time() + 300]);

        return [
            'status' => 'offer', 'confirmation' => $token, 'title' => $title, 'library' => $match->libraryTitle,
            'source' => $this->badge->alongside($target->badge), 'destination' => $target->badge->alongside($this->badge),
        ];
    }

    public function send(string $key, bool $episode, string $bytes): string
    {
        $writer = $this->target?->backgrounds;
        try {
            if ($writer === null || ($episode && !$writer->applyEpisodeBackground($key, $bytes))) {
                return 'The second server did not confirm the episode background.';
            }
            if (!$episode) {
                $writer->uploadBackground($key, $bytes);
            }
        } catch (PlexException) {
            return 'The second server could not apply the background.';
        }
        try {
            $writer->lockBackground($key);
        } catch (PlexException) {
            return 'Background copied but not locked on the second server.';
        }

        return 'Background also applied to the second server.';
    }
}
