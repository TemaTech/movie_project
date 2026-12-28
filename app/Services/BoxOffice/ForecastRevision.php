<?php

namespace App\Services\BoxOffice;

use Carbon\CarbonImmutable;

/**
 * 公開後の途中経過による、最終興行収入の予想の自動の見直し。書き出しのたびに計算し直す。
 *
 *   見直した予想 = 最新の日曜までの累計 + その1週間の伸び × 過去作の倍率
 *   過去作の倍率 = 2週目のあとに伸びた額 ÷ 2週目の1週間の伸び
 *
 * 手で決めた基準（latest.throughDate の累計。日曜）から7日ごとに、公式発表（trend.actuals）と自動で記録した値
 * （data/history）から累計を1つずつ決めて進む。最初の1週間がそろうまでは最初の予想のまま。
 * 自動の値は、前の週と比べて伸びすぎなら誤記とみて使わない。伸びなさすぎなら半端な更新とみて木曜まで待つ。
 */
class ForecastRevision
{
    private const WEEK = 7;

    /** 1週間の伸びが前の週の何倍までなら使うか。下限を割る値は、水曜までは半端な更新とみて待つ。 */
    public const MAX_WEEKLY_RATIO = 2.0;

    public const MIN_WEEKLY_RATIO = 1 / 3;

    /** 公式発表は「100億円突破」のように切り捨てが多いので、自動の値がこの倍数までなら高くても正しいとみる。 */
    private const ROUNDING = 1.1;

    /** 週末の集計が出そろうまでの日数（日曜から数えて水曜まで）。 */
    private const SETTLE_DAYS = 3;

    /** 日曜からこれより遅く載った値は、平日の売上も入っているとみて、その週の累計にしない（木曜まで）。 */
    private const LATEST_REPORT_DAYS = 4;

    /** 累計の分かる週がこれより長く空いたら、直近の勢いが分からないので、次の週まで見直さない。 */
    public const MAX_GAP_WEEKS = 2;

    /** 累計がこれより長く増えなければ、予想の材料が古すぎるとみなす。 */
    public const MAX_SILENT_DAYS = 28;

    /**
     * revision は見直しの材料（まだ見直せないときは null）。current は最新の累計（予想がこれを下回らないように使う。
     * 材料が足りないときは 0）。autoPoints は誤記とみた値を除いた自動の値（グラフ用。材料が足りないときは null）。stale は、累計が長く増えず予想を出すべきでないとき true。
     *
     * @param  array<string, mixed>  $config  OpeningForecast::load で金額のキーをそろえた設定
     * @param  list<array<string, mixed>>  $comparables  予想で比べる作品（選んだあとのもの）
     * @param  list<mixed>  $autoPoints  記録済みの自動の値（at か observedAt と、boxOffice）
     * @return array{revision: array{date: string, amount: int, weekGain: int, weeks: int, multipliers: list<float>}|null, current: int, autoPoints: list<array{at: string, boxOffice: int}>|null, stale: bool}
     */
    public static function from(array $config, array $comparables, array $autoPoints, CarbonImmutable $today, ForecastMarket $market): array
    {
        $none = ['revision' => null, 'current' => 0, 'autoPoints' => null, 'stale' => false];
        $through = self::date($config['latest']['throughDate'] ?? null);
        $base = $config['latest']['amount'] ?? null;
        if ($through === null || ! is_int($base) || $base <= 0) {
            return $none;
        }
        $multipliers = self::multipliers($comparables);
        $range = self::firstWeekRange($config['latest'], $comparables);
        if (count($multipliers) < OpeningForecast::MIN_COMPARABLES || $range === null) {
            return $none;
        }

        // 書き方を間違えた公式発表は、グラフと同じく全部使わない
        try {
            $actuals = TrendForecastChart::validateActuals($config['trend']['actuals'] ?? null, (string) ($config['trend']['releaseDate'] ?? ''), $market);
        } catch (\InvalidArgumentException) {
            $actuals = [];
        }
        $records = self::records($actuals, $autoPoints, $through, $today, $market);
        $last = ['day' => 0, 'date' => $through->format('Y-m-d'), 'amount' => $base];
        [$min, $max] = $range;
        $weekGain = null;
        $revision = null;
        // 週が抜けたときは、伸びが毎週同じ割合で減る（倍率 k なら k÷(1+k) 倍ずつ）とみて、最後の1週間の伸びを見積もる。
        $middle = OpeningForecast::quantile($multipliers, 0.5);
        $decline = max(0.3, $middle / (1 + $middle));
        $todayDay = (int) $through->diffInDays($today->setTimezone('Asia/Tokyo')->startOfDay());
        $lastWeek = $records === [] ? 0 : intdiv($records[array_key_last($records)]['day'], self::WEEK);
        for ($week = 1; $week <= $lastWeek; $week++) {
            $sunday = $week * self::WEEK;
            $weeks = $week - intdiv($last['day'], self::WEEK);
            $share = 0.0;
            for ($i = 0; $i < $weeks; $i++) {
                $share += $decline ** -$i;
            }
            $gainOf = fn (int $amount): float => ($amount - $last['amount']) / $share;
            $lower = $min * self::MIN_WEEKLY_RATIO ** ($weeks - 1);
            $record = self::weekTotal($records, $sunday, $gainOf, $lower, $max);
            if ($record === null || $record['amount'] <= $last['amount']) {
                continue;
            }
            $gain = $gainOf($record['amount']);
            if (! $record['official'] && $gain < $lower && $todayDay <= $sunday + self::SETTLE_DAYS) {
                continue;
            }
            $last = ['day' => $sunday] + $record;
            $min = $gain * self::MIN_WEEKLY_RATIO;
            // 半端な更新のあとで伸びが小さく見えた週があっても、もう1つ前の週の勢いまでは認める
            $max = max($gain * self::MAX_WEEKLY_RATIO, $weekGain ?? 0);
            $weekGain = $gain;
            if ($weeks <= self::MAX_GAP_WEEKS) {
                $revision = ['date' => $record['date'], 'amount' => $record['amount'], 'weekGain' => (int) round($gain), 'weeks' => $weeks, 'multipliers' => $multipliers];
            }
        }

        // 週の途中の更新も含めた最新の累計。伸びすぎの値（誤記の疑い）は除く。
        $current = $last['amount'];
        $grewOn = $last['date'];
        foreach ($records as $record) {
            $limit = $last['amount'] + $max * ($record['day'] - $last['day']) / self::WEEK;
            if ($record['day'] < $last['day'] || $record['amount'] < $last['amount'] || (! $record['official'] && $record['amount'] > $limit)) {
                continue;
            }
            if ($record['amount'] > $current) {
                $grewOn = $record['date'];
                $current = $record['amount'];
            }
        }

        return [
            'revision' => $revision,
            'current' => $current,
            'autoPoints' => array_values(array_map(
                fn (array $record): array => ['at' => $record['date'], 'boxOffice' => $record['amount']],
                array_filter($records, fn (array $record): bool => ! $record['official'] && $record['amount'] <= $current),
            )),
            'stale' => self::date($grewOn)->diffInDays($today->setTimezone('Asia/Tokyo')->startOfDay()) > self::MAX_SILENT_DAYS,
        ];
    }

    /**
     * その日曜（$sunday は基準の日からの日数）までの累計。公式発表があればそれを使う（切り捨てなら自動の値で補う）。
     * 自動の値は、日曜のあと木曜までに最初に載った値。そのあとの更新は平日の売上を含むので使わない。
     * ただし最初の値が半端（伸びが $lower 未満）なら、次の値に置き換える。
     *
     * @param  list<array{day: int, date: string, amount: int, official: bool}>  $records
     * @param  callable(int): float  $gainOf  累計から1週間の伸びを出す
     * @return array{day: int, date: string, amount: int, official: bool}|null
     */
    private static function weekTotal(array $records, int $sunday, callable $gainOf, float $lower, float $max): ?array
    {
        $chosen = null;
        $announced = null;
        foreach ($records as $record) {
            $after = $record['day'] - $sunday;
            if ($record['official']) {
                if ($after === 0) {
                    $announced = $record;
                }

                continue;
            }
            $gain = $gainOf($record['amount']);
            if ($after < 1 || $after > self::LATEST_REPORT_DAYS || $gain <= 0 || $gain > $max) {
                continue;
            }
            $before = $chosen === null ? null : $gainOf($chosen['amount']);
            if ($before === null || ($before < $lower && $gain > $before)) {
                $chosen = $record;
            }
        }

        if ($announced !== null && ($chosen === null || $chosen['amount'] < $announced['amount'] || $chosen['amount'] > $announced['amount'] * self::ROUNDING)) {
            return $announced;
        }

        return $chosen;
    }

    /**
     * 高すぎたと分かった自動の値を外す。分かるのは、その日以降の公式発表がそれよりはっきり低いときと、
     * 続く2件の自動の値がどちらもそれより低いとき（1件だけや、前の値まで下回るものは、低いほうの誤記とみる）。
     *
     * @param  list<array{day: int, date: string, amount: int, official: bool}>  $records  日付順
     * @return list<array{day: int, date: string, amount: int, official: bool}>
     */
    private static function withoutCorrected(array $records): array
    {
        $officials = array_filter($records, fn (array $record): bool => $record['official']);
        $auto = array_values(array_filter($records, function (array $record) use ($officials): bool {
            foreach ($officials as $official) {
                if ($official['day'] >= $record['day'] && $record['amount'] > $official['amount'] * self::ROUNDING) {
                    return false;
                }
            }

            return ! $record['official'];
        }));
        // 公開中かどうかだけが変わった記録は、同じ額がもう1件残るのでまとめる
        $auto = array_values(array_filter($auto, fn (array $record, int $i): bool => $i === 0 || $record['amount'] !== $auto[$i - 1]['amount'], ARRAY_FILTER_USE_BOTH));
        $kept = [];
        $previous = 0;
        foreach ($auto as $i => $record) {
            $next = isset($auto[$i + 2]) ? [$auto[$i + 1]['amount'], $auto[$i + 2]['amount']] : null;
            if ($next !== null && max($next) < $record['amount'] && min($next) >= $previous) {
                continue;
            }
            $kept[] = $record;
            $previous = $record['amount'];
        }

        return self::sorted([...$kept, ...$officials]);
    }

    /**
     * @param  list<array{day: int, date: string, amount: int, official: bool}>  $records
     * @return list<array{day: int, date: string, amount: int, official: bool}>
     */
    private static function sorted(array $records): array
    {
        // 同じ日の中は記録した順（usort は順番を保つ）。公式発表は最後に置く
        usort($records, fn (array $a, array $b): int => [$a['day'], $a['official']] <=> [$b['day'], $b['official']]);

        return $records;
    }

    /**
     * 過去作1本の倍率（2週目のあとの伸び ÷ 2週目の伸び）。額がそろっていなければ null。
     *
     * @param  array<string, mixed>  $row
     */
    public static function multiplier(array $row): ?float
    {
        $opening = $row['openingAmount'] ?? null;
        $second = $row['secondWeekendAmount'] ?? null;
        $final = $row['finalAmount'] ?? null;
        if (! is_int($opening) || ! is_int($second) || ! is_int($final) || $opening <= 0 || $second <= $opening || $final < $second) {
            return null;
        }

        return ($final - $second) / ($second - $opening);
    }

    /**
     * @param  list<array<string, mixed>>  $comparables
     * @return list<float> 小さい順
     */
    private static function multipliers(array $comparables): array
    {
        $values = array_values(array_filter(array_map(self::multiplier(...), $comparables), fn (?float $value): bool => $value !== null));
        sort($values);

        return $values;
    }

    /**
     * 基準の次の1週間の伸びとして、ありうる範囲。基準が2週目までなら2週目の伸びから、
     * 公開直後だけなら過去作の「2週目の伸び ÷ 公開直後の額」から決める。
     *
     * @param  array<string, mixed>  $latest
     * @param  list<array<string, mixed>>  $comparables
     * @return array{float, float}|null
     */
    private static function firstWeekRange(array $latest, array $comparables): ?array
    {
        $opening = $latest['openingAmount'] ?? null;
        if (is_int($opening) && $opening > 0 && $opening < $latest['amount']) {
            $gain = $latest['amount'] - $opening;

            return [$gain * self::MIN_WEEKLY_RATIO, $gain * self::MAX_WEEKLY_RATIO];
        }
        $ratios = [];
        foreach ($comparables as $row) {
            if (self::multiplier($row) !== null) {
                $ratios[] = $row['secondWeekendAmount'] / $row['openingAmount'] - 1;
            }
        }

        return $ratios === [] ? null : [$latest['amount'] * min($ratios) * 0.5, $latest['amount'] * max($ratios) * 1.5];
    }

    /**
     * 公式発表と自動の値を日付順に並べる。day は基準の日からの日数（公式発表は集計の最終日、自動の値は記録した日）。
     *
     * @param  list<array<string, mixed>>  $actuals
     * @param  list<mixed>  $autoPoints
     * @return list<array{day: int, date: string, amount: int, official: bool}>
     */
    private static function records(array $actuals, array $autoPoints, CarbonImmutable $through, CarbonImmutable $today, ForecastMarket $market): array
    {
        $records = [];
        $add = function (?CarbonImmutable $date, mixed $amount, bool $official) use (&$records, $through, $today, $market): void {
            if ($date === null || $date->lessThan($through) || $date->greaterThan($today) || ! is_int($amount) || $amount <= 0 || $amount > $market->maxAmount()) {
                return;
            }
            $records[] = ['day' => (int) $through->diffInDays($date), 'date' => $date->format('Y-m-d'), 'amount' => $amount, 'official' => $official];
        };
        foreach ($actuals as $row) {
            $add(self::date($row['date']), $row['amount'], true);
        }
        foreach ($autoPoints as $point) {
            $at = is_array($point) ? ($point['observedAt'] ?? $point['at'] ?? null) : null;
            if (is_string($at)) {
                try {
                    $date = CarbonImmutable::parse($at)->setTimezone('Asia/Tokyo')->startOfDay();
                } catch (\Throwable) {
                    continue;
                }
                $add($date, $point['boxOffice'] ?? null, false);
            }
        }

        return self::withoutCorrected(self::sorted($records));
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'Asia/Tokyo');
    }
}
