<?php

namespace App\Services\BoxOffice;

/**
 * TMDB の世界興行収入（米ドル）のうち、明らかに誤った値を「不明」（0）として扱う。
 *
 * TMDB は誰でも編集でき、ビデオ発売の作品に「1,465ドル」のような値が入っていることがある。
 * 劇場公開された作品の世界興収が10万ドルに届かないことはまず無いので、それより小さい値は使わない。
 * 1,000,000,000 ちょうどは、取得元が不明の代わりに入れる仮の値。
 */
final class TmdbRevenue
{
    public const MIN_PLAUSIBLE_USD = 100_000;

    public const PLACEHOLDER_USD = 1_000_000_000;

    public static function isPlausible(int|float|string|null $usd): bool
    {
        if (! is_numeric($usd)) {
            return false;
        }
        $usd = (int) $usd;

        return $usd >= self::MIN_PLAUSIBLE_USD && $usd !== self::PLACEHOLDER_USD;
    }

    /**
     * 0 より大きいのに小さすぎる値か。金額は出さないが、作品の記録はある（TMDB が何か値を入れている）。
     * 元から 0 の作品や仮の値とは分けて扱う（シリーズに残し、検索にも載せる）。
     */
    public static function isImplausiblySmall(int|float|string|null $usd): bool
    {
        return is_numeric($usd) && (int) $usd > 0 && (int) $usd < self::MIN_PLAUSIBLE_USD;
    }

    /**
     * 使える値ならそのまま、使えない値なら 0（不明）を返す。
     */
    public static function usdOrZero(int|float|string|null $usd): int
    {
        return self::isPlausible($usd) ? (int) $usd : 0;
    }
}
