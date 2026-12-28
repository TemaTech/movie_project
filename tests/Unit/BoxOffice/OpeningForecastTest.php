<?php

namespace Tests\Unit\BoxOffice;

use App\Services\BoxOffice\ForecastMarket;
use App\Services\BoxOffice\OpeningForecast;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class OpeningForecastTest extends TestCase
{
    public function test_quantile_uses_linear_interpolation(): void
    {
        $sorted = [1.0, 2.0, 3.0, 4.0, 5.0];
        $this->assertEqualsWithDelta(2.0, OpeningForecast::quantile($sorted, 0.25), 1e-9);
        $this->assertEqualsWithDelta(3.0, OpeningForecast::quantile($sorted, 0.5), 1e-9);
        $this->assertEqualsWithDelta(4.0, OpeningForecast::quantile($sorted, 0.75), 1e-9);
        $this->assertEqualsWithDelta(2.5, OpeningForecast::quantile([1.0, 2.0, 3.0, 4.0], 0.5), 1e-9);
        $this->assertEqualsWithDelta(1.75, OpeningForecast::quantile([1.0, 2.0, 3.0, 4.0], 0.25), 1e-9);
    }

    public function test_compute_multiplies_opening_by_low_mid_high_multipliers(): void
    {
        $forecast = OpeningForecast::compute($this->config(), $this->ranking(), $this->today());

        $this->assertNotNull($forecast);
        // 倍率 2, 4, 6, 8, 10 → 下位25%点=4、中央値=6、上位25%点=8
        $this->assertEqualsWithDelta(4.0, $forecast['scenarios']['low']['multiplier'], 1e-9);
        $this->assertEqualsWithDelta(6.0, $forecast['scenarios']['mid']['multiplier'], 1e-9);
        $this->assertEqualsWithDelta(8.0, $forecast['scenarios']['high']['multiplier'], 1e-9);
        $this->assertSame(4_000_000_000, $forecast['scenarios']['low']['amount']);
        $this->assertSame(6_000_000_000, $forecast['scenarios']['mid']['amount']);
        $this->assertSame(8_000_000_000, $forecast['scenarios']['high']['amount']);
        $this->assertCount(5, $forecast['comparables']);
    }

    public function test_rank_counts_only_other_movies_above_the_amount(): void
    {
        $forecast = OpeningForecast::compute($this->config(), $this->ranking(), $this->today());

        // 他作品: 90億, 70億, 50億, 30億（対象作品自身の10億は数えない）
        $this->assertSame(4, $forecast['scenarios']['low']['rank']);   // 40億 → 90,70,50 の下
        $this->assertSame(3, $forecast['scenarios']['mid']['rank']);   // 60億 → 90,70 の下
        $this->assertSame(2, $forecast['scenarios']['high']['rank']);  // 80億 → 90 の下
    }

    public function test_rank_for_ties_share_the_position_and_excludes_self(): void
    {
        $ranking = $this->ranking();
        $this->assertSame(2, OpeningForecast::rankFor(7_000_000_000, $ranking, 'jp-target'));
        $this->assertSame(1, OpeningForecast::rankFor(10_000_000_000, $ranking, 'jp-target'));
        $this->assertSame(5, OpeningForecast::rankFor(1, $ranking, 'jp-target'));
        $this->assertSame(6, OpeningForecast::rankFor(1, $ranking));
    }

    public function test_expired_config_is_not_shown(): void
    {
        $config = $this->config();
        $config['showUntil'] = '2026-12-12';

        $this->assertNull(OpeningForecast::compute($config, $this->ranking(), CarbonImmutable::parse('2026-12-13 00:00:01', 'Asia/Tokyo')));
        $this->assertNotNull(OpeningForecast::compute($config, $this->ranking(), CarbonImmutable::parse('2026-12-12 23:59:59', 'Asia/Tokyo')));
    }

    public function test_missing_or_invalid_until_date_is_not_shown(): void
    {
        $config = $this->config();
        unset($config['showUntil']);
        $this->assertNull(OpeningForecast::compute($config, $this->ranking(), $this->today()));

        $config['showUntil'] = 'そのうち';
        $this->assertNull(OpeningForecast::compute($config, $this->ranking(), $this->today()));
    }

    public function test_base_must_be_a_three_day_value(): void
    {
        $config = $this->config();
        $config['latest']['periodDays'] = 10;

        $this->assertNull(OpeningForecast::compute($config, $this->ranking(), $this->today()));
    }

    public function test_too_few_usable_comparables_is_not_shown(): void
    {
        $config = $this->config();
        $config['comparables'] = array_slice($config['comparables'], 0, 2);
        $config['comparables'][] = ['title' => '最終値なし', 'openingAmount' => 1_000_000_000];

        $this->assertNull(OpeningForecast::compute($config, $this->ranking(), $this->today()));
    }

    public function test_load_returns_empty_when_file_is_missing_or_broken(): void
    {
        $dir = sys_get_temp_dir().'/opening-forecast-test-'.bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $this->assertSame([], OpeningForecast::load($dir.'/missing.json'));

            file_put_contents($dir.'/broken.json', '{"forecasts": [');
            $this->assertSame([], OpeningForecast::load($dir.'/broken.json'));

            file_put_contents($dir.'/wrong.json', '"just a string"');
            $this->assertSame([], OpeningForecast::load($dir.'/wrong.json'));

            file_put_contents($dir.'/ok.json', json_encode(['forecasts' => [$this->config(), 'junk', ['movieId' => '']]]));
            $this->assertSame(['jp-target'], array_keys(OpeningForecast::load($dir.'/ok.json')));
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            rmdir($dir);
        }
    }

    public function test_config_quantiles_are_used_only_when_valid(): void
    {
        $config = $this->config();
        $config['quantiles'] = ['low' => 0.25, 'mid' => 0.5, 'high' => 0.6];
        $forecast = OpeningForecast::compute($config, $this->ranking(), $this->today());
        // 倍率 2,4,6,8,10 の 60%点 = 6.8
        $this->assertEqualsWithDelta(6.8, $forecast['scenarios']['high']['multiplier'], 1e-9);

        $this->assertSame(OpeningForecast::QUANTILES, OpeningForecast::quantilesFrom(['low' => 0.8, 'mid' => 0.5, 'high' => 0.9]));
        $this->assertSame(OpeningForecast::QUANTILES, OpeningForecast::quantilesFrom(['low' => 0.1, 'mid' => 0.5, 'high' => 1.5]));
        $this->assertSame(OpeningForecast::QUANTILES, OpeningForecast::quantilesFrom(['low' => 0.1, 'mid' => '0.5', 'high' => 0.9]));
        $this->assertSame(OpeningForecast::QUANTILES, OpeningForecast::quantilesFrom(null));
    }

    public function test_group_summaries_give_range_and_median_per_kind(): void
    {
        $config = $this->config();
        foreach ($config['comparables'] as $i => $row) {
            // 倍率 10, 2, 6 → live、8, 4 → series（元の並び順）
            $config['comparables'][$i]['group'] = $i < 3 ? 'live' : 'series';
        }
        $config['groupLabels'] = ['live' => '実写'];
        $groups = OpeningForecast::compute($config, $this->ranking(), $this->today())['groups'];

        $this->assertSame(['live', 'series'], array_keys($groups));
        $this->assertSame('実写', $groups['live']['label']);
        $this->assertSame(3, $groups['live']['count']);
        $this->assertEqualsWithDelta(2.0, $groups['live']['min'], 1e-9);
        $this->assertEqualsWithDelta(6.0, $groups['live']['median'], 1e-9);
        $this->assertEqualsWithDelta(10.0, $groups['live']['max'], 1e-9);
        $this->assertSame('series', $groups['series']['label']);
        $this->assertEqualsWithDelta(6.0, $groups['series']['median'], 1e-9);
    }

    public function test_repository_config_is_valid_and_lists_sources(): void
    {
        $configs = OpeningForecast::load();
        $this->assertArrayHasKey('jp-tmdb-1653140', $configs);
        $vivant = $configs['jp-tmdb-1653140'];
        $this->assertSame(3, $vivant['latest']['periodDays']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $vivant['showUntil']);
        $this->assertNotEmpty($vivant['latest']['sources']);
        foreach ($vivant['comparables'] as $row) {
            $this->assertNotEmpty($row['openingSources'], $row['title']);
            $this->assertNotEmpty($row['finalSources'], $row['title']);
            foreach (array_merge($row['openingSources'], $row['finalSources']) as $source) {
                $this->assertStringStartsWith('https://', $source['url']);
            }
        }
        $this->assertGreaterThanOrEqual(OpeningForecast::MIN_COMPARABLES, count($vivant['comparables']));

        // 実写・ドラマ映画化を5本以上。口コミで何か月も伸びた作品は比べる対象に入れない。
        $live = array_filter($vivant['comparables'], fn (array $row): bool => ($row['group'] ?? '') === 'live');
        $this->assertGreaterThanOrEqual(5, count($live));
        $titles = array_column($vivant['comparables'], 'title');
        foreach (['アナと雪の女王', '君の名は。', '劇場版「鬼滅の刃」無限列車編'] as $longRun) {
            $this->assertNotContains($longRun, $titles);
        }
        foreach ($vivant['excluded'] as $row) {
            $this->assertNotSame('', trim((string) ($row['reason'] ?? '')), (string) ($row['title'] ?? ''));
        }
    }

    public function test_repository_global_config_covers_every_comparable_with_sources(): void
    {
        $doomsday = OpeningForecast::load(null, ForecastMarket::Global)['tmdb-1003596'];
        $this->assertSame('secondWeekend', $doomsday['latest']['period']);
        $this->assertCount(14, $doomsday['comparables']);
        foreach ($doomsday['comparables'] as $row) {
            // 選び方（最初の週末までに4億ドル以上）を守る
            $this->assertGreaterThanOrEqual(400_000_000, $row['openingAmount'], $row['title']);
            $this->assertGreaterThan($row['openingAmount'], $row['secondWeekendAmount'], $row['title']);
            $this->assertGreaterThan($row['secondWeekendAmount'], $row['finalAmount'], $row['title']);
            foreach (['openingSources', 'secondWeekendSources', 'finalSources'] as $key) {
                $this->assertNotEmpty($row[$key], $row['title']);
                foreach ($row[$key] as $source) {
                    $this->assertStringStartsWith('https://', $source['url']);
                }
            }
        }

        $forecast = OpeningForecast::compute($doomsday, [], $this->today(), ForecastMarket::Global);
        $this->assertNotNull($forecast);
        $this->assertSame(ForecastMarket::Global, $forecast['market']);
        // 2週目までの伸びが1.7倍以下の5本だけと比べ、この作品自身もその条件に入る
        $this->assertEqualsCanonicalizing([
            'ワイルド・スピード ICE BREAK',
            'キャプテン・マーベル',
            'ドクター・ストレンジ／マルチバース・オブ・マッドネス',
            'スター・ウォーズ／最後のジェダイ',
            'バットマン vs スーパーマン ジャスティスの誕生',
        ], array_column($forecast['comparables'], 'title'));
        $this->assertCount(9, $forecast['similar']['dissimilar']);
        $this->assertLessThanOrEqual($forecast['similar']['maxGrowth'], $forecast['similar']['growth']);
    }

    public function test_similar_growth_filters_comparables_and_keeps_the_unfiltered_range(): void
    {
        $forecast = OpeningForecast::compute($this->globalConfig(), [], $this->today(), ForecastMarket::Global);

        // 伸び 1.5・1.6・1.7 倍の3本（倍率 1.2, 1.4, 1.6）だけ。1.7倍ちょうどは入れる
        $this->assertSame(['作品0', '作品1', '作品2'], array_column($forecast['comparables'], 'title'));
        $this->assertSame(['作品3', '作品4'], array_column($forecast['similar']['dissimilar'], 'title'));
        $this->assertEqualsWithDelta(1.4, $forecast['scenarios']['mid']['multiplier'], 1e-9);
        $this->assertSame(2_100_000_000, $forecast['scenarios']['mid']['amount']);
        $this->assertEqualsWithDelta(1.5, $forecast['similar']['growth'], 1e-9);
        // 5本すべてなら倍率 1.2, 1.4, 1.6, 2, 3 の中央値
        $this->assertSame(2_400_000_000, $forecast['similar']['allScenarios']['mid']['amount']);
    }

    public function test_second_weekend_base_without_filter_uses_every_comparable(): void
    {
        $config = $this->globalConfig();
        unset($config['similar']);
        $forecast = OpeningForecast::compute($config, [], $this->today(), ForecastMarket::Global);

        $this->assertNull($forecast['similar']);
        $this->assertCount(5, $forecast['comparables']);
        $this->assertSame(2_400_000_000, $forecast['scenarios']['mid']['amount']);
    }

    public function test_broken_similar_condition_or_missing_period_value_is_not_shown(): void
    {
        foreach ([1.7, 'すこし', [], ['maxGrowth' => 'すこし'], ['maxGrowth' => 1], ['maxGrowth' => 1.55]] as $similar) {
            $config = $this->globalConfig();
            $config['similar'] = $similar;
            $this->assertNull(OpeningForecast::compute($config, [], $this->today(), ForecastMarket::Global));
        }

        // 2回目の週末までの額が無い作品は使わない。最初の週末の額で代わりに計算しない
        $config = $this->globalConfig();
        unset($config['comparables'][0]['secondWeekendAmount']);
        $this->assertNull(OpeningForecast::compute($config, [], $this->today(), ForecastMarket::Global));
    }

    public function test_opening_period_and_currency_must_match_the_market(): void
    {
        // 日本の設定（公開3日間・円）を世界の予想として読んでも、逆でも出さない
        foreach ([ForecastMarket::Japan, ForecastMarket::Global] as $market) {
            $other = $market === ForecastMarket::Japan ? ForecastMarket::Global : ForecastMarket::Japan;
            $configs = OpeningForecast::load($market->configPath(), $other);
            $this->assertNotEmpty($configs);
            foreach ($configs as $config) {
                $this->assertNull(OpeningForecast::compute($config, [], $this->today(), $other));
            }
        }
    }

    /**
     * 2回目の週末までの額を基準にし、伸び1.7倍以下の作品だけと比べる設定。
     *
     * @return array<string, mixed>
     */
    private function globalConfig(): array
    {
        $comparables = [];
        foreach ([[1.5, 1.2], [1.6, 1.4], [1.7, 1.6], [1.8, 2], [2, 3]] as $i => [$growth, $multiplier]) {
            $second = (int) round(1_000_000_000 * $growth);
            $comparables[] = [
                'title' => '作品'.$i,
                'openingAmount' => 1_000_000_000,
                'secondWeekendAmount' => $second,
                'finalAmount' => (int) round($second * $multiplier),
            ];
        }

        return [
            'movieId' => 'tmdb-target',
            'title' => 'テスト作品',
            'showUntil' => '2027-03-31',
            'latest' => ['period' => 'secondWeekend', 'amount' => 1_500_000_000, 'openingAmount' => 1_000_000_000],
            'similar' => ['maxGrowth' => 1.7],
            'comparables' => $comparables,
        ];
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-13 12:00', 'Asia/Tokyo');
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        $comparables = [];
        foreach ([10, 2, 6, 4, 8] as $i => $multiplier) {
            $comparables[] = [
                'title' => '過去作'.$i,
                'openingAmount' => 1_000_000_000,
                'finalAmount' => 1_000_000_000 * $multiplier,
                'openingSources' => [['name' => 'x', 'url' => 'https://example.com/o']],
                'finalSources' => [['name' => 'x', 'url' => 'https://example.com/f']],
            ];
        }

        return [
            'movieId' => 'jp-target',
            'title' => 'テスト作品',
            'showUntil' => '2027-03-31',
            'latest' => ['periodDays' => 3, 'amount' => 1_000_000_000, 'announcedOn' => '2026-12-07'],
            'comparables' => $comparables,
            'excluded' => [['title' => '除外作', 'reason' => '2日間の値しかない']],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ranking(): array
    {
        return [
            ['id' => 'jp-a', 'boxOffice' => 9_000_000_000],
            ['id' => 'jp-b', 'boxOffice' => 7_000_000_000],
            ['id' => 'jp-c', 'boxOffice' => 5_000_000_000],
            ['id' => 'jp-d', 'boxOffice' => 3_000_000_000],
            ['id' => 'jp-target', 'boxOffice' => 1_000_000_000],
        ];
    }
}
