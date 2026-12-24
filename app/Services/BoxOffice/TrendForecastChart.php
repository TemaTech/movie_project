<?php

namespace App\Services\BoxOffice;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * 公開中の作品ページに出す「興行収入の実績と予想」グラフ。見えるのはグラフと凡例（実績・予想）だけで、
 * 説明と出典は detailsItems() で「計算方法と出典」に畳む。
 *
 * - 横軸は公開からの日数、縦軸は累計の興行収入。
 * - 実績: data/forecasts/（japan.json・global.json）の trend.actuals（公式発表の節目。手で足す）を点と実線で描く。
 * - 自動の値: ビルドごとに記録している値（data/history。日本は Wikipedia、世界は TMDB の掲載値）を白抜きの点で描く（凡例は「実績」にまとめる）。
 *   減った値・急に何倍にもなった値・公開前の値は捨て、前の値のまま続ける。
 * - 予想: 最新の点から OpeningForecast の低め〜高めを帯で塗り、中央を点線で描く。
 *   途中の曲がり方は trend.curve.films（過去作の「公開◯日間で◯億円」）を平均した形を借りる。
 * - 歴代の近い順位の横線（最大3本）を、同じ市場のランキングの現在の金額から引く。
 * - 金額の単位と文言は、予想の対象の市場（ForecastMarket）で切り替える。
 *
 * 外部ライブラリや JS は使わず、ビルド時に SVG の文字列を作るだけ。
 * 材料がおかしいときは InvalidArgumentException を投げる（呼び出し側でグラフなしにする）。
 */
class TrendForecastChart
{
    /** 自動の値が、直前の値から何倍を超えて増えたら捨てるか。 */
    public const AUTO_MAX_JUMP = 3.0;

    /** 曲がり方を借りるのに必要な作品数。足りなければ単純な曲線にして「イメージ」と書く。 */
    public const MIN_CURVE_FILMS = 2;

    public const DEFAULT_AXIS_DAYS = 120;

    public const DEFAULT_FINAL_DAY = 150;

    public const MAX_RANK_LINES = 3;

    /**
     * viewBox の幅と高さ。スマホ（表示幅およそ340〜350px）で 1単位 ≒ 1px になる幅にし、
     * 文字（FONT 単位）が実寸14px前後で読めるようにする。縦長にして横線どうしの間を空ける。
     */
    private const W = 360;

    private const H = 380;

    /** グラフの文字の大きさ（viewBox の単位）。 */
    private const FONT = 15;

    private const PAD_L = 52.0;

    /** 右余白の最小値。実際は右端の「290〜340億」の幅から決める。 */
    private const PAD_R_MIN = 60.0;

    private const PAD_T = 26.0;

    private const PAD_B = 36.0;

    private const BG = '#0a0a0a';

    private const GOLD = '#FFD700';

    private const SCENARIO_LABELS = ['high' => '高め', 'mid' => '中央', 'low' => '低め'];

    /**
     * グラフの中身を作る。
     *
     * @param  array<string, mixed>  $trend  設定の trend（OpeningForecast::load で金額のキーをそろえたもの）
     * @param  array<string, mixed>  $forecast  OpeningForecast::compute の結果
     * @param  list<array<string, mixed>>  $rankingMovies  同じ市場のランキング（id・title・boxOffice）
     * @param  list<mixed>  $autoPoints  記録済みの自動の値（at・boxOffice）。pageHistory.sparkline
     * @return array<string, mixed>
     */
    public static function build(array $trend, array $forecast, array $rankingMovies, array $autoPoints = []): array
    {
        $market = $forecast['market'] ?? ForecastMarket::Japan;
        $release = self::date($trend['releaseDate'] ?? null);
        if ($release === null) {
            throw new InvalidArgumentException('trend.releaseDate が YYYY-MM-DD ではありません');
        }
        $releaseDate = $release->format('Y-m-d');
        $axisDays = $trend['axisDays'] ?? self::DEFAULT_AXIS_DAYS;
        if (! is_int($axisDays) || $axisDays < 30 || $axisDays > 400) {
            $axisDays = self::DEFAULT_AXIS_DAYS;
        }

        $actuals = self::validateActuals($trend['actuals'] ?? null, $releaseDate, $market);
        $lastActual = $actuals[array_key_last($actuals)];
        $auto = self::autoPoints($autoPoints, $releaseDate, $lastActual, $axisDays, $market);

        $start = $auto !== [] ? $auto[array_key_last($auto)] : $lastActual;
        $shape = self::curveShape($trend['curve'] ?? null, $axisDays);
        $g = $shape['g'];

        $scenarios = [];
        foreach (array_keys(self::SCENARIO_LABELS) as $key) {
            $final = (int) ($forecast['scenarios'][$key]['amount'] ?? 0);
            if ($final <= 0) {
                throw new InvalidArgumentException("予想の {$key} がありません");
            }
            $effective = max($final, (int) $start['amount']);
            $scenarios[$key] = [
                'finalAmount' => $final,
                'endAmount' => $effective,
                'reached' => $effective > $final,
                'points' => self::projection($start['day'], (int) $start['amount'], $effective, $g, $axisDays),
            ];
        }

        $movieId = (string) ($forecast['movieId'] ?? '');
        $lines = self::rankLines(
            $rankingMovies,
            $movieId,
            min(array_column($scenarios, 'endAmount')),
            max(array_column($scenarios, 'endAmount')),
            (int) $start['amount'],
            is_array($trend['shortTitles'] ?? null) ? $trend['shortTitles'] : [],
        );

        $autoSource = is_array($trend['autoSource'] ?? null) ? $trend['autoSource'] : [];

        return [
            'market' => $market,
            'movieId' => $movieId,
            'title' => (string) ($forecast['title'] ?? ''),
            'releaseDate' => $releaseDate,
            'axisDays' => $axisDays,
            'actuals' => $actuals,
            'auto' => $auto,
            'autoSource' => [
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
    public static function validateActuals(mixed $actuals, string $releaseDate, ForecastMarket $market = ForecastMarket::Japan): array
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
            $amount = $row['amount'] ?? null;
            if (! is_int($amount) || $amount <= 0 || $amount > $market->maxAmount()) {
                throw new InvalidArgumentException("actuals の{$n}行目の金額が正しくありません（単位付きのキーと範囲を確かめてください）");
            }
            $sources = self::httpsSources($row['sources'] ?? null);
            if ($sources === []) {
                throw new InvalidArgumentException("actuals の{$n}行目に https の出典がありません");
            }
            if ($previous !== null) {
                if ($date->lessThanOrEqualTo($previous['dateObj'])) {
                    throw new InvalidArgumentException("actuals の{$n}行目の date が前の行より古いか同じです（古い順に並べてください）");
                }
                if ($amount < $previous['amount']) {
                    throw new InvalidArgumentException("actuals の{$n}行目の累計が前の行より減っています");
                }
            }
            $day = (int) $release->diffInDays($date) + 1;
            $label = is_string($row['label'] ?? null) && trim($row['label']) !== '' ? trim($row['label']) : self::oku($amount, $market);
            $current = [
                'date' => $date->format('Y-m-d'),
                'dateObj' => $date,
                'day' => $day,
                'amount' => $amount,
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
     * 自動で記録した値のうち、最後の公式発表より後で、より大きく、
     * おかしくないものだけを残す。おかしい値は捨てて、前の値のまま続ける。
     *
     * @param  list<mixed>  $points
     * @param  array<string, mixed>  $lastActual
     * @return list<array{day: int, date: string, at: string, amount: int, kind: string}>
     */
    public static function autoPoints(
        array $points,
        string $releaseDate,
        array $lastActual,
        int $axisDays,
        ForecastMarket $market = ForecastMarket::Japan,
    ): array {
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
            $rows[] = ['at' => $at, 'amount' => $amount];
        }
        usort($rows, fn (array $a, array $b) => $a['at']->getTimestamp() <=> $b['at']->getTimestamp());

        $kept = [];
        $previousDay = (int) $lastActual['day'];
        $previousAmount = (int) $lastActual['amount'];
        foreach ($rows as $row) {
            $day = (int) $release->diffInDays($row['at']->startOfDay()) + 1;
            if ($row['at']->lessThan($release) || $day <= $previousDay || $day > $axisDays) {
                continue;
            }
            $amount = $row['amount'];
            if ($amount <= $previousAmount || $amount > $market->maxAmount() || $amount > $previousAmount * self::AUTO_MAX_JUMP) {
                continue;
            }
            $kept[] = [
                'day' => $day,
                'date' => $row['at']->format('Y-m-d'),
                'at' => $row['at']->toIso8601String(),
                'amount' => $amount,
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
                'finalAmount' => (int) $film['finalAmount'],
                'finalDay' => $knots[array_key_last($knots)][0],
                'finalDayAssumed' => ! is_int($film['finalDay'] ?? null),
                'milestones' => array_map(fn (array $m) => [
                    'day' => (int) $m['day'],
                    'amount' => (int) $m['amount'],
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
     * 歴代の順位の横線（最大 MAX_RANK_LINES 本）。低め〜高めの範囲に入る順位を先に選び、
     * 残りをすぐ上・すぐ下の順位で埋める。作品名は shortTitles（作品ID => 短い名前）があれば使う。
     *
     * @param  list<array<string, mixed>>  $rankingMovies
     * @param  array<string, mixed>  $shortTitles
     * @return list<array{rank: int, title: string, amount: int}>
     */
    public static function rankLines(array $rankingMovies, string $movieId, int $low, int $high, int $floor, array $shortTitles = []): array
    {
        $others = [];
        foreach ($rankingMovies as $movie) {
            $id = is_array($movie) ? (string) ($movie['id'] ?? '') : '';
            if (! is_array($movie) || $id === $movieId) {
                continue;
            }
            $amount = (int) ($movie['boxOffice'] ?? 0);
            $title = trim((string) ($movie['title'] ?? ''));
            if ($amount > 0 && $title !== '') {
                $short = is_string($shortTitles[$id] ?? null) && trim($shortTitles[$id]) !== '' ? trim($shortTitles[$id]) : self::shortTitle($title);
                $others[] = ['title' => $short, 'amount' => $amount];
            }
        }
        usort($others, fn (array $a, array $b) => $b['amount'] <=> $a['amount']);

        $above = null;
        $inside = [];
        $below = null;
        foreach ($others as $row) {
            if ($row['amount'] > $high) {
                $above = $row;
            } elseif ($row['amount'] >= $low) {
                $inside[] = $row;
            } elseif ($below === null && $row['amount'] > $floor) {
                $below = $row;
            }
        }

        $picked = array_slice($inside, 0, self::MAX_RANK_LINES);
        if ($above !== null && count($picked) < self::MAX_RANK_LINES) {
            array_unshift($picked, $above);
        }
        if ($below !== null && count($picked) < self::MAX_RANK_LINES) {
            $picked[] = $below;
        }

        return array_map(fn (array $row) => [
            'rank' => OpeningForecast::rankFor($row['amount'], $rankingMovies, $movieId),
            'title' => $row['title'],
            'amount' => $row['amount'],
        ], $picked);
    }

    /**
     * 作品ページに入れるグラフ（figure）。見えるのはグラフと「実績」「予想」の凡例だけ。
     * 説明・出典は detailsItems() で「計算方法と出典」の中に入れる。
     *
     * @param  array<string, mixed>  $model
     */
    public static function html(array $model): string
    {
        return '<figure class="movie-trend">'
            .'<div class="movie-trend-svg">'.self::svg($model).'</div>'
            .'<ul class="movie-trend-legend" aria-hidden="true">'
            .'<li><span class="movie-trend-key is-actual"></span>実績</li>'
            .'<li><span class="movie-trend-key is-forecast"></span>予想</li>'
            // 図の中は「億」だけなので、円ではない市場では単位を書き添える
            .($model['market'] === ForecastMarket::Japan ? '' : '<li>単位: '.$model['market']->unit().'</li>')
            .'</ul>'
            .'</figure>';
    }

    /**
     * 「計算方法と出典」に入れるグラフの説明（短い箇条書きの li）。
     *
     * @param  array<string, mixed>  $model
     */
    public static function detailsItems(array $model): string
    {
        $market = $model['market'];
        $official = [];
        foreach ($model['actuals'] as $row) {
            $official[] = self::e(self::shortLabel($row, $market)).'（'.self::links($row['sources']).'）';
        }
        $items = '<li>グラフの実績（公式発表）: '.implode('、', $official).'</li>';

        if ($model['auto'] !== []) {
            $last = $model['auto'][array_key_last($model['auto'])];
            $source = $model['autoSource']['url'] !== ''
                ? '<a href="'.self::e($model['autoSource']['url']).'" target="_blank" rel="noreferrer">'.self::e($market->autoSourceName()).'</a>'
                : self::e($market->autoSourceName());
            $items .= '<li>白抜きの点: '.$source.'の掲載値を自動で記録したもの（最新は'.self::e(self::jpDate($last['date'])).'に'.self::e(self::oku($last['amount'], $market)).'）。公式発表ではなく、記録した日に置いています。</li>';
        }

        $s = $model['scenarios'];
        $items .= '<li>予想の線: 最新の点から公開'.$model['axisDays'].'日目に低め約'.self::e(self::oku($s['low']['endAmount'], $market))
            .'〜高め約'.self::e(self::oku($s['high']['endAmount'], $market)).'へ伸ばした線（真ん中の点線は中央の約'.self::e(self::oku($s['mid']['endAmount'], $market)).'）。</li>';

        $reached = [];
        foreach ($model['scenarios'] as $key => $scenario) {
            if ($scenario['reached']) {
                $reached[] = self::SCENARIO_LABELS[$key].'（'.self::oku($scenario['finalAmount'], $market).'）';
            }
        }
        if ($reached !== []) {
            $items .= '<li>最新の累計がすでに'.self::e(implode('・', $reached)).'の目安を超えたため、その線は横ばいにしています。</li>';
        }

        if ($model['shape']['isImage']) {
            $items .= '<li>途中の曲がり方: 借りられる過去作の推移が足りないため、単純な曲線にしています（途中の形はイメージです）。</li>';
        } else {
            $films = [];
            foreach ($model['shape']['films'] as $film) {
                $steps = [];
                foreach ($film['milestones'] as $m) {
                    $steps[] = ($m['day'] === 1 ? '初日' : $m['day'].'日間').self::e(self::okuShort($m['amount'], $market)).'（'.self::links($m['sources']).'）';
                }
                $films[] = '<li>'.self::e($film['title']).': '.implode('、', $steps).' → 最終'.self::e(self::okuShort($film['finalAmount'], $market)).'</li>';
            }
            $items .= '<li>途中の曲がり方: 下の'.count($model['shape']['films']).'本の「累計÷最終」の平均の形を借りました（終わった日が分からない作品は'
                .$model['shape']['assumedFinalDay'].'日目と仮定）。<ul>'.implode('', $films).'</ul></li>';
        }

        if ($model['lines'] !== []) {
            $items .= '<li>横線: このサイトの'.$market->label().'ランキングの現在の金額（この作品自身は除く）。</li>';
        }

        return $items;
    }

    /**
     * 読み上げ用の短い説明（SVG の desc）。
     *
     * @param  array<string, mixed>  $model
     */
    public static function summary(array $model): string
    {
        $market = $model['market'];
        $actuals = array_map(fn (array $row) => self::shortLabel($row, $market), $model['actuals']);
        $text = '実績: '.implode('、', $actuals).'。';
        if ($model['auto'] !== []) {
            $last = $model['auto'][array_key_last($model['auto'])];
            $text .= $market->autoSourceName().'の掲載値: '.$last['day'].'日目に'.self::okuShort($last['amount'], $market).'。';
        }
        $s = $model['scenarios'];
        $text .= '予想（試算で公式の数字ではありません）: 公開'.$model['axisDays'].'日目に約'
            .self::roundedRange($s['low']['endAmount'], $s['high']['endAmount']).$market->unit().'。';
        if ($model['lines'] !== []) {
            $text .= '横線: '.implode('、', array_map(fn (array $l) => self::lineLabel($l, $market), $model['lines'])).'。';
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $model
     */
    public static function svg(array $model): string
    {
        $market = $model['market'];
        $axisDays = (int) $model['axisDays'];
        $s = $model['scenarios'];
        $hasBand = $s['high']['points'] !== [] && $s['low']['points'] !== [];
        $range = self::roundedRange($s['low']['endAmount'], $s['high']['endAmount']).'億';
        // 右端の幅のラベルがはみ出さないよう、右余白をその幅から決める
        $padR = max(self::PAD_R_MIN, $hasBand ? self::textWidth($range, self::FONT, true) + 10 : 0);
        $plotW = self::W - self::PAD_L - $padR;
        $plotH = self::H - self::PAD_T - self::PAD_B;
        $baseY = self::PAD_T + $plotH;
        $xRight = self::PAD_L + $plotW;

        $top = max(
            max(array_column($model['scenarios'], 'endAmount')),
            $model['lines'] === [] ? 0 : max(array_column($model['lines'], 'amount')),
        ) * 1.06;
        [$yMax, $step] = self::yScale($top);

        $x = fn (float $day): float => self::PAD_L + ($day / $axisDays) * $plotW;
        $y = fn (float $yen): float => $baseY - ($yen / $yMax) * $plotH;
        $f = fn (float $v): string => rtrim(rtrim(sprintf('%.1f', $v), '0'), '.');
        $pts = fn (array $list): string => implode(' ', array_map(fn (array $p) => $f($x($p[0])).','.$f($y($p[1])), $list));

        $fs = self::FONT;
        $out = '';
        // 目盛り（横のガイド線と縦軸の金額）
        for ($v = 0; $v <= $yMax + 1; $v += $step) {
            $gy = $y($v);
            // 「0億」は下の「公開」と離すため少し上げる
            $out .= '<line x1="'.$f(self::PAD_L).'" y1="'.$f($gy).'" x2="'.$f($xRight).'" y2="'.$f($gy).'" stroke="#ffffff" stroke-opacity="'.($v === 0 ? '0.35' : '0.08').'"/>';
            $out .= '<text x="'.$f(self::PAD_L - 6).'" y="'.$f($gy + ($v === 0 ? 1 : 5)).'" text-anchor="end" font-size="'.$fs.'" fill="#a0a0a0">'.($v / 100_000_000).'億</text>';
        }
        // 横軸（公開・◯か月）
        foreach ([1, 30, 60, 90, 120, 150, 180] as $tick) {
            if ($tick > $axisDays) {
                continue;
            }
            $tx = $x($tick);
            // どの目盛りも中央揃え（「公開」は左余白へ、右端は右余白へはみ出してよい）。端に寄せると隣とぶつかる
            $label = $tick === 1 ? '公開' : intdiv($tick, 30).'か月';
            $out .= '<text x="'.$f($tx).'" y="'.$f($baseY + 23).'" text-anchor="middle" font-size="'.$fs.'" fill="#a0a0a0">'.$label.'</text>';
        }

        // 予想の帯の上端・下端（画面の座標）。順位のラベルを帯と重ならない位置に置くのに使う
        $toScreen = fn (array $list): array => array_map(fn (array $p) => [$x($p[0]), $y($p[1])], $list);
        $bandTop = $hasBand ? $toScreen($s['high']['points']) : [];
        $bandBottom = $hasBand ? $toScreen($s['low']['points']) : [];

        // 最新の点の金額のラベル（重なりの判定にも使う）
        $start = $model['start'];
        $startText = ($start['day'] === 1 ? '初日' : $start['day'].'日間').' '.self::okuShort((int) $start['amount'], $market);
        $startX = $x($start['day']) + 8;
        $startBase = $y($start['amount']) + 5;
        $taken = [[$startX - 2, $startBase - $fs - 1, $startX + self::textWidth($startText, $fs) + 2, $startBase + 4]];

        // 歴代の順位の横線（近すぎる線は重なるので省く）
        $rankYs = [];
        foreach ($model['lines'] as $line) {
            $ly = $y($line['amount']);
            foreach ($rankYs as $py) {
                if (abs($py - $ly) < $fs + 3) {
                    continue 2;
                }
            }
            $rankYs[] = $ly;
            $out .= '<line x1="'.$f(self::PAD_L).'" y1="'.$f($ly).'" x2="'.$f($xRight).'" y2="'.$f($ly).'" stroke="#9ca3af" stroke-opacity="0.75" stroke-width="1"/>';
        }
        // ラベルは「線の上・左」「線の上・右」「線の下・右」「線の下・左」のうち、帯と重なる部分が
        // いちばん少ない所に置く。どこも重なるときも、地の色の矩形を敷いて文字の上に帯が来ないようにする。
        $rankLabels = '';
        foreach ($model['lines'] as $line) {
            $ly = $y($line['amount']);
            if (! in_array($ly, $rankYs, true)) {
                continue;
            }
            $text = self::lineLabel($line, $market);
            $w = self::textWidth($text, $fs);
            $best = null;
            foreach ([[true, 'left'], [true, 'right'], [false, 'right'], [false, 'left']] as [$above, $side]) {
                $x1 = $side === 'left' ? self::PAD_L + 4 : $xRight - 4 - $w;
                $base = $above ? $ly - 5 : $ly + $fs + 2;
                $box = [$x1 - 2, $base - $fs + 1, $x1 + $w + 2, $base + 3];
                if ($box[0] < self::PAD_L || $box[1] < 0 || $box[3] > $baseY - 1 || self::boxHitsAny($box, $taken)) {
                    continue;
                }
                foreach ($rankYs as $other) {
                    if ($other !== $ly && $other > $box[1] - 1 && $other < $box[3] + 1) {
                        continue 2;
                    }
                }
                $score = self::bandOverlap($box, $bandTop, $bandBottom);
                if ($best === null || $score < $best['score'] - 0.5) {
                    $best = ['score' => $score, 'x' => $x1, 'base' => $base, 'box' => $box];
                }
            }
            if ($best === null) {
                $best = ['x' => self::PAD_L + 4, 'base' => $ly - 5];
                $best['box'] = [$best['x'] - 2, $best['base'] - $fs + 1, $best['x'] + $w + 2, $best['base'] + 3];
            }
            $taken[] = $best['box'];
            [$bx1, $by1, $bx2, $by2] = $best['box'];
            $rankLabels .= '<rect x="'.$f($bx1).'" y="'.$f($by1).'" width="'.$f($bx2 - $bx1).'" height="'.$f($by2 - $by1).'" rx="2" fill="'.self::BG.'"/>'
                .'<text x="'.$f($best['x']).'" y="'.$f($best['base']).'" font-size="'.$fs.'" fill="#d1d5db">'.self::e($text).'</text>';
        }

        // 予想の帯と点線（中央）
        if ($hasBand) {
            $band = array_merge($s['high']['points'], array_reverse($s['low']['points']));
            $out .= '<polygon points="'.$pts($band).'" fill="'.self::GOLD.'" fill-opacity="0.18"/>';
            $out .= '<polyline points="'.$pts($s['mid']['points']).'" fill="none" stroke="'.self::GOLD.'" stroke-width="2" stroke-dasharray="7 5"/>';
            $out .= '<text x="'.$f($xRight + 5).'" y="'.$f($y($s['mid']['endAmount']) + 5).'" font-size="'.$fs.'" font-weight="bold" fill="'.self::GOLD.'">'.self::e($range).'</text>';
        }

        // 実績（公式）の実線と点
        $actualPts = [[0, 0]];
        foreach ($model['actuals'] as $row) {
            $actualPts[] = [$row['day'], $row['amount']];
        }
        $out .= '<polyline points="'.$pts($actualPts).'" fill="none" stroke="'.self::GOLD.'" stroke-width="2.5" stroke-linejoin="round"/>';
        foreach ($model['actuals'] as $row) {
            $out .= '<circle cx="'.$f($x($row['day'])).'" cy="'.$f($y($row['amount'])).'" r="4.5" fill="'.self::GOLD.'"/>';
        }

        // 自動で記録した値（白抜きの点。凡例は「実績」にまとめ、違いは「計算方法と出典」に書く）
        if ($model['auto'] !== []) {
            $lastActual = $model['actuals'][array_key_last($model['actuals'])];
            $autoPts = array_merge([[$lastActual['day'], $lastActual['amount']]], array_map(fn (array $r) => [$r['day'], $r['amount']], $model['auto']));
            $out .= '<polyline points="'.$pts($autoPts).'" fill="none" stroke="'.self::GOLD.'" stroke-width="2" stroke-opacity="0.8"/>';
            foreach ($model['auto'] as $row) {
                $out .= '<circle cx="'.$f($x($row['day'])).'" cy="'.$f($y($row['amount'])).'" r="4.5" fill="'.self::BG.'" stroke="'.self::GOLD.'" stroke-width="2"/>';
            }
        }

        // 最新の点だけに金額を書く
        $out .= self::haloText($startX, $startBase, $startText, $fs, '#ffffff', 'start');
        $out .= $rankLabels;

        $id = 'trend-'.preg_replace('/[^a-z0-9-]/i', '', (string) $model['movieId']);
        $title = ($model['title'] !== '' ? '『'.$model['title'].'』の' : '').'興行収入の実績と予想のグラフ';

        return '<svg xmlns="http://www.w3.org/2000/svg" class="movie-trend-chart" viewBox="0 0 '.self::W.' '.self::H.'" role="img" aria-labelledby="'.$id.'-title '.$id.'-desc" font-family="system-ui, -apple-system, \'Hiragino Sans\', \'Noto Sans JP\', sans-serif">'
            .'<title id="'.$id.'-title">'.self::e($title).'</title>'
            .'<desc id="'.$id.'-desc">'.self::e(self::summary($model)).'</desc>'
            .$out
            .'</svg>';
    }

    /**
     * 短い金額（グラフ用。「億」まで）。日本は10億円以上を整数、それ未満を小数1桁。世界は桁が小さいので常に小数1桁。
     */
    public static function okuShort(int $value, ForecastMarket $market = ForecastMarket::Japan): string
    {
        $oku = $value / 100_000_000;
        $text = $oku >= 10 && $market === ForecastMarket::Japan
            ? number_format(round($oku))
            : (string) preg_replace('/\.0$/', '', number_format($oku, 1));

        return $text.'億';
    }

    /**
     * 結論の1行やグラフに出す、丸めた金額の幅（「億」は付けない）。例: 285.5億〜341.9億 → 「290〜340」。
     * 100億以上は10億単位、それ未満は1億単位。同じになれば1つだけ。
     */
    public static function roundedRange(int $low, int $high): string
    {
        $round = function (int $value): string {
            $oku = $value / 100_000_000;

            return number_format($oku >= 100 ? round($oku / 10) * 10 : round($oku));
        };
        $lowText = $round($low);
        $highText = $round($high);

        return $lowText === $highText ? $highText : $lowText.'〜'.$highText;
    }

    /**
     * 長い作品名を短くする（shortTitles が無いとき）。「劇場版」などを外し、全角8文字程度で切る。
     */
    public static function shortTitle(string $title): string
    {
        $short = (string) preg_replace('/^(劇場版|映画)\s*/u', '', $title);
        $short = trim((string) preg_replace(['/[「『]/u', '/[」』]\s*/u', '/\s+/u'], ['', ' ', ' '], $short));

        return mb_strimwidth($short !== '' ? $short : $title, 0, 16, '…');
    }

    /**
     * @param  array{rank: int, title: string, amount: int}  $line
     */
    private static function lineLabel(array $line, ForecastMarket $market): string
    {
        return $line['rank'].'位 '.$line['title'].' '.self::okuShort($line['amount'], $market);
    }

    /**
     * 金額の表示。桁数はランキングの表示と同じ（日本は小数1桁の億円、世界は小数2桁の億ドル）。
     */
    public static function oku(int $value, ForecastMarket $market = ForecastMarket::Japan): string
    {
        return number_format($value / 100_000_000, $market === ForecastMarket::Japan ? 1 : 2).$market->unit();
    }

    /**
     * @return array{0: int, 1: int} 縦軸の上端と目盛りの間隔
     */
    private static function yScale(float $top): array
    {
        foreach ([1, 2, 5, 10, 20, 25, 50, 100, 200] as $okuStep) {
            $step = $okuStep * 100_000_000;
            $count = (int) ceil($top / $step);
            if ($count <= 5) {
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
    private static function shortLabel(array $row, ForecastMarket $market): string
    {
        $head = $row['day'] === 1 ? '初日' : $row['day'].'日間';

        return $head.' '.self::oku((int) $row['amount'], $market);
    }

    /**
     * 文字列のおおよその幅（viewBox の単位）。全角は1文字分、半角の数字・英字は0.62文字分、空白は0.3文字分。
     * 実際より少し広めに見積もる（はみ出し・重なりを防ぐため）。
     */
    private static function textWidth(string $text, int $size, bool $bold = false): float
    {
        $em = 0.0;
        foreach (mb_str_split($text) as $char) {
            $em += match (true) {
                $char === ' ' => 0.3,
                strlen($char) === 1 => $bold ? 0.66 : 0.62,
                default => 1.0,
            };
        }

        return $em * $size;
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box  [x1, y1, x2, y2]
     * @param  list<array{0: float, 1: float, 2: float, 3: float}>  $boxes
     */
    private static function boxHitsAny(array $box, array $boxes): bool
    {
        foreach ($boxes as $other) {
            if ($box[0] < $other[2] && $other[0] < $box[2] && $box[1] < $other[3] && $other[1] < $box[3]) {
                return true;
            }
        }

        return false;
    }

    /**
     * 矩形と予想の帯（上端 $top・下端 $bottom の折れ線、画面の座標）が重なる面積のおおよそ。
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @param  list<array{0: float, 1: float}>  $top
     * @param  list<array{0: float, 1: float}>  $bottom
     */
    private static function bandOverlap(array $box, array $top, array $bottom): float
    {
        if ($top === [] || $bottom === []) {
            return 0.0;
        }
        $area = 0.0;
        for ($px = $box[0]; $px <= $box[2]; $px += 2) {
            $yTop = self::lineAt($top, $px);
            $yBottom = self::lineAt($bottom, $px);
            if ($yTop === null || $yBottom === null) {
                continue;
            }
            // 線の太さ（点線）の分だけ広げる
            $overlap = min($box[3], $yBottom + 2) - max($box[1], $yTop - 2);
            $area += max(0.0, $overlap) * 2;
        }

        return $area;
    }

    /**
     * 折れ線の x での y。範囲外は null。
     *
     * @param  list<array{0: float, 1: float}>  $points  x の小さい順
     */
    private static function lineAt(array $points, float $px): ?float
    {
        $count = count($points);
        if ($count === 0 || $px < $points[0][0] || $px > $points[$count - 1][0]) {
            return null;
        }
        for ($i = 1; $i < $count; $i++) {
            [$x1, $y1] = $points[$i];
            if ($px <= $x1) {
                [$x0, $y0] = $points[$i - 1];

                return $x1 > $x0 ? $y0 + ($y1 - $y0) * ($px - $x0) / ($x1 - $x0) : $y1;
            }
        }

        return $points[$count - 1][1];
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
        $final = $film['finalAmount'] ?? null;
        $milestones = $film['milestones'] ?? null;
        if ($title === '' || ! is_int($final) || $final <= 0 || ! is_array($milestones) || $milestones === [] || ! array_is_list($milestones)) {
            return null;
        }
        $knots = [[0, 0.0]];
        foreach ($milestones as $m) {
            if (! is_array($m) || ! is_int($m['day'] ?? null) || ! is_int($m['amount'] ?? null) || self::httpsSources($m['sources'] ?? null) === []) {
                return null;
            }
            [$lastDay, $lastRatio] = $knots[array_key_last($knots)];
            $ratio = $m['amount'] / $final;
            if ($m['day'] <= $lastDay || $m['amount'] <= 0 || $ratio > 1.0 || $ratio < $lastRatio) {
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
