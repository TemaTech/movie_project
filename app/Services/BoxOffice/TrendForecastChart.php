<?php

namespace App\Services\BoxOffice;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * 公開中の作品ページに出す「興行収入の推移と最終の目安（試算）」グラフ。
 *
 * - 横軸は公開からの日数、縦軸は累計の興行収入。
 * - 実績: data/forecasts/japan.json の trend.actuals（公式発表の節目。手で足す）を点と実線で描く。
 * - 自動の値: ビルドごとに記録している Wikipedia の掲載値（data/history）を白抜きの点で描く。
 *   減った値・急に何倍にもなった値・公開前の値は捨て、前の値のまま続ける。
 * - 予想: 最新の点から OpeningForecast の低め・中央・高めまで点線で描き、低め〜高めを帯で塗る。
 *   途中の曲がり方は trend.curve.films（過去作の「公開◯日間で◯億円」）を平均した形を借りる。
 * - 日本歴代の近い順位の横線を、日本ランキングの現在の金額から引く。
 *
 * 外部ライブラリや JS は使わず、ビルド時に SVG の文字列を作るだけ。
 * 材料がおかしいときは InvalidArgumentException を投げる（呼び出し側でグラフなしにする）。
 */
class TrendForecastChart
{
    /** 1作品の累計としてありえない額（1000億円）。これ以上は入力ミスとみなす。 */
    public const MAX_YEN = 100_000_000_000;

    /** 自動の値が、直前の値から何倍を超えて増えたら捨てるか。 */
    public const AUTO_MAX_JUMP = 3.0;

    /** 曲がり方を借りるのに必要な作品数。足りなければ単純な曲線にして「イメージ」と書く。 */
    public const MIN_CURVE_FILMS = 2;

    public const DEFAULT_AXIS_DAYS = 120;

    public const DEFAULT_FINAL_DAY = 150;

    public const MAX_RANK_LINES = 4;

    private const W = 400;

    private const H = 310;

    private const PAD_L = 50.0;

    private const PAD_R = 92.0;

    private const PAD_T = 30.0;

    private const PAD_B = 40.0;

    private const BG = '#0a0a0a';

    private const GOLD = '#FFD700';

    private const AUTO = '#7dd3fc';

    private const SCENARIO_LABELS = ['high' => '高め', 'mid' => '中央', 'low' => '低め'];

    /**
     * グラフの中身を作る。
     *
     * @param  array<string, mixed>  $trend  data/forecasts/japan.json の trend
     * @param  array<string, mixed>  $forecast  OpeningForecast::compute の結果
     * @param  list<array<string, mixed>>  $rankingMovies  日本ランキング（id・title・boxOffice）
     * @param  list<mixed>  $autoPoints  記録済みの自動の値（at・boxOffice）。pageHistory.sparkline
     * @return array<string, mixed>
     */
    public static function build(array $trend, array $forecast, array $rankingMovies, array $autoPoints = []): array
    {
        $release = self::date($trend['releaseDate'] ?? null);
        if ($release === null) {
            throw new InvalidArgumentException('trend.releaseDate が YYYY-MM-DD ではありません');
        }
        $releaseDate = $release->format('Y-m-d');
        $axisDays = $trend['axisDays'] ?? self::DEFAULT_AXIS_DAYS;
        if (! is_int($axisDays) || $axisDays < 30 || $axisDays > 400) {
            $axisDays = self::DEFAULT_AXIS_DAYS;
        }

        $actuals = self::validateActuals($trend['actuals'] ?? null, $releaseDate);
        $lastActual = $actuals[array_key_last($actuals)];
        $auto = self::autoPoints($autoPoints, $releaseDate, $lastActual, $axisDays);

        $start = $auto !== [] ? $auto[array_key_last($auto)] : $lastActual;
        $shape = self::curveShape($trend['curve'] ?? null, $axisDays);
        $g = $shape['g'];

        $scenarios = [];
        foreach (array_keys(self::SCENARIO_LABELS) as $key) {
            $final = (int) ($forecast['scenarios'][$key]['amountYen'] ?? 0);
            if ($final <= 0) {
                throw new InvalidArgumentException("予想の {$key} がありません");
            }
            $effective = max($final, (int) $start['amountYen']);
            $scenarios[$key] = [
                'finalYen' => $final,
                'endYen' => $effective,
                'reached' => $effective > $final,
                'points' => self::projection($start['day'], (int) $start['amountYen'], $effective, $g, $axisDays),
            ];
        }

        $movieId = (string) ($forecast['movieId'] ?? '');
        $lines = self::rankLines(
            $rankingMovies,
            $movieId,
            min(array_column($scenarios, 'endYen')),
            max(array_column($scenarios, 'endYen')),
            (int) $start['amountYen'],
        );

        $autoSource = is_array($trend['autoSource'] ?? null) ? $trend['autoSource'] : [];

        return [
            'movieId' => $movieId,
            'title' => (string) ($forecast['title'] ?? ''),
            'releaseDate' => $releaseDate,
            'axisDays' => $axisDays,
            'actuals' => $actuals,
            'auto' => $auto,
            'autoSource' => [
                'name' => is_string($autoSource['name'] ?? null) ? $autoSource['name'] : 'Wikipedia の掲載値（自動で記録）',
                'url' => is_string($autoSource['url'] ?? null) && str_starts_with($autoSource['url'], 'https://') ? $autoSource['url'] : '',
            ],
            'start' => $start,
            'scenarios' => $scenarios,
            'lines' => $lines,
            'shape' => ['films' => $shape['films'], 'isImage' => $shape['isImage'], 'assumedFinalDay' => $shape['assumedFinalDay']],
        ];
    }

    /**
     * 手で書いた公式発表の実績を確かめる。日付の形・公開日以降・日付順・累計が減らない・
     * 金額の範囲・https の出典があること。1つでも違えば例外（グラフは出さない）。
     *
     * @return list<array<string, mixed>>
     */
    public static function validateActuals(mixed $actuals, string $releaseDate): array
    {
        if (! is_array($actuals) || $actuals === [] || ! array_is_list($actuals)) {
            throw new InvalidArgumentException('trend.actuals が空です');
        }
        $release = self::date($releaseDate);
        $rows = [];
        $previous = null;
        foreach ($actuals as $i => $row) {
            $n = $i + 1;
            if (! is_array($row)) {
                throw new InvalidArgumentException("actuals の{$n}行目の形が違います");
            }
            $date = self::date($row['date'] ?? null);
            if ($date === null) {
                throw new InvalidArgumentException("actuals の{$n}行目の date が YYYY-MM-DD ではありません");
            }
            if ($date->lessThan($release)) {
                throw new InvalidArgumentException("actuals の{$n}行目の date が公開日より前です");
            }
            $amount = $row['amountYen'] ?? null;
            if (! is_int($amount) || $amount <= 0 || $amount > self::MAX_YEN) {
                throw new InvalidArgumentException("actuals の{$n}行目の amountYen が正しくありません");
            }
            $sources = self::httpsSources($row['sources'] ?? null);
            if ($sources === []) {
                throw new InvalidArgumentException("actuals の{$n}行目に https の出典がありません");
            }
            if ($previous !== null) {
                if ($date->lessThanOrEqualTo($previous['dateObj'])) {
                    throw new InvalidArgumentException("actuals の{$n}行目の date が前の行より古いか同じです（古い順に並べてください）");
                }
                if ($amount < $previous['amountYen']) {
                    throw new InvalidArgumentException("actuals の{$n}行目の累計が前の行より減っています");
                }
            }
            $day = (int) $release->diffInDays($date) + 1;
            $label = is_string($row['label'] ?? null) && trim($row['label']) !== '' ? trim($row['label']) : self::oku($amount);
            $current = [
                'date' => $date->format('Y-m-d'),
                'dateObj' => $date,
                'day' => $day,
                'amountYen' => $amount,
                'label' => $label,
                'announcedOn' => is_string($row['announcedOn'] ?? null) ? $row['announcedOn'] : '',
                'announcedBy' => is_string($row['announcedBy'] ?? null) ? $row['announcedBy'] : '',
                'sources' => $sources,
                'kind' => 'official',
            ];
            $rows[] = $current;
            $previous = $current;
        }

        return array_map(function (array $row) {
            unset($row['dateObj']);

            return $row;
        }, $rows);
    }

    /**
     * 自動で記録した値（Wikipedia の掲載値）のうち、最後の公式発表より後で、より大きく、
     * おかしくないものだけを残す。おかしい値は捨てて、前の値のまま続ける。
     *
     * @param  list<mixed>  $points
     * @param  array<string, mixed>  $lastActual
     * @return list<array{day: int, date: string, at: string, amountYen: int, kind: string}>
     */
    public static function autoPoints(array $points, string $releaseDate, array $lastActual, int $axisDays): array
    {
        $release = self::date($releaseDate);
        $rows = [];
        foreach ($points as $point) {
            if (! is_array($point) || ! is_string($point['at'] ?? null)) {
                continue;
            }
            $amount = $point['boxOffice'] ?? null;
            if (! is_int($amount) || $amount <= 0) {
                continue;
            }
            try {
                $at = CarbonImmutable::parse($point['at'])->setTimezone('Asia/Tokyo');
            } catch (\Throwable) {
                continue;
            }
            $rows[] = ['at' => $at, 'amountYen' => $amount];
        }
        usort($rows, fn (array $a, array $b) => $a['at']->getTimestamp() <=> $b['at']->getTimestamp());

        $kept = [];
        $previousDay = (int) $lastActual['day'];
        $previousAmount = (int) $lastActual['amountYen'];
        foreach ($rows as $row) {
            $day = (int) $release->diffInDays($row['at']->startOfDay()) + 1;
            if ($row['at']->lessThan($release) || $day <= $previousDay || $day > $axisDays) {
                continue;
            }
            $amount = $row['amountYen'];
            if ($amount <= $previousAmount || $amount > self::MAX_YEN || $amount > $previousAmount * self::AUTO_MAX_JUMP) {
                continue;
            }
            $kept[] = [
                'day' => $day,
                'date' => $row['at']->format('Y-m-d'),
                'at' => $row['at']->toIso8601String(),
                'amountYen' => $amount,
                'kind' => 'auto',
            ];
            $previousDay = $day;
            $previousAmount = $amount;
        }

        return $kept;
    }

    /**
     * 日ごとの「最終に対する累計の割合」の曲線 g(0..axisDays)。g(axisDays) = 1。
     *
     * @return array{g: array<int, float>, films: list<array<string, mixed>>, isImage: bool, assumedFinalDay: int}
     */
    public static function curveShape(mixed $curve, int $axisDays): array
    {
        $curve = is_array($curve) ? $curve : [];
        $assumed = $curve['assumedFinalDay'] ?? self::DEFAULT_FINAL_DAY;
        if (! is_int($assumed) || $assumed < 30 || $assumed > 400) {
            $assumed = self::DEFAULT_FINAL_DAY;
        }

        $films = [];
        foreach ((array) ($curve['films'] ?? []) as $film) {
            $knots = is_array($film) ? self::filmKnots($film, $assumed) : null;
            if ($knots === null) {
                continue;
            }
            $films[] = [
                'title' => trim((string) $film['title']),
                'finalYen' => (int) $film['finalYen'],
                'finalDay' => $knots[array_key_last($knots)][0],
                'finalDayAssumed' => ! is_int($film['finalDay'] ?? null),
                'milestones' => array_map(fn (array $m) => [
                    'day' => (int) $m['day'],
                    'amountYen' => (int) $m['amountYen'],
                    'sources' => self::httpsSources($m['sources'] ?? null),
                ], $film['milestones']),
                'knots' => $knots,
            ];
        }

        $g = [];
        if (count($films) >= self::MIN_CURVE_FILMS) {
            $avg = [];
            $reach = $axisDays + intdiv($axisDays, 6) + 1;
            for ($d = 0; $d <= $reach; $d++) {
                $sum = 0.0;
                foreach ($films as $film) {
                    $sum += self::interpolate($film['knots'], $d);
                }
                $avg[$d] = $sum / count($films);
            }
            // 節目を直線でつないだ折れ目をならす。幅は日数に比例（公開直後はほぼそのまま）。
            // 窓の両端が日数とともに右へしか動かないので、増え続ける形は崩れない。
            $smooth = [];
            for ($d = 0; $d <= $axisDays; $d++) {
                $w = intdiv($d, 6);
                $smooth[$d] = array_sum(array_slice($avg, $d - $w, 2 * $w + 1)) / (2 * $w + 1);
            }
            $end = $smooth[$axisDays];
            if ($end > 0) {
                foreach ($smooth as $d => $value) {
                    $g[$d] = min(1.0, $value / $end);
                }
            }
        }

        $isImage = $g === [];
        if ($isImage) {
            // 借りる形が無いときの単純な曲線（最初に大きく伸び、だんだん緩やかになる）。
            $tau = 18.0;
            $end = 1 - exp(-$axisDays / $tau);
            for ($d = 0; $d <= $axisDays; $d++) {
                $g[$d] = (1 - exp(-$d / $tau)) / $end;
            }
            $films = [];
        }

        foreach ($films as &$film) {
            unset($film['knots']);
        }
        unset($film);

        return ['g' => $g, 'films' => $films, 'isImage' => $isImage, 'assumedFinalDay' => $assumed];
    }

    /**
     * 最新の点 (d0, a0) から axisDays 日目に end まで、借りた形 g に沿って伸ばした点の列。
     *
     * @param  array<int, float>  $g
     * @return list<array{0: int, 1: int}>
     */
    public static function projection(int $d0, int $a0, int $end, array $g, int $axisDays): array
    {
        if ($d0 >= $axisDays) {
            return [];
        }
        $g0 = $g[$d0] ?? 0.0;
        $points = [[$d0, $a0]];
        for ($d = $d0 + 1; $d <= $axisDays; $d++) {
            if ($d > 30 && $d % 5 !== 0 && $d !== $axisDays) {
                continue;
            }
            $ratio = $g0 >= 1.0 ? 1.0 : (($g[$d] ?? 1.0) - $g0) / (1.0 - $g0);
            $points[] = [$d, (int) round($a0 + ($end - $a0) * max(0.0, min(1.0, $ratio)))];
        }

        return $points;
    }

    /**
     * 低め〜高めの範囲に入る順位と、そのすぐ上・すぐ下の順位の横線。
     *
     * @param  list<array<string, mixed>>  $rankingMovies
     * @return list<array{rank: int, title: string, amountYen: int}>
     */
    public static function rankLines(array $rankingMovies, string $movieId, int $low, int $high, int $floor): array
    {
        $others = [];
        foreach ($rankingMovies as $movie) {
            if (! is_array($movie) || (string) ($movie['id'] ?? '') === $movieId) {
                continue;
            }
            $amount = (int) ($movie['boxOffice'] ?? 0);
            $title = trim((string) ($movie['title'] ?? ''));
            if ($amount > 0 && $title !== '') {
                $others[] = ['title' => $title, 'amountYen' => $amount];
            }
        }
        usort($others, fn (array $a, array $b) => $b['amountYen'] <=> $a['amountYen']);

        $above = null;
        $inside = [];
        $below = null;
        foreach ($others as $row) {
            if ($row['amountYen'] > $high) {
                $above = $row;
            } elseif ($row['amountYen'] >= $low) {
                $inside[] = $row;
            } elseif ($below === null && $row['amountYen'] > $floor) {
                $below = $row;
            }
        }

        $room = self::MAX_RANK_LINES - ($above ? 1 : 0) - ($below ? 1 : 0);
        $picked = array_merge($above ? [$above] : [], array_slice($inside, 0, max(0, $room)), $below ? [$below] : []);

        return array_map(fn (array $row) => [
            'rank' => OpeningForecast::rankFor($row['amountYen'], $rankingMovies, $movieId),
            'title' => $row['title'],
            'amountYen' => $row['amountYen'],
        ], $picked);
    }

    /**
     * 作品ページに入れる HTML（figure + 凡例 + 注意書き + 出典）。
     *
     * @param  array<string, mixed>  $model
     */
    public static function html(array $model): string
    {
        $summary = self::summary($model);
        $svg = self::svg($model, $summary);

        $officialSources = [];
        foreach ($model['actuals'] as $row) {
            $by = $row['announcedBy'] !== '' ? $row['announcedBy'].'発表、' : '';
            $officialSources[] = '<li>'.self::e($row['label']).'（'.self::e($by).self::e(self::jpDate($row['date'])).'までの累計）: '
                .self::links($row['sources']).'</li>';
        }

        $autoNote = '';
        if ($model['auto'] !== []) {
            $last = $model['auto'][array_key_last($model['auto'])];
            $source = $model['autoSource']['url'] !== ''
                ? '<a href="'.self::e($model['autoSource']['url']).'" target="_blank" rel="noreferrer">'.self::e($model['autoSource']['name']).'</a>'
                : self::e($model['autoSource']['name']);
            $autoNote = '<li>白抜きの点（最新は'.self::e(self::jpDate($last['date'])).'に記録した'.self::e(self::oku($last['amountYen'])).'）: '.$source
                .'。公式発表ではなく、記録した日に置いているため、実際の集計日より後ろにずれることがあります。</li>';
        }

        if ($model['shape']['isImage']) {
            $shapeNote = '<p class="movie-trend-note">途中の曲がり方は、借りられる過去作の推移が足りないため単純な曲線にしています。<strong>途中の形はイメージです。</strong></p>';
        } else {
            $items = '';
            foreach ($model['shape']['films'] as $film) {
                $steps = [];
                foreach ($film['milestones'] as $m) {
                    $steps[] = $m['day'].'日間 '.self::e(self::oku($m['amountYen'])).'（'.self::links($m['sources']).'）';
                }
                $finalDay = $film['finalDayAssumed']
                    ? '最終'.self::e(self::oku($film['finalYen'])).'（'.$model['shape']['assumedFinalDay'].'日目に届いたと仮定）'
                    : '最終'.self::e(self::oku($film['finalYen'])).'（公開'.$film['finalDay'].'日間）';
                $items .= '<li>'.self::e($film['title']).': '.implode('、', $steps).'、'.$finalDay.'</li>';
            }
            $shapeNote = '<details class="movie-trend-details"><summary>途中の曲がり方の決め方（借りた作品'.count($model['shape']['films']).'本と出典）</summary>'
                .'<p>比べた作品のうち「公開◯日間で◯億円」の報道を確認できた作品について、最終興収に対する累計の割合を日ごとに直線でつなぎ、平均した形を借りています。'
                .'最新の点からその形に沿って、公開'.$model['axisDays'].'日目に最終の目安に届くように伸ばしています。最後の節目から最終興収まではだんだん緩やかになる曲線でつなぎ、終映日が分からない作品は'.$model['shape']['assumedFinalDay'].'日目に最終興収に届いたと仮定しました。曲がり方はあくまで目安です。</p>'
                .'<ul>'.$items.'</ul></details>';
        }

        $reachedNote = '';
        foreach ($model['scenarios'] as $key => $scenario) {
            if ($scenario['reached']) {
                $reachedNote .= self::SCENARIO_LABELS[$key].'（'.self::oku($scenario['finalYen']).'）、';
            }
        }
        if ($reachedNote !== '') {
            $reachedNote = '<p class="movie-trend-note">最新の累計がすでに'.self::e(rtrim($reachedNote, '、')).'の目安を超えているため、その線は最新の累計で横ばいにしています。</p>';
        }

        return '<figure class="movie-trend" aria-labelledby="trend-caption">'
            .'<h3 class="movie-trend-heading">興行収入の推移と最終の目安（グラフ・試算）</h3>'
            .'<div class="movie-trend-svg">'.$svg.'</div>'
            .'<ul class="movie-trend-legend" aria-hidden="true">'
            .'<li><span class="movie-trend-key is-actual"></span>実績（公式発表）</li>'
            .($model['auto'] !== [] ? '<li><span class="movie-trend-key is-auto"></span>自動で記録した値（Wikipedia）</li>' : '')
            .'<li><span class="movie-trend-key is-mid"></span>予想（中央）</li>'
            .'<li><span class="movie-trend-key is-band"></span>低め〜高めの幅</li>'
            .'<li><span class="movie-trend-key is-rank"></span>日本歴代の順位</li>'
            .'</ul>'
            .'<figcaption id="trend-caption" class="movie-trend-caption">'.self::e($summary).'</figcaption>'
            .'<p class="movie-trend-note"><strong>点線と帯はムビランの予想・試算で、公式の数字ではありません。</strong>'
            .'横線はこのサイトの日本ランキングの現在の金額です（この作品自身は除く）。</p>'
            .'<p class="movie-trend-note">グラフの実績の出典:</p><ul class="movie-trend-sources">'.implode('', $officialSources).$autoNote.'</ul>'
            .$reachedNote
            .$shapeNote
            .'</figure>';
    }

    /**
     * 代替テキスト（SVG の desc と figcaption に使う）。
     *
     * @param  array<string, mixed>  $model
     */
    public static function summary(array $model): string
    {
        $title = $model['title'] !== '' ? '『'.$model['title'].'』の' : '';
        $actuals = [];
        foreach ($model['actuals'] as $row) {
            $actuals[] = $row['day'] === 1
                ? '初日（'.self::jpDate($row['date']).'）に'.self::oku($row['amountYen'])
                : '公開'.$row['day'].'日間（'.self::jpDate($row['date']).'まで）で'.self::oku($row['amountYen']);
        }
        $text = $title.'累計興行収入の推移と最終の目安。横軸は公開からの日数、縦軸は累計の興行収入。'
            .'公式発表の実績: '.implode('、', $actuals).'。';
        if ($model['auto'] !== []) {
            $last = $model['auto'][array_key_last($model['auto'])];
            $text .= 'Wikipedia の掲載値（自動記録）: '.self::jpDate($last['date']).'に'.self::oku($last['amountYen']).'。';
        }
        $s = $model['scenarios'];
        $text .= '予想（ムビランの試算で公式の数字ではない）: 公開'.$model['axisDays'].'日目に低め約'.self::oku($s['low']['endYen'])
            .'、中央約'.self::oku($s['mid']['endYen']).'、高め約'.self::oku($s['high']['endYen']).'。';
        if ($model['lines'] !== []) {
            $lines = array_map(fn (array $l) => $l['rank'].'位『'.$l['title'].'』'.self::oku($l['amountYen']), $model['lines']);
            $text .= '横線は日本歴代の順位: '.implode('、', $lines).'。';
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $model
     */
    public static function svg(array $model, ?string $summary = null): string
    {
        $summary ??= self::summary($model);
        $axisDays = (int) $model['axisDays'];
        $plotW = self::W - self::PAD_L - self::PAD_R;
        $plotH = self::H - self::PAD_T - self::PAD_B;
        $baseY = self::PAD_T + $plotH;
        $xRight = self::PAD_L + $plotW;

        $top = max(
            max(array_column($model['scenarios'], 'endYen')),
            $model['lines'] === [] ? 0 : max(array_column($model['lines'], 'amountYen')),
        ) * 1.06;
        [$yMax, $step] = self::yScale($top);

        $x = fn (float $day): float => self::PAD_L + ($day / $axisDays) * $plotW;
        $y = fn (float $yen): float => $baseY - ($yen / $yMax) * $plotH;
        $f = fn (float $v): string => rtrim(rtrim(sprintf('%.1f', $v), '0'), '.');
        $pts = fn (array $list): string => implode(' ', array_map(fn (array $p) => $f($x($p[0])).','.$f($y($p[1])), $list));

        $out = '';
        // 目盛り（横のガイド線と縦軸の金額）
        for ($v = 0; $v <= $yMax + 1; $v += $step) {
            $gy = $y($v);
            $out .= '<line x1="'.$f(self::PAD_L).'" y1="'.$f($gy).'" x2="'.$f($xRight).'" y2="'.$f($gy).'" stroke="#ffffff" stroke-opacity="'.($v === 0 ? '0.35' : '0.08').'"/>';
            $out .= '<text x="'.$f(self::PAD_L - 6).'" y="'.$f($gy + 5).'" text-anchor="end" font-size="15" fill="#a0a0a0">'.($v / 100_000_000).'億</text>';
        }
        // 横軸の日数
        foreach ([1, 30, 60, 90, $axisDays] as $tick) {
            if ($tick > $axisDays || ($tick !== $axisDays && $axisDays - $tick < 15)) {
                continue;
            }
            $tx = $x($tick);
            $anchor = $tick === 1 ? 'start' : ($tick === $axisDays ? 'end' : 'middle');
            $label = $tick === 1 ? '初日' : $tick.'日';
            $out .= '<line x1="'.$f($tx).'" y1="'.$f($baseY).'" x2="'.$f($tx).'" y2="'.$f($baseY + 4).'" stroke="#ffffff" stroke-opacity="0.35"/>';
            $out .= '<text x="'.$f($tx).'" y="'.$f($baseY + 21).'" text-anchor="'.$anchor.'" font-size="15" fill="#a0a0a0">'.$label.'</text>';
        }
        $out .= '<text x="'.$f(self::PAD_L).'" y="18" font-size="14" fill="#a0a0a0">累計の興行収入</text>';
        $out .= '<text x="'.$f($xRight).'" y="'.(self::H - 2).'" text-anchor="end" font-size="14" fill="#a0a0a0">公開からの日数</text>';

        // 日本歴代の順位の横線（近すぎる線は重なるので省く）
        $placed = [];
        foreach ($model['lines'] as $line) {
            $ly = $y($line['amountYen']);
            foreach ($placed as $py) {
                if (abs($py - $ly) < 17) {
                    continue 2;
                }
            }
            $placed[] = $ly;
            $label = $line['rank'].'位 '.mb_strimwidth($line['title'], 0, 22, '…').' '.self::oku($line['amountYen']);
            $out .= '<line x1="'.$f(self::PAD_L).'" y1="'.$f($ly).'" x2="'.$f($xRight).'" y2="'.$f($ly).'" stroke="#9ca3af" stroke-opacity="0.75" stroke-width="1"/>';
            $out .= self::haloText(self::PAD_L + 4, $ly - 4, $label, 14, '#d1d5db', 'start');
        }

        // 予想の帯と点線
        $s = $model['scenarios'];
        if ($s['high']['points'] !== [] && $s['low']['points'] !== []) {
            $band = array_merge($s['high']['points'], array_reverse($s['low']['points']));
            $out .= '<polygon points="'.$pts($band).'" fill="'.self::GOLD.'" fill-opacity="0.14"/>';
            $out .= '<polyline points="'.$pts($s['high']['points']).'" fill="none" stroke="'.self::GOLD.'" stroke-opacity="0.55" stroke-width="1.5" stroke-dasharray="3 4"/>';
            $out .= '<polyline points="'.$pts($s['low']['points']).'" fill="none" stroke="'.self::GOLD.'" stroke-opacity="0.55" stroke-width="1.5" stroke-dasharray="3 4"/>';
            $out .= '<polyline points="'.$pts($s['mid']['points']).'" fill="none" stroke="'.self::GOLD.'" stroke-width="2" stroke-dasharray="7 5"/>';

            // 右端のラベル（重ならないように上下にずらす）
            $labels = [];
            foreach (self::SCENARIO_LABELS as $key => $name) {
                $labels[] = ['y' => $y($s[$key]['endYen']), 'text' => $name.' '.self::oku($s[$key]['endYen'], true), 'mid' => $key === 'mid'];
            }
            $labels = self::spread($labels, 17, self::PAD_T + 6, $baseY);
            foreach ($labels as $label) {
                $out .= '<text x="'.$f($xRight + 5).'" y="'.$f($label['y'] + 5).'" font-size="15" fill="'.self::GOLD.'"'.($label['mid'] ? ' font-weight="bold"' : ' fill-opacity="0.85"').'>'.self::e($label['text']).'</text>';
            }
        }

        // 実績（公式）の実線と点
        $actualPts = [[0, 0]];
        foreach ($model['actuals'] as $row) {
            $actualPts[] = [$row['day'], $row['amountYen']];
        }
        $out .= '<polyline points="'.$pts($actualPts).'" fill="none" stroke="'.self::GOLD.'" stroke-width="2.5" stroke-linejoin="round"/>';
        foreach ($model['actuals'] as $row) {
            $out .= '<circle cx="'.$f($x($row['day'])).'" cy="'.$f($y($row['amountYen'])).'" r="4.5" fill="'.self::GOLD.'"/>';
        }
        $actualLabels = [];
        foreach ($model['actuals'] as $row) {
            $actualLabels[] = ['y' => $y($row['amountYen']), 'x' => $x($row['day']), 'text' => self::shortLabel($row)];
        }
        foreach (self::spread($actualLabels, 16, self::PAD_T + 6, $baseY - 4) as $label) {
            $out .= self::haloText($label['x'] + 8, $label['y'] + 5, $label['text'], 15, '#ffffff', 'start');
        }

        // 自動で記録した値（白抜きの点）
        if ($model['auto'] !== []) {
            $lastActual = $model['actuals'][array_key_last($model['actuals'])];
            $autoPts = array_merge([[$lastActual['day'], $lastActual['amountYen']]], array_map(fn (array $r) => [$r['day'], $r['amountYen']], $model['auto']));
            $out .= '<polyline points="'.$pts($autoPts).'" fill="none" stroke="'.self::AUTO.'" stroke-width="1.5" stroke-opacity="0.8"/>';
            foreach ($model['auto'] as $row) {
                $out .= '<circle cx="'.$f($x($row['day'])).'" cy="'.$f($y($row['amountYen'])).'" r="4.5" fill="'.self::BG.'" stroke="'.self::AUTO.'" stroke-width="2"/>';
            }
            $last = $model['auto'][array_key_last($model['auto'])];
            $out .= self::haloText($x($last['day']) + 8, $y($last['amountYen']) + 18, $last['day'].'日目 '.self::oku($last['amountYen']), 14, self::AUTO, 'start');
        }

        $id = 'trend-'.preg_replace('/[^a-z0-9-]/i', '', (string) $model['movieId']);
        $title = ($model['title'] !== '' ? '『'.$model['title'].'』' : '').'興行収入の推移と最終の目安（試算）';

        return '<svg xmlns="http://www.w3.org/2000/svg" class="movie-trend-chart" viewBox="0 0 '.self::W.' '.self::H.'" role="img" aria-labelledby="'.$id.'-title '.$id.'-desc" font-family="system-ui, -apple-system, \'Hiragino Sans\', \'Noto Sans JP\', sans-serif">'
            .'<title id="'.$id.'-title">'.self::e($title).'</title>'
            .'<desc id="'.$id.'-desc">'.self::e($summary).'</desc>'
            .$out
            .'</svg>';
    }

    /**
     * 金額の表示。100億円以上で short のときは整数に丸める。
     */
    public static function oku(int $yen, bool $short = false): string
    {
        $oku = $yen / 100_000_000;
        if ($short && $oku >= 100) {
            return number_format($oku, 0).'億';
        }

        return number_format($oku, 1).'億円';
    }

    /**
     * @return array{0: int, 1: int} 縦軸の上端と目盛りの間隔（円）
     */
    private static function yScale(float $top): array
    {
        foreach ([10, 20, 25, 50, 100, 200] as $okuStep) {
            $step = $okuStep * 100_000_000;
            $count = (int) ceil($top / $step);
            if ($count <= 9) {
                return [max(1, $count) * $step, $step];
            }
        }
        $step = 50_000_000_000;

        return [(int) ceil($top / $step) * $step, $step];
    }

    /**
     * ラベルの y が近すぎるときに上下へずらす。
     *
     * @param  list<array<string, mixed>>  $labels
     * @return list<array<string, mixed>>
     */
    private static function spread(array $labels, float $gap, float $minY, float $maxY): array
    {
        usort($labels, fn (array $a, array $b) => $a['y'] <=> $b['y']);
        $count = count($labels);
        for ($i = 1; $i < $count; $i++) {
            if ($labels[$i]['y'] - $labels[$i - 1]['y'] < $gap) {
                $labels[$i]['y'] = $labels[$i - 1]['y'] + $gap;
            }
        }
        if ($count > 0 && $labels[$count - 1]['y'] > $maxY) {
            $labels[$count - 1]['y'] = $maxY;
            for ($i = $count - 2; $i >= 0; $i--) {
                $labels[$i]['y'] = min($labels[$i]['y'], $labels[$i + 1]['y'] - $gap);
            }
        }
        foreach ($labels as &$label) {
            $label['y'] = max($minY, $label['y']);
        }
        unset($label);

        return $labels;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function shortLabel(array $row): string
    {
        $head = $row['day'] === 1 ? '初日' : $row['day'].'日間';

        return $head.' '.self::oku((int) $row['amountYen']);
    }

    private static function haloText(float $x, float $y, string $text, int $size, string $color, string $anchor): string
    {
        return sprintf(
            '<text x="%.1f" y="%.1f" text-anchor="%s" font-size="%d" fill="%s" stroke="%s" stroke-width="4" stroke-linejoin="round" paint-order="stroke">%s</text>',
            $x,
            $y,
            $anchor,
            $size,
            $color,
            self::BG,
            self::e($text),
        );
    }

    /**
     * @param  array<string, mixed>  $film
     * @return list<array{0: int, 1: float}>|null  (日, 割合) の折れ線。使えない作品は null
     */
    private static function filmKnots(array $film, int $assumedFinalDay): ?array
    {
        $title = is_string($film['title'] ?? null) ? trim($film['title']) : '';
        $final = $film['finalYen'] ?? null;
        $milestones = $film['milestones'] ?? null;
        if ($title === '' || ! is_int($final) || $final <= 0 || ! is_array($milestones) || $milestones === [] || ! array_is_list($milestones)) {
            return null;
        }
        $knots = [[0, 0.0]];
        foreach ($milestones as $m) {
            if (! is_array($m) || ! is_int($m['day'] ?? null) || ! is_int($m['amountYen'] ?? null) || self::httpsSources($m['sources'] ?? null) === []) {
                return null;
            }
            [$lastDay, $lastRatio] = $knots[array_key_last($knots)];
            $ratio = $m['amountYen'] / $final;
            if ($m['day'] <= $lastDay || $m['amountYen'] <= 0 || $ratio > 1.0 || $ratio < $lastRatio) {
                return null;
            }
            $knots[] = [$m['day'], $ratio];
        }
        $lastDay = $knots[array_key_last($knots)][0];
        $finalDay = $film['finalDay'] ?? null;
        $finalDay = is_int($finalDay) && $finalDay > $lastDay ? $finalDay : max($assumedFinalDay, $lastDay + 30);
        $knots[] = [$finalDay, 1.0];

        return $knots;
    }

    /**
     * @param  list<array{0: int, 1: float}>  $knots
     */
    private static function interpolate(array $knots, int $day): float
    {
        $count = count($knots);
        for ($i = 1; $i < $count; $i++) {
            [$d1, $r1] = $knots[$i];
            if ($day <= $d1) {
                [$d0, $r0] = $knots[$i - 1];
                $t = ($day - $d0) / max(1, $d1 - $d0);
                // 最後の節目から最終興収までは報道が無いので、だんだん緩やかになる曲線（2次）でつなぐ。
                if ($i === $count - 1) {
                    $t = 1 - (1 - $t) ** 2;
                }

                return $r0 + ($r1 - $r0) * $t;
            }
        }

        return 1.0;
    }

    /**
     * @return list<array{name: string, url: string}>
     */
    private static function httpsSources(mixed $sources): array
    {
        $out = [];
        foreach (is_array($sources) ? $sources : [] as $source) {
            $url = is_array($source) && is_string($source['url'] ?? null) ? $source['url'] : '';
            if (! str_starts_with($url, 'https://')) {
                continue;
            }
            $name = is_string($source['name'] ?? null) && $source['name'] !== '' ? $source['name'] : $url;
            $out[] = ['name' => $name, 'url' => $url];
        }

        return $out;
    }

    /**
     * @param  list<array{name: string, url: string}>  $sources
     */
    private static function links(array $sources): string
    {
        return implode('、', array_map(
            fn (array $s) => '<a href="'.self::e($s['url']).'" target="_blank" rel="noreferrer">'.self::e($s['name']).'</a>',
            $sources,
        ));
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'Asia/Tokyo');
        } catch (\Throwable) {
            return null;
        }

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    private static function jpDate(string $ymd): string
    {
        $date = self::date($ymd);

        return $date ? $date->format('n月j日') : $ymd;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
