<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\LibraryExclusions;
use App\Plex\Import\ImportCancelled;
use App\Plex\Import\ImportLock;
use App\Plex\Import\ImportReport;
use App\Plex\Import\ImportRun;
use App\Plex\Import\ImportService;
use App\Plex\PlexClient;
use App\Plex\PlexException;
use App\Plex\PlexFailureMessage;
use App\Plex\PlexMediaType;
use App\Support\Flash;
use App\Support\LastCategory;
use App\Support\Scalar;
use App\Support\Session\SessionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Slim\Views\Twig;
use Throwable;

/**
 * The Plex page: choose libraries and media types, and run an import.
 */
final class PlexImportController
{
    public function __construct(
        private readonly Twig $twig,
        private readonly PlexClient $plex,
        private readonly ImportService $import,
        private readonly ImportRun $run,
        private readonly LoggerInterface $logger,
        private readonly Flash $flash,
        private readonly SessionInterface $session,
        private readonly LibraryExclusions $exclusions,
        private readonly PlexFailureMessage $plexMessage,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $configured = $this->plex->isConfigured();
        $libraries = [];
        $error = null;

        if ($configured) {
            try {
                $libraries = $this->plex->libraries();
            } catch (PlexException $e) {
                $error = $this->plexMessage->for($e);
            }
        }

        return $this->twig->render($response, 'plex.html.twig', [
            'import_status' => $this->run->status(),
            'configured' => $configured,
            'libraries' => $libraries,
            // The client has already dropped excluded libraries, so an empty
            // list here can mean either "the server has none" or "they are all
            // excluded"; the template needs this to word the difference.
            'has_exclusions' => $this->exclusions->hasAny(),
            'error' => $error,
            'mediaTypes' => [
                ['value' => 'movie', 'label' => 'Movies'],
                ['value' => 'show', 'label' => 'TV Shows'],
                ['value' => 'season', 'label' => 'TV Seasons'],
                ['value' => 'collection', 'label' => 'Collections'],
            ],
            'flash' => $this->flash->pull(),
            'back_url' => LastCategory::backUrl($this->session),
        ]);
    }

    public function run(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $sections = $this->stringList($body['sections'] ?? null);
        $types = [];
        foreach ($this->stringList($body['types'] ?? null) as $value) {
            $type = PlexMediaType::fromString($value);
            if ($type !== null) {
                $types[] = $type;
            }
        }

        if ($sections === [] || $types === []) {
            $this->flash->add('error', 'Select at least one library and one media type.');

            return $this->backToPlex($response);
        }

        $force = isset($body['force']);
        $lock = ImportLock::fromFormValue($body['lock'] ?? null);

        if (!$this->run->start(false)) {
            if ($request->getHeaderLine('X-Requested-With') === 'fetch') {
                return $this->status($request, $response)->withStatus(409);
            }
            $this->flash->add('error', 'An import is already running on this server.');

            return $this->backToPlex($response);
        }

        // Finish the HTTP response and release the session before contacting
        // Plex. The profile lock bounds background work to one FPM worker per
        // server, leaving the other workers available for navigation.
        $work = function () use ($sections, $types, $force, $lock): void {
            try {
                $result = $this->import->import($sections, $types, $force, $lock, $this->run);
                $this->run->finish($result->summary(), $result->failed() > 0);
            } catch (ImportCancelled) {
                $this->run->cancelled();
            } catch (Throwable $e) {
                $this->logger->error('Manual Plex import failed.', ['exception' => $e]);
                $this->run->finish($e instanceof PlexException ? $this->plexMessage->for($e) : 'Import failed. Please try again.', true);
            }
        };

        if (function_exists('fastcgi_finish_request')) {
            ignore_user_abort(true);
            register_shutdown_function(static function () use ($work): void {
                session_write_close();
                fastcgi_finish_request();
                set_time_limit(0);
                $work();
            });
            if ($request->getHeaderLine('X-Requested-With') === 'fetch') {
                return $this->status($request, $response)->withStatus(202);
            }
        } else {
            // The PHP development server has no FastCGI response boundary.
            $work();
            $status = $this->run->status();
            $this->flash->add($status['state'] === 'complete' ? 'success' : 'error', $status['message']);
        }

        return $this->backToPlex($response);
    }

    public function status(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response->getBody()->write(json_encode($this->run->status(), JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }

    public function control(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $accepted = $this->run->control(Scalar::string($body['id'] ?? null), Scalar::string($body['action'] ?? null));

        return $this->status($request, $response)->withStatus($accepted ? 202 : 409);
    }

    public function details(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $params = $request->getQueryParams();
        $rows = $this->run->details(
            Scalar::string($params['id'] ?? null),
            Scalar::string($params['kind'] ?? null),
            Scalar::int($params['page'] ?? 1),
        );
        $response = $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
        if ($rows === null || $rows === []) {
            return $response->withStatus(404);
        }
        $response->getBody()->write(json_encode(['items' => $rows, 'size' => ImportReport::PAGE_SIZE], JSON_THROW_ON_ERROR));

        return $response;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $result[] = $item;
            }
        }

        return $result;
    }

    private function backToPlex(ResponseInterface $response): ResponseInterface
    {
        return $response->withHeader('Location', '/plex')->withStatus(302);
    }
}
