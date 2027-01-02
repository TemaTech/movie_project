<?php

namespace Tests\Feature\BoxOffice;

use App\Console\Commands\FetchGlobalBoxOffice;
use App\Services\BoxOffice\GlobalRankingAssembler;
use App\Services\BoxOffice\HistoryRecorder;
use App\Services\Series\BrandCatalog;
use App\Services\Tmdb\TmdbClient;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class FetchGlobalBoxOfficeTest extends TestCase
{
    private string $historyDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->historyDir = sys_get_temp_dir().'/global-rank-'.bin2hex(random_bytes(4));
        mkdir($this->historyDir.'/observations/global', 0777, true);
        mkdir($this->historyDir.'/observations/japan', 0777, true);
        file_put_contents($this->historyDir.'/registry.json', "{\"movies\":{},\"aliases\":{}}\n");
        config(['box_office.history_path' => $this->historyDir]);
        config(['services.tmdb.api_key' => 'test-api-key']);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->historyDir);
        parent::tearDown();
    }

    public function test_previous_ranking_film_is_restored_when_discover_omits_it(): void
    {
        $this->rememberGlobalFilm(99861, 'アベンジャーズ／エイジ・オブ・ウルトロン', 1_405_403_694, '2015-04-22');
        $this->fakeMovie(99861, 'アベンジャーズ／エイジ・オブ・ウルトロン', 1_405_403_694, 20_000, '2015-04-22');

        $discover = [
            $this->rankingRow(10, '高い作品', 1_000_000_000),
            $this->rankingRow(11, '中くらい', 900_000_000),
            $this->rankingRow(12, '低い作品', 800_000_000),
        ];

        $command = $this->command();
        $merged = $this->invoke($command, 'appendPreviousRankingMovies', $discover, []);
        $ranking = GlobalRankingAssembler::finalize($merged, 3);

        $this->assertSame(99861, $ranking[0]['tmdb_id']);
        $this->assertSame(1, $ranking[0]['rank']);
        $this->assertSame(1_405_403_694, $ranking[0]['box_office']);
        $this->assertSame([99861, 10, 11], array_column($ranking, 'tmdb_id'));
        $this->assertNotContains(12, array_column($ranking, 'tmdb_id'));
    }

    public function test_series_extra_above_the_cutoff_is_promoted_into_the_ranking(): void
    {
        $this->fakeMovie(1858, 'トランスフォーマー', 709_709_780, 9_000, '2007-06-27');

        $discover = [
            $this->rankingRow(10, '高い作品', 1_000_000_000),
            $this->rankingRow(11, '中くらい', 900_000_000),
            $this->rankingRow(12, '低い作品', 500_000_000),
        ];
        $extras = [[
            'tmdb_id' => 1858,
            'title' => 'トランスフォーマー',
            'box_office' => 709_709_780,
            'release_date' => '2007-06-27',
        ]];

        $command = $this->command();
        $merged = $this->invoke($command, 'promoteHighGrossingExtras', $discover, $extras, []);
        $ranking = GlobalRankingAssembler::finalize($merged, 3);

        $this->assertSame(1858, $ranking[2]['tmdb_id']);
        $this->assertSame(3, $ranking[2]['rank']);
        $this->assertNotContains(12, array_column($ranking, 'tmdb_id'));
    }

    public function test_low_vote_and_dummy_revenue_extras_are_not_promoted(): void
    {
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, '/movie/1?')) {
                return Http::response($this->tmdbPayload(1, '投票不足', 900_000_000, 12, '2020-01-01'));
            }
            if (str_contains($url, '/movie/2?')) {
                return Http::response($this->tmdbPayload(2, 'ダミー興収', 1_000_000_000, 5_000, '2020-01-01'));
            }

            return Http::response('', 404);
        });

        $discover = [
            $this->rankingRow(10, '高い作品', 1_000_000_000),
            $this->rankingRow(11, '中くらい', 900_000_000),
            $this->rankingRow(12, '低い作品', 800_000_000),
        ];
        $extras = [
            ['tmdb_id' => 1, 'title' => '投票不足', 'box_office' => 900_000_000, 'release_date' => '2020-01-01'],
            ['tmdb_id' => 2, 'title' => 'ダミー興収', 'box_office' => 1_000_000_000, 'release_date' => '2020-01-01'],
        ];

        $command = $this->command();
        $merged = $this->invoke($command, 'promoteHighGrossingExtras', $discover, $extras, []);

        $this->assertSame([10, 11, 12], array_column($merged, 'tmdb_id'));
    }

    public function test_previous_ranking_dummy_revenue_is_not_restored(): void
    {
        $this->rememberGlobalFilm(99, 'ダミー興収', 1_000_000_000, '2020-01-01');
        $this->fakeMovie(99, 'ダミー興収', 1_000_000_000, 5_000, '2020-01-01');

        $discover = [
            $this->rankingRow(10, '高い作品', 1_000_000_000),
            $this->rankingRow(11, '中くらい', 900_000_000),
            $this->rankingRow(12, '低い作品', 800_000_000),
        ];

        $command = $this->command();
        $merged = $this->invoke($command, 'appendPreviousRankingMovies', $discover, []);

        $this->assertSame([10, 11, 12], array_column($merged, 'tmdb_id'));
        $this->assertNotContains(99, array_column($merged, 'tmdb_id'));
    }

    public function test_restored_world_ranking_puts_mcu_back_to_25_films(): void
    {
        $path = base_path('tests/fixtures/global-ranking-build-393.json');
        $discover = json_decode((string) file_get_contents($path), true);
        $movies = array_map(fn (array $row): array => [
            'tmdb_id' => $row['tmdbId'],
            'movie_id' => $row['id'],
            'title' => $row['title'],
            'box_office' => $row['boxOffice'],
        ], $discover);
        $movies[] = [
            'tmdb_id' => 99861,
            'movie_id' => 'tmdb-99861',
            'title' => 'アベンジャーズ／エイジ・オブ・ウルトロン',
            'box_office' => 1_405_403_694,
        ];
        $movies[] = [
            'tmdb_id' => 1858,
            'movie_id' => 'tmdb-1858',
            'title' => 'トランスフォーマー',
            'box_office' => 709_709_780,
        ];

        $ranking = GlobalRankingAssembler::finalize($movies, 200);
        $catalog = BrandCatalog::world(array_map(fn (array $row): array => [
            'id' => $row['movie_id'],
            'tmdbId' => $row['tmdb_id'],
            'title' => $row['title'],
            'boxOffice' => $row['box_office'],
            'inRanking' => true,
            'rank' => $row['rank'],
        ], $ranking));
        $mcu = collect($catalog['series'])->firstWhere('slug', 'mcu');

        $this->assertIsArray($mcu);
        $this->assertSame(25, $mcu['filmCount']);
        $this->assertSame(29_763_289_672, $mcu['totalUsd']);
        $this->assertContains('tmdb-99861', array_column($mcu['films'], 'id'));
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function fakeMovie(int $tmdbId, string $title, int $revenue, int $voteCount, string $releaseDate): void
    {
        Http::fake([
            'api.themoviedb.org/3/movie/'.$tmdbId.'*' => Http::response(
                $this->tmdbPayload($tmdbId, $title, $revenue, $voteCount, $releaseDate)
            ),
            'image.tmdb.org/*' => Http::response('', 404),
        ]);
    }

    public function test_ranking_film_falls_back_to_japanese_revenue_when_english_is_implausible(): void
    {
        // 英語の詳細は 1,465ドル。日本語の詳細が正しければそちらを、どちらも使えなければ載せない
        $japanese = [31 => 80_000_000, 32 => 1_465];
        Http::fake(function ($request) use ($japanese) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            foreach ($japanese as $tmdbId => $ja) {
                if (str_contains($request->url(), '/movie/'.$tmdbId.'?')) {
                    $revenue = ($query['language'] ?? '') === 'en-US' ? 1_465 : $ja;

                    return Http::response($this->tmdbPayload($tmdbId, '作品'.$tmdbId, $revenue, 5_000, '2020-01-01'));
                }
            }

            return Http::response('', 404);
        });
        $command = $this->command();

        $this->assertSame(80_000_000, $this->invoke($command, 'buildMovieRecord', ['id' => 31], 1, [])['box_office'] ?? null);
        $this->assertNull($this->invoke($command, 'buildMovieRecord', ['id' => 32], 2, []));
    }

    public function test_series_extra_with_implausibly_small_revenue_keeps_the_tmdb_value(): void
    {
        // [日本語, 英語, 保存する値]。英語に使える値があればそれを、無ければ TMDB の値のまま保存する
        // （金額を出さないのは書き出しで決める）。日本語が 0 なら、英語の小さな値も残して「不明」と分かるようにする
        $cases = [
            990_001_430 => [1_465, 450_000, 450_000],
            990_002_430 => [1_465, 1_465, 1_465],
            990_003_430 => [0, 1_465, 1_465],
        ];
        Http::fake(function ($request) use ($cases) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            foreach ($cases as $tmdbId => [$japanese, $english]) {
                if (str_contains($request->url(), '/movie/'.$tmdbId)) {
                    $revenue = ($query['language'] ?? '') === 'en-US' ? $english : $japanese;

                    return Http::response($this->tmdbPayload($tmdbId, 'ビデオ作品', $revenue, 500, '2004-02-10'));
                }
            }

            return Http::response([], 404);
        });
        $command = $this->command();

        try {
            foreach ($cases as $tmdbId => [, , $expected]) {
                $record = $this->invoke($command, 'buildSeriesExtraRecord', ['id' => $tmdbId, 'title' => 'ビデオ作品'], 'テスト シリーズ', 1);
                $this->assertSame($expected, $record['box_office'], 'tmdb '.$tmdbId);
            }
        } finally {
            foreach (array_keys($cases) as $tmdbId) {
                @unlink(storage_path('app/tmdb-series/movies/'.$tmdbId.'.json'));
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function tmdbPayload(int $tmdbId, string $title, int $revenue, int $voteCount, string $releaseDate): array
    {
        return [
            'id' => $tmdbId,
            'title' => $title,
            'original_title' => $title,
            'revenue' => $revenue,
            'budget' => 100_000_000,
            'vote_count' => $voteCount,
            'release_date' => $releaseDate,
            'poster_path' => null,
            'genres' => [['name' => 'アクション']],
            'belongs_to_collection' => null,
            'production_countries' => [['iso_3166_1' => 'US']],
            'release_dates' => ['results' => []],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rankingRow(int $tmdbId, string $title, int $boxOffice): array
    {
        return [
            'movie_id' => 'tmdb-'.$tmdbId,
            'tmdb_id' => $tmdbId,
            'title' => $title,
            'box_office' => $boxOffice,
            'rank' => 0,
            'in_ranking' => 1,
        ];
    }

    private function rememberGlobalFilm(int $tmdbId, string $title, int $boxOffice, string $releaseDate): void
    {
        $history = HistoryRecorder::fromBasePath($this->historyDir);
        $history->resolve([
            'region' => 'global',
            'title' => $title,
            'tmdbId' => $tmdbId,
            'releaseYear' => (int) substr($releaseDate, 0, 4),
            'releaseDate' => $releaseDate,
        ]);
        $history->save();
        file_put_contents(
            $this->historyDir.'/observations/global/2026-08.ndjson',
            json_encode([
                'key' => 'tmdb-'.$tmdbId,
                'observedAt' => '2026-08-15T03:40:40+09:00',
                'boxOffice' => $boxOffice,
                'isActive' => false,
            ], JSON_UNESCAPED_UNICODE)."\n"
        );
    }

    private function command(): FetchGlobalBoxOffice
    {
        $command = $this->app->make(FetchGlobalBoxOffice::class);
        $input = new ArrayInput([]);
        $command->setLaravel($this->app);
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, new NullOutput));
        $tmdb = new ReflectionProperty(FetchGlobalBoxOffice::class, 'tmdb');
        $tmdb->setAccessible(true);
        $tmdb->setValue($command, new TmdbClient('test-api-key', 1));
        $history = new ReflectionProperty(FetchGlobalBoxOffice::class, 'history');
        $history->setAccessible(true);
        $history->setValue($command, HistoryRecorder::fromBasePath($this->historyDir));
        $observations = new ReflectionProperty(FetchGlobalBoxOffice::class, 'globalObservations');
        $observations->setAccessible(true);
        $observations->setValue($command, null);

        return $command;
    }

    private function invoke(FetchGlobalBoxOffice $command, string $method, mixed ...$arguments): mixed
    {
        $reflection = new ReflectionMethod(FetchGlobalBoxOffice::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($command, ...$arguments);
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
