<?php

namespace Tests\Unit\BoxOffice;

use App\Services\BoxOffice\ForecastMarket;
use App\Services\BoxOffice\OpeningForecast;
use App\Services\BoxOffice\TrendForecastChart;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TrendForecastChartTest extends TestCase
{
    private const OKU = 100_000_000;

    public function test_actuals_get_day_numbers_from_release_date(): void
    {
        $rows = TrendForecastChart::validateActuals($this->actuals(), '2026-12-04');

        $this->assertSame([1, 3], array_column($rows, 'day'));
        $this->assertSame([19 * self::OKU, 5_811_000_000], array_column($rows, 'amount'));
        $this->assertSame('official', $rows[0]['kind']);
        $this->assertSame('https://example.com/day1', $rows[0]['sources'][0]['url']);
    }

    public function test_actuals_must_be_in_date_order(): void
    {
        $actuals = array_reverse($this->actuals());
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('古い順');
        TrendForecastChart::validateActuals($actuals, '2026-12-04');
    }

    public function test_actuals_with_the_same_date_twice_are_rejected(): void
    {
        $actuals = $this->actuals();
        $actuals[1]['date'] = '2026-12-04';
        $this->expectException(InvalidArgumentException::class);
        TrendForecastChart::validateActuals($actuals, '2026-12-04');
    }

    public function test_actuals_cumulative_must_not_decrease(): void
    {
        $actuals = $this->actuals();
        $actuals[] = ['date' => '2026-12-10', 'amount' => 50 * self::OKU, 'sources' => [['url' => 'https://example.com/x']]];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('減っています');
        TrendForecastChart::validateActuals($actuals, '2026-12-04');
    }

    /**
     * @param  array<string, mixed>  $row
     */
    #[DataProvider('brokenActualRows')]
    public function test_broken_actual_rows_are_rejected(array $row): void
    {
        $this->expectException(InvalidArgumentException::class);
        TrendForecastChart::validateActuals([$row], '2026-12-04');
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function brokenActualRows(): array
    {
        $source = [['name' => 'A', 'url' => 'https://example.com/a']];

        return [
            '公開日より前' => [['date' => '2026-12-03', 'amount' => self::OKU, 'sources' => $source]],
            '日付の形が違う' => [['date' => '2026/12/05', 'amount' => self::OKU, 'sources' => $source]],
            'ありえない日付' => [['date' => '2026-12-32', 'amount' => self::OKU, 'sources' => $source]],
            '金額が文字' => [['date' => '2026-12-05', 'amount' => '19億', 'sources' => $source]],
            '金額が0' => [['date' => '2026-12-05', 'amount' => 0, 'sources' => $source]],
            '金額が大きすぎる' => [['date' => '2026-12-05', 'amount' => 2_000 * self::OKU, 'sources' => $source]],
            '出典なし' => [['date' => '2026-12-05', 'amount' => self::OKU, 'sources' => []]],
            'httpsでない出典' => [['date' => '2026-12-05', 'amount' => self::OKU, 'sources' => [['url' => 'http://example.com']]]],
        ];
    }

    public function test_empty_actuals_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TrendForecastChart::validateActuals([], '2026-12-04');
    }

    public function test_auto_points_skip_bad_values_and_keep_the_previous_value(): void
    {
        $last = ['day' => 3, 'amount' => 58 * self::OKU];
        $points = [
            ['at' => '2026-12-05T03:00:00+09:00', 'boxOffice' => 70 * self::OKU], // 最後の公式発表より前の日
            ['at' => '2026-12-08T03:00:00+09:00', 'boxOffice' => 58 * self::OKU], // 公式発表と同じ（新しい情報がない）
            ['at' => '2026-12-15T03:00:00+09:00', 'boxOffice' => 102 * self::OKU], // 使う
            ['at' => '2026-12-16T03:00:00+09:00', 'boxOffice' => 990 * self::OKU], // 急に約10倍
            ['at' => '2026-12-17T03:00:00+09:00', 'boxOffice' => 90 * self::OKU], // 減った
            ['at' => 'not-a-date', 'boxOffice' => 120 * self::OKU],
            ['at' => '2026-12-18T03:00:00+09:00', 'boxOffice' => '120億'],
            ['at' => '2026-12-23T03:00:00+09:00', 'boxOffice' => 151 * self::OKU], // 使う
            ['at' => '2027-06-30T03:00:00+09:00', 'boxOffice' => 300 * self::OKU], // 横軸の外
        ];

        $kept = TrendForecastChart::autoPoints($points, '2026-12-04', $last, 120);

        $this->assertSame([12, 20], array_column($kept, 'day'));
        $this->assertSame([102 * self::OKU, 151 * self::OKU], array_column($kept, 'amount'));
        $this->assertSame(['auto', 'auto'], array_column($kept, 'kind'));
        $this->assertSame('2026-12-15', $kept[0]['date']);
    }

    public function test_curve_shape_is_averaged_from_films_and_ends_at_one(): void
    {
        $shape = TrendForecastChart::curveShape($this->curve(), 120);

        $this->assertFalse($shape['isImage']);
        $this->assertCount(2, $shape['films']);
        $g = $shape['g'];
        $this->assertSame(0.0, $g[0]);
        $this->assertEqualsWithDelta(1.0, $g[120], 1e-9);
        for ($d = 1; $d <= 120; $d++) {
            $this->assertGreaterThanOrEqual($g[$d - 1], $g[$d], "day {$d}");
        }
        // 2本とも10日目に最終の半分 → 10日目は 0.5 ÷ g(120) 付近
        $this->assertGreaterThan(0.4, $g[10]);
        $this->assertLessThan(0.7, $g[10]);
    }

    public function test_curve_skips_broken_films_and_falls_back_to_image_curve(): void
    {
        $curve = $this->curve();
        $curve['films'][1]['milestones'][0]['amount'] = 999 * self::OKU; // 最終より多い
        $curve['films'][] = ['title' => '出典なし', 'finalAmount' => 10 * self::OKU, 'milestones' => [['day' => 3, 'amount' => self::OKU]]];

        $shape = TrendForecastChart::curveShape($curve, 120);

        $this->assertTrue($shape['isImage']);
        $this->assertSame([], $shape['films']);
        $this->assertSame(0.0, $shape['g'][0]);
        $this->assertEqualsWithDelta(1.0, $shape['g'][120], 1e-9);
    }

    public function test_projection_runs_from_latest_point_to_final(): void
    {
        $g = TrendForecastChart::curveShape($this->curve(), 120)['g'];
        $points = TrendForecastChart::projection(3, 58 * self::OKU, 300 * self::OKU, $g, 120);

        $this->assertSame([3, 58 * self::OKU], $points[0]);
        $this->assertSame([120, 300 * self::OKU], $points[array_key_last($points)]);
        $amounts = array_column($points, 1);
        $sorted = $amounts;
        sort($sorted);
        $this->assertSame($sorted, $amounts);
        $this->assertSame([], TrendForecastChart::projection(120, self::OKU, 2 * self::OKU, $g, 120));
    }

    public function test_rank_lines_pick_range_and_neighbours_and_skip_self(): void
    {
        $ranking = [
            ['id' => 'a', 'title' => '1位作品', 'boxOffice' => 407 * self::OKU],
            ['id' => 'b', 'title' => '2位作品', 'boxOffice' => 403 * self::OKU],
            ['id' => 'c', 'title' => '3位作品', 'boxOffice' => 316 * self::OKU],
            ['id' => 'd', 'title' => '4位作品', 'boxOffice' => 277 * self::OKU],
            ['id' => 'e', 'title' => '5位作品', 'boxOffice' => 255 * self::OKU],
            ['id' => 'self', 'title' => '対象', 'boxOffice' => 58 * self::OKU],
        ];

        $lines = TrendForecastChart::rankLines($ranking, 'self', 285 * self::OKU, 342 * self::OKU, 58 * self::OKU, ['c' => '短い3位']);

        // 範囲内（3位）＋すぐ上（2位）＋すぐ下（4位）の3本まで。短い名前があれば使う
        $this->assertSame([2, 3, 4], array_column($lines, 'rank'));
        $this->assertSame(['2位作品', '短い3位', '4位作品'], array_column($lines, 'title'));
    }

    public function test_rank_lines_are_at_most_three_and_prefer_the_range(): void
    {
        $ranking = [
            ['id' => 'a', 'title' => 'A', 'boxOffice' => 500 * self::OKU],
            ['id' => 'b', 'title' => 'B', 'boxOffice' => 330 * self::OKU],
            ['id' => 'c', 'title' => 'C', 'boxOffice' => 310 * self::OKU],
            ['id' => 'd', 'title' => 'D', 'boxOffice' => 290 * self::OKU],
            ['id' => 'e', 'title' => 'E', 'boxOffice' => 200 * self::OKU],
        ];

        $lines = TrendForecastChart::rankLines($ranking, 'self', 285 * self::OKU, 342 * self::OKU, 58 * self::OKU);

        $this->assertSame(['B', 'C', 'D'], array_column($lines, 'title'));
    }

    public function test_short_title_drops_prefix_and_brackets(): void
    {
        $this->assertSame('鬼滅の刃 無限城…', TrendForecastChart::shortTitle('劇場版「鬼滅の刃」無限城編 第一章 猗窩座再来'));
        $this->assertSame('タイタニック', TrendForecastChart::shortTitle('タイタニック'));
        $this->assertSame('317億', TrendForecastChart::okuShort(31_680_000_000));
        $this->assertSame('58億', TrendForecastChart::okuShort(5_811_000_000));
        $this->assertSame('1.5億', TrendForecastChart::okuShort(150_000_000));
        $this->assertSame('290〜340', TrendForecastChart::roundedRange(28_550_000_000, 34_190_000_000));
        $this->assertSame('40〜80', TrendForecastChart::roundedRange(4_000_000_000, 8_000_000_000));
        $this->assertSame('100', TrendForecastChart::roundedRange(9_960_000_000, 10_040_000_000));
    }

    public function test_build_and_svg_have_title_desc_and_disclaimer(): void
    {
        $model = TrendForecastChart::build($this->trend(), $this->forecast(), $this->ranking());

        $this->assertSame(3, $model['start']['day']);
        $this->assertSame(315 * self::OKU, $model['scenarios']['mid']['endAmount']);
        $svg = TrendForecastChart::svg($model);
        $this->assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg" class="movie-trend-chart" viewBox="0 0 360 380" role="img" aria-labelledby="trend-jp-target-title trend-jp-target-desc"', $svg);
        $this->assertStringContainsString('<title id="trend-jp-target-title">『対象作品』の興行収入の実績と予想のグラフ</title>', $svg);
        $this->assertStringContainsString('<desc id="trend-jp-target-desc">実績: 初日 19.0億円、3日間 58.1億円。予想（試算で公式の数字ではありません）: 公開120日目に約290〜340億円。横線: 2位 2位作品 403億、3位 3位作品 316億、4位 4位作品 277億。</desc>', $svg);
        $this->assertStringContainsString('>3位</text>', $svg);
        $this->assertStringContainsString('>予想 290〜340億円</text>', $svg);
        $this->assertStringContainsString('>実績 3日間 58億</text>', $svg);
        $this->assertSame(3, substr_count($svg, 'stroke="#9ca3af"'), '順位の横線は3本まで');
        $this->assertStringNotContainsString('<script', $svg);

        $html = TrendForecastChart::html($model);
        $this->assertStringContainsString('<figure class="movie-trend"', $html);
        // 広い画面用はグラフの右に作品名まで、スマホ用はグラフの下に作品名を並べる
        $this->assertStringContainsString('viewBox="0 0 880 400"', $html);
        $this->assertStringContainsString('>3位 3位作品 316億</text>', $html);
        $this->assertStringContainsString('<li><strong>3位</strong> 3位作品 316億</li>', $html);
        preg_match_all('/<title id="([^"]+)"/', $html, $ids);
        $this->assertSame(['trend-jp-target-wide-title', 'trend-jp-target-title'], $ids[1]);
        $this->assertStringNotContainsString('href=', $html, '出典は畳んだ中に置く');

        $details = TrendForecastChart::detailsItems($model);
        $this->assertStringContainsString('href="https://example.com/day1"', $details);
        $this->assertStringContainsString('下の2本の「累計÷最終」の平均の形を借りました', $details);
        $this->assertStringNotContainsString('途中の形はイメージ', $details);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('chartWidths')]
    public function test_svg_text_is_one_size_fits_and_stays_off_the_band(bool $wide, int $width): void
    {
        $svg = TrendForecastChart::svg(TrendForecastChart::build($this->trend(), $this->forecast(), $this->ranking()), $wide);

        preg_match('/<polygon points="([^"]+)"/', $svg, $m);
        $band = array_map(fn (string $p) => array_map('floatval', explode(',', $p)), explode(' ', $m[1]));
        preg_match_all('/<text x="([\d.]+)" y="([\d.]+)"(?: text-anchor="(\w+)")? font-size="(\d+)"[^>]*>([^<]+)<\/text>/u', $svg, $texts, PREG_SET_ORDER);
        $this->assertCount(substr_count($svg, '<text '), $texts);

        // 文字はすべて15単位（スマホの表示幅およそ340pxで実寸14px前後）
        $this->assertSame(['15'], array_values(array_unique(array_column($texts, 4))));

        $boxes = [];
        foreach ($texts as [, $x, $y, $anchor, , $text]) {
            // 全角1文字・半角0.62文字・空白0.3文字で見積もる
            $w = 15 * array_sum(array_map(fn (string $c) => $c === ' ' ? 0.3 : (strlen($c) === 1 ? 0.62 : 1.0), mb_str_split($text)));
            $left = (float) $x - match ($anchor) {
                'end' => $w,
                'middle' => $w / 2,
                default => 0,
            };
            $this->assertGreaterThanOrEqual(0, $left, $text);
            $this->assertLessThanOrEqual($width, $left + $w, $text);
            if (preg_match('/位|予想/u', $text) === 1) {
                $boxes[$text] = [$left, (float) $y - 13, $left + $w, (float) $y + 2];
            }
        }

        // 順位のラベルと「予想」の文字は、帯にも互いにも重ならない
        $this->assertCount(4, $boxes);
        foreach ($boxes as $text => [$x1, $y1, $x2, $y2]) {
            for ($px = $x1; $px <= $x2; $px += 2) {
                for ($py = $y1; $py <= $y2; $py += 2) {
                    $this->assertFalse($this->inPolygon($px, $py, $band), $text.' が帯に重なっています');
                }
            }
            foreach ($boxes as $other => $b) {
                $this->assertFalse($other !== $text && $x1 < $b[2] && $b[0] < $x2 && $y1 < $b[3] && $b[1] < $y2, $text.' と '.$other);
            }
        }
    }

    /**
     * @return array<string, array{bool, int}>
     */
    public static function chartWidths(): array
    {
        return ['スマホ用' => [false, 360], '広い画面用' => [true, 880]];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $polygon
     */
    private function inPolygon(float $x, float $y, array $polygon): bool
    {
        $inside = false;
        $count = count($polygon);
        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            [$xi, $yi] = $polygon[$i];
            [$xj, $yj] = $polygon[$j];
            if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    public function test_build_flattens_scenarios_already_passed_by_latest_value(): void
    {
        $auto = [['at' => '2027-01-20T03:00:00+09:00', 'boxOffice' => 300 * self::OKU]];
        $trend = $this->trend();
        $model = TrendForecastChart::build($trend, $this->forecast(), $this->ranking(), [
            ['at' => '2026-12-20T03:00:00+09:00', 'boxOffice' => 150 * self::OKU],
            ...$auto,
        ]);

        $this->assertSame('auto', $model['start']['kind']);
        $this->assertTrue($model['scenarios']['low']['reached']);
        $this->assertSame(300 * self::OKU, $model['scenarios']['low']['endAmount']);
        $this->assertFalse($model['scenarios']['mid']['reached']);
        $details = TrendForecastChart::detailsItems($model);
        $this->assertStringContainsString('すでに低め', $details);
        $this->assertStringContainsString('白抜きの点までの線: ', $details);
        $this->assertStringContainsString('>実績 48日間 300億</text>', TrendForecastChart::svg($model));
    }

    public function test_build_rejects_missing_release_date(): void
    {
        $trend = $this->trend();
        unset($trend['releaseDate']);
        $this->expectException(InvalidArgumentException::class);
        TrendForecastChart::build($trend, $this->forecast(), $this->ranking());
    }

    #[DataProvider('repositoryForecasts')]
    public function test_repository_trend_config_is_valid(ForecastMarket $market, string $movieId): void
    {
        $path = __DIR__.'/../../../data/forecasts/'.$market->value.'.json';
        $entry = OpeningForecast::load($path, $market)[$movieId] ?? null;
        $this->assertNotNull($entry);
        $trend = $entry['trend'];

        $actuals = TrendForecastChart::validateActuals($trend['actuals'], $trend['releaseDate'], $market);
        $this->assertContains($entry['latest']['amount'], array_column($actuals, 'amount'), '予想の基準の値が実績にもあること');

        $shape = TrendForecastChart::curveShape($trend['curve'], $trend['axisDays']);
        $this->assertFalse($shape['isImage']);
        $this->assertCount(count($trend['curve']['films']), $shape['films'], '曲線の材料の作品はすべて使える形であること');
        $comparableTitles = array_column($entry['comparables'], 'title');
        foreach ($trend['curve']['films'] as $film) {
            $this->assertContains($film['title'], $comparableTitles, '曲線は比べた作品から借りる');
        }
        $this->assertStringStartsWith('https://', $trend['autoSource']['url']);
    }

    /**
     * @return array<string, array{ForecastMarket, string}>
     */
    public static function repositoryForecasts(): array
    {
        return [
            'VIVANT（日本）' => [ForecastMarket::Japan, 'jp-tmdb-1653140'],
            'ドゥームズデイ（世界）' => [ForecastMarket::Global, 'tmdb-1003596'],
        ];
    }

    public function test_global_market_uses_dollars_and_one_decimal(): void
    {
        $global = ForecastMarket::Global;
        $this->assertSame('29.2億', TrendForecastChart::okuShort(2_923_706_026, $global));
        $this->assertSame('30億', TrendForecastChart::okuShort(3_000_000_000, $global));
        $this->assertSame('9.77億ドル', TrendForecastChart::oku(977_200_000, $global));

        $this->expectException(InvalidArgumentException::class);
        TrendForecastChart::validateActuals(
            [['date' => '2026-12-04', 'amount' => 12_000_000_000, 'sources' => [['url' => 'https://example.com/x']]]],
            '2026-12-04',
            $global,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function actuals(): array
    {
        return [
            ['date' => '2026-12-04', 'amount' => 19 * self::OKU, 'label' => '初日 19億円', 'announcedBy' => '配給', 'sources' => [['name' => '発表1', 'url' => 'https://example.com/day1']]],
            ['date' => '2026-12-06', 'amount' => 5_811_000_000, 'label' => '公開3日間', 'sources' => [['name' => '発表2', 'url' => 'https://example.com/day3']]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function curve(): array
    {
        $src = [['name' => '報道', 'url' => 'https://example.com/m']];

        return [
            'assumedFinalDay' => 150,
            'films' => [
                ['title' => '過去作A', 'finalAmount' => 100 * self::OKU, 'finalDay' => 120, 'milestones' => [
                    ['day' => 3, 'amount' => 20 * self::OKU, 'sources' => $src],
                    ['day' => 10, 'amount' => 50 * self::OKU, 'sources' => $src],
                ]],
                ['title' => '過去作B', 'finalAmount' => 50 * self::OKU, 'finalDay' => null, 'milestones' => [
                    ['day' => 3, 'amount' => 10 * self::OKU, 'sources' => $src],
                    ['day' => 10, 'amount' => 25 * self::OKU, 'sources' => $src],
                ]],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function trend(): array
    {
        return [
            'releaseDate' => '2026-12-04',
            'axisDays' => 120,
            'actuals' => $this->actuals(),
            'autoSource' => ['name' => 'Wikipedia', 'url' => 'https://ja.wikipedia.org/wiki/x'],
            'curve' => $this->curve(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function forecast(): array
    {
        return [
            'movieId' => 'jp-target',
            'title' => '対象作品',
            'scenarios' => [
                'low' => ['amount' => 285 * self::OKU],
                'mid' => ['amount' => 315 * self::OKU],
                'high' => ['amount' => 342 * self::OKU],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ranking(): array
    {
        return [
            ['id' => 'a', 'title' => '1位作品', 'boxOffice' => 407 * self::OKU],
            ['id' => 'b', 'title' => '2位作品', 'boxOffice' => 403 * self::OKU],
            ['id' => 'c', 'title' => '3位作品', 'boxOffice' => 316 * self::OKU],
            ['id' => 'd', 'title' => '4位作品', 'boxOffice' => 277 * self::OKU],
            ['id' => 'jp-target', 'title' => '対象作品', 'boxOffice' => 58 * self::OKU],
        ];
    }
}
