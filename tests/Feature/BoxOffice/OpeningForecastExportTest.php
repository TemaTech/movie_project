<?php

namespace Tests\Feature\BoxOffice;

use App\Console\Commands\ExportStaticSite;
use Carbon\CarbonImmutable;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

class OpeningForecastExportTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureViteManifest();
        $this->dir = sys_get_temp_dir().'/forecast-export-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_movie_page_shows_forecast_section_with_disclaimer_and_method(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Tokyo'));
        $command = $this->app->make(ExportStaticSite::class);
        $japan = $this->japan();
        $this->attach($command, $japan, $this->writeConfig('2027-03-31'));

        $target = $japan[2];
        $this->assertSame(['label' => '公開中・予想あり', 'href' => '/movies/jp-target/#forecast'], $target['forecastBadge']);
        $this->assertArrayNotHasKey('forecastBadge', $japan[0]);
        // ランキング本体の順位と金額は変えない
        $this->assertSame(3, $target['rank']);
        $this->assertSame(1_000_000_000, $target['boxOffice']);
        $this->assertSame('10.0億円', $target['revenue']);

        $html = $this->moviePageHtml($command, $target);
        $this->assertStringContainsString('<section class="movie-section movie-forecast" id="forecast"', $html);
        $this->assertStringContainsString('最終興行収入の目安（試算）', $html);
        $this->assertStringContainsString('公式の数字ではありません', $html);
        $this->assertStringContainsString('テスト用の比較作品の伸び方（比べた作品数は5本）', $html);
        $this->assertStringContainsString('実写（3本）は2.00〜6.00倍（中央値4.00倍）', $html);
        $this->assertStringContainsString('シリーズ（2本）は8.00〜10.00倍（中央値9.00倍）', $html);
        $this->assertStringContainsString('<td>ドラマ映画化</td>', $html);
        $this->assertStringContainsString('参考・伸び方が違うため除外:', $html);
        $this->assertStringNotContainsString('歴代1位も', $html);
        $this->assertStringContainsString('下位25%点', $html);
        $this->assertStringContainsString('中央値', $html);
        $this->assertStringContainsString('上位25%点', $html);
        // 倍率 2,4,6,8,10 → 40億・60億・80億。他作品は90億と50億
        $this->assertStringContainsString('<td>約40.0億円</td><td>日本歴代3位</td>', $html);
        $this->assertStringContainsString('<td>約60.0億円</td><td>日本歴代2位</td>', $html);
        $this->assertStringContainsString('<td>約80.0億円</td><td>日本歴代2位</td>', $html);
        $this->assertStringContainsString('href="https://example.com/latest"', $html);
        $this->assertStringContainsString('2日間の値しかない', $html);
        $this->assertStringContainsString('2027年3月31日まで表示', $html);
        // 他の作品のページには出ない
        $this->assertStringNotContainsString('movie-forecast', $this->moviePageHtml($command, $japan[0]));
    }

    public function test_expired_forecast_is_not_rendered(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-04-01 00:00:01', 'Asia/Tokyo'));
        $command = $this->app->make(ExportStaticSite::class);
        $japan = $this->japan();
        $this->attach($command, $japan, $this->writeConfig('2027-03-31'));

        $this->assertArrayNotHasKey('forecastBadge', $japan[2]);
        $this->assertStringNotContainsString('movie-forecast', $this->moviePageHtml($command, $japan[2]));
        $this->assertStringNotContainsString('予想あり', $this->rankingStaticHtml($command, $japan));
    }

    public function test_missing_or_broken_config_does_not_break_export(): void
    {
        $command = $this->app->make(ExportStaticSite::class);

        $japan = $this->japan();
        $this->attach($command, $japan, $this->dir.'/missing.json');
        $this->assertArrayNotHasKey('forecastBadge', $japan[2]);
        $this->assertStringContainsString('<h1 class="movie-page-title">', $this->moviePageHtml($command, $japan[2]));

        file_put_contents($this->dir.'/broken.json', '{"forecasts": [{"movieId": "jp-target", ');
        $japan = $this->japan();
        $this->attach($command, $japan, $this->dir.'/broken.json');
        $this->assertArrayNotHasKey('forecastBadge', $japan[2]);
        $this->assertStringNotContainsString('movie-forecast', $this->moviePageHtml($command, $japan[2]));
    }

    public function test_japan_static_ranking_marks_only_the_forecast_movie(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Tokyo'));
        $command = $this->app->make(ExportStaticSite::class);
        $japan = $this->japan();
        $this->attach($command, $japan, $this->writeConfig('2027-03-31'));

        $html = $this->rankingStaticHtml($command, $japan);
        $this->assertSame(1, substr_count($html, 'class="ranking-static-forecast"'));
        $this->assertStringContainsString(
            '<a href="/movies/jp-target/">対象作品</a>  <a class="ranking-static-forecast" href="/movies/jp-target/#forecast">公開中・予想あり</a><span class="ranking-static-revenue">10.0億円</span>',
            $html
        );
        $this->assertStringContainsString('<span class="ranking-static-rank">3</span>', $html);
    }

    /**
     * @param  list<array<string, mixed>>  $japan
     */
    private function attach(ExportStaticSite $command, array &$japan, string $path): void
    {
        $method = new ReflectionMethod(ExportStaticSite::class, 'attachForecasts');
        $method->setAccessible(true);
        $args = [&$japan, $path];
        $method->invokeArgs($command, $args);
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function moviePageHtml(ExportStaticSite $command, array $movie): string
    {
        $property = new ReflectionProperty(ExportStaticSite::class, 'relatedIndexes');
        $property->setAccessible(true);
        $property->setValue($command, ['series' => [], 'brand' => [], 'rankingGlobal' => [], 'rankingJapan' => []]);
        $method = new ReflectionMethod(ExportStaticSite::class, 'moviePageHtml');
        $method->setAccessible(true);

        return $method->invoke($command, $movie, true, sys_get_temp_dir(), []);
    }

    /**
     * @param  list<array<string, mixed>>  $japan
     */
    private function rankingStaticHtml(ExportStaticSite $command, array $japan): string
    {
        $method = new ReflectionMethod(ExportStaticSite::class, 'rankingStaticHtml');
        $method->setAccessible(true);

        return $method->invoke($command, $japan, true, null);
    }

    private function writeConfig(string $showUntil): string
    {
        $comparables = [];
        foreach ([2, 4, 6, 8, 10] as $i => $multiplier) {
            $comparables[] = [
                'title' => '過去作'.$i,
                'year' => 2020 + $i,
                'openingYen' => 1_000_000_000,
                'finalYen' => 1_000_000_000 * $multiplier,
                'openingSources' => [['name' => '報道A', 'url' => 'https://example.com/o'.$i]],
                'finalSources' => [['name' => '報道B', 'url' => 'https://example.com/f'.$i]],
                'note' => '',
                'kind' => $i < 3 ? 'ドラマ映画化' : 'アニメ',
                'group' => $i < 3 ? 'live' : 'series',
            ];
        }
        $path = $this->dir.'/forecast.json';
        file_put_contents($path, json_encode(['forecasts' => [[
            'movieId' => 'jp-target',
            'title' => '対象作品',
            'showUntil' => $showUntil,
            'latest' => [
                'periodDays' => 3,
                'periodLabel' => '公開3日間',
                'amountYen' => 1_000_000_000,
                'amountLabel' => '10億円',
                'announcedOn' => '2026-12-07',
                'announcedBy' => '配給',
                'sources' => [['name' => '最新の報道', 'url' => 'https://example.com/latest']],
            ],
            'basisLabel' => 'テスト用の比較作品',
            'groupLabels' => ['live' => '実写', 'series' => 'シリーズ'],
            'comparables' => $comparables,
            'excluded' => [
                ['category' => '参考・伸び方が違うため除外', 'title' => '長期作', 'reason' => '口コミで伸びた', 'sources' => [['name' => '報道C', 'url' => 'https://example.com/ref']]],
                ['title' => '除外作', 'reason' => '2日間の値しかない'],
            ],
        ]]], JSON_UNESCAPED_UNICODE));

        return $path;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function japan(): array
    {
        $row = fn (string $id, string $title, int $boxOffice, int $rank, bool $active) => [
            'id' => $id,
            'slug' => $id,
            'title' => $title,
            'rank' => $rank,
            'boxOffice' => $boxOffice,
            'revenue' => number_format($boxOffice / 100000000, 1).'億円',
            'isActive' => $active,
            'posterUrl' => '',
            'genres' => [],
        ];

        return [
            $row('jp-a', '上位作品', 9_000_000_000, 1, false),
            $row('jp-b', '中位作品', 5_000_000_000, 2, false),
            $row('jp-target', '対象作品', 1_000_000_000, 3, true),
        ];
    }

    private function ensureViteManifest(): void
    {
        $dir = public_path('build');
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $path = $dir.'/manifest.json';
        if (! is_file($path)) {
            file_put_contents($path, json_encode([
                'resources/js/static-site.js' => [
                    'file' => 'assets/static-site-test.js',
                    'css' => ['assets/static-site-test.css'],
                ],
            ]));
        }
    }
}
