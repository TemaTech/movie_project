<?php

namespace App\Services\BoxOffice;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * 公開中の作品の「最終興行収入の予想（試算）」。
 *
 * 手で管理する data/forecasts/japan.json を読み、
 * 最新の公式値（公開3日間の興収）× 過去の大ヒット作の倍率（最終興収 ÷ 公開3日間の興収）で
 * 低め・中央・高めの3つの最終興収を出す。ランキング本体の順位と金額には一切手を入れない。
 *
 * 設定ファイルが無い・壊れている・表示期限を過ぎた場合は何も出さない（ビルドは止めない）。
 */
class OpeningForecast
{
    /** 倍率の計算に必要な過去作の最少本数。これより少なければ欄を出さない。 */
    public const MIN_COMPARABLES = 3;

    /** 低め・中央・高めに使う倍率の分位点（0〜1）。 */
    public const QUANTILES = ['low' => 0.25, 'mid' => 0.5, 'high' => 0.75];

    public static function defaultPath(): string
    {
        return base_path('data/forecasts/japan.json');
    }

    /**
     * 設定ファイルを読み、作品ID => 設定 の配列を返す。読めない・形が違うときは空配列。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function load(?string $path = null): array
    {
        $path ??= self::defaultPath();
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
                $byId[$id] = $entry;
            }
        }

        return $byId;
    }

    /**
     * 1作品分の予想を計算する。表示しない（期限切れ・材料不足・設定不正）ときは null。
     *
     * @param  array<string, mixed>  $config
     * @param  list<array<string, mixed>>  $rankingMovies  日本ランキング（boxOffice と id を持つ行）
     * @return array<string, mixed>|null
     */
    public static function compute(array $config, array $rankingMovies, ?CarbonImmutable $today = null): ?array
    {
        $today ??= CarbonImmutable::now('Asia/Tokyo');
        if (! self::isShowable($config, $today)) {
            return null;
        }

        $latest = is_array($config['latest'] ?? null) ? $config['latest'] : [];
        $baseYen = self::positiveInt($latest['amountYen'] ?? null);
        // 倍率は「最終 ÷ 公開3日間」なので、掛ける値も公開3日間の値でなければ意味が合わない。
        if ($baseYen === null || ($latest['periodDays'] ?? null) !== 3) {
            return null;
        }

        $comparables = [];
        foreach ((array) ($config['comparables'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $opening = self::positiveInt($row['openingYen'] ?? null);
            $final = self::positiveInt($row['finalYen'] ?? null);
            $title = is_string($row['title'] ?? null) ? trim($row['title']) : '';
            if ($opening === null || $final === null || $title === '') {
                continue;
            }
            $row['multiplier'] = $final / $opening;
            $comparables[] = $row;
        }
        if (count($comparables) < self::MIN_COMPARABLES) {
            return null;
        }

        $multipliers = array_column($comparables, 'multiplier');
        sort($multipliers);

        $movieId = (string) ($config['movieId'] ?? '');
        $quantiles = self::quantilesFrom($config['quantiles'] ?? null);
        $scenarios = [];
        foreach ($quantiles as $key => $q) {
            $multiplier = self::quantile($multipliers, $q);
            $amount = (int) round($baseYen * $multiplier);
            $scenarios[$key] = [
                'quantile' => $q,
                'multiplier' => $multiplier,
                'amountYen' => $amount,
                'rank' => self::rankFor($amount, $rankingMovies, $movieId),
            ];
        }

        return [
            'movieId' => $movieId,
            'title' => (string) ($config['title'] ?? ''),
            'showUntil' => (string) $config['showUntil'],
            'latest' => $latest + ['amountYen' => $baseYen],
            'comparables' => $comparables,
            'excluded' => array_values(array_filter((array) ($config['excluded'] ?? []), 'is_array')),
            'quantiles' => $quantiles,
            'quantileNote' => is_string($config['quantileNote'] ?? null) ? trim($config['quantileNote']) : '',
            'basisLabel' => is_string($config['basisLabel'] ?? null) ? trim($config['basisLabel']) : '',
            'scenarios' => $scenarios,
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
     * その金額で終わったら日本歴代何位か。対象作品自身は除き、
     * 金額がそれより大きい作品の数 + 1（同額は同順位）。
     *
     * @param  list<array<string, mixed>>  $rankingMovies
     */
    public static function rankFor(int $amountYen, array $rankingMovies, string $excludeMovieId = ''): int
    {
        $above = 0;
        foreach ($rankingMovies as $movie) {
            if ($excludeMovieId !== '' && (string) ($movie['id'] ?? '') === $excludeMovieId) {
                continue;
            }
            if ((int) ($movie['boxOffice'] ?? 0) > $amountYen) {
                $above++;
            }
        }

        return $above + 1;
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
