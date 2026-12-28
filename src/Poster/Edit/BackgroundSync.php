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
        if (!$target || !$target->accessible() || $this->plex->serverUrl === $target->plex->serverUrl) {
            return null;
        }
        $match = $target->match($source);
        if (!$match) {
            return null;
        }
        $key = $match->ratingKey;
        $title = $match->mediaType === 'season' ? $match->parentTitle . ' · S' . $match->seasonNumber : $match->title;
        if ($art['thumbnail']) {
            if ($art['season'] === null || $art['number'] === null) {
                return null;
            }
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

    public function send(string $key, bool $thumbnail, string $bytes): string
    {
        $target = $this->target;
        if ($target === null) {
            return 'The second server is unavailable.';
        }
        try {
            if ($thumbnail) {
                $target->thumbs->uploadPoster($key, $bytes);
            } else {
                $target->backgrounds->uploadBackground($key, $bytes);
            }
        } catch (PlexException) {
            return $thumbnail ? 'The second server could not apply the thumbnail.' : 'The second server could not apply the background.';
        }
        try {
            if ($thumbnail) {
                $target->thumbs->lockPoster($key);
            } else {
                $target->backgrounds->lockBackground($key);
            }
        } catch (PlexException) {
            return $thumbnail ? 'Thumbnail copied but not locked on the second server.' : 'Background copied but not locked on the second server.';
        }

        return $thumbnail ? 'Thumbnail also applied to the second server.' : 'Background also applied to the second server.';
    }
}
