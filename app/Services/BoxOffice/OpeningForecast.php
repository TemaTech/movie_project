<?php

namespace App\Services\BoxOffice;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * 公開中の作品の「最終興行収入の予想（試算）」。
 *
 * 手で管理する data/forecasts/japan.json（日本・円）と global.json（世界・米ドル）を読み、
 * 公開直後の公式値 × 過去の大ヒット作の倍率（最終興収 ÷ 公開直後の興収）で
 * 低め・中央・高めの3つの最終興収を出す。「公開直後」は日本が公開3日間、世界が最初の週末までか
 * 2回目の週末まで（ForecastMarket::baseKey）。
 * 設定に similar.maxGrowth があれば、最初の週末から2回目の週末までの伸びがその倍率以下の作品だけと比べる。
 * 公開後の実績がたまったら、途中経過から自動で見直す（ForecastRevision）。見直す前の予想は initialScenarios に残す。
 * ランキング本体の順位と金額には一切手を入れない。
 *
 * 設定ファイルが無い・壊れている・表示期限を過ぎた場合は何も出さない（ビルドは止めない）。
 */
class OpeningForecast
{
    /** 倍率の計算に必要な過去作の最少本数。これより少なければ欄を出さない。 */
    public const MIN_COMPARABLES = 3;

    /** 低め・中央・高めに使う倍率の分位点（0〜1）。 */
    public const QUANTILES = ['low' => 0.25, 'mid' => 0.5, 'high' => 0.75];

    /**
     * 設定ファイルを読み、作品ID => 設定 の配列を返す。読めない・形が違うときは空配列。
     * 金額のキーは単位なしの名前（amount など）にそろえる。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function load(?string $path = null, ForecastMarket $market = ForecastMarket::Japan): array
    {
        $path ??= $market->configPath();
        if (! is_file($path)) {
            return [];
        }

        try {
            $decoded = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable $exception) {
            Log::warning('Forecast config could not be read', ['path' => $path, 'error' => $exception->getMessage()]);

            return [];
        }

        $entries = is_array($decoded) && is_array($decoded['forecasts'] ?? null) ? $decoded['forecasts'] : [];
        $byId = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $id = $entry['movieId'] ?? null;
            if (is_string($id) && $id !== '') {
                $byId[$id] = self::renameKeys($entry, $market->amountKeys());
            }
        }

        return $byId;
    }

    /**
     * 1作品分の予想を計算する。表示しない（期限切れ・材料不足・設定不正）ときは null。
     *
     * @param  array<string, mixed>  $config
     * @param  list<array<string, mixed>>  $rankingMovies  同じ市場のランキング（boxOffice と id を持つ行）
     * @param  list<mixed>  $autoPoints  記録済みの自動の値（at・boxOffice）。途中経過での見直しに使う
     * @return array<string, mixed>|null
     */
    public static function compute(
        array $config,
        array $rankingMovies,
        ?CarbonImmutable $today = null,
        ForecastMarket $market = ForecastMarket::Japan,
        array $autoPoints = [],
    ): ?array {
        $today ??= CarbonImmutable::now('Asia/Tokyo');
        if (! self::isShowable($config, $today)) {
            return null;
        }

        $latest = is_array($config['latest'] ?? null) ? $config['latest'] : [];
        $base = self::positiveInt($latest['amount'] ?? null);
        // 倍率は「最終 ÷ 公開直後」なので、掛ける値も同じ期間の値でなければ意味が合わない。
        $baseKey = $market->baseKey($latest);
        if ($base === null || $baseKey === null) {
            return null;
        }

        $similar = $config['similar'] ?? null;
        $maxGrowth = is_array($similar) ? ($similar['maxGrowth'] ?? null) : null;
        // 選ぶ条件が読めないまま全作品で計算すると、説明と違う予想になる。
        if ($similar !== null && (! is_numeric($maxGrowth) || $maxGrowth <= 1)) {
            return null;
        }

        $comparables = [];
        $dissimilar = [];
        foreach ((array) ($config['comparables'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $amount = self::positiveInt($row[$baseKey] ?? null);
            $final = self::positiveInt($row['finalAmount'] ?? null);
            $title = is_string($row['title'] ?? null) ? trim($row['title']) : '';
            if ($amount === null || $final === null || $title === '') {
                continue;
            }
            $row['multiplier'] = $final / $amount;
            if ($similar !== null) {
                $row['growth'] = self::growth($row['openingAmount'] ?? null, $row['secondWeekendAmount'] ?? null);
                if ($row['growth'] === null) {
                    continue;
                }
                if ($row['growth'] > $maxGrowth) {
                    $dissimilar[] = $row;

                    continue;
                }
            }
            $comparables[] = $row;
        }
        if (count($comparables) < self::MIN_COMPARABLES) {
            return null;
        }

        $movieId = (string) ($config['movieId'] ?? '');
        $quantiles = self::quantilesFrom($config['quantiles'] ?? null);
        $scenariosFrom = function (array $rows) use ($quantiles, $base, $rankingMovies, $movieId): array {
            $multipliers = array_column($rows, 'multiplier');
            sort($multipliers);
            $scenarios = [];
            foreach ($quantiles as $key => $q) {
                $multiplier = self::quantile($multipliers, $q);
                $amount = (int) round($base * $multiplier);
                $scenarios[$key] = [
                    'quantile' => $q,
                    'multiplier' => $multiplier,
                    'amount' => $amount,
                    'rank' => self::rankFor($amount, $rankingMovies, $movieId),
                ];
            }

            return $scenarios;
        };
        $initial = $scenariosFrom($comparables);
        ['revision' => $revision, 'current' => $current, 'autoPoints' => $cleanPoints, 'stale' => $stale] = ForecastRevision::from($config, $comparables, $autoPoints, $today, $market);
        // 累計が長く増えていないのに、勢いがあったころの予想を出し続けない。
        if ($stale) {
            return null;
        }
        $scenarios = $initial;
        if ($revision !== null) {
            // 過去作で確かめると、下位25%〜上位25%の幅では実際の最終額が外れやすいので、最小〜最大を使う。
            foreach (['low' => 0.0, 'mid' => 0.5, 'high' => 1.0] as $key => $q) {
                $multiplier = self::quantile($revision['multipliers'], $q);
                $amount = (int) round($revision['amount'] + $revision['weekGain'] * $multiplier);
                $scenarios[$key] = [
                    'quantile' => $q,
                    'multiplier' => $multiplier,
                    'amount' => $amount,
                    'rank' => self::rankFor($amount, $rankingMovies, $movieId),
                ];
            }
        }
        // すでに稼いだ額より低い予想は出さない。
        $raisedTo = null;
        foreach ($scenarios as $key => $scenario) {
            if ($scenario['amount'] < $current) {
                $raisedTo = $current;
                $scenarios[$key]['amount'] = $current;
                $scenarios[$key]['rank'] = self::rankFor($current, $rankingMovies, $movieId);
            }
        }

        return [
            'market' => $market,
            'movieId' => $movieId,
            'title' => (string) ($config['title'] ?? ''),
            'showUntil' => (string) $config['showUntil'],
            'latest' => $latest + ['amount' => $base],
            'baseKey' => $baseKey,
            'comparables' => $comparables,
            // 伸び方が似た作品だけを選んだときの、選び方と外れた作品と、選ばずに計算した場合の予想
            'similar' => $similar === null ? null : [
                'maxGrowth' => (float) $maxGrowth,
                'growth' => self::growth($latest['openingAmount'] ?? null, $base),
                'note' => is_string($similar['note'] ?? null) ? trim($similar['note']) : '',
                'dissimilar' => $dissimilar,
                'allScenarios' => $scenariosFrom(array_merge($comparables, $dissimilar)),
            ],
            'excluded' => array_values(array_filter((array) ($config['excluded'] ?? []), 'is_array')),
            'quantiles' => $quantiles,
            'quantileNote' => is_string($config['quantileNote'] ?? null) ? trim($config['quantileNote']) : '',
            'basisLabel' => is_string($config['basisLabel'] ?? null) ? trim($config['basisLabel']) : '',
            'scenarios' => $scenarios,
            'initialScenarios' => $initial,
            'revision' => $revision,
            // 予想が最新の累計を下回り、その額まで引き上げたときの累計
            'raisedTo' => $raisedTo,
            // 誤記とみた値を除いた自動の値。グラフに使う（材料が足りないときは null）
            'autoPoints' => $cleanPoints,
            'groups' => self::groupSummaries($comparables, is_array($config['groupLabels'] ?? null) ? $config['groupLabels'] : []),
            'rankingCount' => count($rankingMovies),
        ];
    }

    /**
     * 比べた作品を種類（group）ごとにまとめ、倍率の幅（最小・中央値・最大）を出す。
     *
     * @param  list<array<string, mixed>>  $comparables
     * @param  array<mixed>  $labels
     * @return array<string, array{label: string, count: int, min: float, median: float, max: float}>
     */
    public static function groupSummaries(array $comparables, array $labels = []): array
    {
        $byGroup = [];
        foreach ($comparables as $row) {
            $group = is_string($row['group'] ?? null) && $row['group'] !== '' ? $row['group'] : 'other';
            $byGroup[$group][] = (float) $row['multiplier'];
        }

        $summaries = [];
        foreach ($byGroup as $group => $values) {
            sort($values);
            $summaries[$group] = [
                'label' => is_string($labels[$group] ?? null) ? $labels[$group] : $group,
                'count' => count($values),
                'min' => $values[0],
                'median' => self::quantile($values, 0.5),
                'max' => $values[count($values) - 1],
            ];
        }

        return $summaries;
    }

    /**
     * 設定の分位点（低め・中央・高め）。0〜1 で 低め ≤ 中央 ≤ 高め のときだけ使い、
     * それ以外は既定（下位25%点・中央値・上位25%点）。
     *
     * @return array{low: float, mid: float, high: float}
     */
    public static function quantilesFrom(mixed $value): array
    {
        if (! is_array($value)) {
            return self::QUANTILES;
        }
        $picked = [];
        foreach (array_keys(self::QUANTILES) as $key) {
            $q = $value[$key] ?? null;
            if (! is_int($q) && ! is_float($q)) {
                return self::QUANTILES;
            }
            $q = (float) $q;
            if ($q < 0.0 || $q > 1.0) {
                return self::QUANTILES;
            }
            $picked[$key] = $q;
        }
        if ($picked['low'] > $picked['mid'] || $picked['mid'] > $picked['high']) {
            return self::QUANTILES;
        }

        return $picked;
    }

    /**
     * 表示期限（showUntil、日本時間でその日まで）を過ぎていないか。
     *
     * @param  array<string, mixed>  $config
     */
    public static function isShowable(array $config, CarbonImmutable $today): bool
    {
        $until = $config['showUntil'] ?? null;
        if (! is_string($until) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
            return false;
        }

        try {
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $until, 'Asia/Tokyo')->endOfDay();
        } catch (\Throwable) {
            return false;
        }

        return $today->setTimezone('Asia/Tokyo')->lessThanOrEqualTo($end);
    }

    /**
     * 並べ替え済みの値の分位点（線形補間。Excel の PERCENTILE.INC と同じ決め方）。
     *
     * @param  list<float>  $sorted
     */
    public static function quantile(array $sorted, float $q): float
    {
        $n = count($sorted);
        if ($n === 0) {
            return 0.0;
        }
        $pos = ($n - 1) * max(0.0, min(1.0, $q));
        $lower = (int) floor($pos);
        $upper = (int) ceil($pos);
        $fraction = $pos - $lower;

        return $sorted[$lower] + ($sorted[$upper] - $sorted[$lower]) * $fraction;
    }

    /**
     * その金額で終わったらランキングの何位か。対象作品自身は除き、
     * 金額がそれより大きい作品の数 + 1（同額は同順位）。
     *
     * @param  list<array<string, mixed>>  $rankingMovies
     */
    public static function rankFor(int $amount, array $rankingMovies, string $excludeMovieId = ''): int
    {
        $above = 0;
        foreach ($rankingMovies as $movie) {
            if ($excludeMovieId !== '' && (string) ($movie['id'] ?? '') === $excludeMovieId) {
                continue;
            }
            if ((int) ($movie['boxOffice'] ?? 0) > $amount) {
                $above++;
            }
        }

        return $above + 1;
    }

    /**
     * 入れ子の中も含めて、キーの名前を付け替える。
     *
     * @param  array<mixed>  $value
     * @param  array<string, string>  $names
     * @return array<mixed>
     */
    private static function renameKeys(array $value, array $names): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[$names[$key] ?? $key] = is_array($item) ? self::renameKeys($item, $names) : $item;
        }

        return $out;
    }

    /** 最初の週末までの累計が、2回目の週末までに何倍になったか。どちらかが読めなければ null。 */
    private static function growth(mixed $opening, mixed $secondWeekend): ?float
    {
        $opening = self::positiveInt($opening);
        $secondWeekend = self::positiveInt($secondWeekend);

        return $opening === null || $secondWeekend === null ? null : $secondWeekend / $opening;
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_float($value) && $value > 0) {
            return (int) round($value);
        }

        return null;
    }
}
