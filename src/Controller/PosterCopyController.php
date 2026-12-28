<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\LibraryExclusions;
use App\Config\PlexConfig;
use App\Database\PlexItemRepository;
use App\Plex\Connection\ServerBadge;
use App\Plex\Export\ExportException;
use App\Plex\PlexException;
use App\Poster\Edit\CopyDestination;
use App\Poster\PosterCategory;
use App\Poster\PosterStorage;
use App\Support\Session\SessionInterface;
use App\Support\Translator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Slim\Exception\HttpNotFoundException;

final readonly class PosterCopyController
{
    private const PENDING = 'poster_copy';

    public function __construct(
        private readonly Translator $translator,
        private ServerBadge $badge,
        private PlexConfig $plex,
        private PlexItemRepository $items,
        private LibraryExclusions $exclusions,
        private PosterStorage $storage,
        private SessionInterface $session,
        private ?CopyDestination $target,
    ) {
    }

    /** @param array<string, string> $args */
    public function copy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $category = PosterCategory::fromSlug($args['category'] ?? '');
        $target = $this->target;
        if ($category === null || $target === null) {
            throw new HttpNotFoundException($request);
        }

        $body = (array) $request->getParsedBody();
        $filename = $body['filename'] ?? null;
        $pending = $this->session->get(self::PENDING);
        $this->session->set(self::PENDING, null);
        $source = is_string($filename) ? $this->items->findByFilename($category->value, $filename) : null;
        if (!$source || $this->exclusions->isExcluded($source->libraryTitle)) {
            return $this->reply($response, 'unlinked');
        }

        $name = $target->badge->alongside($this->badge);
        if (!$target->accessible()) {
            return $this->reply($response, 'unavailable', "Connect and sign in to {$name} to copy posters.");
        }
        if ($this->plex->serverUrl === $target->plex->serverUrl) {
            return $this->reply($response, 'unavailable', 'Both server addresses are identical.');
        }

        $match = $target->match($source);
        $path = $this->storage->path($category, $source->filename);
        $other = $match ? $target->storage->path($category, $match->filename) : null;
        if (!$match || !$path || !$other) {
            return $this->reply($response, 'unmatched', "No unique imported match on {$name}.");
        }

        $bytes = file_get_contents($path);
        $previous = hash_file('sha256', $other);
        if ($bytes === false || $previous === false) {
            return $this->reply($response, 'failed', 'Could not read the posters.');
        }

        // Bind consent to both connections, the exact items and both images.
        // Another import or edit between the two requests invalidates the offer.
        $fingerprint = hash('sha256', serialize([
            $this->plex->serverUrl, $this->plex->token, $source, hash('sha256', $bytes),
            $target->plex->serverUrl, $target->plex->token, $match, $previous,
        ]));
        if (!array_key_exists('confirmation', $body)) {
            $token = bin2hex(random_bytes(24));
            $this->session->set(self::PENDING, [
                'token' => $token, 'fingerprint' => $fingerprint, 'expires' => time() + 300,
            ]);
            $title = $match->mediaType === 'season'
                ? $match->parentTitle . ($this->translator->language === 'fr' ? ' · Saison ' : ' · Season ') . $match->seasonNumber
                : $match->title . ($match->year ? " ({$match->year})" : '');

            return $this->reply($response, 'offer', details: [
                'confirmation' => $token,
                'title' => $title,
                'library' => $match->libraryTitle,
                'source' => $this->badge->alongside($target->badge),
                'destination' => $name,
                'poster' => $this->badge->profile->prefix . '/posters/' . $category->value
                    . '/' . rawurlencode($source->filename) . '?v=' . substr($fingerprint, 0, 16),
            ]);
        }

        if (!is_array($pending) || !is_string($body['confirmation']) || !is_string($pending['token'] ?? null)
            || !hash_equals($pending['token'], $body['confirmation'])
            || ($pending['fingerprint'] ?? null) !== $fingerprint || ($pending['expires'] ?? 0) < time()) {
            return $this->reply($response, 'expired', 'Copy expired or a poster changed. Send to Plex again to retry.');
        }

        try {
            $sent = $target->change->changeFromBytes($category, $match->filename, $bytes);
        } catch (ExportException | PlexException) {
            $sent = false;
        } catch (RuntimeException) {
            return $this->reply($response, 'failed', "Could not save the poster on {$name}.");
        }

        return $sent
            ? $this->reply($response, 'copied', "Poster also applied to {$name}.")
            : $this->reply($response, 'not_sent', "Saved in the {$name} gallery. Plex did not confirm the update.");
    }

    /** @param array<string, string> $details */
    private function reply(ResponseInterface $response, string $status, string $message = '', array $details = []): ResponseInterface
    {
        $message = $this->translator->text($message);
        $response->getBody()->write(json_encode(compact('status', 'message') + $details, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }
}
