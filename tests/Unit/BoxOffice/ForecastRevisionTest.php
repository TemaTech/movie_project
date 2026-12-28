<?php

namespace Tests\Unit\BoxOffice;

use App\Services\BoxOffice\ForecastMarket;
use App\Services\BoxOffice\ForecastRevision;
use App\Services\BoxOffice\OpeningForecast;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ForecastRevisionTest extends TestCase
{
    private const OKU = 100_000_000;

    public function test_adds_latest_week_times_past_multiplier_to_the_latest_total(): void
    {
        $forecast = $this->compute(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 150]);

        // 最初の予想は公開3日間50億 × 倍率 3・4・5。見直しは 150億 + 直近1週間20億 × 1・2・3
        $this->assertSame([175, 200, 225], $this->oku($forecast['initialScenarios']));
        $this->assertSame([170, 190, 210], $this->oku($forecast['scenarios']));
        $this->assertSame('2026-12-28', $forecast['revision']['date']);
        $this->assertSame(20 * self::OKU, $forecast['revision']['weekGain']);
    }

    public function test_initial_forecast_stays_until_a_full_week_after_the_base(): void
    {
        // 基準（12/6 の日曜まで）の次の日曜までの集計がまだ無い
        $early = $this->compute(['2026-12-13' => 95], today: '2026-12-13');
        $this->assertNull($early['revision']);
        $this->assertSame($early['initialScenarios'], $early['scenarios']);
        $this->assertSame('2026-12-14', $this->compute(['2026-12-14' => 100], today: '2026-12-15')['revision']['date']);

        // 手で基準をあとの日に決め直したら、そこからまた1週間待つ
        $config = $this->config();
        $config['latest'] = ['periodDays' => 3, 'throughDate' => '2026-12-20', 'openingAmount' => 100 * self::OKU, 'amount' => 130 * self::OKU];
        $points = ['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-27' => 148];
        $this->assertNull($this->compute($points, $config)['revision']);
        $this->assertNotNull($this->compute($points + ['2026-12-28' => 150], $config)['revision']);
    }

    public function test_each_sunday_total_is_the_settled_value_of_that_week(): void
    {
        // 水曜や木曜に載っても、同じ日曜までの集計として数える
        $gain = fn (array $points): int => (int) round($this->compute($points)['revision']['weekGain'] / self::OKU);
        $this->assertSame(20, $gain(['2026-12-16' => 100, '2026-12-21' => 130, '2026-12-30' => 150]));
        $this->assertSame(20, $gain(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-31' => 150]));
        $this->assertSame(14, $gain(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-31' => 150, '2027-01-04' => 164]));
        // 月曜の半端な値は、火曜にそろった値で置き換わる。土曜に初めて載った値は次の週の分も入っているので使わない
        $this->assertSame(20, $gain(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 135, '2026-12-29' => 150]));
        $this->assertSame(30, $gain(['2026-12-14' => 100, '2026-12-21' => 130, '2027-01-02' => 162]));
    }

    public function test_weekday_updates_are_not_counted_as_the_weekend(): void
    {
        $points = ['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 150];
        $this->assertSame(
            $this->compute($points)['scenarios'],
            $this->compute($points + ['2026-12-29' => 153, '2026-12-30' => 156, '2027-01-02' => 159])['scenarios'],
        );
    }

    public function test_total_corrected_in_a_later_week_is_forgotten(): void
    {
        // 12/28 の 180億 は誤記で、次の週から正しい値に直った
        $revision = $this->compute(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 180, '2027-01-04' => 160, '2027-01-11' => 172])['revision'];

        $this->assertSame('2027-01-11', $revision['date']);
        $this->assertSame(12 * self::OKU, $revision['weekGain']);

        // 公式発表を足せば、すぐに直る
        $config = $this->config();
        $config['trend']['actuals'][] = $this->official('2027-01-03', 162);
        $revision = $this->compute(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 180, '2027-01-04' => 162], $config)['revision'];
        $this->assertSame(162 * self::OKU, $revision['amount']);
        $this->assertLessThan(20 * self::OKU, $revision['weekGain']);
    }

    public function test_real_drop_is_taken_after_the_weekend_settles(): void
    {
        $points = ['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 160, '2027-01-04' => 165];
        // 3分の1を割る伸びは、水曜までは半端な更新とみて待ち、木曜になっても変わらなければ取り込む
        $this->assertSame('2026-12-28', $this->compute($points, today: '2027-01-06')['revision']['date']);
        $this->assertSame(5 * self::OKU, $this->compute($points, today: '2027-01-07')['revision']['weekGain']);
    }

    public function test_missing_week_estimates_the_last_week_from_the_usual_decline(): void
    {
        // 2週間で50億。毎週3分の2に減るとみて、30億 + 20億 の20億を使う
        $revision = $this->compute(['2026-12-14' => 100, '2026-12-28' => 150])['revision'];

        $this->assertSame(20 * self::OKU, $revision['weekGain']);
        $this->assertSame(2, $revision['weeks']);
    }

    public function test_wrongly_low_total_does_not_erase_the_earlier_weeks(): void
    {
        $points = ['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 150];
        foreach ([60, 120] as $typo) {
            foreach ([[], ['2026-12-31' => $typo + 1], ['2027-01-02' => 151]] as $after) {
                $forecast = $this->compute($points + ['2026-12-29' => $typo] + $after);
                $this->assertSame([170, 190, 210], $this->oku($forecast['scenarios']));
                $this->assertContains(150 * self::OKU, array_column($forecast['autoPoints'], 'boxOffice'));
            }
        }
    }

    public function test_initial_forecast_is_raised_to_the_current_total(): void
    {
        // 基準のあと3週間分の累計がまとめて載った。勢いは分からないが、最初の予想の低めはもう超えている
        $forecast = $this->compute(['2026-12-28' => 190], today: '2026-12-29');

        $this->assertNull($forecast['revision']);
        $this->assertSame([190, 200, 225], $this->oku($forecast['scenarios']));
        $this->assertSame([175, 200, 225], $this->oku($forecast['initialScenarios']));
        $this->assertSame(190 * self::OKU, $forecast['raisedTo']);
    }

    public function test_official_and_recorded_totals_use_the_same_day_count(): void
    {
        $config = $this->config();
        $config['trend']['actuals'][] = $this->official('2026-12-27', 150);
        // 公式発表の日曜までと、月曜に記録した日曜までの差は、ちょうど1週間。減った値と未来の値は使わない
        $revision = $this->compute(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-23' => 90, '2026-12-28' => 145, '2028-01-01' => 160], $config)['revision'];

        $this->assertSame(150 * self::OKU, $revision['amount']);
        $this->assertSame(20 * self::OKU, $revision['weekGain']);
    }

    public function test_mistyped_totals_change_nothing(): void
    {
        $clean = $this->compute(['2026-12-14' => 100, '2026-12-21' => 130]);
        foreach ([733, 1300] as $typo) {
            // 直っていない間も、直ったあとも、誤記の額は予想に入らない
            $this->assertSame($clean['scenarios'], $this->compute(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => $typo])['scenarios']);
            $fixed = $this->compute(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => $typo, '2026-12-29' => 150]);
            $this->assertSame([170, 190, 210], $this->oku($fixed['scenarios']));
        }
        // 同じ誤記が2回記録されても、あとの2件で直ったと分かる
        $twice = $this->compute(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 185, '2026-12-29' => 185, '2026-12-31' => 150, '2027-01-04' => 164]);
        $this->assertSame(14 * self::OKU, $twice['revision']['weekGain']);
        // 週の途中の誤記も、最新の累計として扱わない
        $this->assertSame([170, 190, 210], $this->oku($this->compute(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 150, '2026-12-30' => 189])['scenarios']));
        $this->assertSame([170, 190, 210], $this->oku($this->compute(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 150, '2027-01-07' => 215])['scenarios']));
        // 比べる前の週が無い最初の1週間でも止める
        $first = $this->compute(['2026-12-14' => 505], today: '2026-12-15');
        $this->assertNull($first['revision']);
        $this->assertSame([175, 200, 225], $this->oku($first['scenarios']));
    }

    public function test_official_announcement_is_trusted_even_when_it_jumps(): void
    {
        $config = $this->config();
        $config['trend']['actuals'][] = $this->official('2026-12-27', 230);

        $this->assertSame(100 * self::OKU, $this->compute(['2026-12-14' => 100, '2026-12-21' => 130], $config)['revision']['weekGain']);
    }

    public function test_rounded_down_announcement_does_not_replace_the_exact_total(): void
    {
        $points = ['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 150];
        // 日曜までの「145億円突破」と、平日の「150億円突破」（記録は150.9億円）
        foreach ([['2026-12-27', 145, 150], ['2026-12-31', 150, 150.9]] as [$date, $announced, $recorded]) {
            $config = $this->config();
            $config['trend']['actuals'][] = $this->official($date, $announced);
            $revision = $this->compute(['2026-12-28' => $recorded] + $points, $config)['revision'];
            $this->assertSame((int) round($recorded * self::OKU), $revision['amount']);
            $this->assertSame('2026-12-28', $revision['date']);
        }
    }

    public function test_broken_announcements_are_ignored_like_the_chart(): void
    {
        $config = $this->config();
        // 130億 を 230億 と書き間違えると、次の行で累計が減る
        array_push($config['trend']['actuals'], $this->official('2026-12-20', 230), $this->official('2026-12-27', 150));

        $this->assertSame([170, 190, 210], $this->oku($this->compute(['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 150], $config)['scenarios']));
    }

    public function test_small_partial_updates_do_not_collapse_the_forecast(): void
    {
        $points = ['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 150];
        $this->assertSame([170, 190, 210], $this->oku($this->compute($points + ['2026-12-30' => 150.1, '2027-01-02' => 150.3])['scenarios']));
        // 月曜の半端な更新は飛ばし、火曜にそろった額を使う
        $this->assertSame([170, 190, 210], $this->oku($this->compute($points + ['2027-01-04' => 150.5], today: '2027-01-04')['scenarios']));
        $this->assertSame(14 * self::OKU, $this->compute($points + ['2027-01-04' => 150.5, '2027-01-05' => 164])['revision']['weekGain']);
    }

    public function test_long_gap_waits_for_the_next_week_but_never_falls_below_the_current_total(): void
    {
        $points = ['2026-12-14' => 100, '2026-12-21' => 130, '2027-01-11' => 200];
        $forecast = $this->compute($points);
        $this->assertSame('2026-12-21', $forecast['revision']['date']);
        // 130億 + 30億 × 1・2・3 = 160・190・220億。最新の累計200億を下回る分は200億にする
        $this->assertSame([200, 200, 220], $this->oku($forecast['scenarios']));

        $forecast = $this->compute($points + ['2027-01-18' => 210], today: '2027-01-19');
        $this->assertSame([220, 230, 240], $this->oku($forecast['scenarios']));
    }

    public function test_forecast_disappears_when_the_total_stopped_growing(): void
    {
        $points = ['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 150];
        $this->assertNotNull($this->compute($points, today: '2027-01-25'));
        $this->assertNull($this->compute($points, today: '2027-01-26'));
    }

    public function test_incomplete_material_keeps_the_initial_forecast(): void
    {
        $points = ['2026-12-14' => 100, '2026-12-21' => 130, '2026-12-28' => 150];
        $withoutSecondWeek = $this->config();
        unset($withoutSecondWeek['comparables'][0]['secondWeekendAmount']);
        $badBase = $this->config();
        $badBase['latest']['throughDate'] = '12月6日';
        foreach ([$withoutSecondWeek, $badBase] as $config) {
            $forecast = $this->compute($points, $config);
            $this->assertNull($forecast['revision']);
            $this->assertSame([175, 200, 225], $this->oku($forecast['scenarios']));
        }
        $junk = ['junk', ['at' => 'x', 'boxOffice' => 1], ['at' => '2026-12-20']];
        $this->assertNull(OpeningForecast::compute($this->config(), [], CarbonImmutable::parse('2026-12-29'), ForecastMarket::Japan, $junk)['revision']);
    }

    /** data/forecasts に載せる作品は、全部この自動の見直しに乗せる。 */
    #[DataProvider('markets')]
    public function test_every_repository_forecast_has_the_material_for_revision(ForecastMarket $market): void
    {
        foreach (OpeningForecast::load(null, $market) as $id => $config) {
            $through = $config['latest']['throughDate'] ?? null;
            $base = array_values(array_filter($config['trend']['actuals'], fn (array $row): bool => $row['date'] === $through));
            $this->assertCount(1, $base, $id.': latest.throughDate と同じ日の実績が trend.actuals にあること');
            $this->assertSame($config['latest']['amount'], $base[0]['amount'], $id);
            $this->assertTrue(CarbonImmutable::parse($through)->isSunday(), $id.': 週末の集計で比べるので、基準は日曜までにすること');
            foreach ($config['comparables'] as $row) {
                $this->assertNotNull(ForecastRevision::multiplier($row), $id.': '.$row['title'].' に2週目までの累計があること');
                $this->assertStringStartsWith('https://', $row['secondWeekendSources'][0]['url'] ?? '', $row['title']);
            }
        }
    }

    /**
     * @return array<string, array{ForecastMarket}>
     */
    public static function markets(): array
    {
        return ['日本' => [ForecastMarket::Japan], '世界' => [ForecastMarket::Global]];
    }

    public function test_vivant_is_revised_from_its_recorded_totals(): void
    {
        $config = OpeningForecast::load()['jp-tmdb-1653140'];
        $points = $this->points(['2026-12-08' => 58.1, '2026-12-14' => 105.8, '2026-12-21' => 130.8, '2026-12-28' => 146.6]);
        $forecast = OpeningForecast::compute($config, [], CarbonImmutable::parse('2026-12-29', 'Asia/Tokyo'), ForecastMarket::Japan, $points);

        $this->assertSame([286, 316, 342], $this->oku($forecast['initialScenarios']));
        $this->assertSame([182, 190, 205], $this->oku($forecast['scenarios']));
    }

    public function test_doomsday_keeps_the_hand_set_forecast_until_the_next_week_is_recorded(): void
    {
        $config = OpeningForecast::load(null, ForecastMarket::Global)['tmdb-1003596'];
        $points = $this->points(['2026-12-24' => 11.71, '2026-12-25' => 12.53, '2026-12-28' => 15.45183377]);
        $compute = fn (array $points): array => OpeningForecast::compute($config, [], CarbonImmutable::parse('2027-01-05', 'Asia/Tokyo'), ForecastMarket::Global, $points);
        $this->assertNull($compute($points)['revision']);
        // 次の日曜の集計がそろう前の、週の途中の小さな更新では動かない
        $this->assertNull($compute([...$points, ...$this->points(['2027-01-02' => 15.6, '2027-01-03' => 15.7])])['revision']);

        $next = $compute([...$points, ...$this->points(['2027-01-04' => 18.0])]);
        $this->assertSame('2027-01-04', $next['revision']['date']);
        $this->assertCount(5, $next['revision']['multipliers']);
    }

    /** 過去作で答え合わせ: 1本ずつ除いて予想すると、2週目の実績を使うほうが最初の週末だけより外れにくい。 */
    public function test_second_week_beats_opening_only_on_past_films(): void
    {
        foreach (ForecastMarket::cases() as $market) {
            foreach (OpeningForecast::load(null, $market) as $config) {
                $openingError = $revisedError = 0.0;
                foreach ($config['comparables'] as $i => $film) {
                    $others = $config['comparables'];
                    unset($others[$i]);
                    $ratios = array_map(fn (array $row): float => $row['finalAmount'] / $row['openingAmount'], array_values($others));
                    $multipliers = array_map(ForecastRevision::multiplier(...), array_values($others));
                    sort($ratios);
                    sort($multipliers);
                    $openingError += abs($film['openingAmount'] * OpeningForecast::quantile($ratios, 0.5) / $film['finalAmount'] - 1);
                    $revised = $film['secondWeekendAmount'] + ($film['secondWeekendAmount'] - $film['openingAmount']) * OpeningForecast::quantile($multipliers, 0.5);
                    $revisedError += abs($revised / $film['finalAmount'] - 1);
                }
                $this->assertLessThan($openingError, $revisedError, (string) $config['title']);
            }
        }
    }

    /**
     * @param  array<string, float|int>  $okuByDate
     * @param  array<string, mixed>|null  $config
     * @return array<string, mixed>|null
     */
    private function compute(array $okuByDate, ?array $config = null, string $today = '2027-01-15'): ?array
    {
        return OpeningForecast::compute($config ?? $this->config(), [], CarbonImmutable::parse($today.' 12:00', 'Asia/Tokyo'), ForecastMarket::Japan, $this->points($okuByDate));
    }

    /**
     * @param  array<string, float|int>  $okuByDate
     * @return list<array{at: string, boxOffice: int}>
     */
    private function points(array $okuByDate): array
    {
        $points = [];
        foreach ($okuByDate as $date => $oku) {
            $points[] = ['at' => $date.'T21:00:00+09:00', 'boxOffice' => (int) round($oku * self::OKU)];
        }

        return $points;
    }

    /**
     * @param  array<string, array<string, mixed>>  $scenarios
     * @return list<int>
     */
    private function oku(array $scenarios): array
    {
        return array_map(fn (array $scenario): int => (int) round($scenario['amount'] / self::OKU), array_values($scenarios));
    }

    /**
     * @return array<string, mixed>
     */
    private function official(string $date, int $oku): array
    {
        return ['date' => $date, 'amount' => $oku * self::OKU, 'sources' => [['name' => '出典', 'url' => 'https://example.com/']]];
    }

    /**
     * 公開3日間50億円。過去作は3日間10億・10日間20億で、最終は30・40・50億（見直しの倍率 1・2・3）。
     *
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return [
            'movieId' => 'jp-target',
            'title' => 'テスト作品',
            'showUntil' => '2027-03-31',
            'latest' => ['periodDays' => 3, 'throughDate' => '2026-12-06', 'amount' => 50 * self::OKU],
            'trend' => ['releaseDate' => '2026-12-04', 'actuals' => [$this->official('2026-12-06', 50)]],
            'comparables' => array_map(fn (int $final): array => [
                'title' => '過去作'.$final,
                'openingAmount' => 10 * self::OKU,
                'secondWeekendAmount' => 20 * self::OKU,
                'finalAmount' => $final * self::OKU,
            ], [30, 40, 50]),
        ];
    }
}
