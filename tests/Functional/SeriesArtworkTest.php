<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Auth\CsrfMiddleware;
use App\Database\Database;
use App\Database\PlexItemRecord;
use App\Database\PlexItemRepository;
use App\Plex\PlexArtworkReader;
use App\Plex\PlexBackgroundWriter;
use App\Plex\PlexClient;
use App\Plex\PlexException;
use App\Plex\PlexMediaType;
use App\Plex\PlexPosterWriter;
use App\Plex\Poster\PlexPosterList;
use App\Poster\Source\PosterCandidate;
use App\Poster\Source\PosterSearchResult;
use App\Poster\Source\PosterSet;
use App\Poster\Source\PosterSetItem;
use App\Poster\Source\PosterSetReference;
use App\Poster\Source\PosterSetResult;
use App\Poster\Source\PosterSetType;
use App\Poster\Source\PosterSource;
use App\Tests\AppTestCase;
use App\Tests\Support\FakePosterSource;
use App\Tests\Support\MakesImages;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\TestWith;
use SimpleXMLElement;
use Slim\Psr7\Factory\ServerRequestFactory;

final class SeriesArtworkTest extends AppTestCase
{
    use MakesImages;

    private const BACKGROUND = '/library/tv-seasons/change/background';
    private const URL = 'https://93.184.216.34/art.png';
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->makeTempDir();
        $repo = new PlexItemRepository(new Database($this->dir . '/marquee.sqlite'));
        foreach (['movies', 'tv-shows', 'tv-seasons'] as $category) {
            mkdir($this->dir . '/' . $category);
        }
        $this->writePng($this->dir . '/movies/movie.png');
        $repo->upsert(new PlexItemRecord('19', 'movie', 'movies', 'Movies', 'Film', 'movie.png', 1));
        $this->writePng($this->dir . '/tv-shows/show.png');
        $this->writePng($this->dir . '/tv-seasons/s0.png');
        $repo->upsert(new PlexItemRecord('20', 'show', 'tv-shows', 'Shows', 'Example', 'show.png', 1, year: 2020, tmdbId: '42', setKeys: ['20']));
        $repo->upsert(new PlexItemRecord('21', 'season', 'tv-seasons', 'Shows', 'Specials', 's0.png', 1, seasonNumber: 0, tmdbId: '42', parentTitle: 'Example', setKeys: ['20']));
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    /** @return array<string, string> */
    private function env(): array
    {
        return ['DATA_DIR' => $this->dir, 'POSTERS_DIR' => $this->dir];
    }

    #[TestWith(['tv-seasons', 's0.png'])]
    #[TestWith(['tv-shows', 'show.png'])]
    public function testSeriesSearchAndReview(string $category, string $file): void
    {
        $ref = new PosterSetReference(55, PosterSetType::Show);
        $cover = new PosterCandidate('https://img/cover.jpg', creator: 'Artist', set: $ref);
        $source = new FakePosterSource(PosterSearchResult::found([
            new PosterCandidate('https://img/single.jpg'),
            $cover,
            new PosterCandidate('https://img/duplicate.jpg', set: $ref),
            new PosterCandidate('https://img/movie.jpg', set: new PosterSetReference(56, PosterSetType::Movie)),
        ]), PosterSetResult::found(new PosterSet('Artist', [
            new PosterSetItem(PlexMediaType::Show, 'Example', $cover, '42'),
            new PosterSetItem(PlexMediaType::Season, 'Example', new PosterCandidate('https://img/specials.jpg'), '42', 0),
        ])));
        $app = $this->makeSignedInApp($this->env(), [PosterSource::class => static fn (): PosterSource => $source]);
        $result = $this->get($app, "/library/{$category}/find-posters?filename={$file}&series=1");
        self::assertSame(PlexMediaType::Show, $source->asked?->mediaType);
        self::assertSame('Example', $source->asked->title);
        self::assertNull($source->asked->seasonNumber);
        self::assertSame('42', $source->asked->tmdbId);
        $json = (string) $result->getBody();
        self::assertStringContainsString('"series":"show.png"', $json);
        self::assertStringContainsString('cover.jpg', $json);
        self::assertStringNotContainsString('single.jpg', $json);
        self::assertStringNotContainsString('duplicate.jpg', $json);
        self::assertStringNotContainsString('movie.jpg', $json);

        $review = $this->get($app, '/library/tv-shows/matching-set?filename=show.png&type=show&id=55&url=' . urlencode($cover->url));
        /** @var array{rows: list<array{filename:string,url:string,selected:bool}>} $data */
        $data = json_decode((string) $review->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['show.png', 's0.png'], array_column($data['rows'], 'filename'));
        self::assertSame([$cover->url, 'https://img/specials.jpg'], array_column($data['rows'], 'url'));
        self::assertSame([true, true], array_column($data['rows'], 'selected'));
    }

    #[TestWith(['movies', 'movie.png', '19', false])]
    #[TestWith(['movies', 'movie.png', '19', true])]
    #[TestWith(['tv-shows', 'show.png', '20', false])]
    #[TestWith(['tv-shows', 'show.png', '20', true])]
    #[TestWith(['tv-seasons', 's0.png', '21', false])]
    #[TestWith(['tv-seasons', 's0.png', '21', true])]
    public function testOnlySelectedBackgroundChanges(string $category, string $filename, string $key, bool $upload): void
    {
        $image = $this->pngBytes(16, 9);
        $http = $this->createMock(ClientInterface::class);
        $http->expects($upload ? self::never() : self::once())->method('request')->willReturn(new Response(200, [], $image));
        $writer = $this->createMock(PlexBackgroundWriter::class);
        $writer->expects(self::once())->method('uploadBackground')->with($key, $image);
        $lock = $writer->expects(self::once())->method('lockBackground')->with($key);
        if ($upload) {
            $lock->willThrowException(PlexException::connectionFailed());
        }
        $app = $this->makeSignedInApp($this->env(), [
            ClientInterface::class => static fn (): ClientInterface => $http,
            PlexBackgroundWriter::class => static fn (): PlexBackgroundWriter => $writer,
        ]);
        $endpoint = "/library/{$category}/change/background";
        $form = ['filename' => $filename, 'ratingKey' => '999', 'url' => self::URL];
        self::assertSame(403, $this->postFormWithoutToken($app, $endpoint, $form)->getStatusCode());
        $request = (new ServerRequestFactory())->createServerRequest('POST', $endpoint)
            ->withParsedBody($form + [CsrfMiddleware::FIELD => $this->csrfToken($app)]);
        if ($upload) {
            $path = $this->dir . '/landscape.png';
            file_put_contents($path, $image);
            $request = $request->withUploadedFiles(['poster' => new UploadedFile($path, strlen($image), UPLOAD_ERR_OK)]);
        }
        $response = $app->handle($request);
        self::assertStringContainsString($upload ? '"unlocked"' : '"changed"', (string) $response->getBody());
        self::assertSame($this->pngBytes(), file_get_contents("{$this->dir}/{$category}/{$filename}"));
    }

    #[TestWith(['show.png', ''])]
    #[TestWith(['s0.png', 'Shows'])]
    #[TestWith(['s0.png', ''])]
    public function testInvalidTargetOrImageNeverWritesToPlex(string $file, string $excluded): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects($file === 's0.png' && $excluded === '' ? self::once() : self::never())
            ->method('request')->willReturn(new Response(200, [], 'invalid'));
        $writer = $this->createMock(PlexBackgroundWriter::class);
        $writer->expects(self::never())->method('uploadBackground');
        $writer->expects(self::never())->method('lockBackground');
        $app = $this->makeSignedInApp($this->env() + ['EXCLUDED_LIBRARIES' => $excluded], [
            ClientInterface::class => static fn (): ClientInterface => $http,
            PlexBackgroundWriter::class => static fn (): PlexBackgroundWriter => $writer,
        ]);
        $response = $this->postForm($app, self::BACKGROUND, ['filename' => $file, 'url' => self::URL]);
        self::assertStringContainsString('"failed"', (string) $response->getBody());
    }

    public function testManualSeriesIncludesShowAndSpecials(): void
    {
        $app = $this->makeSignedInApp($this->env());
        $response = $this->get($app, '/library/tv-seasons/series-items?filename=s0.png');
        /** @var array{rows:list<array{filename:string}>} $data */
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['show.png', 's0.png'], array_column($data['rows'], 'filename'));
    }

    #[TestWith(['thumbnail'])]
    #[TestWith(['background'])]
    public function testEpisodeOnlyAcceptsThumbnailChanges(string $art): void
    {
        $reader = $this->createMock(PlexArtworkReader::class);
        $reader->method('episodes')->with('21')->willReturn([['key' => '34', 'number' => 1, 'title' => 'Pilot']]);
        $thumbs = $this->createMock(PlexPosterWriter::class);
        $backgrounds = $this->createMock(PlexBackgroundWriter::class);
        $image = $this->pngBytes(16, 9);
        $http = $this->createMock(ClientInterface::class);
        $http->expects($art === 'thumbnail' ? self::once() : self::never())->method('request')->willReturn(new Response(200, [], $image));
        $thumbs->expects($art === 'thumbnail' ? self::once() : self::never())->method('uploadPoster')->with('34', $image);
        $thumbs->expects($art === 'thumbnail' ? self::once() : self::never())->method('lockPoster')->with('34');
        $backgrounds->expects(self::never())->method('uploadBackground');
        $backgrounds->expects(self::never())->method('lockBackground');
        $app = $this->makeSignedInApp($this->env(), [
            ClientInterface::class => static fn (): ClientInterface => $http,
            PlexArtworkReader::class => static fn (): PlexArtworkReader => $reader,
            PlexBackgroundWriter::class => static fn (): PlexBackgroundWriter => $backgrounds,
            PlexPosterWriter::class => static fn (): PlexPosterWriter => $thumbs,
        ]);
        $episodes = $this->get($app, '/library/tv-seasons/episodes?filename=s0.png');
        self::assertStringContainsString('Pilot', (string) $episodes->getBody());
        $form = ['filename' => 's0.png', 'url' => self::URL, 'art' => $art];
        $invalid = $this->postForm($app, self::BACKGROUND, $form + ['episode' => '999']);
        self::assertStringContainsString('"status":"failed"', (string) $invalid->getBody());
        if ($art === 'thumbnail') {
            self::assertStringContainsString('"status":"failed"', (string) $this->postForm($app, self::BACKGROUND, $form)->getBody());
        }
        $result = $this->postForm($app, self::BACKGROUND, $form + ['episode' => '34']);
        self::assertStringContainsString($art === 'thumbnail' ? '"status":"changed"' : '"status":"failed"', (string) $result->getBody());
    }

    public function testOnlySignedPlexArtForThisTargetCanBeApplied(): void
    {
        $reader = $this->createMock(PlexArtworkReader::class);
        $reader->method('itemArt')->with('21')->willReturn(PlexPosterList::fromXml(new SimpleXMLElement(
            '<MediaContainer><Photo key="/library/metadata/21/art/2" ratingKey="upload://image"/></MediaContainer>'
        )));
        $image = $this->pngBytes(16, 9);
        $plex = $this->createMock(PlexClient::class);
        $plex->expects(self::once())->method('imageAt')->with('/library/metadata/21/art/2')->willReturn($image);
        $writer = $this->createMock(PlexBackgroundWriter::class);
        $writer->expects(self::once())->method('uploadBackground')->with('21', $image);
        $app = $this->makeSignedInApp($this->env(), [
            PlexArtworkReader::class => static fn (): PlexArtworkReader => $reader,
            PlexBackgroundWriter::class => static fn (): PlexBackgroundWriter => $writer,
            PlexClient::class => static fn (): PlexClient => $plex,
        ]);
        $response = $this->get($app, '/library/tv-seasons/plex-posters?filename=s0.png&art=background');
        /** @var array{uploaded:list<array{ref:string}>} $data */
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $args = ['filename' => 's0.png', 'art' => 'background'];
        $bad = $this->postForm($app, self::BACKGROUND, $args + ['token' => 'bad']);
        self::assertStringContainsString('"status":"failed"', (string) $bad->getBody());
        $ok = $this->postForm($app, self::BACKGROUND, $args + ['token' => $data['uploaded'][0]['ref']]);
        self::assertStringContainsString('"status":"changed"', (string) $ok->getBody());
    }

    public function testOnlineEpisodeSearchUsesTheSeasonAndEpisodeNumbers(): void
    {
        $reader = $this->createMock(PlexArtworkReader::class);
        $reader->method('episodes')->with('21')->willReturn([['key' => '34', 'number' => 1, 'title' => 'Pilot']]);
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('request')
            ->with('GET', 'https://api.themoviedb.org/3/tv/42/season/0/episode/1/images')
            ->willReturn(new Response(200, [], '{"stills":[{"file_path":"/a.jpg"}]}'));
        $app = $this->makeSignedInApp($this->env() + ['TMDB_READ_TOKEN' => 'test'], [
            PlexArtworkReader::class => static fn (): PlexArtworkReader => $reader,
            ClientInterface::class => static fn (): ClientInterface => $http,
        ]);
        $response = $this->get($app, '/library/tv-seasons/find-posters?filename=s0.png&art=thumbnail&episode=34');
        self::assertStringContainsString('https://image.tmdb.org/t/p/original/a.jpg', (string) $response->getBody());
    }
}
