<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Auth\SessionAuthenticator;

use function App\buildContainer;

use App\Config\PlexConfig;
use App\Config\ServerProfile;

use function App\createApp;

use App\Database\Database;
use App\Database\PlexItemRecord;
use App\Database\PlexItemRepository;
use App\Database\PlexServerRepository;

use function App\handleRequest;

use App\Plex\Connection\PlexConnectionStore;
use App\Plex\Import\AutoImportService;
use App\Plex\Import\ImportRun;
use App\Plex\PlexArtworkReader;
use App\Plex\PlexBackgroundWriter;
use App\Plex\PlexException;
use App\Plex\PlexPosterWriter;
use App\Poster\Edit\CopyDestination;
use App\Settings\SettingsStore;
use App\Tests\AppTestCase;
use App\Tests\Support\FakePlexPosterWriter;
use App\Tests\Support\MakesImages;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\TestWith;
use Slim\Psr7\Factory\ServerRequestFactory;

final class DualServerTest extends AppTestCase
{
    use MakesImages;

    private string $dir;
    private PlexItemRepository $other;
    private const COPY = '/library/movies/copy';
    private const FORM = ['filename' => 'First.png'];

    protected function setUp(): void
    {
        $this->dir = $this->makeTempDir();
        $this->makeConnectedApp([
            'DATA_DIR' => $this->dir,
            'SESSION_DIR' => $this->dir . '/sessions',
            'POSTERS_DIR' => $this->dir . '/images',
            'PLEX_SERVER_URL_2' => 'http://second:32400',
            'PLEX_LOGIN_REQUIRED' => 'FALSE',
        ]);
        handleRequest((new ServerRequestFactory())->createServerRequest('GET', '/'));
        $second = $this->dir . '/server-2';
        (new PlexConnectionStore($second))->storeToken('other-owner');
        mkdir($this->dir . '/images/movies', 0o775, true);
        mkdir($this->dir . '/images/server-2/movies', 0o775, true);
        file_put_contents($this->dir . '/images/movies/First.png', $this->pngBytes(3, 5));
        file_put_contents($this->dir . '/images/server-2/movies/Second.png', $this->pngBytes(2, 4));
        (new PlexServerRepository(new Database($this->dir . '/marquee.sqlite')))->remember('Home');
        (new PlexServerRepository(new Database($second . '/marquee.sqlite')))->remember('Family');
        $first = new PlexItemRepository(new Database($this->dir . '/marquee.sqlite'));
        $this->other = new PlexItemRepository(new Database($second . '/marquee.sqlite'));
        $first->upsert(new PlexItemRecord('7', 'movie', 'movies', 'One', 'Solaris', 'First.png', 1, tmdbId: '593'));
        $this->other->upsert(new PlexItemRecord('9', 'movie', 'movies', 'Two', 'Solaris', 'Second.png', 1, tmdbId: '593'));
    }

    protected function tearDown(): void
    {
        putenv('PLEX_SERVER_URL_2');
        putenv('PLEX_LOGIN_REQUIRED');
        putenv('SESSION_DIR');
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $_SESSION = [];
        $this->removeDir($this->dir);
    }

    public function testSecondScheduleWorksDuringFirstImportAndUsesOnlyItsOwnSelection(): void
    {
        $primary = ServerProfile::primary();
        $first = buildContainer(server: $primary)->get(ImportRun::class);
        self::assertInstanceOf(ImportRun::class, $first);
        self::assertTrue($first->start(false));
        $another = buildContainer(server: $primary)->get(ImportRun::class);
        self::assertInstanceOf(ImportRun::class, $another);
        self::assertFalse($another->start(true));
        $second = buildContainer(server: $primary->other())->get(ImportRun::class);
        self::assertInstanceOf(ImportRun::class, $second);
        self::assertTrue($second->start(false));
        self::assertFalse($second->control($first->status()['id'], 'cancel'));
        self::assertTrue($another->control($first->status()['id'], 'pause'));
        self::assertSame('', $second->status()['pending']);
        $second->finish('Done');

        $settings = buildContainer(server: $primary->other())->get(SettingsStore::class);
        self::assertInstanceOf(SettingsStore::class, $settings);
        $settings->setMany([
            'auto_import_enabled' => true, 'auto_import_hour' => 19,
            'auto_import_movies' => false, 'auto_import_shows' => true,
            'excluded_libraries' => ['Hidden'],
        ]);
        $libraries = '<MediaContainer><Directory type="movie" key="1" title="Films"/>'
            . '<Directory type="show" key="2" title="Shows"/><Directory type="show" key="3" title="Hidden"/></MediaContainer>';
        $mock = new MockHandler([
            new Response(200, [], $libraries),
            new Response(200, [], '<MediaContainer><Directory ratingKey="23" title="Series" thumb="/cover"/></MediaContainer>'),
            new Response(200, [], $this->pngBytes(3, 5)),
        ]);
        $http = new Client(['handler' => HandlerStack::create($mock)]);
        $container = buildContainer([ClientInterface::class => $http], $primary->other());
        $auto = $container->get(AutoImportService::class);
        $run = $container->get(ImportRun::class);
        self::assertInstanceOf(AutoImportService::class, $auto);
        self::assertInstanceOf(ImportRun::class, $run);
        self::assertNull($auto->run(new DateTimeImmutable('2026-07-14 19:00 Europe/Paris'), $run));
        $time = new DateTimeImmutable('2026-07-14 21:00 Europe/Paris');
        self::assertSame(1, $auto->run($time, $run)?->imported(), $auto->skipReason());
        self::assertNull($auto->run($time, $run));
        self::assertSame('Shows', $this->other->findByRatingKey('23')?->libraryTitle);
        $request = $mock->getLastRequest();
        self::assertNotNull($request);
        self::assertSame('second', $request->getUri()->getHost());
        self::assertSame('other-owner', $request->getHeaderLine('X-Plex-Token'));
        self::assertSame('running', $another->status()['state']);
        self::assertSame('complete', $run->status()['state']);
        self::assertTrue($run->status()['scheduled']);
        $first->finish('Done');
        self::assertTrue($another->start(true));
        $another->finish('Done');
    }

    public function testInterruptedImportDoesNotBlockTheNextOne(): void
    {
        $run = buildContainer()->get(ImportRun::class);
        self::assertInstanceOf(ImportRun::class, $run);
        self::assertTrue($run->start(false));
        unset($run);
        gc_collect_cycles();
        $next = buildContainer()->get(ImportRun::class);
        self::assertInstanceOf(ImportRun::class, $next);
        self::assertSame('failed', $next->status()['state']);
        self::assertTrue($next->start(false));
        $next->finish('Done');
        self::assertSame('complete', $next->status()['state']);
    }

    public function testScheduledFailuresAreVisibleOnlyOnTheImportingServer(): void
    {
        $profile = ServerProfile::primary()->other();
        $mock = new MockHandler([
            new Response(200, [], '<MediaContainer><Directory key="2" type="show" title="TV"/></MediaContainer>'),
            new Response(200, [], '<MediaContainer><Directory ratingKey="35" title="Series on server two"/></MediaContainer>'),
        ]);
        $container = buildContainer([ClientInterface::class => new Client(['handler' => HandlerStack::create($mock)])], $profile);
        $settings = $container->get(SettingsStore::class);
        self::assertInstanceOf(SettingsStore::class, $settings);
        $settings->setMany(['auto_import_enabled' => true, 'auto_import_shows' => true, 'auto_import_hour' => 10]);
        $auto = $container->get(AutoImportService::class);
        $run = $container->get(ImportRun::class);
        self::assertInstanceOf(AutoImportService::class, $auto);
        self::assertInstanceOf(ImportRun::class, $run);
        self::assertSame(1, $auto->run(new DateTimeImmutable('2026-07-14 10:00 UTC'), $run)?->failed());
        $status = $run->status();
        self::assertTrue($status['scheduled']);
        $path = '/plex/import/details?kind=failed&id=' . $status['id'];
        $factory = new ServerRequestFactory();
        self::assertSame(404, handleRequest($factory->createServerRequest('GET', $path))->getStatusCode());
        $report = handleRequest($factory->createServerRequest('GET', '/server-2' . $path));
        self::assertSame(200, $report->getStatusCode());
        self::assertStringContainsString('Series on server two', (string) $report->getBody());
    }

    public function testUpdateCheckSeesBothProfilesAndNeverRecreatesAMissingIndex(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/check-storage.php') . ' 2>&1';
        exec($command, $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        self::assertStringNotContainsString('other-owner', implode("\n", $output));
        self::assertCount(2, $output);
        unset($this->other);
        $database = $this->dir . '/server-2/marquee.sqlite';
        rename($database, $database . '.saved');
        exec($command, $failure, $status);
        self::assertSame(1, $status);
        self::assertStringContainsString('indexed posters unavailable', implode("\n", $failure));
        self::assertFileDoesNotExist($database);
        self::assertFileExists($this->dir . '/marquee.sqlite');
    }

    public function testSecondServerHasIndependentRoutesAndOwner(): void
    {
        $factory = new ServerRequestFactory();
        $root = $factory->createServerRequest('GET', '/server-2/');
        self::assertSame('/server-2/library/all', handleRequest($root)->getHeaderLine('Location'));
        $page = handleRequest($factory->createServerRequest('GET', '/server-2/library/all'));
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        self::assertStringContainsString('src="/server-2/posters/movies/Second.png', $html);
        self::assertStringContainsString('action="/server-2/library/movies/send-to-plex"', $html);
        self::assertStringContainsString('href="/server-2/settings"', $html);
        self::assertStringContainsString('class="server-link" href="/"', $html);
        self::assertStringContainsString('class="server-link__name">Home</span>', $html);
        self::assertStringContainsString('class="server-link__name">Family</span>', $html);
        self::assertMatchesRegularExpression('~class="server-link" href="/server-2/connect"\s+aria-current="true"~', $html);
        self::assertStringContainsString('class="modal modal--copy"', $html);
        self::assertStringContainsString('aria-controls="server-menu-1"', $html);
        self::assertStringContainsString('aria-controls="server-menu-2"', $html);
        self::assertStringContainsString('class="btn nav-item" href="/connect"', $html);
        self::assertStringContainsString('class="btn nav-item" href="/server-2/connect"', $html);
        self::assertStringNotContainsString('First.png', $html);
        self::assertStringNotContainsString('other-owner', $html);
        $config = buildContainer(server: ServerProfile::primary()->other())->get(PlexConfig::class);
        self::assertInstanceOf(PlexConfig::class, $config);
        self::assertSame('http://second:32400', $config->serverUrl);
        self::assertSame('other-owner', $config->token);
        putenv('PLEX_SERVER_URL_2');
        self::assertSame(404, handleRequest($root)->getStatusCode());
    }

    public function testBrandingFollowsTheServerEvenBeforeSigningIn(): void
    {
        $logo = $this->pngBytes(64, 64);
        $settings = new SettingsStore($this->dir . '/server-2');
        $settings->setMany(['theme_accent' => '#00ccff', 'theme_logo' => base64_encode($logo)]);
        putenv('PLEX_LOGIN_REQUIRED=TRUE');
        $factory = new ServerRequestFactory();
        $url = $settings->appearance()->icon('/server-2');
        $login = (string) handleRequest($factory->createServerRequest('GET', '/server-2/login'))->getBody();
        self::assertStringContainsString('--accent: #00ccff;', $login);
        self::assertStringContainsString('rel="icon" href="' . $url . '"', $login);
        self::assertSame($logo, (string) handleRequest($factory->createServerRequest('GET', $url))->getBody());
        $first = (string) handleRequest($factory->createServerRequest('GET', '/login'))->getBody();
        self::assertStringContainsString('/assets/favicon.svg', $first);
        self::assertStringNotContainsString($url, $first);
    }

    public function testDuplicateNamesStayDistinctInTheSelectorAndTab(): void
    {
        (new PlexServerRepository(new Database($this->dir . '/server-2/marquee.sqlite')))->remember('Home');
        $page = handleRequest((new ServerRequestFactory())->createServerRequest('GET', '/library/all'));
        $html = (string) $page->getBody();
        self::assertStringContainsString('<title>Home (1) · ', $html);
        self::assertStringContainsString('class="server-link__name">Home (1)</span>', $html);
        self::assertStringContainsString('class="server-link__name">Home (2)</span>', $html);
    }

    public function testOwnersMustSignInSeparatelyForCopyAndLogoutIsScoped(): void
    {
        putenv('PLEX_LOGIN_REQUIRED=TRUE');
        $app = createApp(buildContainer());
        $this->signIn($app);
        $root = (new ServerRequestFactory())->createServerRequest('GET', '/server-2/');
        self::assertSame('/server-2/login', handleRequest($root)->getHeaderLine('Location'));
        self::assertStringContainsString('"unavailable"', (string) $this->postForm($app, self::COPY, self::FORM)->getBody());
        $other = buildContainer(server: ServerProfile::primary()->other())->get(SessionAuthenticator::class);
        self::assertInstanceOf(SessionAuthenticator::class, $other);
        $login = handleRequest((new ServerRequestFactory())->createServerRequest('GET', '/server-2/login'));
        self::assertStringNotContainsString('>Family</span>', (string) $login->getBody());
        $other->establish();
        self::assertStringContainsString('"offer"', (string) $this->postForm($app, self::COPY, self::FORM)->getBody());
        $other->logout();
        self::assertStringContainsString('"unavailable"', (string) $this->postForm($app, self::COPY, self::FORM)->getBody());
    }

    #[TestWith(['confirm'])]
    #[TestWith(['wrong'])]
    #[TestWith(['stale'])]
    #[TestWith(['changed-source'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['plex-failure'])]
    public function testCopyRequiresFreshSingleUseConsent(string $scenario): void
    {
        $writer = new FakePlexPosterWriter();
        $target = buildContainer([PlexPosterWriter::class => $writer], ServerProfile::primary()->other());
        $app = createApp(buildContainer(['copy.target' => $target->get(CopyDestination::class)]));
        $file = $this->dir . '/images/server-2/movies/Second.png';
        self::assertSame(403, $this->postFormWithoutToken($app, self::COPY, self::FORM)->getStatusCode());
        $offer = json_decode((string) $this->postForm($app, self::COPY, self::FORM)->getBody(), true);
        self::assertIsArray($offer);
        self::assertSame('offer', $offer['status']);
        self::assertSame('Home', $offer['source']);
        self::assertSame('Family', $offer['destination']);
        self::assertSame('Solaris', $offer['title']);
        self::assertSame('Two', $offer['library']);
        self::assertIsString($offer['poster']);
        self::assertStringStartsWith('/posters/movies/First.png?v=', $offer['poster']);
        self::assertIsString($offer['confirmation']);
        self::assertSame([], $writer->uploaded);
        self::assertSame($this->pngBytes(2, 4), file_get_contents($file));
        if ($scenario === 'stale') {
            file_put_contents($file, $this->pngBytes(4, 4));
        } elseif ($scenario === 'changed-source') {
            file_put_contents($this->dir . '/images/movies/First.png', $this->pngBytes(8, 8));
        } elseif ($scenario === 'duplicate') {
            $this->other->upsert(new PlexItemRecord('11', 'movie', 'movies', 'Three', 'Solaris', 'Third.png', 1, tmdbId: '593'));
        } elseif ($scenario === 'plex-failure') {
            $writer->refuse = ['9'];
        }
        $form = self::FORM + ['confirmation' => $scenario === 'wrong' ? 'invalid' : $offer['confirmation']];
        $reply = (string) $this->postForm($app, self::COPY, $form)->getBody();
        $this->postForm($app, self::COPY, $form);
        if ($scenario === 'confirm' || $scenario === 'plex-failure') {
            self::assertStringContainsString($scenario === 'confirm' ? '"copied"' : '"not_sent"', $reply);
            self::assertSame(['9'], $writer->uploaded);
            self::assertSame($this->pngBytes(3, 5), file_get_contents($file));
        } else {
            self::assertSame([], $writer->uploaded);
            self::assertSame($scenario === 'stale' ? $this->pngBytes(4, 4) : $this->pngBytes(2, 4), file_get_contents($file));
        }
    }

    public function testSeasonUsesBothShowIdAndSeasonNumber(): void
    {
        $season = static fn (int $number): PlexItemRecord => new PlexItemRecord(
            (string) $number,
            'season',
            'tv-seasons',
            'TV',
            'Season',
            $number . '.png',
            1,
            seasonNumber: $number,
            tmdbId: '42',
        );
        $this->other->upsert($season(1));
        self::assertNull($this->other->counterpart($season(0)));
        $this->other->upsert($season(0));
        self::assertSame('0', $this->other->counterpart($season(0))?->ratingKey);
    }

    #[TestWith(['movie', 'both'])]
    #[TestWith(['movie', 'local'])]
    #[TestWith(['special', 'both'])]
    #[TestWith(['episode', 'both'])]
    #[TestWith(['episode', 'ambiguous'])]
    #[TestWith(['episode', 'local'])]
    #[TestWith(['episode', 'sourceFailure'])]
    #[TestWith(['episode', 'targetFailure'])]
    #[TestWith(['episode', 'lockFailure'])]
    #[TestWith(['episode', 'stale'])]
    public function testArtworkCopyChecksBothServersAndSharesOnlyConfirmedBytes(string $kind, string $choice): void
    {
        $episode = $kind !== 'movie';
        $first = $this->createMock(PlexBackgroundWriter::class);
        $second = $this->createMock(PlexBackgroundWriter::class);
        $firstThumbs = $this->createMock(PlexPosterWriter::class);
        $secondThumbs = $this->createMock(PlexPosterWriter::class);
        $sourceReader = $this->createMock(PlexArtworkReader::class);
        $otherReader = $this->createMock(PlexArtworkReader::class);
        $args = self::FORM;
        $endpoint = '/library/movies/change/background';
        $repo = new PlexItemRepository(new Database($this->dir . '/marquee.sqlite'));
        if ($kind === 'special') {
            $repo->upsert(new PlexItemRecord('41', 'season', 'tv-seasons', 'Shows', 'Specials', 'Test.png', 1, seasonNumber: 0, tmdbId: '23', parentTitle: 'Test'));
            $this->other->upsert(new PlexItemRecord('42', 'season', 'tv-seasons', 'Series', 'Specials', 'Other.png', 1, seasonNumber: 0, tmdbId: '23', parentTitle: 'Test'));
            $args = ['filename' => 'Test.png', 'episode' => '51', 'art' => 'thumbnail'];
            $endpoint = '/library/tv-seasons/change/background';
            $sourceReader->method('episodes')->with('41')->willReturn([['key' => '51', 'title' => 'Bonus', 'number' => 1]]);
            $otherReader->method('episodes')->with('42')->willReturn([['key' => '61', 'title' => 'Bonus', 'number' => 1]]);
        } elseif ($episode) {
            $repo->upsert(new PlexItemRecord('41', 'show', 'tv-shows', 'Shows', 'Test', 'Test.png', 1, tmdbId: '23'));
            $this->other->upsert(new PlexItemRecord('42', 'show', 'tv-shows', 'Series', 'Test', 'Other.png', 1, tmdbId: '23'));
            $args = ['filename' => 'Test.png', 'episode' => '51', 'art' => 'thumbnail'];
            $endpoint = '/library/tv-shows/change/background';
            $sourceReader->method('showEpisodes')->with('41')->willReturn([
                ['key' => '51', 'title' => 'Pilot', 'number' => 1, 'season' => 2],
            ]);
            $otherReader->method('showEpisodes')->with('42')->willReturn([
                ['key' => '60', 'title' => 'Unrelated', 'number' => 1, 'season' => $choice === 'ambiguous' ? 2 : 1],
                ['key' => '61', 'title' => 'Pilot', 'number' => 1, 'season' => 2],
            ]);
        }
        $bytes = $this->pngBytes(16, 9);
        $http = $this->createMock(ClientInterface::class);
        $write = !in_array($choice, ['ambiguous', 'stale'], true);
        $copy = in_array($choice, ['both', 'targetFailure', 'lockFailure'], true);
        $http->expects($write ? self::once() : self::never())->method('request')->willReturn(new Response(200, [], $bytes));
        $first->expects(!$episode ? self::once() : self::never())->method('uploadBackground')->with('7', $bytes);
        $first->expects(!$episode ? self::once() : self::never())->method('lockBackground')->with('7');
        $second->expects(!$episode && $copy ? self::once() : self::never())->method('uploadBackground')->with('9', $bytes);
        $second->expects(!$episode && $copy ? self::once() : self::never())->method('lockBackground')->with('9');
        $sourceUpload = $firstThumbs->expects($episode && $write ? self::once() : self::never())->method('uploadPoster')->with('51', $bytes);
        $firstThumbs->expects($episode && $write && $choice !== 'sourceFailure' ? self::once() : self::never())->method('lockPoster')->with('51');
        $targetUpload = $secondThumbs->expects($episode && $copy ? self::once() : self::never())->method('uploadPoster')->with('61', $bytes);
        $targetLock = $secondThumbs->expects($episode && $copy && $choice !== 'targetFailure' ? self::once() : self::never())->method('lockPoster')->with('61');
        if ($choice === 'sourceFailure') {
            $sourceUpload->willThrowException(PlexException::connectionFailed());
        } elseif ($choice === 'targetFailure') {
            $targetUpload->willThrowException(PlexException::connectionFailed());
        } elseif ($choice === 'lockFailure') {
            $targetLock->willThrowException(PlexException::connectionFailed());
        }
        $target = buildContainer([
            PlexBackgroundWriter::class => $second, PlexPosterWriter::class => $secondThumbs, PlexArtworkReader::class => $otherReader,
        ], ServerProfile::primary()->other());
        $app = createApp(buildContainer([
            'copy.target' => $target->get(CopyDestination::class),
            PlexBackgroundWriter::class => $first, PlexPosterWriter::class => $firstThumbs, PlexArtworkReader::class => $sourceReader,
            ClientInterface::class => $http,
        ]));
        $offer = json_decode((string) $this->postForm($app, $endpoint, $args + ['offer' => '1'])->getBody(), true);
        self::assertIsArray($offer);
        if ($choice === 'ambiguous') {
            self::assertSame('unmatched', $offer['status']);

            return;
        }
        self::assertSame('offer', $offer['status']);
        self::assertIsString($offer['confirmation']);
        if ($kind === 'special') {
            self::assertSame('Test · S0E1 · Bonus', $offer['title']);
        }
        $args['url'] = 'https://93.184.216.34/art.png';
        if ($choice !== 'local') {
            $args['confirmation'] = $offer['confirmation'];
        }
        if ($choice === 'stale') {
            unset($args['episode'], $args['art']);
        }
        $reply = (string) $this->postForm($app, $endpoint, $args)->getBody();
        self::assertStringContainsString(in_array($choice, ['sourceFailure', 'stale'], true) ? '"failed"' : '"changed"', $reply);
        if ($episode && $copy) {
            self::assertStringContainsString(match ($choice) {
                'targetFailure' => 'The second server could not apply the thumbnail.',
                'lockFailure' => 'Thumbnail copied but not locked on the second server.',
                default => 'Thumbnail also applied to the second server.',
            }, $reply);
        }
        if ($choice === 'both') {
            self::assertStringContainsString('"failed"', (string) $this->postForm($app, $endpoint, $args)->getBody());
        }
    }
}
