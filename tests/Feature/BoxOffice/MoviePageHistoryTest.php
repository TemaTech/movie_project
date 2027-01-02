<?php

namespace Tests\Feature\BoxOffice;

use App\Console\Commands\ExportStaticSite;
use App\Models\GlobalMovie;
use App\Models\JapaneseMovie;
use App\Services\BoxOffice\Insights;
use App\Services\Series\RelatedMovies;
use DateTimeImmutable;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

class MoviePageHistoryTest extends TestCase
{
    public function test_trajectory_svg_requires_two_distinct_points(): void
    {
        $command = $this->app->make(ExportStaticSite::class);

        $this->assertSame('', $this->invoke($command, 'trajectorySvg', [[
            'at' => '2026-08-01T03:00:00+09:00',
            'boxOffice' => 4_000_000_000,
        ]], true));

        $this->assertSame('', $this->invoke($command, 'trajectorySvg', [
            ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 5_000_000_000],
            ['at' => '2026-08-10T03:00:00+09:00', 'boxOffice' => 5_000_000_000],
        ], true));

        $svg = $this->invoke($command, 'trajectorySvg', [
            ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 4_000_000_000],
            ['at' => '2026-08-10T03:00:00+09:00', 'boxOffice' => 6_000_000_000],
        ], true, '2026-08-01');

        $this->assertStringContainsString('movie-chart-frame is-wide', $svg);
        $this->assertStringContainsString('>8/1<', $svg);
        $this->assertStringContainsString('>8/10<', $svg);
        $this->assertStringContainsString('2026/8/10（公開9日）', $svg);
        $this->assertStringContainsString('2026/8/1（公開当日）', $svg);
        $this->assertStringNotContainsString('>当日<', $svg);
        $this->assertStringContainsString('movie-chart-tip', $svg);
        $this->assertStringContainsString('data-y-zoomed="1"', $svg);
        $this->assertDoesNotMatchRegularExpression('/class="movie-chart-guide-label">0億円</', $svg);
        $this->assertMatchesRegularExpression('/class="movie-chart-guide-label">50億円</', $svg);
        $this->assertDoesNotMatchRegularExpression('/class="movie-chart-guide-label">[^<]*\.\d/', $svg);
        $this->assertMatchesRegularExpression(
            '/<text x="70\.0" y="[0-9.]+" text-anchor="start" class="movie-chart-point-label">/',
            $svg,
        );
        $this->assertMatchesRegularExpression(
            '/<text x="622\.0" y="[0-9.]+" text-anchor="end" class="movie-chart-point-label">/',
            $svg,
        );

        $globalSvg = $this->invoke($command, 'trajectorySvg', [
            ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 400_000_000],
            ['at' => '2026-08-10T03:00:00+09:00', 'boxOffice' => 600_000_000],
        ], false, '2026-08-01');
        $this->assertStringContainsString('data-y-zoomed="1"', $globalSvg);
        $this->assertDoesNotMatchRegularExpression('/class="movie-chart-guide-label">0億ドル</', $globalSvg);
        $this->assertMatchesRegularExpression('/class="movie-chart-guide-label">5億ドル</', $globalSvg);
        $this->assertDoesNotMatchRegularExpression('/class="movie-chart-guide-label">[^<]*\.\d/', $globalSvg);

        $wide = $this->invoke($command, 'trajectorySvg', [
            ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 1_000_000_000],
            ['at' => '2026-08-10T03:00:00+09:00', 'boxOffice' => 8_000_000_000],
        ], true, '2026-08-01');
        $this->assertDoesNotMatchRegularExpression('/data-y-zoomed=/', $wide);
        $this->assertMatchesRegularExpression('/class="movie-chart-guide-label">0億円</', $wide);

        $clustered = $this->invoke($command, 'trajectorySvg', [
            ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 4_000_000_000],
            ['at' => '2026-08-03T03:00:00+09:00', 'boxOffice' => 4_500_000_000],
            ['at' => '2026-08-20T03:00:00+09:00', 'boxOffice' => 6_000_000_000],
            ['at' => '2026-08-22T03:00:00+09:00', 'boxOffice' => 6_200_000_000],
        ], true, '2026-08-01');
        foreach (['8/1', '8/3', '8/20', '8/22'] as $date) {
            $this->assertStringContainsString('>'.$date.'<', $clustered);
        }
    }

    public function test_trajectory_axis_labels_announcement_dates_and_skips_overlaps(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $revival = $this->invoke($command, 'trajectorySvg', [
            ['at' => '2026-08-15T03:00:00+09:00', 'boxOffice' => 2_799_000_000],
            ['at' => '2026-09-29T03:00:00+09:00', 'boxOffice' => 2_885_000_000],
            ['at' => '2026-10-13T03:00:00+09:00', 'boxOffice' => 2_927_000_000],
            ['at' => '2026-10-22T03:00:00+09:00', 'boxOffice' => 2_939_000_000],
        ], false, '2026-09-25');

        foreach (['8/15', '9/29', '10/13', '10/22'] as $date) {
            $this->assertStringContainsString('>'.$date.'<', $revival, $date.' が横軸にない');
        }
        $this->assertStringContainsString('2026/9/29（公開4日）', $revival);
        $this->assertStringContainsString('2026/10/13（公開18日）', $revival);
        $this->assertStringContainsString('2026/8/15', $revival);
        $this->assertStringNotContainsString('2026/8/15（公開当日）', $revival);
        $this->assertStringNotContainsString('>4日<', $revival);
        $this->assertStringNotContainsString('>当日<', $revival);

        $dense = [];
        for ($day = 1; $day <= 20; $day++) {
            $dense[] = [
                'at' => sprintf('2026-08-%02dT03:00:00+09:00', $day),
                'boxOffice' => 4_000_000_000 + $day * 50_000_000,
            ];
        }
        $svg = $this->invoke($command, 'trajectorySvg', $dense, true, '2026-08-01');
        preg_match_all(
            '/<text x="([0-9.]+)" y="314" text-anchor="(?:start|middle|end)" class="movie-chart-axis">([^<]+)/',
            $svg,
            $axis,
            PREG_SET_ORDER,
        );
        $labels = array_column($axis, 2);
        $this->assertContains('8/1', $labels);
        $this->assertContains('8/20', $labels);
        $this->assertNotContains('8/2', $labels);
        $this->assertLessThan(count($dense), count($labels));
        $xs = array_map(fn (array $row): float => (float) $row[1], $axis);
        for ($i = 1; $i < count($xs); $i++) {
            $this->assertGreaterThanOrEqual(28, $xs[$i] - $xs[$i - 1]);
        }
    }

    public function test_old_film_day_labels_use_original_release_and_collapse_same_date(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $svg = $this->invoke($command, 'trajectorySvg', [
            ['at' => '2026-08-15T03:40:40+09:00', 'boxOffice' => 2_799_439_100],
            ['at' => '2026-09-27T20:10:40+09:00', 'boxOffice' => 2_810_639_100],
            ['at' => '2026-09-29T07:52:06+09:00', 'boxOffice' => 2_885_439_100],
            ['at' => '2026-10-04T03:15:00+09:00', 'boxOffice' => 2_891_000_000],
            ['at' => '2026-10-04T21:15:00+09:00', 'boxOffice' => 2_892_000_000],
        ], false, '2019-04-24');

        $this->assertStringNotContainsString('公開当日', $svg);
        $this->assertStringContainsString('2026/8/15（公開2670日）', $svg);
        $this->assertStringContainsString('2026/9/27（公開2713日）', $svg);
        $this->assertStringContainsString('2026/9/29（公開2715日）', $svg);
        $this->assertStringContainsString('2026/10/4（公開2720日）', $svg);
        preg_match_all('/class="movie-chart-hit is-self[ "]/', $svg, $hits);
        $this->assertCount(4, $hits[0]);
        $this->assertStringContainsString('28.92億ドル', $svg);
        $this->assertStringNotContainsString('28.91億ドル', $svg);

        $peer = $this->invoke($command, 'chartRows', [
            ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 400_000_000],
            ['at' => '2026-08-20T03:00:00+09:00', 'boxOffice' => 800_000_000],
        ], '2026-08-01', 'day', false);
        $series = new ReflectionProperty($command, 'activeSeries');
        $series->setAccessible(true);
        $series->setValue($command, [
            'japan' => [],
            'global' => [[
                'key' => 'tmdb-new',
                'title' => '新作',
                'color' => '#7dd3fc',
                'points' => $peer,
            ]],
        ]);

        $html = $this->invoke($command, 'trajectorySection', [
            'title' => 'アベンジャーズ／エンドゲーム',
            'isActive' => true,
            'id' => 'tmdb-299534',
            'pageHistory' => [
                'seriesKey' => 'tmdb-299534',
                'sparkline' => [
                    ['at' => '2026-08-15T03:40:40+09:00', 'boxOffice' => 2_799_439_100],
                    ['at' => '2026-10-04T03:15:00+09:00', 'boxOffice' => 2_891_000_000],
                    ['at' => '2026-10-04T21:15:00+09:00', 'boxOffice' => 2_892_000_000],
                ],
                'releaseDate' => '2019-04-24',
                'releaseDatePrecision' => 'day',
            ],
        ], false);
        $this->assertStringContainsString('公開2670日', $html);
        $this->assertStringContainsString('>2720日<', $html);
        $this->assertStringNotContainsString('公開当日', $html);
        $this->assertStringNotContainsString('公開中と比較', $html);
        preg_match_all('/<th scope="row">2026\/10\/4<\/th>/', $html, $tableDates);
        $this->assertCount(1, $tableDates[0]);
    }

    public function test_new_release_keeps_opening_day_labels_and_can_compare(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $newFilm = $this->invoke($command, 'chartRows', [
            ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 400_000_000],
            ['at' => '2026-08-20T03:00:00+09:00', 'boxOffice' => 800_000_000],
        ], '2026-08-01', 'day', false);
        $peer = $this->invoke($command, 'chartRows', [
            ['at' => '2026-07-20T03:00:00+09:00', 'boxOffice' => 300_000_000],
            ['at' => '2026-08-10T03:00:00+09:00', 'boxOffice' => 600_000_000],
        ], '2026-07-20', 'day', false);

        $series = new ReflectionProperty($command, 'activeSeries');
        $series->setAccessible(true);
        $series->setValue($command, [
            'japan' => [],
            'global' => [[
                'key' => 'tmdb-peer',
                'title' => '同時期の新作',
                'color' => '#7dd3fc',
                'points' => $peer,
            ]],
        ]);

        $html = $this->invoke($command, 'trajectorySection', [
            'title' => '新作',
            'isActive' => true,
            'id' => 'tmdb-new',
            'pageHistory' => [
                'seriesKey' => 'tmdb-new',
                'sparkline' => [
                    ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 400_000_000],
                    ['at' => '2026-08-20T03:00:00+09:00', 'boxOffice' => 800_000_000],
                ],
                'releaseDate' => '2026-08-01',
                'releaseDatePrecision' => 'day',
            ],
        ], false);

        $this->assertStringContainsString('2026/8/1（公開当日）', $html);
        $this->assertStringContainsString('2026/8/20（公開19日）', $html);
        $this->assertStringContainsString('公開中と比較', $html);
        $this->assertStringContainsString('公開日数を揃えて比較しています。', $html);
        $this->assertCount(2, $newFilm);
        $this->assertSame(0, $newFilm[0]['day']);
        $this->assertSame(19, $newFilm[1]['day']);
    }

    public function test_trajectory_svg_zooms_when_totals_stay_in_a_narrow_band(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $points = [
            ['at' => '2026-10-01T03:00:00+09:00', 'boxOffice' => 2_790_000_000],
            ['at' => '2026-10-02T03:00:00+09:00', 'boxOffice' => 2_811_000_000],
            ['at' => '2026-10-06T03:00:00+09:00', 'boxOffice' => 2_885_000_000],
            ['at' => '2026-10-10T03:00:00+09:00', 'boxOffice' => 2_890_000_000],
            ['at' => '2026-10-11T03:00:00+09:00', 'boxOffice' => 2_920_000_000],
            ['at' => '2026-10-12T03:00:00+09:00', 'boxOffice' => 2_926_000_000],
            ['at' => '2026-10-18T03:00:00+09:00', 'boxOffice' => 2_927_000_000],
            ['at' => '2026-10-24T03:00:00+09:00', 'boxOffice' => 2_939_000_000],
        ];
        $svg = $this->invoke($command, 'trajectorySvg', $points, false, '2026-10-01');

        $this->assertStringContainsString('data-y-zoomed="1"', $svg);
        $this->assertStringContainsString('変化が見える範囲に拡大', $svg);
        foreach (['0億ドル', '5億ドル', '10億ドル', '15億ドル', '20億ドル', '25億ドル'] as $hidden) {
            $this->assertStringNotContainsString('class="movie-chart-guide-label">'.$hidden, $svg);
        }
        $this->assertStringContainsString('class="movie-chart-guide-label">28億ドル', $svg);
        $this->assertStringContainsString('class="movie-chart-guide-label">29億ドル', $svg);

        preg_match_all(
            '/<text x="([0-9.]+)" y="([0-9.]+)" text-anchor="(?:start|middle|end)" class="movie-chart-point-label">([^<]+)/',
            $svg,
            $labels,
            PREG_SET_ORDER,
        );
        $shown = array_column($labels, 3);
        $this->assertContains('27.90億', $shown);
        $this->assertContains('29.39億', $shown);
        $this->assertLessThan(count($points), count($shown));
        for ($i = 0; $i < count($labels); $i++) {
            for ($j = $i + 1; $j < count($labels); $j++) {
                $dx = abs((float) $labels[$i][1] - (float) $labels[$j][1]);
                $dy = abs((float) $labels[$i][2] - (float) $labels[$j][2]);
                $this->assertTrue(
                    $dx >= 46 || $dy >= 16,
                    $labels[$i][3].' と '.$labels[$j][3].' が重なっています',
                );
            }
        }

        $html = $this->invoke($command, 'trajectorySection', [
            'title' => 'エンドゲーム',
            'isActive' => false,
            'pageHistory' => [
                'sparkline' => $points,
                'releaseDate' => '2026-10-01',
                'releaseDatePrecision' => 'day',
            ],
        ], false);
        $this->assertStringContainsString('縦軸は変化が見える範囲に拡大しています。', $html);
        $this->assertStringNotContainsString('横軸は公開からの日数', $html);
        $this->assertStringNotContainsString('点に触れると', $html);
    }

    public function test_point_labels_do_not_cover_nearby_dots(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $svg = $this->invoke($command, 'trajectorySvg', [
            ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 1_000_000_000],
            ['at' => '2026-09-01T03:00:00+09:00', 'boxOffice' => 2_233_000_000],
            ['at' => '2026-09-03T03:00:00+09:00', 'boxOffice' => 2_333_000_000],
            ['at' => '2026-09-20T03:00:00+09:00', 'boxOffice' => 2_335_000_000],
        ], false, '2026-07-01');

        preg_match_all(
            '/<circle cx="([0-9.]+)" cy="([0-9.]+)" r="([0-9.]+)" class="movie-chart-dot/',
            $svg,
            $dots,
            PREG_SET_ORDER,
        );
        preg_match_all(
            '/<text x="([0-9.]+)" y="([0-9.]+)" text-anchor="(start|middle|end)" class="movie-chart-point-label">([^<]+)/',
            $svg,
            $labels,
            PREG_SET_ORDER,
        );
        $shown = array_column($labels, 4);
        $this->assertContains('22.33億', $shown);
        $this->assertContains('23.33億', $shown);

        foreach ($labels as $label) {
            $width = $this->invoke($command, 'chartLabelWidth', $label[4]) + 6;
            $rect = $this->invoke($command, 'chartLabelRect', (float) $label[1], (float) $label[2], $width, $label[3]);
            $rect[0] -= 2;
            $rect[1] -= 2;
            $rect[2] += 2;
            $rect[3] += 2;
            foreach ($dots as $dot) {
                $px = (float) $dot[1];
                $py = (float) $dot[2];
                $nearestX = min(max($px, $rect[0]), $rect[2]);
                $nearestY = min(max($py, $rect[1]), $rect[3]);
                $distance = hypot($px - $nearestX, $py - $nearestY);
                $this->assertGreaterThanOrEqual(
                    (float) $dot[3] + 2,
                    $distance,
                    $label[4].' が丸点に被っています',
                );
            }
        }
    }

    public function test_trajectory_svg_collapses_display_equal_totals(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $svg = $this->invoke($command, 'trajectorySvg', [
            ['at' => '2026-08-17T09:49:11+09:00', 'boxOffice' => 2_021_832_000],
            ['at' => '2026-08-31T21:08:06+09:00', 'boxOffice' => 2_332_508_000],
            ['at' => '2026-09-01T09:21:14+09:00', 'boxOffice' => 2_333_326_398],
        ], false, '2026-07-29');

        preg_match_all('/class="movie-chart-point-label">([^<]+)/', $svg, $labels);
        $this->assertSame(['20.22億', '23.33億'], $labels[1]);
        $this->assertStringContainsString('2026/8/31（公開33日）', $svg);
        $this->assertStringNotContainsString('2026/9/1', $svg);
    }

    public function test_trajectory_section_does_not_show_a_drop_after_a_downward_revision(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $now = new DateTimeImmutable('2026-10-24T12:00:00+09:00');
        $michael = Insights::compute('global', [[
            'key' => 'tmdb-936075',
            'title' => 'Michael／マイケル',
            'boxOffice' => 1_028_703_388,
            'isActive' => false,
        ]], [
            'tmdb-936075' => [
                ['key' => 'tmdb-936075', 'observedAt' => '2026-08-15T03:40:40+09:00', 'boxOffice' => 1_021_000_000, 'isActive' => true],
                ['key' => 'tmdb-936075', 'observedAt' => '2026-08-29T21:20:28+09:00', 'boxOffice' => 1_032_616_139, 'isActive' => true],
                ['key' => 'tmdb-936075', 'observedAt' => '2026-09-23T19:36:23+09:00', 'boxOffice' => 1_042_616_139, 'isActive' => true],
                ['key' => 'tmdb-936075', 'observedAt' => '2026-10-12T23:04:36+09:00', 'boxOffice' => 1_028_703_388, 'isActive' => true, 'correction' => true],
                ['key' => 'tmdb-936075', 'observedAt' => '2026-10-23T01:25:41+09:00', 'boxOffice' => 1_028_703_388, 'isActive' => false],
            ],
        ], [], $now)['movies']['tmdb-936075'];

        $html = $this->invoke($command, 'trajectorySection', [
            'title' => 'Michael／マイケル',
            'isActive' => false,
            'pageHistory' => [
                'sparkline' => $michael['sparkline'],
                'releaseDate' => '2026-01-31',
                'releaseDatePrecision' => 'day',
            ],
        ], false);

        $this->assertStringContainsString('10.21億ドル', $html);
        $this->assertStringContainsString('10.29億ドル', $html);
        $this->assertStringContainsString('+0.08億ドル', $html);
        $this->assertStringNotContainsString('10.43億ドル', $html);
        $this->assertStringNotContainsString('−', $html);
        $this->assertStringNotContainsString('is-down', $html);
        preg_match_all('/<td class="is-amount">([^<]+)/', $html, $amounts);
        $this->assertSame(['10.29億ドル', '10.21億ドル'], $amounts[1]);
        preg_match_all('/<td class="is-delta(?: is-up)?">([^<]+)/', $html, $deltas);
        $this->assertSame(['+0.08億ドル', '—'], $deltas[1]);

        $jedi = Insights::compute('japan', [[
            'key' => 'jp-tmdb-1892',
            'title' => 'スター・ウォーズ/ジェダイの復讐',
            'boxOffice' => 5_340_000_000,
            'isActive' => false,
        ]], [
            'jp-tmdb-1892' => [
                ['key' => 'jp-tmdb-1892', 'observedAt' => '2026-08-15T03:40:12+09:00', 'boxOffice' => 6_330_000_000, 'isActive' => false],
                ['key' => 'jp-tmdb-1892', 'observedAt' => '2026-10-01T21:10:32+09:00', 'boxOffice' => 5_340_000_000, 'isActive' => false, 'correction' => true],
            ],
        ], [], $now)['movies']['jp-tmdb-1892'];
        $jediHtml = $this->invoke($command, 'trajectorySection', [
            'title' => 'スター・ウォーズ/ジェダイの復讐',
            'isActive' => false,
            'pageHistory' => [
                'sparkline' => $jedi['sparkline'],
                'releaseDate' => '1983-07-02',
                'releaseDatePrecision' => 'day',
            ],
        ], true);
        $this->assertSame('', $jediHtml);
        $this->assertSame(5_340_000_000, $jedi['sparkline'][0]['boxOffice']);
    }

    public function test_trajectory_section_includes_day_and_total_table(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $html = $this->invoke($command, 'trajectorySection', [
            'title' => 'テスト作品',
            'isActive' => false,
            'pageHistory' => [
                'sparkline' => [
                    ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 4_000_000_000],
                    ['at' => '2026-08-10T03:00:00+09:00', 'boxOffice' => 4_100_000_000],
                    ['at' => '2026-08-20T03:00:00+09:00', 'boxOffice' => 6_000_000_000],
                ],
                'releaseDate' => '2026-08-01',
                'releaseDatePrecision' => 'day',
            ],
        ], true);

        $this->assertStringContainsString('movie-chart-table', $html);
        $this->assertStringContainsString('増分は前回発表との差。', $html);
        $this->assertStringNotContainsString('日数と累計の対応です', $html);
        $this->assertStringContainsString('公開日数', $html);
        $this->assertStringContainsString('>当日<', $html);
        $this->assertStringContainsString('>9日<', $html);
        $this->assertStringContainsString('>19日<', $html);
        $this->assertStringContainsString('40.0億円', $html);
        $this->assertStringContainsString('41.0億円', $html);
        $this->assertStringContainsString('60.0億円', $html);
        $this->assertStringContainsString('+1.0億円', $html);
        $this->assertStringContainsString('+19.0億円', $html);
        preg_match('/<tbody>(.*?)<\/tbody>/s', $html, $body);
        $this->assertMatchesRegularExpression('/^<tr class="is-latest">.*?>19日</s', $body[1]);
        $this->assertMatchesRegularExpression('/>19日<.*?>9日<.*?>当日</s', $body[1]);

        $elapsed = $this->invoke($command, 'trajectorySection', [
            'title' => '年のみ',
            'isActive' => false,
            'pageHistory' => [
                'sparkline' => [
                    ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 400_000_000],
                    ['at' => '2026-08-04T03:00:00+09:00', 'boxOffice' => 410_000_000],
                ],
                'releaseDate' => '2026',
                'releaseDatePrecision' => 'year',
            ],
        ], false);

        $this->assertStringContainsString('横軸は最初の観測からの日数です。', $elapsed);
        $this->assertStringContainsString('経過日数', $elapsed);
        $this->assertStringContainsString('>初日<', $elapsed);
        $this->assertStringContainsString('>3日<', $elapsed);
        preg_match('/<tbody>(.*?)<\/tbody>/s', $elapsed, $elapsedBody);
        $this->assertMatchesRegularExpression('/^<tr class="is-latest">.*?>3日<.*?>初日</s', $elapsedBody[1]);
        $this->assertStringContainsString('4.00億ドル', $elapsed);
        $this->assertStringContainsString('4.10億ドル', $elapsed);
        $this->assertStringContainsString('+0.10億ドル', $elapsed);
    }

    public function test_trajectory_table_shows_small_nonzero_delta_instead_of_zero(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $html = $this->invoke($command, 'trajectorySection', [
            'title' => '小さな伸び',
            'isActive' => true,
            'pageHistory' => [
                'sparkline' => [
                    ['at' => '2026-12-01T03:00:00+09:00', 'boxOffice' => 636_400_000],
                    ['at' => '2026-12-02T03:00:00+09:00', 'boxOffice' => 636_600_000],
                ],
                'releaseDate' => '2026-06-01',
                'releaseDatePrecision' => 'day',
            ],
        ], false);

        $this->assertStringContainsString('6.36億ドル', $html);
        $this->assertStringContainsString('6.37億ドル', $html);
        $this->assertStringContainsString('+20万ドル', $html);
        $this->assertStringNotContainsString('+0.00億ドル', $html);
        preg_match_all('/<td class="is-delta(?: is-up)?">([^<]+)/', $html, $deltas);
        $this->assertSame(['+20万ドル', '—'], $deltas[1]);
    }

    public function test_revenue_label_keeps_small_nonzero_box_office(): void
    {
        $command = $this->app->make(ExportStaticSite::class);

        $this->assertSame('1,465ドル', $this->invoke($command, 'revenueLabel', 1_465, false, false));
        $this->assertSame('10万ドル', $this->invoke($command, 'revenueLabel', 100_000, false, false));
        $this->assertSame('0.01億ドル', $this->invoke($command, 'revenueLabel', 1_000_000, false, false));
        $this->assertSame('22万円', $this->invoke($command, 'yenLabel', 219_750));
        $this->assertSame('1,465ドル', $this->invoke($command, 'usdLabel', 1_465));
        $this->assertSame('不明', $this->invoke($command, 'yenLabel', 0));
        $this->assertSame('不明', $this->invoke($command, 'usdLabel', 0));
    }

    public function test_movie_data_formats_small_global_revenue(): void
    {
        config(['box_office.usd_jpy' => 150]);
        $command = $this->app->make(ExportStaticSite::class);
        $movie = new GlobalMovie([
            'movie_id' => 'tmdb-1',
            'tmdb_id' => 1,
            'title' => '小さな公開の作品',
            'box_office' => 120_000,
            'genres' => [],
            'is_active' => false,
        ]);

        $payload = $this->invoke($command, 'movieData', $movie, null, false, false);

        $this->assertSame('12万ドル', $payload['revenue']);
        $this->assertSame('0.2億円', $payload['revenueYen']);
        $this->assertSame(120_000, $payload['boxOffice']);
    }

    public function test_movie_data_treats_implausibly_small_global_revenue_as_unknown(): void
    {
        config(['box_office.usd_jpy' => 150]);
        $command = $this->app->make(ExportStaticSite::class);
        // TMDB に入っていた『ライオン・キング3 ハクナ・マタタ』（ビデオ発売）の世界興収
        $movie = new GlobalMovie([
            'movie_id' => 'tmdb-11430',
            'tmdb_id' => 11430,
            'title' => 'ライオン・キング3 ハクナ・マタタ',
            'box_office' => 1_465,
            'genres' => [],
            'is_active' => false,
        ]);

        $payload = $this->invoke($command, 'movieData', $movie, null, false, false);

        $this->assertSame('不明', $payload['revenue']);
        $this->assertNull($payload['revenueYen']);
        $this->assertSame(0, $payload['boxOffice']);
        $this->assertTrue($payload['amountWithheld']);
        $this->assertSame('0.0', $payload['revenueBillion']);
        $this->assertStringNotContainsString('1,465', json_encode($payload, JSON_UNESCAPED_UNICODE));

        // 境目: 99,999ドルは不明、100,000ドルは出す
        $movie->box_office = 99_999;
        $this->assertSame('不明', $this->invoke($command, 'movieData', $movie, null, false, false)['revenue']);
        $movie->box_office = 100_000;
        $this->assertSame('10万ドル', $this->invoke($command, 'movieData', $movie, null, false, false)['revenue']);
        $this->assertFalse($this->invoke($command, 'movieData', $movie, null, false, false)['amountWithheld']);

        // 元から 0 の作品と仮の値は「金額を外した作品」にしない（検索から外す今の決まりのまま）
        foreach ([0, 1_000_000_000] as $usd) {
            $movie->box_office = $usd;
            $this->assertFalse($this->invoke($command, 'movieData', $movie, null, false, false)['amountWithheld'], (string) $usd);
        }
    }

    public function test_movie_data_keeps_small_japan_box_office_in_yen(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $movie = new JapaneseMovie([
            'movie_id' => 'jp-1',
            'title' => '日本の作品',
            'box_office' => 50_000,
            'genres' => [],
            'is_active' => false,
        ]);

        $payload = $this->invoke($command, 'movieData', $movie, 1, true, true);

        // 日本の興収は円（Wikipedia）なので、米ドルの基準は使わない
        $this->assertSame(50_000, $payload['boxOffice']);
        $this->assertNotSame('不明', $payload['revenue']);
    }

    public function test_movie_title_mentions_trajectory_only_when_the_section_is_shown(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $command = $this->app->make(ExportStaticSite::class);
        $movie = [
            'id' => 'jp-tmdb-1',
            'title' => 'テスト作品',
            'revenue' => '60.0億円',
            'boxOffice' => 6_000_000_000,
            'rank' => 5,
            'posterUrl' => '',
            'genres' => [],
            'pageHistory' => [
                'sparkline' => [
                    ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 4_000_000_000],
                    ['at' => '2026-08-20T03:00:00+09:00', 'boxOffice' => 6_000_000_000],
                ],
                'releaseDate' => '2026-08-01',
                'releaseDatePrecision' => 'day',
            ],
        ];

        $html = $this->invoke($command, 'moviePageHtml', $movie, true, sys_get_temp_dir(), []);
        $this->assertStringContainsString('<title>テスト作品 の興行収入 60.0億円・推移 | 日本ランキング第5位 - MUBIRAN</title>', $html);
        $this->assertStringContainsString('<h2>興収の推移</h2>', $html);
        $this->assertStringContainsString('<h1 class="movie-page-title">テスト作品の興行収入</h1>', $html);

        array_pop($movie['pageHistory']['sparkline']);
        $single = $this->invoke($command, 'moviePageHtml', $movie, true, sys_get_temp_dir(), []);
        $this->assertStringContainsString('<title>テスト作品 の興行収入 60.0億円 | 日本ランキング第5位 - MUBIRAN</title>', $single);
        $this->assertStringNotContainsString('興収の推移', $single);
    }

    public function test_movie_history_html_hides_next_target_for_first_place(): void
    {
        $command = $this->app->make(ExportStaticSite::class);

        $first = $this->invoke($command, 'movieHistoryHtml', [
            'momentum' => ['hasHistory' => false],
            'pageHistory' => [
                'sparkline' => [],
                'milestones' => [],
                'nextToOvertake' => null,
            ],
        ], true);
        $this->assertSame('', $first);

        $second = $this->invoke($command, 'movieHistoryHtml', [
            'momentum' => ['hasHistory' => false],
            'pageHistory' => [
                'sparkline' => [],
                'milestones' => [],
                'nextToOvertake' => [
                    'key' => 'jp-first',
                    'title' => '南極物語',
                    'rank' => 41,
                    'remainingLabel' => '2.1億円',
                ],
            ],
        ], true);

        $this->assertStringContainsString('次に抜く作品', $second);
        $this->assertStringContainsString('/movies/jp-first/', $second);
        $this->assertStringContainsString('南極物語', $second);
        $this->assertStringContainsString('第41位', $second);
        $this->assertStringContainsString('発表ベースの記録です', $second);
    }

    public function test_trajectory_section_draws_a_narrow_chart_for_phones_and_folds_the_table(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $html = $this->invoke($command, 'movieHistoryHtml', [
            'title' => 'テスト作品',
            'pageHistory' => [
                'sparkline' => [
                    ['at' => '2026-08-01T03:00:00+09:00', 'boxOffice' => 4_000_000_000],
                    ['at' => '2026-08-10T03:00:00+09:00', 'boxOffice' => 5_000_000_000],
                    ['at' => '2026-08-20T03:00:00+09:00', 'boxOffice' => 5_500_000_000],
                ],
                'milestones' => [['threshold' => 5_000_000_000, 'daysToReach' => 9]],
                'releaseDate' => '2026-08-01',
                'releaseDatePrecision' => 'day',
            ],
        ], true);

        $this->assertStringContainsString('movie-chart-frame is-wide', $html);
        $this->assertStringContainsString('movie-chart-frame is-narrow', $html);
        $this->assertStringContainsString('viewBox="0 0 320 318"', $html);
        // 片方を display:none にしてもグラデーションが消えないよう、id は別にする
        preg_match_all('/<linearGradient id="([^"]+)"/', $html, $ids);
        $this->assertSame(['chartFill-solo', 'chartFill-solo-narrow'], $ids[1]);
        $this->assertStringContainsString('<details class="movie-records"><summary>発表ごとの記録（3回分）</summary>', $html);
        $this->assertStringContainsString('<strong>50億円</strong>公開9日目に突破', $html);
        $this->assertStringContainsString('class="movie-chart-bar" style="width:100.0%"', $html);
        $this->assertStringContainsString('class="movie-chart-bar" style="width:50.0%"', $html);
    }

    public function test_pace_bars_show_growth_per_day_between_announcements(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $rows = fn (array $points) => $this->invoke($command, 'chartRows', array_map(
            fn (string $date, int $oku): array => ['at' => $date.'T03:00:00+09:00', 'boxOffice' => $oku * 100_000_000],
            array_keys($points),
            array_values($points),
        ), '2026-08-01', 'day', true);
        $perDay = fn (array $points): array => array_map(
            fn (array $pace): float => round($pace['perDay'] / 100_000_000, 2),
            $this->invoke($command, 'chartPaces', $rows($points)),
        );

        // 間隔が違っても日数で割る
        $this->assertSame([5.0, 2.0], $perDay(['2026-08-02' => 10, '2026-08-04' => 20, '2026-08-14' => 40]));
        // 比べる相手が無いときは出さない
        $this->assertSame([], $perDay(['2026-08-02' => 10, '2026-08-04' => 20]));
        // 下方修正から戻っただけの分は数えない
        $this->assertSame([5.0, 1.0], $perDay(['2026-08-02' => 10, '2026-08-04' => 20, '2026-08-05' => 15, '2026-08-06' => 20, '2026-08-07' => 21]));
        // 長い推移では1週間以上をまとめ、1日おきの発表だけ跳ね上がらない。半端な終わりは最後の棒に含める
        $this->assertSame([2.0, 1.0], $perDay([
            '2026-08-02' => 10, '2026-08-03' => 20, '2026-08-12' => 30, '2026-08-22' => 40, '2026-08-24' => 42,
        ]));

        $svg = $this->invoke($command, 'trajectorySvg', [
            ['at' => '2026-08-02T03:00:00+09:00', 'boxOffice' => 1_000_000_000],
            ['at' => '2026-08-04T03:00:00+09:00', 'boxOffice' => 2_000_000_000],
            ['at' => '2026-08-14T03:00:00+09:00', 'boxOffice' => 4_000_000_000],
        ], true, '2026-08-01');
        $this->assertStringContainsString('>1日あたりの伸び</text>', $svg);
        $this->assertStringContainsString('class="movie-chart-pace-label">+5億</text>', $svg);
        $this->assertSame(1, substr_count($svg, 'movie-chart-pace is-last'));
    }

    public function test_race_section_places_the_film_between_its_neighbours(): void
    {
        $this->travelTo('2026-08-20T12:00:00+09:00');
        $html = $this->raceHtml(['delta' => 1_000_000_000, 'daysSincePrev' => 1, 'dailyPaceLabel' => '1日10.0億円'], '2026-08-20T03:00:00+09:00');

        $this->assertStringContainsString('<h2>次に抜く作品</h2>', $html);
        $this->assertStringContainsString('前回の発表から1作品を抜きました。', $html);
        $this->assertStringContainsString('この伸びが続けば、次の発表で追い抜きそうです。', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="true"'));
        $this->assertMatchesRegularExpression('/is-self.*?>2<small>位/s', $html);
        $this->assertStringContainsString('あと5.0億円', $html);
        $this->assertStringContainsString('>抜いた<', $html);
        $this->assertStringContainsString('15.0億円下', $html);
        $this->assertStringNotContainsString('href="/movies/jp-self/"', $html);
    }

    public function test_race_pace_counts_from_the_day_the_gross_last_increased(): void
    {
        $this->travelTo('2026-08-20T12:00:00+09:00');

        // 残り5億円・1日1億円なら5日。増えた日から2日たっているので、あと3日
        $momentum = ['delta' => 100_000_000, 'daysSincePrev' => 1, 'dailyPaceLabel' => '1日1.0億円'];
        $this->assertStringContainsString('1日1.0億円の今のペースなら、あと3日ほどで追い抜きそうです。', $this->raceHtml($momentum, '2026-08-18T03:00:00+09:00'));

        // 最後に増えてから1週間を過ぎたら、古い伸びを「今のペース」と言わない
        $stale = $this->raceHtml($momentum, '2026-08-10T03:00:00+09:00');
        $this->assertStringNotContainsString('ペース', $stale);
        $this->assertStringNotContainsString('抜きました', $stale);

        // 14日より先のことは書かない
        $slow = ['delta' => 10_000_000, 'daysSincePrev' => 1, 'dailyPaceLabel' => '1日0.1億円'];
        $this->assertStringNotContainsString('ペース', $this->raceHtml($slow, '2026-08-20T03:00:00+09:00'));
    }

    public function test_hero_hides_growth_smaller_than_the_displayed_digits(): void
    {
        $command = $this->app->make(ExportStaticSite::class);

        $this->assertSame('', $this->invoke($command, 'heroGrowthRow', ['isActive' => true, 'momentum' => ['deltaLabel' => '+0.00億ドル', 'daysSincePrev' => 15]]));
        $this->assertSame('', $this->invoke($command, 'heroGrowthRow', ['isActive' => false, 'momentum' => ['deltaLabel' => '+0.1億円', 'daysSincePrev' => 87]]));
        $this->assertStringContainsString(
            '+0.71億ドル<small>前回の発表から1日で</small><small>1週間で3位上昇</small>',
            $this->invoke($command, 'heroGrowthRow', ['isActive' => true, 'momentum' => ['deltaLabel' => '+0.71億ドル', 'daysSincePrev' => 1, 'rankDeltaLabel' => '3位上昇']]),
        );
        $this->assertStringContainsString(
            '+20万ドル<small>前回の発表から1日で</small>',
            $this->invoke($command, 'heroGrowthRow', ['isActive' => true, 'momentum' => ['deltaLabel' => '+20万ドル', 'daysSincePrev' => 1]]),
        );
    }

    /**
     * @param  array<string, mixed>  $momentum
     */
    private function raceHtml(array $momentum, string $increasedAt): string
    {
        $command = $this->app->make(ExportStaticSite::class);
        $rows = [];
        foreach (['jp-top' => 10_500_000_000, 'jp-self' => 10_000_000_000, 'jp-passed' => 9_500_000_000, 'jp-below' => 8_500_000_000] as $id => $boxOffice) {
            $rows[] = ['id' => $id, 'title' => $id, 'boxOffice' => $boxOffice, 'rank' => count($rows) + 1];
        }
        $property = new ReflectionProperty(ExportStaticSite::class, 'relatedIndexes');
        $property->setValue($command, RelatedMovies::buildIndexes([], [], [], $rows, []));

        return $this->invoke($command, 'movieHistoryHtml', [
            'id' => 'jp-self',
            'title' => 'テスト作品',
            'boxOffice' => 10_000_000_000,
            'isActive' => true,
            'momentum' => $momentum,
            'pageHistory' => [
                'grossIncreasedAt' => $increasedAt,
                'nextToOvertake' => ['key' => 'jp-top', 'title' => 'トップ', 'rank' => 1, 'remaining' => 500_000_000, 'remainingLabel' => '5.0億円'],
            ],
        ], true);
    }

    public function test_footer_includes_tmdb_disclaimer_and_wikipedia_license(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $footer = $this->invoke($command, 'siteFooterInnerHtml');

        $this->assertStringContainsString('/images/tmdb-logo.svg', $footer);
        $this->assertStringContainsString('not endorsed, certified, or otherwise approved by TMDB', $footer);
        $this->assertStringContainsString('CC BY-SA 4.0', $footer);
        $this->assertStringContainsString('1ドル=150円', $footer);
    }

    public function test_client_payload_strips_page_history(): void
    {
        $command = $this->app->make(ExportStaticSite::class);
        $payload = $this->invoke($command, 'moviesForClientPayload', [[
            'id' => 'jp-a',
            'title' => 'テスト',
            'pageHistory' => ['sparkline' => [1]],
            'momentum' => ['hasHistory' => true],
        ]]);

        $this->assertArrayNotHasKey('pageHistory', $payload[0]);
        $this->assertTrue($payload[0]['momentum']['hasHistory']);
    }

    private function invoke(ExportStaticSite $command, string $method, mixed ...$arguments): mixed
    {
        $reflection = new ReflectionMethod($command, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($command, ...$arguments);
    }
}
