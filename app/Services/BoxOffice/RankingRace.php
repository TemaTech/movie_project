<?php

namespace App\Services\BoxOffice;

/**
 * 作品ページの「順位の階段」に並べる、ランキングで前後にいる作品を選ぶ。
 */
class RankingRace
{
    /** この作品を含めて並べる数。 */
    public const SIZE = 5;

    /** この作品より上に並べる数。1位に近いときは減り、そのぶん下を増やす。 */
    public const ABOVE = 2;

    /** 幅の狭い画面で残す数。 */
    public const NARROW_SIZE = 3;

    /**
     * @param  list<array<string, mixed>>  $ranking  順位の昇順（RelatedMovies::rankingIndex の並び）
     * @param  int|null  $previousBoxOffice  前回の発表の累計。渡すと、そこから今回までに抜いた作品に印を付ける
     * @return array{
     *     rows: list<array{id: string, title: string, href: string, revenue: ?string, posterUrl: ?string, rank: int, gap: int, isSelf: bool, isPassed: bool, isFar: bool}>,
     *     passedCount: int
     * }|null
     */
    public static function build(string $id, array $ranking, ?int $previousBoxOffice = null): ?array
    {
        $ranking = array_values(array_filter(
            $ranking,
            fn (array $row): bool => is_int($row['rank'] ?? null) && (int) ($row['boxOffice'] ?? 0) > 0,
        ));
        $self = array_search($id, array_column($ranking, 'id'), true);
        if ($id === '' || $self === false || count($ranking) < 2) {
            return null;
        }

        $amount = (int) $ranking[$self]['boxOffice'];
        $isPassed = fn (array $row): bool => $previousBoxOffice !== null
            && $row['id'] !== $id
            && (int) $row['boxOffice'] > $previousBoxOffice
            && (int) $row['boxOffice'] < $amount;

        [$start, $length] = self::window($self, count($ranking), self::SIZE, self::ABOVE);
        [$narrowStart, $narrowLength] = self::window($self, count($ranking), self::NARROW_SIZE, 1);

        $rows = [];
        for ($index = $start; $index < $start + $length; $index++) {
            $row = $ranking[$index];
            $rows[] = [
                'id' => (string) $row['id'],
                'title' => (string) $row['title'],
                'href' => (string) $row['href'],
                'revenue' => $row['revenue'] ?? null,
                'posterUrl' => $row['posterUrl'] ?? null,
                'rank' => $row['rank'],
                'gap' => (int) $row['boxOffice'] - $amount,
                'isSelf' => $index === $self,
                'isPassed' => $isPassed($row),
                'isFar' => $index < $narrowStart || $index >= $narrowStart + $narrowLength,
            ];
        }

        return [
            'rows' => $rows,
            'passedCount' => count(array_filter($ranking, $isPassed)),
        ];
    }

    /**
     * @return array{0: int, 1: int} 先頭の位置と数
     */
    private static function window(int $self, int $total, int $size, int $above): array
    {
        $length = min($size, $total);
        $start = max(0, min($self - $above, $total - $length));

        return [$start, $length];
    }
}
