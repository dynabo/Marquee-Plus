<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\LibraryExclusions;
use App\Config\ServerProfile;
use App\Database\PlexItemRecord;
use App\Database\PlexItemRepository;
use App\Plex\Export\ExportException;
use App\Plex\PlexArtworkReader;
use App\Plex\PlexBackgroundWriter;
use App\Plex\PlexClient;
use App\Plex\PlexException;
use App\Plex\PlexFailureMessage;
use App\Plex\PlexMediaType;
use App\Plex\PlexPosterWriter;
use App\Plex\Poster\PlexPosterCandidate;
use App\Plex\Poster\PlexPosterList;
use App\Plex\Poster\PlexPosterListing;
use App\Plex\Poster\PlexPosterOutcome;
use App\Plex\Poster\PlexPosterService;
use App\Plex\SignedImagePath;
use App\Poster\Edit\BackgroundSync;
use App\Poster\Edit\ChangePosterService;
use App\Poster\Poster;
use App\Poster\PosterCategory;
use App\Poster\PosterStorage;
use App\Poster\Source\LandscapeSearch;
use App\Poster\Source\MatchingSet;
use App\Poster\Source\MatchingSetReview;
use App\Poster\Source\MatchingSetRow;
use App\Poster\Source\PosterCandidate;
use App\Poster\Source\PosterQuery;
use App\Poster\Source\PosterSearchOutcome;
use App\Poster\Source\PosterSearchResult;
use App\Poster\Source\PosterSection;
use App\Poster\Source\PosterSet;
use App\Poster\Source\PosterSetOutcome;
use App\Poster\Source\PosterSetReference;
use App\Poster\Source\PosterSetType;
use App\Poster\Source\PosterSource;
use App\Poster\Upload\UploadException;
use App\Support\Flash;
use App\Support\Translator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use Slim\Exception\HttpNotFoundException;
use Throwable;

/**
 * Per-poster editing: change from a file, a URL, a Plex re-pull, or a found
 * poster; search the poster source for candidates; and show which library items
 * a candidate's matching set covers.
 */
final class ChangePosterController
{
    public function __construct(
        private readonly Translator $translator,
        private readonly ChangePosterService $change,
        private readonly BackgroundSync $sync,
        private readonly PlexItemRepository $items,
        private readonly PosterSource $source,
        private readonly LandscapeSearch $landscapes,
        private readonly Flash $flash,
        private readonly LoggerInterface $logger,
        private readonly PlexFailureMessage $plexMessage,
        private readonly PlexPosterService $plexPosters,
        private readonly SignedImagePath $signedPaths,
        private readonly MatchingSet $matchingSet,
        private readonly PosterStorage $storage,
        private readonly ServerProfile $server,
        private readonly LibraryExclusions $exclusions,
        private readonly PlexBackgroundWriter $backgrounds,
        private readonly PlexArtworkReader $artwork,
        private readonly PlexClient $plex,
        private readonly PlexPosterWriter $thumbs,
    ) {
    }

    /**
     * @param array<string, string> $args
     */
    public function upload(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = $this->requireCategory($request, $args);
        $filename = $this->filename($request);
        $file = $request->getUploadedFiles()['poster'] ?? null;

        try {
            if (!$file instanceof UploadedFileInterface) {
                throw UploadException::failed();
            }
            $pushed = $this->change->changeFromUploadedFile($category, $filename, $file);
            $level = 'success';
            $message = $this->changedMessage($pushed);
        } catch (UploadException $e) {
            $level = 'error';
            $message = $this->plexMessage->for($e);
        } catch (ExportException | PlexException $e) {
            $level = 'warning';
            $message = $this->notPushedMessage($e);
        }

        return $this->changeResponse($request, $response, $category, $level, $message);
    }

    /** @param array<string, string> $args */
    public function background(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = $this->requireCategory($request, $args);
        $item = $this->items->findByFilename($category->value, $this->filename($request));
        if ($item === null || PlexMediaType::fromString($item->mediaType)?->category() !== $category
            || $this->exclusions->isExcluded($item->libraryTitle)) {
            return $this->json($response, ['status' => 'failed', 'message' => 'This item is unavailable.']);
        }

        $body = (array) $request->getParsedBody();
        $image = $request->getUploadedFiles()['poster'] ?? $body['url'] ?? null;
        $thumbnail = ($body['art'] ?? '') === 'thumbnail';
        $name = $thumbnail ? 'Episode thumbnail' : 'Background';
        try {
            $target = $this->artTarget($item, $body);
            $key = $target['key'];
            if (($body['offer'] ?? null) === '1') {
                return $this->json($response, $this->sync->resolve($item, $target) ?? [
                    'status' => 'unmatched', 'message' => 'No unique match on a connected second server.',
                ]);
            }
            $other = null;
            if (isset($body['confirmation'])) {
                $token = $body['confirmation'];
                $other = is_string($token) ? $this->sync->resolve($item, $target, $token) : null;
                if ($other === null) {
                    return $this->json($response, ['status' => 'failed', 'message' => 'The copy expired or the match changed. Please try again.']);
                }
            }
            $existing = null;
            if (isset($body['token'])) {
                $path = is_string($body['token']) ? $this->signedPaths->pathFor($body['token']) : null;
                $candidate = $path === null ? null : $this->artList($target)->withPath($path);
                if ($path === null || $candidate === null) {
                    throw UploadException::failed();
                }
                $existing = $candidate->posterKey !== '' ? $candidate->posterKey : null;
                $bytes = $this->plex->imageAt($path);
                if ($bytes === '') {
                    throw UploadException::failed();
                }
            } elseif ($image instanceof UploadedFileInterface || is_string($image)) {
                $bytes = $this->change->backgroundBytes($image);
            } else {
                throw UploadException::failed();
            }
            if ($thumbnail) {
                $this->thumbs->uploadPoster($key, $bytes);
            } elseif ($target['number'] !== null) {
                if (!$this->backgrounds->applyEpisodeBackground($key, $bytes, $existing)) {
                    return $this->json($response, [
                        'status' => 'unconfirmed',
                        'message' => 'Plex did not confirm a separate episode background. It may keep showing the series background.',
                    ]);
                }
            } else {
                $this->backgrounds->uploadBackground($key, $bytes);
            }
        } catch (UploadException | PlexException $e) {
            return $this->json($response, ['status' => 'failed', 'message' => $this->plexMessage->for($e)]);
        }
        $status = 'changed';
        $message = $name . ' updated in Plex.';
        try {
            if ($thumbnail) {
                $this->thumbs->lockPoster($key);
            } else {
                $this->backgrounds->lockBackground($key);
            }
        } catch (PlexException) {
            $status = 'unlocked';
            $message = $name . ' uploaded, but Plex could not lock it against future refreshes.';
        }
        $copy = $other === null ? null : $this->sync->send($other['key'], $target['number'] !== null, $bytes);

        return $this->json($response, ['status' => $status, 'message' => $message, 'copyMessage' => $copy]);
    }

    /** @param array<string,string> $args */
    public function episodes(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = $this->requireCategory($request, $args);
        $filename = $request->getQueryParams()['filename'] ?? null;
        $item = is_string($filename) ? $this->items->findByFilename($category->value, $filename) : null;
        if ($item === null || !in_array($item->mediaType, ['show', 'season'], true) || $this->exclusions->isExcluded($item->libraryTitle)) {
            return $this->json($response, ['episodes' => [], 'error' => 'This season is unavailable.']);
        }
        try {
            return $this->json($response, ['episodes' => $item->mediaType === 'show'
                ? $this->artwork->showEpisodes($item->ratingKey) : $this->artwork->episodes($item->ratingKey)]);
        } catch (PlexException $e) {
            return $this->json($response, ['episodes' => [], 'error' => $this->plexMessage->for($e)]);
        }
    }

    /**
     * Resolve the episode against the active server again on every read and write.
     *
     * @param array<array-key,mixed> $input
     * @return array{key:string, thumbnail:bool, number:?int, season:?int}
     */
    private function artTarget(?PlexItemRecord $item, array $input): array
    {
        $art = $input['art'] ?? 'background';
        if ($item === null || $this->exclusions->isExcluded($item->libraryTitle)
            || !in_array($item->mediaType, ['movie', 'show', 'season'], true)
            || !in_array($art, ['background', 'thumbnail'], true)) {
            throw UploadException::failed();
        }
        if (!array_key_exists('episode', $input) && $art === 'background') {
            return ['key' => $item->ratingKey, 'thumbnail' => false, 'number' => null, 'season' => null];
        }
        if ($item->mediaType !== 'movie' && is_string($input['episode'] ?? null)) {
            $episodes = $item->mediaType === 'show'
                ? $this->artwork->showEpisodes($item->ratingKey) : $this->artwork->episodes($item->ratingKey);
            foreach ($episodes as $episode) {
                if ($episode['key'] === $input['episode']) {
                    return ['key' => $episode['key'], 'thumbnail' => $art === 'thumbnail', 'number' => $episode['number'], 'season' => $episode['season'] ?? $item->seasonNumber];
                }
            }
        }

        throw UploadException::failed();
    }

    /** @param array{key:string, thumbnail:bool, number:?int, season:?int} $target */
    private function artList(array $target): PlexPosterList
    {
        return $target['thumbnail'] ? $this->plex->itemPosters($target['key']) : $this->artwork->itemArt($target['key']);
    }

    /** @param array<string,string> $args */
    public function seriesItems(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = $this->requireCategory($request, $args);
        $filename = $request->getQueryParams()['filename'] ?? null;
        $item = is_string($filename) ? $this->items->findByFilename($category->value, $filename) : null;
        $show = $item === null ? null : $this->seriesFor($item);
        if ($show === null) {
            return $this->json($response, ['rows' => [], 'error' => 'Import the series and its seasons first.']);
        }
        $seasons = $this->items->findBySetKey($show->ratingKey);
        usort($seasons, static fn (PlexItemRecord $a, PlexItemRecord $b): int => $a->seasonNumber <=> $b->seasonNumber);
        $rows = [];
        foreach ([$show, ...$seasons] as $entry) {
            if ($entry !== $show && ($entry->mediaType !== 'season' || $entry->libraryTitle !== $show->libraryTitle)) {
                continue;
            }
            $poster = $this->posterOf($entry);
            if ($poster !== null) {
                $rows[] = [
                    'category' => $entry->category,
                    'filename' => $entry->filename,
                    'title' => $this->titleOf($entry),
                    'type' => $this->translator->text($poster->category->badgeLabel()),
                    'current' => $this->server->prefix . $poster->url(),
                ];
            }
        }

        return $this->json($response, ['rows' => $rows]);
    }

    /**
     * Answers with a redirect and an on-screen message, or with JSON when that is
     * what was asked for.
     *
     * The JSON answer is for a matching set, which calls this once per poster. The
     * redirect would draw the whole gallery each time just to carry one sentence,
     * and would leave the last message waiting to appear on an unrelated page.
     *
     * @param array<string, string> $args
     */
    public function url(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = $this->requireCategory($request, $args);
        $filename = $this->filename($request);
        $body = (array) $request->getParsedBody();
        $url = isset($body['url']) && is_string($body['url']) ? $body['url'] : '';

        try {
            $level = 'success';
            $message = $this->changedMessage($this->change->changeFromUrl($category, $filename, $url));
        } catch (UploadException $e) {
            $level = 'error';
            $message = $this->plexMessage->for($e);
        } catch (ExportException | PlexException $e) {
            $level = 'warning';
            $message = $this->notPushedMessage($e);
        }

        return $this->changeResponse($request, $response, $category, $level, $message);
    }

    /** @param 'success'|'warning'|'error' $level */
    private function changeResponse(ServerRequestInterface $request, ResponseInterface $response, PosterCategory $category, string $level, string $message): ResponseInterface
    {
        if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return $this->json($response, [
                'status' => match ($level) {
                    'success' => 'changed',
                    'warning' => 'not_sent',
                    'error' => 'failed',
                },
                'message' => $message,
            ]);
        }

        $this->flash->add($level, $message);

        return $this->back($response, $category);
    }

    /**
     * @param array<string, string> $args
     */
    public function sendToPlex(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = $this->requireCategory($request, $args);
        $filename = $this->filename($request);

        try {
            $this->change->sendToPlex($category, $filename);
            $this->flash->add('success', 'Sent the current poster to Plex.');
        } catch (ExportException | PlexException $e) {
            $this->flash->add('error', $this->plexMessage->for($e));
        }

        return $this->back($response, $category);
    }

    /**
     * @param array<string, string> $args
     */
    public function fetchFromPlex(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = $this->requireCategory($request, $args);
        $filename = $this->filename($request);

        try {
            $this->change->fetchFromPlex($category, $filename);
            $this->flash->add('success', 'Fetched the current poster from Plex.');
        } catch (ExportException | PlexException $e) {
            $this->flash->add('error', $this->plexMessage->for($e));
        }

        return $this->back($response, $category);
    }

    /**
     * The posters Plex already holds for this poster's item, in two groups.
     *
     * Kept apart from findPosters() rather than folded into it: that searches a
     * title and can fail in ways a rating key cannot, and its candidates carry
     * provider attribution these do not.
     *
     * @param array<string, string> $args
     */
    public function plexPosters(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = $this->requireCategory($request, $args);
        $params = $request->getQueryParams();
        $filename = isset($params['filename']) && is_string($params['filename']) ? $params['filename'] : '';

        if (isset($params['art'])) {
            try {
                $item = $this->items->findByFilename($category->value, $filename);
                $listing = PlexPosterListing::of($this->artList($this->artTarget($item, $params)));
            } catch (PlexException | UploadException) {
                $listing = PlexPosterListing::failed(PlexPosterOutcome::Unavailable);
            }
        } else {
            $listing = $this->plexPosters->forPoster($category, $filename);
        }

        return $this->json($response, [
            'uploaded' => $this->candidates($listing->uploaded()),
            // One list, deliberately. Whether Plex already has the bytes decides
            // how applying works, but it is not a distinction a user is choosing
            // between — they are picking a poster. The two are still ordered
            // held-first, so the ones that need no upload come up first.
            'available' => array_merge(
                $this->candidates($listing->server()),
                $this->offered($listing->offered()),
            ),
            'error' => $this->plexPosterMessageFor($listing->outcome),
        ]);
    }

    /**
     * Apply one of those posters, named by the signed path the listing gave out.
     *
     * @param array<string, string> $args
     */
    public function usePlexPoster(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = $this->requireCategory($request, $args);
        $filename = $this->filename($request);
        $body = (array) $request->getParsedBody();
        $token = isset($body['token']) && is_string($body['token']) ? $body['token'] : '';

        $path = $this->signedPaths->pathFor($token);
        if ($path === null) {
            // The only way here is a token this application did not sign, so
            // there is nothing to explain to the user beyond the refusal.
            return $this->changeResponse($request, $response, $category, 'error', 'That poster could not be applied.');
        }

        try {
            $level = 'success';
            $message = $this->changedMessage($this->change->changeFromPlexPath($category, $filename, $path));
        } catch (UploadException $e) {
            $level = 'error';
            $message = $this->plexMessage->for($e);
        } catch (ExportException | PlexException $e) {
            $level = 'warning';
            $message = $this->notPushedMessage($e);
        }

        return $this->changeResponse($request, $response, $category, $level, $message);
    }

    /**
     * A candidate Plex holds, as the grid needs it: an opaque, signed address
     * for the image and nothing that discloses where on Plex it lives.
     *
     * `ref` is the signed token standing for the full-resolution path, so
     * applying sends back the same opaque value the grid was given.
     *
     * @param list<PlexPosterCandidate> $candidates
     *
     * @return list<array{ref: string, thumb: string, selected: bool, held: bool}>
     */
    private function candidates(array $candidates): array
    {
        return array_map(
            fn (PlexPosterCandidate $c): array => [
                'ref' => $this->signedPaths->sign($c->path),
                'thumb' => $this->server->prefix . '/plex-poster-image/' . $this->signedPaths->sign($c->thumbPath),
                'selected' => $c->selected,
                // Says which of the two ways this candidate is applied, since
                // the grid mixes both. Never shown to the user.
                'held' => true,
            ],
            $candidates,
        );
    }

    /**
     * Artwork Plex has not downloaded, as plain URLs.
     *
     * No token and no proxy: there is nothing on the Plex server to address and
     * no Plex credential involved, so these behave exactly like an address a
     * user pasted into the From URL tab — which is also how applying one works.
     *
     * `ref` is the provider URL itself — the same field a held candidate carries
     * a token in, so one grid renders both and one handler applies either.
     *
     * @param list<PlexPosterCandidate> $candidates
     *
     * @return list<array{ref: string, thumb: string, selected: bool, held: bool}>
     */
    private function offered(array $candidates): array
    {
        return array_map(
            static fn (PlexPosterCandidate $c): array => [
                'ref' => $c->path,
                'thumb' => $c->thumbPath,
                'selected' => $c->selected,
                'held' => false,
            ],
            $candidates,
        );
    }

    private function plexPosterMessageFor(PlexPosterOutcome $outcome): ?string
    {
        return match ($outcome) {
            PlexPosterOutcome::Ok => null,
            PlexPosterOutcome::None => 'Plex has no posters of its own for this item.',
            PlexPosterOutcome::NotLinked => 'This poster is not linked to a Plex item.',
            PlexPosterOutcome::Unavailable => 'Plex could not be reached. Trying again shortly may work.',
        };
    }

    /**
     * @param array<string, string> $args
     */
    public function findPosters(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = PosterCategory::fromSlug($args['category'] ?? '');
        if ($category === null) {
            throw new HttpNotFoundException($request);
        }

        $params = $request->getQueryParams();
        $filename = isset($params['filename']) && is_string($params['filename']) ? $params['filename'] : '';
        $record = $this->items->findByFilename($category->value, $filename);
        $type = $record === null ? null : PlexMediaType::fromString($record->mediaType);

        if ($record === null || $type === null) {
            return $this->json($response, [
                'sections' => [],
                'error' => 'This poster is not linked to a Plex item.',
                'partial' => false,
            ]);
        }

        $landscape = isset($params['art']);
        $series = !$landscape && ($params['series'] ?? null) === '1';
        if ($series) {
            $record = $this->seriesFor($record);
            if ($record === null) {
                return $this->json($response, [
                    'sections' => [],
                    'error' => 'No linked series found. Import the show and its seasons first.',
                    'partial' => false,
                ]);
            }
            $type = PlexMediaType::Show;
        }

        $query = new PosterQuery(
            title: $record->title,
            mediaType: $type,
            seasonNumber: $record->seasonNumber,
            year: $record->year,
            tmdbId: $record->tmdbId,
        );

        if ($landscape) {
            try {
                $target = $this->artTarget($record, $params);
                $images = $this->landscapes->find($record, $target['number'], $target['season']);
                if ($images === []) {
                    foreach ($this->artList($target)->offered() as $candidate) {
                        $images[] = new PosterCandidate($candidate->path, $candidate->thumbPath);
                    }
                }
            } catch (PlexException | UploadException) {
                return $this->json($response, ['sections' => [], 'error' => 'Could not load artwork for this item.']);
            }
            if ($images === []) {
                return $this->json($response, ['sections' => [], 'error' => 'No online images found. Try Plex Posters, a file or a URL.']);
            }
            $result = PosterSearchResult::found($images);
        } else {
            $result = $this->source->find($query);
            $this->correctStaleTmdbId($record, $query, $result);
        }

        // Sections rather than a flat list, each already labelled: the page
        // renders whatever it is handed, in the order handed, and never learns a
        // provider name. Adding a provider is a change on this side only.
        //
        // Four fields, four different jobs. `page` is the supplying service's own
        // page for the work and nearly every candidate has one, so the browser
        // offers it as provenance. `attributionRequired` marks the few whose
        // licence compels that link to be rendered, and is the only thing the
        // required credit is keyed on. `creator` is a person who has to be named
        // with their poster, and the preview shows it whenever it is there. `set`
        // names the matching set the poster belongs to, and its presence is the
        // only thing the offer to view that set is keyed on. So it is left out for a
        // film's own set when there is no second copy of the film: that set holds one
        // poster, and opening it would show nothing new.
        //
        // `source` stays off the payload, even though it would be the obvious
        // way to spot a TVmaze poster. Keying the credit on a provider name
        // would teach the page a provider for the first time and make the next
        // service licensed this way a client release rather than a server one —
        // and withholding the slug is what makes writing that check take a
        // payload change first, rather than a one-line edit in a template.
        $offerFilmSets = !$landscape && $type === PlexMediaType::Movie
            && $this->matchingSet->hasOtherCopies($record, $result->correctedTmdbId ?? $record->tmdbId);
        $sections = array_map(
            fn (PosterSection $s): array => [
                'label' => $this->translator->text($s->label),
                'posters' => array_map(
                    static fn (PosterCandidate $c): array => [
                        'url' => $c->url,
                        'thumb' => $c->displayUrl(),
                        'page' => $c->page,
                        'attributionRequired' => $c->attributionRequired,
                        'creator' => $c->creator,
                        'set' => $c->set === null || ($c->set->type === PosterSetType::Movie && !$offerFilmSets)
                            ? null
                            : ['id' => $c->set->id, 'type' => $c->set->type->value],
                    ],
                    $s->candidates,
                ),
            ],
            $result->sections(seriesOnly: $series),
        );

        return $this->json($response, ($series ? ['series' => $record->filename] : []) + [
            'sections' => $sections,
            'error' => $this->messageFor($result->outcome),
            'partial' => $result->outcome === PosterSearchOutcome::Partial,
        ]);
    }

    private function seriesFor(PlexItemRecord $item): ?PlexItemRecord
    {
        if ($this->exclusions->isExcluded($item->libraryTitle)) {
            return null;
        }
        if ($item->mediaType === PlexMediaType::Show->value) {
            return $item;
        }
        if ($item->mediaType !== PlexMediaType::Season->value) {
            return null;
        }

        // Older imports may only carry the parent TMDB ID. Never guess by title.
        if (count($item->setKeys) === 1) {
            $show = $this->items->findByRatingKey($item->setKeys[0]);
            if ($show !== null && $show->mediaType === PlexMediaType::Show->value && $show->libraryTitle === $item->libraryTitle) {
                return $show;
            }
        }
        if ($item->tmdbId === null) {
            return null;
        }
        $shows = array_values(array_filter(
            $this->items->findByTmdbId(PlexMediaType::Show->value, $item->tmdbId),
            static fn (PlexItemRecord $show): bool => $show->libraryTitle === $item->libraryTitle,
        ));

        return count($shows) === 1 ? $shows[0] : null;
    }

    /**
     * What a candidate's matching set would change in this library. Changes
     * nothing: the page shows this, and applies each poster through url().
     *
     * @param array<string, string> $args
     */
    public function matchingSet(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = $this->requireCategory($request, $args);
        $params = $request->getQueryParams();
        $filename = isset($params['filename']) && is_string($params['filename']) ? $params['filename'] : '';
        $previewUrl = isset($params['url']) && is_string($params['url']) ? $params['url'] : '';

        $start = $this->items->findByFilename($category->value, $filename);
        if ($start === null) {
            return $this->noMatchingSet($response, 'This poster is not linked to a Plex item.');
        }

        $reference = PosterSetReference::parse($params['id'] ?? null, $params['type'] ?? null);
        if ($reference === null) {
            return $this->noMatchingSet($response, $this->setMessageFor(PosterSetOutcome::NotFound));
        }

        $result = $this->source->set($reference);
        if ($result->set === null) {
            return $this->noMatchingSet($response, $this->setMessageFor($result->outcome));
        }

        $review = $this->matchingSet->review($result->set, $start, $previewUrl);
        $named = $review->spansLibraries();

        return $this->json($response, [
            'creator' => $result->set->creator,
            'page' => $result->set->page,
            'rows' => array_map(
                fn (MatchingSetRow $row): array => $this->matchingRow($row, $named),
                $review->rows,
            ),
            'notCovered' => array_map(
                fn (PlexItemRecord $item): string => $this->titleOf($item)
                    . ($named ? ' (' . $item->libraryTitle . ')' : ''),
                $review->notCovered,
            ),
            'notice' => $result->outcome === PosterSetOutcome::Partial
                ? 'Some of this set could not be read, so posters may be missing.'
                : null,
            'note' => $this->matchingNote($review, $result->set, $result->outcome),
            'error' => null,
        ]);
    }

    private function noMatchingSet(ResponseInterface $response, string $error): ResponseInterface
    {
        return $this->json($response, [
            'creator' => null,
            'page' => null,
            'rows' => [],
            'notCovered' => [],
            'notice' => null,
            'note' => null,
            'error' => $error,
        ]);
    }

    /**
     * One item, its current poster and the one that would replace it.
     *
     * `page` and `attributionRequired` mean what they do in findPosters(): a
     * poster whose licence compels a link needs it here too, because this is a
     * place the poster is shown.
     *
     * @return array<string, string|bool|null>
     */
    private function matchingRow(MatchingSetRow $row, bool $nameLibrary): array
    {
        return [
            'category' => $row->item->category,
            'filename' => $row->item->filename,
            'title' => $this->titleOf($row->item),
            // A collection is often named exactly like its first film.
            'type' => $this->translator->text(PosterCategory::fromSlug($row->item->category)?->badgeLabel() ?? ''),
            'library' => $nameLibrary ? $row->item->libraryTitle : null,
            'current' => ($poster = $this->posterOf($row->item)) === null ? null : $this->server->prefix . $poster->url(),
            'url' => $row->poster->url,
            'thumb' => $row->poster->displayUrl(),
            'page' => $row->poster->page,
            'attributionRequired' => $row->poster->attributionRequired,
            'selected' => $row->selected,
        ];
    }

    /**
     * The same title the item's card shows.
     */
    private function titleOf(PlexItemRecord $item): string
    {
        return $this->posterOf($item)?->captionTitle($item->title, $item->year) ?? $item->title;
    }

    private function posterOf(PlexItemRecord $item): ?Poster
    {
        $category = PosterCategory::fromSlug($item->category);
        $path = $category === null ? null : $this->storage->path($category, $item->filename);
        if ($category === null || $path === null) {
            return null;
        }

        return new Poster($category, $item->filename, (int) @filesize($path), (int) @filemtime($path));
    }

    /**
     * Why a set that loaded has little or nothing to offer, or null when it does.
     *
     * A set of one poster and a set whose other posters are for things the user
     * does not have look the same in the list, so each says which it is. A set
     * that could not be read in full is never called a set of one.
     */
    private function matchingNote(MatchingSetReview $review, PosterSet $set, PosterSetOutcome $outcome): ?string
    {
        if ($review->rows === []) {
            return 'Nothing in this set is in your library.';
        }
        if (!$review->coversOnlyTheStart()) {
            return null;
        }
        if (count($set->items) > 1) {
            return 'This set has other posters, but none for anything else in your library.';
        }

        return $outcome === PosterSetOutcome::Partial ? null : 'This is the only poster in this set.';
    }

    private function setMessageFor(PosterSetOutcome $outcome): string
    {
        return match ($outcome) {
            PosterSetOutcome::RateLimited => 'Too many requests just now. Wait a minute and try again.',
            PosterSetOutcome::Unavailable => 'Matching sets are temporarily unavailable. Trying again shortly may work.',
            default => 'This set is no longer available.',
        };
    }

    /**
     * Replace a stale TMDB id with the one the source actually matched.
     *
     * Only a *wrong* id is replaced, never a missing one. An item with no id is
     * searched by its title every time, and that re-resolves on each search;
     * recording one title-derived guess would pin the item to it permanently,
     * with no later mismatch left to reveal the error. A known-bad id cannot
     * get worse, which is what makes replacing it safe.
     *
     * That last argument holds only while the replacement is well-founded, so
     * the search has to have been able to tell works sharing a title apart —
     * which today means it sent a year. Without one the source's title fallback
     * scores two same-titled works identically and popularity picks between
     * them, making the matched id a guess rather than a finding. The two
     * outcomes are not symmetrical: a stale id fails to resolve on every search
     * and so stays visible and repairable, while a wrong-but-valid id resolves
     * cleanly forever and no later mismatch can reveal it. Keeping the stale id
     * costs one wrong result the item was already getting; writing the guess
     * costs the ability to ever notice.
     *
     * The check is on what *we sent*, never on the source telling us it fell
     * back to the title. A correction only ever arises when the id we sent was
     * unrecognised — which is that fallback — so treating the fallback itself
     * as disqualifying would suppress every correction rather than the
     * unfounded ones.
     *
     * This is a repair of a Plex-derived cache, not an override of Plex: a full
     * re-import writes the id from Plex again. If Plex is still wrong the next
     * search detects it and repairs it again, which costs one request and no
     * schema change.
     */
    private function correctStaleTmdbId(PlexItemRecord $record, PosterQuery $query, PosterSearchResult $result): void
    {
        $corrected = $result->correctedTmdbId;
        if ($corrected === null || $record->tmdbId === null || $corrected === $record->tmdbId) {
            return;
        }

        if ($query->year === null) {
            $this->logger->info('declined a TMDB id correction from a search that could not disambiguate the title', [
                'title' => $record->title,
                'ratingKey' => $record->ratingKey,
                'kept' => $record->tmdbId,
                'notWritten' => $corrected,
            ]);

            return;
        }

        $this->items->updateTmdbId($record->ratingKey, $corrected);

        $this->logger->info('corrected a stale TMDB id from a poster search', [
            'title' => $record->title,
            'ratingKey' => $record->ratingKey,
            'was' => $record->tmdbId,
            'now' => $corrected,
        ]);
    }

    /**
     * The user-facing message for an outcome, or null when there is nothing to
     * say. Each one tells the user something different about what to do next:
     * whether to check the title, wait, retry later, or accept that there is no
     * artwork to find.
     */
    private function messageFor(PosterSearchOutcome $outcome): ?string
    {
        return match ($outcome) {
            PosterSearchOutcome::Ok => null,
            PosterSearchOutcome::Partial => 'Some poster sources did not respond, so these results may be incomplete.',
            PosterSearchOutcome::NoMatch => 'No match for this title.',
            PosterSearchOutcome::NoArtwork => 'This title was found, but no posters are available.',
            PosterSearchOutcome::RateLimited => 'Too many searches just now. Wait a minute and try again.',
            PosterSearchOutcome::Unavailable => 'Poster search is temporarily unavailable. Trying again shortly may work.',
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(ResponseInterface $response, array $payload): ResponseInterface
    {
        foreach (['message', 'copyMessage', 'error', 'notice', 'note'] as $field) {
            if (is_string($payload[$field] ?? null)) {
                $payload[$field] = $this->translator->text($payload[$field]);
            }
        }
        $response->getBody()->write(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
        );

        return $response->withHeader('Content-Type', 'application/json');
    }


    private function changedMessage(bool $pushed): string
    {
        return $pushed ? 'Poster updated and sent to Plex.' : 'Poster updated.';
    }

    /**
     * The poster was replaced on disk and then could not be pushed to Plex —
     * the item is gone (an orphan), or Plex is unreachable or rejecting the
     * token. Reporting that as a plain error would be false twice over: it says
     * nothing changed when the new poster is already stored, and it leaves the
     * gallery showing the old image, because the client only re-renders a card
     * for an operation that stored something.
     *
     * So it is its own level. The message leads with what happened locally and
     * carries the underlying reason, which is the part that tells the user
     * whether to fix Plex or delete an orphan.
     */

    private function notPushedMessage(Throwable $e): string
    {
        return 'Poster updated, but it could not be sent to Plex. ' . $this->plexMessage->for($e);
    }

    /**
     * @param array<string, string> $args
     */
    private function requireCategory(ServerRequestInterface $request, array $args): PosterCategory
    {
        $category = PosterCategory::fromSlug($args['category'] ?? '');
        if ($category === null) {
            throw new HttpNotFoundException($request);
        }

        return $category;
    }

    private function filename(ServerRequestInterface $request): string
    {
        $body = (array) $request->getParsedBody();

        return isset($body['filename']) && is_string($body['filename']) ? $body['filename'] : '';
    }

    private function back(ResponseInterface $response, PosterCategory $category): ResponseInterface
    {
        return $response->withHeader('Location', '/library/' . $category->value)->withStatus(302);
    }
}
