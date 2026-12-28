<?php

namespace Tests\Unit\BoxOffice;

use App\Services\BoxOffice\Insights;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InsightsFormatTest extends TestCase
{
    #[DataProvider('amounts')]
    public function test_format_amount_keeps_large_figures_and_does_not_round_small_nonzero_to_zero(
        int $amount,
        bool $isJapan,
        string $expected,
    ): void {
        $this->assertSame($expected, Insights::formatAmount($amount, $isJapan));
    }

    #[DataProvider('deltas')]
    public function test_format_delta_does_not_round_small_nonzero_growth_to_zero(
        int $amount,
        bool $isJapan,
        string $expected,
    ): void {
        $this->assertSame($expected, Insights::formatDelta($amount, $isJapan));
    }

    public function test_insights_compute_labels_small_global_delta_in_man_dollars(): void
    {
        $result = Insights::compute('global', [[
            'key' => 'tmdb-1087192',
            'title' => 'テスト',
            'boxOffice' => 636_600_000,
            'isActive' => true,
        ]], [
            'tmdb-1087192' => [
                ['key' => 'tmdb-1087192', 'observedAt' => '2026-12-01T03:00:00+09:00', 'boxOffice' => 636_400_000, 'isActive' => true],
                ['key' => 'tmdb-1087192', 'observedAt' => '2026-12-02T03:00:00+09:00', 'boxOffice' => 636_600_000, 'isActive' => true],
            ],
        ], [], new DateTimeImmutable('2026-12-02T12:00:00+09:00'));

        $movie = $result['movies']['tmdb-1087192'];
        $this->assertSame(200_000, $movie['delta']);
        $this->assertSame('+20万ドル', $movie['deltaLabel']);
        $this->assertSame('6.37億ドル', $movie['revenueLabel']);
        $this->assertStringNotContainsString('0.00', (string) $movie['deltaLabel']);
    }

    /**
     * @return array<string, array{int, bool, string}>
     */
    public static function amounts(): array
    {
        return [
            'ゼロ円' => [0, true, '0.0億円'],
            'ゼロドル' => [0, false, '0.00億ドル'],
            'TMDBの1,465ドル' => [1_465, false, '1,465ドル'],
            '1万ドル未満' => [9_999, false, '9,999ドル'],
            'ちょうど1万ドル' => [10_000, false, '1万ドル'],
            '1.5万ドル' => [15_000, false, '1.5万ドル'],
            '10万ドル' => [100_000, false, '10万ドル'],
            '億ドルに丸まらない上限' => [499_999, false, '50万ドル'],
            '0.01億ドルに丸まる下限' => [500_000, false, '0.01億ドル'],
            '100万ドル' => [1_000_000, false, '0.01億ドル'],
            '0.10億ドル' => [10_000_000, false, '0.10億ドル'],
            '1.00億ドル' => [100_000_000, false, '1.00億ドル'],
            '大きな世界興収' => [2_942_000_000, false, '29.42億ドル'],
            '円換算の1,465ドル' => [219_750, true, '22万円'],
            '1万円未満' => [9_999, true, '9,999円'],
            'ちょうど1万円' => [10_000, true, '1万円'],
            '億円に丸まらない上限' => [4_999_999, true, '500万円'],
            '0.1億円に丸まる下限' => [5_000_000, true, '0.1億円'],
            '日本の大きな興収' => [13_700_000_000, true, '137.0億円'],
        ];
    }

    /**
     * @return array<string, array{int, bool, string}>
     */
    public static function deltas(): array
    {
        return [
            'ドル単位の増分' => [1_465, false, '+1,465ドル'],
            '20万ドルの増分' => [200_000, false, '+20万ドル'],
            '既存の0.08億ドル' => [8_000_000, false, '+0.08億ドル'],
            '既存の0.10億ドル' => [10_000_000, false, '+0.10億ドル'],
            '日本の小さな増分' => [3_000_000, true, '+300万円'],
            '既存の1.0億円' => [100_000_000, true, '+1.0億円'],
        ];
    }
}
