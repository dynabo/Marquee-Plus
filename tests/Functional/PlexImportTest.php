<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Auth\CsrfMiddleware;
use App\Plex\Import\ImportCancelled;
use App\Plex\Import\ImportResult;
use App\Plex\Import\ImportRun;
use App\Plex\Import\ImportService;
use App\Plex\PlexClient;
use App\Plex\PlexItem;
use App\Plex\PlexLibrary;
use App\Plex\PlexMediaType;
use App\Plex\PlexPosterWriter;
use App\Tests\AppTestCase;
use App\Tests\Support\FakePlexClient;
use App\Tests\Support\FakePlexPosterWriter;
use App\Tests\Support\MakesImages;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Slim\Psr7\Factory\ServerRequestFactory;

final class PlexImportTest extends AppTestCase
{
    use MakesImages;

    private string $postersDir;
    private string $dataDir;

    protected function setUp(): void
    {
        $this->postersDir = $this->makeTempDir();
        mkdir($this->postersDir . '/movies');
        $this->dataDir = $this->makeTempDir();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->postersDir);
        $this->removeDir($this->dataDir);
    }

    public function testImportPageIsUnreachableUntilPlexIsConnected(): void
    {
        // The import page no longer explains how to connect — it cannot be
        // reached at all until you have. Signed in, so the connection gate is
        // what turns the request away rather than authentication.
        $app = $this->makeApp();
        $this->signIn($app);

        $response = $this->get($app, '/plex');

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/connect', $response->getHeaderLine('Location'));
    }

    public function testImportPageOffersNoConnectionManagement(): void
    {
        $body = (string) $this->get($this->makeSignedInApp(), '/plex')->getBody();

        self::assertStringNotContainsString('Connect to Plex', $body);
        self::assertStringNotContainsString('Disconnect from Plex', $body);
    }

    public function testPlexPageListsLibraries(): void
    {
        $fake = new FakePlexClient([
            new PlexLibrary('1', 'Movies', 'movie'),
            new PlexLibrary('2', 'TV', 'show'),
        ]);

        $app = $this->makeSignedInApp(
            [],
            [PlexClient::class => static fn (): PlexClient => $fake],
        );

        $body = (string) $this->get($app, '/plex')->getBody();

        self::assertStringContainsString('Movies', $body);
        self::assertStringContainsString('TV Seasons', $body);
        self::assertStringContainsString('Import', $body);
        // The rendered page, not just the template source, offers the lock choice.
        self::assertStringContainsString('Plex poster lock', $body);
        self::assertStringContainsString('name="lock" value="leave" checked', $body);
        // Plex keeps one lock per poster, so Unlock also frees posters applied
        // through Marquee. The screen has to say so before anyone presses it.
        self::assertStringContainsString('including for posters you changed in Marquee', $body);
    }

    public function testPlexPageOmitsExcludedLibraries(): void
    {
        $fake = new FakePlexClient(
            [new PlexLibrary('1', 'Movies', 'movie'), new PlexLibrary('3', 'Kids', 'movie')],
            excluded: ['Kids'],
        );

        $app = $this->makeSignedInApp(
            ['EXCLUDED_LIBRARIES' => 'Kids'],
            [PlexClient::class => static fn (): PlexClient => $fake],
        );

        $body = (string) $this->get($app, '/plex')->getBody();

        self::assertStringContainsString('Movies', $body);
        self::assertStringNotContainsString('Kids', $body);
    }

    public function testPlexPageExplainsWhenEveryLibraryIsExcluded(): void
    {
        $fake = new FakePlexClient(
            [new PlexLibrary('1', 'Movies', 'movie'), new PlexLibrary('2', 'TV', 'show')],
            excluded: ['Movies', 'TV'],
        );

        $app = $this->makeSignedInApp(
            ['EXCLUDED_LIBRARIES' => 'Movies,TV'],
            [PlexClient::class => static fn (): PlexClient => $fake],
        );

        $body = (string) $this->get($app, '/plex')->getBody();

        self::assertStringContainsString('every one of them is', $body);
        // Points at the screen that changes exclusions, not at the variable that
        // used to set them — that line no longer configures anything.
        self::assertStringContainsString('href="/settings"', $body);
        self::assertStringNotContainsString('EXCLUDED_LIBRARIES', $body);
        // Not the "your server has no libraries" message, which would be wrong here.
        self::assertStringNotContainsString('were found on your Plex server', $body);
    }

    public function testImportStoresPosters(): void
    {
        $library = new PlexLibrary('1', 'Movies', 'movie');
        $movie = new PlexItem('10', PlexMediaType::Movie, 'Solaris', 1972, '/t/10', 'Movies');
        $fake = new FakePlexClient([$library], ['1' => [$movie]]);

        $app = $this->makeSignedInApp(
            ['POSTERS_DIR' => $this->postersDir, 'DATA_DIR' => $this->dataDir],
            [PlexClient::class => static fn (): PlexClient => $fake],
        );

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/plex/import')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        // Built by hand rather than with postForm() because the import posts
        // array-valued fields. The token still has to travel: this route is
        // state-changing, and bypass does not exempt it.
        $request->getBody()->write(http_build_query([
            'sections' => ['1'],
            'types' => ['movie'],
            CsrfMiddleware::FIELD => $this->csrfToken($app),
        ]));
        $request->getBody()->rewind();

        $response = $app->handle($request);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/plex', $response->getHeaderLine('Location'));

        $status = $this->get($app, '/plex/import/status');
        self::assertSame(200, $status->getStatusCode());
        self::assertSame('no-store', $status->getHeaderLine('Cache-Control'));
        $job = json_decode((string) $status->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($job);
        self::assertSame('complete', $job['state']);
        self::assertFalse($job['scheduled']);
        self::assertSame('Imported 1 poster.', $job['message']);
        self::assertIsString($job['started']);
        self::assertStringEndsWith(' UTC', $job['started']);

        $files = array_filter(
            scandir($this->postersDir . '/movies') ?: [],
            fn (string $f): bool => is_file($this->postersDir . '/movies/' . $f),
        );
        self::assertCount(1, $files);
    }

    public function testManualProgressCountsSelectedPostersAcrossLibrariesAndKeepsLockErrorsSeparate(): void
    {
        foreach (['tv-shows', 'tv-seasons', 'collections'] as $dir) {
            mkdir($this->postersDir . '/' . $dir);
        }
        $film = new PlexItem('10', PlexMediaType::Movie, 'Film', 2025, '/film', 'Films');
        $show = new PlexItem('20', PlexMediaType::Show, 'Show', 2024, '/show', 'Shows');
        $special = new PlexItem('21', PlexMediaType::Season, 'Specials', 2024, '/special', 'Shows', 'Show', seasonNumber: 0);
        $season = new PlexItem('22', PlexMediaType::Season, 'Season 1', 2024, '/one', 'Shows', 'Show', seasonNumber: 1);
        $collection = new PlexItem('30', PlexMediaType::Collection, 'Set', null, '/set', 'Films');
        $fake = new FakePlexClient(
            [new PlexLibrary('1', 'Films', 'movie'), new PlexLibrary('2', 'Shows', 'show')],
            ['1' => [$film], '2' => [$show]],
            ['20' => [$special, $season]],
            ['1' => [$collection]],
            failingKeys: ['22'],
            membersByCollection: ['30' => [$film]],
        );
        $writer = new FakePlexPosterWriter();
        $writer->refuse = ['30'];
        $app = $this->makeSignedInApp(
            ['POSTERS_DIR' => $this->postersDir, 'DATA_DIR' => $this->dataDir],
            [PlexClient::class => static fn (): PlexClient => $fake, PlexPosterWriter::class => static fn (): PlexPosterWriter => $writer],
        );
        $this->postForm($app, '/plex/import', ['sections' => ['1'], 'types' => ['movie']]);
        $this->postForm($app, '/plex/import', [
            'sections' => ['1', '2'], 'types' => ['movie', 'show', 'season', 'collection'], 'lock' => 'lock',
        ]);
        $status = json_decode((string) $this->get($app, '/plex/import/status')->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($status);
        self::assertSame(1, $status['skipped']);
        self::assertSame(1, $status['failed']);
        $progress = $status['progress'];
        self::assertIsArray($progress);
        self::assertSame(5, $progress['total']);
        self::assertSame(5, $progress['processed']);
        self::assertSame(3, $progress['imported']);
        self::assertSame(3, $progress['locked']);
        self::assertSame(1, $progress['lockFailed']);
        self::assertSame('', $progress['title']);
        self::assertSame([
            'movie' => ['total' => 1, 'imported' => 0, 'failed' => 0, 'skipped' => 1],
            'collection' => ['total' => 1, 'imported' => 1, 'failed' => 0, 'skipped' => 0],
            'show' => ['total' => 1, 'imported' => 1, 'failed' => 0, 'skipped' => 0],
            'season' => ['total' => 2, 'imported' => 1, 'failed' => 1, 'skipped' => 0],
        ], $progress['categories']);
    }

    public function testLiveReportAndPartialCountsSurviveCancellation(): void
    {
        $app = $this->makeSignedInApp(['POSTERS_DIR' => $this->postersDir, 'DATA_DIR' => $this->dataDir]);
        $container = $app->getContainer();
        self::assertNotNull($container);
        $run = $container->get(ImportRun::class);
        self::assertInstanceOf(ImportRun::class, $run);
        self::assertTrue($run->start(false));
        $id = $run->status()['id'];
        $result = new ImportResult($run);
        $first = new PlexItem('1', PlexMediaType::Movie, 'Missing', null, null, 'Films');
        $second = new PlexItem('2', PlexMediaType::Show, 'Next', null, '/private-url', 'TV');
        $run->found($first);
        $run->found($second);
        $run->beginProcessing();
        $run->checking('Films', 'Saga', 1, 4);
        $checking = $run->status()['progress'];
        self::assertNotNull($checking);
        self::assertSame('collections', $checking['phase']);
        self::assertSame(4, $checking['collections']);
        self::assertSame(0, $checking['processed']);
        $run->processing($first);
        $result->recordFailed($first, 'No poster');
        $run->processed($first, $result);
        $run->processing($second);
        $active = $run->status()['progress'];
        self::assertNotNull($active);
        self::assertSame(2, $active['position']);
        self::assertSame(1, $active['processed']);
        self::assertSame('Next', $active['title']);
        self::assertStringNotContainsString('/private-url', (string) $this->get($app, '/plex/import/status')->getBody());
        $path = '/plex/import/details?kind=failed&id=' . $id;
        self::assertStringContainsString('Missing', (string) $this->get($app, $path)->getBody());
        $run->cancelled();
        $cancelled = $run->status();
        self::assertSame('cancelled', $cancelled['state']);
        self::assertSame(1, $cancelled['failed']);
        self::assertNotNull($cancelled['progress']);
        self::assertSame(1, $cancelled['progress']['processed']);
        self::assertSame(2, $cancelled['progress']['total']);
        self::assertStringContainsString('Missing', (string) $this->get($app, $path)->getBody());
    }

    public function testControlsRequireTheCurrentManualRunAndCancellationDoesNotCountAsFailure(): void
    {
        $app = $this->makeSignedInApp(['POSTERS_DIR' => $this->postersDir, 'DATA_DIR' => $this->dataDir]);
        $container = $app->getContainer();
        self::assertNotNull($container);
        $run = $container->get(ImportRun::class);
        self::assertInstanceOf(ImportRun::class, $run);
        self::assertTrue($run->start(false));
        $id = $run->status()['id'];
        $path = '/plex/import/control';
        $pause = ['id' => $id, 'action' => 'pause'];
        self::assertSame(403, $this->postFormWithoutToken($app, $path, $pause)->getStatusCode());
        self::assertSame(409, $this->postForm($app, $path, ['id' => $id, 'action' => 'resume'])->getStatusCode());
        self::assertSame(202, $this->postForm($app, $path, $pause)->getStatusCode());
        self::assertSame('pause', $run->status()['pending']);
        self::assertSame(202, $this->postForm($app, $path, ['id' => $id, 'action' => 'cancel'])->getStatusCode());
        self::assertSame('cancel', $run->status()['pending']);
        self::assertFalse($run->control($id, 'pause'));
        try {
            $run->discover('Films');
            self::fail('Cancellation should stop discovery.');
        } catch (ImportCancelled) {
            $run->cancelled();
        }
        self::assertSame('cancelled', $run->status()['state']);
        self::assertSame(0, $run->status()['failed']);
        self::assertSame(409, $this->postForm($app, $path, $pause)->getStatusCode());
        self::assertTrue($run->start(false));
        self::assertSame(409, $this->postForm($app, $path, $pause)->getStatusCode());
        $run->finish('Done');
        self::assertTrue($run->start(true));
        self::assertFalse($run->control($run->status()['id'], 'cancel'));
        self::assertNull($run->status()['progress']);
        $run->finish('Done');
    }

    public function testImportDetailsSeparateFailuresFromUnchangedPostersAndExpireOnNextRun(): void
    {
        $library = new PlexLibrary('1', 'Films', 'movie');
        $movies = [];
        for ($i = 1; $i <= 27; ++$i) {
            $movies[] = new PlexItem((string) $i, PlexMediaType::Movie, 'Film ' . $i, 2001, '/p/' . $i, 'Films');
        }
        $fake = new FakePlexClient([$library], ['1' => $movies], failingKeys: ['27']);
        $app = $this->makeSignedInApp(
            ['POSTERS_DIR' => $this->postersDir, 'DATA_DIR' => $this->dataDir, 'UI_LANGUAGE' => 'fr'],
            [PlexClient::class => static fn (): PlexClient => $fake],
        );
        $form = ['sections' => ['1'], 'types' => ['movie']];
        $this->postForm($app, '/plex/import', $form);
        $this->postForm($app, '/plex/import', $form);
        $summary = (string) $this->get($app, '/plex/import/status')->getBody();
        self::assertStringNotContainsString('Film 27', $summary);
        $status = json_decode($summary, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($status);
        self::assertSame(1, $status['failed']);
        self::assertSame(26, $status['skipped']);
        self::assertIsString($status['id']);
        $path = '/plex/import/details?id=' . $status['id'] . '&kind=';
        $failed = $this->get($app, $path . 'failed');
        self::assertSame('no-store', $failed->getHeaderLine('Cache-Control'));
        $report = json_decode((string) $failed->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertIsArray($report['items']);
        self::assertCount(1, $report['items']);
        self::assertSame([
            'title' => 'Film 27', 'year' => '2001', 'library' => 'Films', 'key' => '27', 'type' => 'Film',
            'reason' => 'La requête vers Plex a échoué. Vérifiez la connexion et réessayez.',
        ], $report['items'][0]);
        $second = (string) $this->get($app, $path . 'skipped&page=2')->getBody();
        self::assertStringContainsString('Film 26', $second);
        self::assertStringNotContainsString('Film 25', $second);
        self::assertStringNotContainsString('Film 27', $second);
        self::assertSame(404, $this->get($app, $path . 'other')->getStatusCode());
        $html = (string) $this->get($app, '/plex')->getBody();
        self::assertStringContainsString('Voir les échecs', $html);
        self::assertStringContainsString('Voir les affiches inchangées', $html);
        $this->postForm($app, '/plex/import', $form);
        self::assertSame(404, $this->get($app, $path . 'failed')->getStatusCode());
    }

    public function testPlexPosterErrorsAreActionableAndDoNotExposeRequestDetails(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '<MediaContainer><Directory key="2" type="show" title="TV"/></MediaContainer>'),
            new Response(200, [], '<MediaContainer><Directory ratingKey="1" title="Missing"/>'
                . '<Directory ratingKey="2" title="Removed" thumb="/private"/>'
                . '<Directory ratingKey="3" title="Invalid" thumb="/bad"/>'
                . '<Directory ratingKey="4" title="Working" thumb="/good"/></MediaContainer>'),
            new Response(404, [], 'private response'),
            new Response(200, [], 'unexpected HTML'),
            new Response(200, [], $this->pngBytes(3, 5)),
        ]);
        $app = $this->makeSignedInApp(
            ['POSTERS_DIR' => $this->postersDir, 'DATA_DIR' => $this->dataDir],
            [ClientInterface::class => new Client(['handler' => HandlerStack::create($mock)])],
        );
        $this->postForm($app, '/plex/import', ['sections' => ['2'], 'types' => ['show']]);
        $status = json_decode((string) $this->get($app, '/plex/import/status')->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($status);
        self::assertSame(3, $status['failed']);
        self::assertIsString($status['id']);
        $report = (string) $this->get($app, '/plex/import/details?kind=failed&id=' . $status['id'])->getBody();
        self::assertStringContainsString('no poster', $report);
        self::assertStringContainsString('HTTP 404', $report);
        self::assertStringContainsString('unreadable image', $report);
        self::assertStringNotContainsString('private', $report);
        self::assertStringNotContainsString('Working', $report);
        $gallery = $this->get($app, '/library/all');
        self::assertSame(200, $gallery->getStatusCode());
        self::assertStringContainsString('Working', (string) $gallery->getBody());
    }

    /**
     * Run one import of a single film through the real app, with the given
     * `lock` field (or none), and return what was written to Plex.
     */
    private function importWithLockField(?string $lock): FakePlexPosterWriter
    {
        $library = new PlexLibrary('1', 'Movies', 'movie');
        $movie = new PlexItem('10', PlexMediaType::Movie, 'Solaris', 1972, '/t/10', 'Movies');
        $fake = new FakePlexClient([$library], ['1' => [$movie]]);
        $writer = new FakePlexPosterWriter();

        // Only the writer is replaced: the import service itself comes from the
        // container, so this also proves autowiring hands it a writer.
        $app = $this->makeSignedInApp(
            ['POSTERS_DIR' => $this->postersDir, 'DATA_DIR' => $this->dataDir],
            [
                PlexClient::class => static fn (): PlexClient => $fake,
                PlexPosterWriter::class => static fn (): PlexPosterWriter => $writer,
            ],
        );

        $fields = [
            'sections' => ['1'],
            'types' => ['movie'],
            CsrfMiddleware::FIELD => $this->csrfToken($app),
        ];
        if ($lock !== null) {
            $fields['lock'] = $lock;
        }

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/plex/import')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        $request->getBody()->write(http_build_query($fields));
        $request->getBody()->rewind();

        self::assertSame(302, $app->handle($request)->getStatusCode());

        return $writer;
    }

    public function testLockChoiceLocksTheImportedItems(): void
    {
        $writer = $this->importWithLockField('lock');

        self::assertSame(['10'], $writer->locked);
        self::assertSame([], $writer->unlocked);
    }

    public function testUnlockChoiceUnlocksTheImportedItems(): void
    {
        $writer = $this->importWithLockField('unlock');

        self::assertSame(['10'], $writer->unlocked);
        self::assertSame([], $writer->locked);
    }

    public function testLeaveAsIsWritesNothingToPlex(): void
    {
        $writer = $this->importWithLockField('leave');

        self::assertSame([], $writer->locked);
        self::assertSame([], $writer->unlocked);
    }

    public function testMissingLockFieldWritesNothingToPlex(): void
    {
        $writer = $this->importWithLockField(null);

        self::assertSame([], $writer->locked);
        self::assertSame([], $writer->unlocked);
    }

    public function testUnrecognisedLockValueWritesNothingToPlex(): void
    {
        $writer = $this->importWithLockField('lock-everything');

        self::assertSame([], $writer->locked);
        self::assertSame([], $writer->unlocked);
    }

    /**
     * Autowiring skips optional constructor parameters, so the import ran for a
     * long time with no logger at all and its warnings went nowhere. The writer
     * is pinned by the lock tests above; this pins the logger.
     */
    public function testContainerGivesTheImportALogger(): void
    {
        $container = $this->makeSignedInApp(
            ['POSTERS_DIR' => $this->postersDir, 'DATA_DIR' => $this->dataDir],
        )->getContainer();
        self::assertNotNull($container);

        $service = $container->get(ImportService::class);
        self::assertInstanceOf(ImportService::class, $service);
        $logger = (new ReflectionProperty(ImportService::class, 'logger'))->getValue($service);

        self::assertInstanceOf(LoggerInterface::class, $logger);
    }
}
