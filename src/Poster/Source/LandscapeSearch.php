<?php

declare(strict_types=1);

namespace App\Poster\Source;

use App\Database\PlexItemRecord;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/** Only contact fixed API hosts. The TMDB credential never leaves the server. */
final class LandscapeSearch
{
    public function __construct(private readonly ClientInterface $http, private readonly string $tmdbToken)
    {
    }

    /** @return list<PosterCandidate> */
    public function find(PlexItemRecord $item, ?int $episode, ?int $season = null): array
    {
        if ($this->tmdbToken !== '' && $item->tmdbId !== null && ctype_digit($item->tmdbId)) {
            $found = $this->tmdb($item, $episode, $season ?? $item->seasonNumber);
            if ($found !== []) {
                return $found;
            }
        }
        if ($item->mediaType === 'movie') {
            return [];
        }

        return $this->tvmaze($item, $episode, $season ?? $item->seasonNumber);
    }

    /** @return list<PosterCandidate> */
    private function tmdb(PlexItemRecord $item, ?int $episode, ?int $season = null): array
    {
        $path = ($item->mediaType === 'movie' ? 'movie/' : 'tv/') . $item->tmdbId;
        if ($episode !== null) {
            if ($season === null) {
                return [];
            }
            $path .= '/season/' . $season . '/episode/' . $episode;
        }
        $data = $this->get('https://api.themoviedb.org/3/' . $path . '/images', $this->tmdbToken);
        $images = $data[$episode === null ? 'backdrops' : 'stills'] ?? null;
        $results = [];
        foreach (is_array($images) ? $images : [] as $image) {
            $file = is_array($image) ? ($image['file_path'] ?? null) : null;
            if (is_string($file) && preg_match('~^/[a-zA-Z0-9_-]+\.(jpg|png|webp)$~D', $file)) {
                $results[] = new PosterCandidate(
                    'https://image.tmdb.org/t/p/original' . $file,
                    'https://image.tmdb.org/t/p/' . ($episode === null ? 'w300' : 'w185') . $file,
                    'tmdb',
                    page: 'https://www.themoviedb.org/' . $path,
                );
            }
        }

        return $results;
    }

    /** @return list<PosterCandidate> */
    private function tvmaze(PlexItemRecord $item, ?int $episode, ?int $season = null): array
    {
        $title = $item->mediaType === 'season' ? $item->parentTitle : $item->title;
        if ($title === '') {
            return [];
        }
        $show = $this->get('https://api.tvmaze.com/singlesearch/shows?q=' . rawurlencode($title));
        $id = $show['id'] ?? null;
        if (!is_int($id)) {
            return [];
        }
        $base = 'https://api.tvmaze.com/shows/' . $id;
        if ($episode !== null) {
            if ($season === null) {
                return [];
            }
            $data = $this->get($base . '/episodebynumber?season=' . $season . '&number=' . $episode);
            $images = [['type' => 'background', 'resolutions' => $data['image'] ?? null]];
        } else {
            $images = $this->get($base . '/images');
        }
        $results = [];
        foreach ($images as $image) {
            if (!is_array($image) || ($image['type'] ?? null) !== 'background') {
                continue;
            }
            $sizes = $image['resolutions'] ?? null;
            $original = is_array($sizes) ? ($sizes['original'] ?? null) : null;
            $url = is_array($original) ? ($original['url'] ?? null) : $original;
            if (is_string($url) && str_starts_with($url, 'https://static.tvmaze.com/')) {
                $results[] = new PosterCandidate($url, source: 'tvmaze', page: 'https://www.tvmaze.com/shows/' . $id, attributionRequired: true);
            }
        }

        return $results;
    }

    /** @return array<array-key,mixed> */
    private function get(string $url, string $token = ''): array
    {
        try {
            $res = $this->http->request('GET', $url, [
                'timeout' => 6,
                'allow_redirects' => false,
                'headers' => $token === '' ? [] : ['Authorization' => 'Bearer ' . $token],
            ]);
            $data = json_decode((string) $res->getBody(), true);

            return is_array($data) ? $data : [];
        } catch (GuzzleException) {
            return [];
        }
    }
}
