<?php

namespace Tests\Feature\BoxOffice;

use App\Console\Commands\ExportStaticSite;
use App\Services\BoxOffice\ForecastMarket;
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
        $this->assertSame(['label' => '予想あり', 'href' => '/movies/jp-target/#forecast'], $target['forecastBadge']);
        $this->assertArrayNotHasKey('forecastBadge', $japan[0]);
        // ランキング本体の順位と金額は変えない
        $this->assertSame(3, $target['rank']);
        $this->assertSame(1_000_000_000, $target['boxOffice']);
        $this->assertSame('10.0億円', $target['revenue']);

        $html = $this->moviePageHtml($command, $target);
        $this->assertStringContainsString('<section class="movie-section movie-forecast" id="forecast"', $html);
        // 見えている部分: 見出し・結論の1行・注記だけ。専門用語は使わない
        $visible = $this->visibleForecast($html);
        $this->assertStringContainsString('<h2 id="forecast-heading">最終興行収入はどこまで伸びる？（ムビランの予想）</h2>', $visible);
        // 倍率 2,4,6,8,10 → 低め40億（3位）・高め80億（2位）。他作品は90億と50億
        $this->assertStringContainsString('<p class="movie-forecast-headline"><strong>約40〜80億円</strong>の見込み。<span>日本歴代2〜3位くらい</span></p>', $visible);
        $this->assertStringContainsString('※過去のヒット作の伸び方をもとにした試算で、公式の数字ではありません', $visible);
        foreach (['倍率', '分位', '中央値', '%点', '<table'] as $jargon) {
            $this->assertStringNotContainsString($jargon, $visible, $jargon);
        }
        // 計算方法と出典は畳む
        $details = $this->forecastDetails($html);
        $this->assertStringStartsWith('<details class="movie-forecast-details"><summary>計算方法と出典</summary>', $details);
        $this->assertStringContainsString('似た過去作5本（テスト用の比較作品）', $details);
        $this->assertStringContainsString('低め 約40.0億円（4.00倍・3位）、中央 約60.0億円（6.00倍・2位）、高め 約80.0億円（8.00倍・2位）', $details);
        $this->assertStringContainsString('下位25%点・中央値・上位25%点', $details);
        $this->assertStringContainsString('実写 3本: 2.00〜6.00倍、シリーズ 2本: 8.00〜10.00倍', $details);
        $this->assertStringContainsString('ランキング本体の順位と金額は公表値のままです', $details);
        $this->assertStringContainsString('参考・伸び方が違うため除外: ', $details);
        $this->assertStringNotContainsString('歴代1位も', $html);
        $this->assertStringContainsString('href="https://example.com/latest"', $details);
        $this->assertStringContainsString('2027年3月31日まで表示', $details);
        // 他の作品のページには出ない
        $this->assertStringNotContainsString('movie-forecast', $this->moviePageHtml($command, $japan[0]));
    }

    public function test_forecast_movie_page_title_and_description_mention_forecast_without_amounts(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Tokyo'));
        $command = $this->app->make(ExportStaticSite::class);
        $japan = $this->japan();
        $this->attach($command, $japan, $this->writeConfig('2027-03-31'));

        $html = $this->moviePageHtml($command, $japan[2]);
        $title = $this->tagText($html, '#<title>([^<]*)</title>#u');
        $description = $this->tagText($html, '#<meta name="description" content="([^"]*)">#u');

        $this->assertSame('対象作品 の興行収入 10.0億円・最終予想・推移 | 日本ランキング第3位 - MUBIRAN', $title);
        $this->assertStringContainsString('最終予想・推移', $description);
        $this->assertStringStartsWith('対象作品の日本興収は10.0億円（日本ランキング第3位）。', $description);
        // 予想額（試算 約40〜80億円）は title・description に入れない。公式の数字と誤解されないため
        foreach (['40', '60', '80', '〜', '見込み'] as $forecastBit) {
            $this->assertStringNotContainsString($forecastBit, $title, $forecastBit);
            $this->assertStringNotContainsString($forecastBit, $description, $forecastBit);
        }
        // og / twitter も同じ文言
        $this->assertStringContainsString('<meta property="og:title" content="'.htmlspecialchars($title, ENT_QUOTES).'">', $html);
        $this->assertStringContainsString('<meta property="og:description" content="'.htmlspecialchars($description, ENT_QUOTES).'">', $html);
        $this->assertStringContainsString('<meta name="twitter:title" content="'.htmlspecialchars($title, ENT_QUOTES).'">', $html);
        // リンク先の予想欄がある
        $this->assertStringContainsString('id="forecast"', $html);

        // 予想が無い作品の title・description は変えない
        $other = $this->moviePageHtml($command, $japan[0]);
        $this->assertSame('上位作品 の興行収入 90.0億円 | 日本ランキング第1位 - MUBIRAN', $this->tagText($other, '#<title>([^<]*)</title>#u'));
        $this->assertStringNotContainsString('最終予想', $other);
        $this->assertStringNotContainsString('推移（', $this->tagText($other, '#<meta name="description" content="([^"]*)">#u'));
    }

    public function test_now_page_links_forecast_movies_to_the_forecast_section(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Tokyo'));
        $command = $this->app->make(ExportStaticSite::class);
        $japan = $this->japan();
        $this->attach($command, $japan, $this->writeConfig('2027-03-31'));

        $insights = [
            'board' => [
                ['key' => 'jp-target', 'slug' => 'jp-target', 'title' => '対象作品', 'delta' => 300_000_000, 'deltaLabel' => '+3.0億円', 'revenueLabel' => '10.0億円', 'boxOffice' => 1_000_000_000],
                ['key' => 'jp-b', 'slug' => 'jp-b', 'title' => '中位作品', 'delta' => 100_000_000, 'deltaLabel' => '+1.0億円', 'revenueLabel' => '50.0億円', 'boxOffice' => 5_000_000_000],
                ['key' => 'jp-a', 'slug' => 'jp-a', 'title' => '上位作品', 'delta' => null, 'revenueLabel' => '90.0億円', 'boxOffice' => 9_000_000_000],
            ],
            'today' => [],
            'milestones' => [],
        ];
        $method = new ReflectionMethod(ExportStaticSite::class, 'attachNowForecastBadges');
        $insights = $method->invoke($command, $insights);

        // now-playing.json（JS 描画）に渡る印。予想がある作品だけ
        $this->assertSame(['label' => '最終予想', 'href' => '/movies/jp-target/#forecast'], $insights['board'][0]['forecastBadge']);
        $this->assertArrayNotHasKey('forecastBadge', $insights['board'][1]);
        $this->assertArrayNotHasKey('forecastBadge', $insights['board'][2]);

        // JS 無効時・検索エンジン向けの静的 HTML にも出る
        $static = (new ReflectionMethod(ExportStaticSite::class, 'nowStaticHtml'))->invoke($command, $insights + ['disclaimer' => ''], false);
        $this->assertSame(1, substr_count($static, 'href="/movies/jp-target/#forecast"'));
        $this->assertStringContainsString('<a class="ranking-static-forecast" href="/movies/jp-target/#forecast">最終予想</a>', $static);
        $this->assertStringNotContainsString('/movies/jp-a/#forecast', $static);
        $this->assertStringNotContainsString('/movies/jp-b/#forecast', $static);
        // リンク先の id="forecast" がある
        $this->assertStringContainsString('id="forecast"', $this->moviePageHtml($command, $japan[2]));
    }

    public function test_global_forecast_uses_dollars_and_world_ranking(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-29 12:00', 'Asia/Tokyo'));
        $command = $this->app->make(ExportStaticSite::class);
        $row = fn (string $id, string $title, int $boxOffice, int $rank) => [
            'id' => $id, 'slug' => $id, 'title' => $title, 'rank' => $rank, 'boxOffice' => $boxOffice,
            'revenue' => number_format($boxOffice / 100000000, 2).'億ドル', 'isActive' => $rank === 3, 'posterUrl' => '', 'genres' => [],
        ];
        $global = [
            $row('tmdb-299534', '上位作品', 2_942_661_253, 1),
            $row('tmdb-969681', '中位作品', 2_533_083_000, 2),
            $row('tmdb-1003596', 'ドゥームズデイ', 1_545_183_377, 3),
        ];
        $global[2]['pageHistory'] = ['sparkline' => [['at' => '2026-12-28T13:06:36+09:00', 'boxOffice' => 1_545_183_377]]];
        // 日本の予想のあとに付けても、日本の予想は消えない
        $japan = $this->japan();
        $this->attach($command, $japan, $this->writeConfig('2027-03-31'));
        $args = [&$global, ForecastMarket::Global];
        (new ReflectionMethod(ExportStaticSite::class, 'attachForecasts'))->invokeArgs($command, $args);

        $this->assertSame('/movies/tmdb-1003596/#forecast', $global[2]['forecastBadge']['href']);
        $this->assertArrayNotHasKey('forecastBadge', $global[0]);
        $this->assertSame(3, $global[2]['rank']);

        $html = $this->moviePageHtml($command, $global[2], false);
        $visible = $this->visibleForecast($html);
        $this->assertStringContainsString('約21〜23億ドルの見込み。世界歴代3位くらい', strip_tags($visible));
        $this->assertStringContainsString('>実績 13日間 15.5億</text>', $visible);
        $this->assertStringContainsString('>予想 21〜23億ドル</text>', $visible);
        $details = $this->forecastDetails($html);
        $this->assertStringContainsString('このサイトの世界ランキングの現在の金額', $details);
        $this->assertStringContainsString('最初の週末まで4.52億ドル → 2回目の週末まで6.88億ドル → 最終9.56億ドル（1.39倍', $details);
        $this->assertStringContainsString('「最終興収÷2回目の週末までの世界興収」', $details);
        // 5本に絞った条件と、絞らなかった場合の幅、外れた作品も見せる
        $this->assertStringContainsString('実写のシリーズ大作すべて（14本）のうち、最初の週末から2回目の週末までの伸びが1.7倍以下だった5本です（この作品は1.58倍）', $details);
        $this->assertStringContainsString('14本すべてで計算すると約22〜28億ドル', $details);
        $this->assertStringContainsString('伸び方が違うため使わなかった作品（9本）', $details);
        $this->assertStringContainsString('最初の週末まで12.24億ドル → 2回目の週末まで21.89億ドル → 最終27.99億ドル（1.28倍', $details);
        $this->assertStringContainsString('>TMDB</a>の掲載値', $details);
        $this->assertStringNotContainsString('いまの予想', $details);

        // 次の週の記録が入ると、設定を変えなくても見直した予想になる
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-05 12:00', 'Asia/Tokyo'));
        $global[2]['boxOffice'] = 1_800_000_000;
        $global[2]['pageHistory']['sparkline'][] = ['at' => '2027-01-04T21:00:00+09:00', 'boxOffice' => 1_800_000_000];
        (new ReflectionMethod(ExportStaticSite::class, 'attachForecasts'))->invokeArgs($command, $args);
        $revisedHtml = $this->moviePageHtml($command, $global[2], false);
        $this->assertStringContainsString('約20〜23億ドルの見込み', strip_tags($this->visibleForecast($revisedHtml)));
        $revised = $this->forecastDetails($revisedHtml);
        $this->assertStringContainsString('2027年1月4日時点の累計18.00億ドルに、直近1週間の伸び2.55億ドル×過去作の倍率を足しました', $revised);
        $this->assertStringContainsString('最初の予想の計算: ', $revised);
        $this->assertStringContainsString('最初の予想の結果: 低め 約21.07億ドル', $revised);
        $this->assertStringContainsString('見直しの倍率0.73倍', $revised);

        // 最新の値が誤って低く、表示用の sparkline から過去の週が消えても、記録そのものから同じ予想を出す
        $recorded = array_map(fn (array $point): array => ['observedAt' => $point['at'], 'boxOffice' => $point['boxOffice']], $global[2]['pageHistory']['sparkline']);
        $recorded[] = ['observedAt' => '2027-01-05T09:00:00+09:00', 'boxOffice' => 180_000_000, 'correction' => true];
        (new ReflectionProperty(ExportStaticSite::class, 'recordedTotals'))->setValue($command, ['tmdb-1003596' => $recorded]);
        $global[2]['pageHistory']['sparkline'] = [['at' => '2027-01-05T09:00:00+09:00', 'boxOffice' => 180_000_000]];
        (new ReflectionMethod(ExportStaticSite::class, 'attachForecasts'))->invokeArgs($command, $args);
        $typo = $this->visibleForecast($this->moviePageHtml($command, $global[2], false));
        $this->assertStringContainsString('約20〜23億ドルの見込み', strip_tags($typo));
        $this->assertStringContainsString('>実績 20日間 18億</text>', $typo);

        // 誤って高い値は、見出しにもグラフにも出さない
        $recorded[2] = ['observedAt' => '2027-01-05T09:00:00+09:00', 'boxOffice' => 4_000_000_000];
        (new ReflectionProperty(ExportStaticSite::class, 'recordedTotals'))->setValue($command, ['tmdb-1003596' => $recorded]);
        $global[2]['pageHistory']['sparkline'] = array_map(fn (array $row): array => ['at' => $row['observedAt'], 'boxOffice' => $row['boxOffice']], $recorded);
        (new ReflectionMethod(ExportStaticSite::class, 'attachForecasts'))->invokeArgs($command, $args);
        $typo = $this->visibleForecast($this->moviePageHtml($command, $global[2], false));
        $this->assertStringContainsString('約20〜23億ドルの見込み', strip_tags($typo));
        $this->assertStringContainsString('>実績 20日間 18億</text>', $typo);

        // 円・日本向けの文言が混ざらない
        $section = $visible.$details;
        foreach (['億円', '日本歴代', '日本ランキング', '3日間」', 'ja.wikipedia'] as $japanOnly) {
            $this->assertStringNotContainsString($japanOnly, $section, $japanOnly);
        }
        $this->assertStringContainsString('最終予想・推移 | 世界ランキング第3位', $html);
        $this->assertStringContainsString('id="forecast"', $this->moviePageHtml($command, $japan[2]));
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
            '<a href="/movies/jp-target/">対象作品</a>  <a class="ranking-static-forecast" href="/movies/jp-target/#forecast">予想あり</a><span class="ranking-static-revenue">10.0億円</span>',
            $html
        );
        $this->assertStringContainsString('<span class="ranking-static-rank">3</span>', $html);
    }

    public function test_trend_chart_is_rendered_inside_forecast_section_only_for_target(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Tokyo'));
        $command = $this->app->make(ExportStaticSite::class);
        $japan = $this->japan();
        $japan[2]['pageHistory'] = ['sparkline' => [
            ['at' => '2026-12-08T03:00:00+09:00', 'boxOffice' => 1_000_000_000],
            ['at' => '2026-12-15T03:00:00+09:00', 'boxOffice' => 1_500_000_000],
        ]];
        $this->attach($command, $japan, $this->writeConfig('2027-03-31', $this->trend()));

        $html = $this->moviePageHtml($command, $japan[2]);
        $this->assertSame(1, substr_count($html, '<figure class="movie-trend"'));
        $this->assertStringContainsString('<svg xmlns="http://www.w3.org/2000/svg" class="movie-trend-chart"', $html);
        $this->assertStringContainsString('<title id="trend-jp-target-title">', $html);
        $this->assertStringContainsString('<desc id="trend-jp-target-desc">', $html);
        // 説明・出典は畳んだ中だけ
        $visible = $this->visibleForecast($html);
        $this->assertStringNotContainsString('figcaption', $visible);
        $this->assertStringNotContainsString('href=', $visible);
        $details = $this->forecastDetails($html);
        $this->assertStringContainsString('href="https://example.com/day1"', $details);
        // 自動の値（記録した履歴）は白抜きの点。説明は畳んだ中
        $this->assertStringContainsString('白抜きの点までの線: ', $details);
        $this->assertStringContainsString('12月15日に15.0億円', $details);
        // グラフは予想欄の中（結論の1行のあと、注記の前）
        $section = strpos($html, 'id="forecast"');
        $headline = strpos($html, 'movie-forecast-headline');
        $figure = strpos($html, '<figure class="movie-trend"');
        $note = strpos($html, 'movie-forecast-note');
        $this->assertTrue($section < $headline && $headline < $figure && $figure < $note);
        // ランキング本体は変えない・他作品には出ない
        $this->assertSame(1_000_000_000, $japan[2]['boxOffice']);
        $this->assertSame(3, $japan[2]['rank']);
        $this->assertStringNotContainsString('movie-trend', $this->moviePageHtml($command, $japan[0]));
    }

    public function test_broken_trend_drops_only_the_chart(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Tokyo'));
        $command = $this->app->make(ExportStaticSite::class);
        $trend = $this->trend();
        $trend['actuals'][1]['amountYen'] = 100_000_000; // 累計が減っている
        $japan = $this->japan();
        $this->attach($command, $japan, $this->writeConfig('2027-03-31', $trend));

        $html = $this->moviePageHtml($command, $japan[2]);
        $this->assertStringContainsString('id="forecast"', $html);
        $this->assertStringNotContainsString('movie-trend', $html);
        $this->assertSame(['label' => '予想あり', 'href' => '/movies/jp-target/#forecast'], $japan[2]['forecastBadge']);
    }

    public function test_trend_chart_disappears_after_show_until(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-04-01 00:00:01', 'Asia/Tokyo'));
        $command = $this->app->make(ExportStaticSite::class);
        $japan = $this->japan();
        $this->attach($command, $japan, $this->writeConfig('2027-03-31', $this->trend()));

        $this->assertStringNotContainsString('movie-trend', $this->moviePageHtml($command, $japan[2]));
    }

    /**
     * @return array<string, mixed>
     */
    private function trend(): array
    {
        $src = fn (string $id) => [['name' => '報道'.$id, 'url' => 'https://example.com/'.$id]];

        return [
            'releaseDate' => '2026-12-04',
            'axisDays' => 120,
            'actuals' => [
                ['date' => '2026-12-04', 'amountYen' => 400_000_000, 'label' => '初日 4億円', 'announcedBy' => '配給', 'sources' => $src('day1')],
                ['date' => '2026-12-06', 'amountYen' => 1_000_000_000, 'label' => '公開3日間 10億円', 'announcedBy' => '配給', 'sources' => $src('day3')],
            ],
            'autoSource' => ['name' => 'Wikipedia', 'url' => 'https://ja.wikipedia.org/wiki/x'],
            'curve' => ['assumedFinalDay' => 150, 'films' => [
                ['title' => '過去作0', 'finalYen' => 2_000_000_000, 'finalDay' => null, 'milestones' => [['day' => 3, 'amountYen' => 1_000_000_000, 'sources' => $src('m0')]]],
                ['title' => '過去作1', 'finalYen' => 4_000_000_000, 'finalDay' => null, 'milestones' => [['day' => 10, 'amountYen' => 2_000_000_000, 'sources' => $src('m1')]]],
            ]],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $japan
     */
    private function attach(ExportStaticSite $command, array &$japan, string $path): void
    {
        $method = new ReflectionMethod(ExportStaticSite::class, 'attachForecasts');
        $method->setAccessible(true);
        $args = [&$japan, ForecastMarket::Japan, $path];
        $method->invokeArgs($command, $args);
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function moviePageHtml(ExportStaticSite $command, array $movie, bool $isJapan = true): string
    {
        $property = new ReflectionProperty(ExportStaticSite::class, 'relatedIndexes');
        $property->setAccessible(true);
        $property->setValue($command, ['series' => [], 'brand' => [], 'rankingGlobal' => [], 'rankingJapan' => []]);
        $method = new ReflectionMethod(ExportStaticSite::class, 'moviePageHtml');
        $method->setAccessible(true);

        return $method->invoke($command, $movie, $isJapan, sys_get_temp_dir(), []);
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

    /**
     * @param  array<string, mixed>|null  $trend
     */
    private function writeConfig(string $showUntil, ?array $trend = null): string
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
            'trend' => $trend,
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

    private function tagText(string $html, string $pattern): string
    {
        $this->assertSame(1, preg_match($pattern, $html, $m), $pattern);

        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** 予想欄のうち、畳んでいない（最初から見えている）部分。 */
    private function visibleForecast(string $html): string
    {
        $start = strpos($html, '<section class="movie-section movie-forecast"');
        $this->assertNotFalse($start);
        $end = strpos($html, '<details class="movie-forecast-details">', $start);
        $this->assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    /** 予想欄の「計算方法と出典」（畳んだ部分）。 */
    private function forecastDetails(string $html): string
    {
        $start = strpos($html, '<details class="movie-forecast-details">');
        $this->assertNotFalse($start);
        $end = strpos($html, '</details>', $start);

        return substr($html, $start, $end - $start + strlen('</details>'));
    }
}
