<?php

namespace App\Services\Series;

/**
 * 世界のシリーズの表示名。TMDB のコレクション名に日本語訳が無いと英語や中国語のまま届くので、
 * 見出し・リンク文言・title・feed に出す名前だけをここで日本語にする。
 * URL（スラッグ）は TMDB の名前から作ったまま変えない（SeriesCatalog::world）。
 * キーは TMDB のコレクション ID。名前は作品の日本語題に合わせ、ほかのシリーズと同じ「〜 シリーズ」にそろえる。
 */
class WorldSeriesNames
{
    /** @var array<int, string> */
    private const NAMES = [
        33514 => 'トワイライト シリーズ',          // Twilight Collection
        471435 => '戦狼 シリーズ',                // 战狼 Collection
        525451 => '唐人街探偵 シリーズ',           // 唐人街探案（系列）
        573436 => 'スパイダーマン (スパイダーバース) シリーズ', // Spider-Man: Spider-Verse Collection
        930409 => '長津湖 シリーズ',              // 长津湖（系列）
        948485 => 'ザ・バットマン シリーズ',        // The Batman Collection
        968080 => 'ウィキッド シリーズ',           // Wicked Collection
        1073029 => '流転の地球 シリーズ',          // 流浪地球（系列）
        1314623 => 'プラダを着た悪魔 シリーズ',     // The Devil Wears Prada Collection
        1393821 => 'ウォンカ シリーズ',            // Wonka Collection
        1434561 => 'スーパーマリオ シリーズ',       // The Super Mario Collection
        1449595 => 'ナタ シリーズ',               // 哪吒（系列）
        1451578 => 'リメンバー・ミー シリーズ',     // Coco Collection
        1458864 => 'ヒックとドラゴン (実写) シリーズ', // How to Train Your Dragon (Live-Action) Collection
        1461530 => 'マインクラフト シリーズ',       // Minecraft Movie Collection
        1504372 => 'リロ＆スティッチ (実写) シリーズ', // Lilo & Stitch (Live-Action) Collection
        1633433 => 'F1／エフワン シリーズ',        // F1 Collection
        1687197 => 'マイケル シリーズ',            // Michael Collection
    ];

    public static function display(int $collectionId, string $tmdbName): string
    {
        return self::NAMES[$collectionId] ?? $tmdbName;
    }
}
