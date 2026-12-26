<?php

namespace Tests\Unit\BoxOffice;

use App\Services\BoxOffice\RankingRace;
use PHPUnit\Framework\TestCase;

class RankingRaceTest extends TestCase
{
    public function test_shows_two_above_and_two_below(): void
    {
        $race = RankingRace::build('m5', $this->ranking(10));

        $this->assertSame([3, 4, 5, 6, 7], array_column($race['rows'], 'rank'));
        $this->assertSame([false, false, true, false, false], array_column($race['rows'], 'isSelf'));
        $this->assertSame([true, false, false, false, true], array_column($race['rows'], 'isFar'));
        $this->assertSame([200, 100, 0, -100, -200], array_column($race['rows'], 'gap'));
        $this->assertSame(0, $race['passedCount']);
    }

    public function test_keeps_the_same_number_of_films_at_both_ends(): void
    {
        $first = RankingRace::build('m1', $this->ranking(10));
        $this->assertSame([1, 2, 3, 4, 5], array_column($first['rows'], 'rank'));
        $this->assertSame([false, false, false, true, true], array_column($first['rows'], 'isFar'));

        $last = RankingRace::build('m10', $this->ranking(10));
        $this->assertSame([6, 7, 8, 9, 10], array_column($last['rows'], 'rank'));
        $this->assertSame([true, true, false, false, false], array_column($last['rows'], 'isFar'));

        $this->assertCount(3, RankingRace::build('m2', $this->ranking(3))['rows']);
    }

    public function test_marks_films_passed_since_the_previous_total(): void
    {
        // m5 は600。前回が350なら、500・400の2作品を抜いた
        $race = RankingRace::build('m5', $this->ranking(10), 350);

        $this->assertSame(2, $race['passedCount']);
        $this->assertSame([false, false, false, true, true], array_column($race['rows'], 'isPassed'));
    }

    public function test_returns_null_when_the_film_is_not_ranked(): void
    {
        $this->assertNull(RankingRace::build('other', $this->ranking(10)));
        $this->assertNull(RankingRace::build('', $this->ranking(10)));
        $this->assertNull(RankingRace::build('m1', $this->ranking(1)));
        $this->assertNull(RankingRace::build('m1', []));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ranking(int $count): array
    {
        return array_map(fn (int $rank): array => [
            'id' => 'm'.$rank,
            'title' => '作品'.$rank,
            'href' => '/movies/m'.$rank.'/',
            'revenue' => null,
            'posterUrl' => null,
            'boxOffice' => (11 - $rank) * 100,
            'rank' => $rank,
        ], range(1, $count));
    }
}
