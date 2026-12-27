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
use App\Plex\PlexPosterWriter;
use App\Poster\Edit\CopyDestination;
use App\Tests\AppTestCase;
use App\Tests\Support\FakePlexPosterWriter;
use App\Tests\Support\MakesImages;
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
}
