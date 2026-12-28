<?php

namespace App\Services\BoxOffice;

/**
 * 最終興行収入の予想（試算）の対象になるランキング。日本（円）と世界（米ドル）で違う、
 * 設定ファイル・金額の単位・文言をここにまとめる。
 *
 * 設定ファイルの金額のキーは単位付き（日本 amountYen・世界 amountUsd など）。
 * 読み込むとき（OpeningForecast::load）に単位なしの名前（amount など）にそろえ、計算と描画は共通にする。
 */
enum ForecastMarket: string
{
    case Japan = 'japan';
    case Global = 'global';

    public static function forRanking(bool $isJapan): self
    {
        return $isJapan ? self::Japan : self::Global;
    }

    public function configPath(): string
    {
        return base_path('data/forecasts/'.$this->value.'.json');
    }

    /**
     * 設定ファイルの金額のキー => 計算で使う名前。
     *
     * @return array<string, string>
     */
    public function amountKeys(): array
    {
        $suffix = $this === self::Japan ? 'Yen' : 'Usd';

        return [
            'amount'.$suffix => 'amount',
            'opening'.$suffix => 'openingAmount',
            'secondWeekend'.$suffix => 'secondWeekendAmount',
            'final'.$suffix => 'finalAmount',
        ];
    }

    /** 1作品の累計としてありえない額（1000億円・100億ドル）。これより大きければ入力ミスとみなす。 */
    public function maxAmount(): int
    {
        return $this === self::Japan ? 100_000_000_000 : 10_000_000_000;
    }

    /** 金額の後ろに付ける単位。 */
    public function unit(): string
    {
        return $this === self::Japan ? '億円' : '億ドル';
    }

    /** 「日本歴代◯位」「日本ランキング」の頭に付ける言葉。 */
    public function label(): string
    {
        return $this === self::Japan ? '日本' : '世界';
    }

    /**
     * 予想の基準（latest）と同じ期間の値が入っている、過去作（comparables）のキー。
     * 日本は公開3日間。世界は、国によって公開日が違うので、最初の公開日から最初の日曜までか、
     * 2回目の日曜まで（最初の週末のあとの落ち込みを予想に入れたいとき）。それ以外の期間は null。
     *
     * @param  array<string, mixed>  $latest
     */
    public function baseKey(array $latest): ?string
    {
        if ($this === self::Japan) {
            return ($latest['periodDays'] ?? null) === 3 ? 'openingAmount' : null;
        }

        return match ($latest['period'] ?? null) {
            'openingWeekend' => 'openingAmount',
            'secondWeekend' => 'secondWeekendAmount',
            default => null,
        };
    }

    /** 倍率の説明で使う、基準の期間の呼び方。 */
    public function baseLabel(string $baseKey): string
    {
        return $this === self::Japan ? '公開3日間' : $this->shortLabel($baseKey).'の世界興収';
    }

    /** 比べた作品の一覧で使う短い呼び方。 */
    public function shortLabel(string $baseKey): string
    {
        return match (true) {
            $this === self::Japan => $baseKey === 'secondWeekendAmount' ? '10日間' : '3日間',
            $baseKey === 'secondWeekendAmount' => '2回目の週末まで',
            default => '最初の週末まで',
        };
    }

    /** 自動で記録している値の取得元。 */
    public function autoSourceName(): string
    {
        return $this === self::Japan ? 'Wikipedia' : 'TMDB';
    }
}
