<?php

namespace Tests\Feature\BoxOffice;

use App\Console\Commands\FetchJapaneseBoxOffice;
use App\Services\BoxOffice\HistoryRecorder;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class FetchJapaneseBoxOfficeTest extends TestCase
{
    /** 2026-12-16 時点の日本語版Wikipedia「日本歴代興行成績上位の映画一覧」の興行収入ランキング部分 */
    private const FIXTURE = __DIR__.'/../../fixtures/japan/wikipedia-ranking-2026-12-16.wikitext';

    private string $historyDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->historyDir = sys_get_temp_dir().'/japan-rank-'.bin2hex(random_bytes(4));
        mkdir($this->historyDir.'/observations/japan', 0777, true);
        file_put_contents($this->historyDir.'/registry.json', "{\"movies\":{},\"aliases\":{}}\n");
        config(['box_office.history_path' => $this->historyDir]);
        // TMDBへの問い合わせを発生させない
        config(['services.tmdb.api_key' => null]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->historyDir);
        parent::tearDown();
    }

    public function test_current_heading_101_to_250_yields_at_least_150_movies_from_rank_1(): void
    {
        $wikitext = file_get_contents(self::FIXTURE);
        $this->assertStringContainsString('総合ランキング（第101位 - 第250位）', $wikitext);

        $movies = $this->parse($wikitext);

        $this->assertRankingFromRankOne($movies);
    }

    public function test_previous_heading_101_to_200_still_yields_at_least_150_movies(): void
    {
        $wikitext = str_replace(
            '総合ランキング（第101位 - 第250位）',
            '総合ランキング（第101位 - 第200位）',
            file_get_contents(self::FIXTURE)
        );

        $movies = $this->parse($wikitext);

        $this->assertRankingFromRankOne($movies);
    }

    #[DataProvider('secondHeadingVariants')]
    public function test_second_table_is_found_for_heading_variants(string $heading): void
    {
        $wikitext = $this->smallWikitext($heading);

        $tables = $this->invoke($this->command(), 'extractRankingTables', $wikitext);

        $this->assertNotNull($tables);
        $this->assertStringContainsString('総合1位', $tables);
        $this->assertStringContainsString('総合101位', $tables);
        $this->assertStringNotContainsString('邦画', $tables);
        $this->assertStringNotContainsString('洋画', $tables);
        $this->assertSame(1, substr_count($tables, '総合1位'), '1〜100位の表を二重に取り込んではいけない');
    }

    public static function secondHeadingVariants(): array
    {
        return [
            '第250位' => ['====総合ランキング（第101位 - 第250位）===='],
            '第200位' => ['====総合ランキング（第101位 - 第200位）===='],
            '第300位' => ['==== 総合ランキング（第101位 - 第300位） ===='],
            '空白なし' => ['===総合ランキング（第101位-第300位）==='],
            '全角ハイフン' => ['====総合ランキング（第101位 － 第300位）===='],
            '波ダッシュ' => ['====総合ランキング（第101位〜第300位）===='],
            '半角括弧' => ['====総合ランキング (第101位 - 第300位)===='],
        ];
    }

    public function test_only_overall_ranking_tables_are_extracted(): void
    {
        $tables = $this->invoke($this->command(), 'extractRankingTables', file_get_contents(self::FIXTURE));

        $this->assertNotNull($tables);
        $this->assertSame(2, substr_count($tables, '{|'), '総合ランキングの2つの表だけを取り出す');
        $this->assertStringContainsString('[[映画 妖怪ウォッチ 誕生の秘密だニャン!]]', $tables);
    }

    public function test_returns_null_when_no_overall_ranking_heading_exists(): void
    {
        $wikitext = "=== 洋画ランキング ===\n{|class=\"wikitable\"\n|-\n!1\n|洋画1位\n|10.0\n|}\n";

        $this->assertNull($this->invoke($this->command(), 'extractRankingTables', $wikitext));
    }

    public function test_country_comes_from_its_own_cell_not_from_footnotes(): void
    {
        $country = array_column($this->parse(file_get_contents(self::FIXTURE)), 'production_country', 'title');

        // 注釈の「日本映画製作者連盟による…」を製作国と読まない
        $this->assertSame('アメリカ', $country['トップガン マーヴェリック']);
        $this->assertSame('アメリカ', $country['ボヘミアン・ラプソディ']);
        $this->assertSame('日本', $country['国宝']);
        $this->assertSame('日本', $country['千と千尋の神隠し']);

        // 国名の後ろに文字が続く書き方でも、既定値の「日本」にしない
        $variant = str_replace("\n|アメリカ\n", "\n|アメリカ合衆国\n", file_get_contents(self::FIXTURE));
        $this->assertSame('アメリカ', array_column($this->parse($variant), 'production_country', 'title')['ラスト サムライ']);

        // 日本・アメリカ以外の国も読む。読めないと既定値の「日本」になり、邦画のページに入ってしまう
        foreach (['ニュージーランド', 'カナダ', 'ドイツ', '台湾'] as $other) {
            $variant = preg_replace('/(\[\[ラスト サムライ\]\]\n\|[^\n]*\n)\|アメリカ\n/u', "$1|{$other}<br />アメリカ\n", file_get_contents(self::FIXTURE), 1);
            $this->assertSame($other, array_column($this->parse($variant), 'production_country', 'title')['ラスト サムライ'], $other);
        }
    }

    public function test_linked_release_years_are_read(): void
    {
        $movies = array_column($this->parse(file_get_contents(self::FIXTURE)), null, 'title');

        // [[1992年の映画|1992]] の書き方。年が無いと TMDB を引けず、ジャンルもポスターも空になる
        $this->assertStringStartsWith('1992', (string) $movies['紅の豚']['release_date']);
        $this->assertStringStartsWith('2002', (string) $movies['猫の恩返し']['release_date']);
        $this->assertStringStartsWith('2015', (string) $movies['バケモノの子']['release_date']);
        $this->assertStringStartsWith('2022', (string) $movies['トップガン マーヴェリック']['release_date']);
        $missing = array_keys(array_filter($movies, fn (array $movie): bool => empty($movie['release_date'])));
        $this->assertSame([], $missing);
    }

    public function test_anime_column_is_used_even_when_tmdb_has_no_genres(): void
    {
        $genres = array_map(
            fn (array $movie): array => json_decode($movie['genres'], true),
            array_column($this->parse(file_get_contents(self::FIXTURE)), null, 'title'),
        );

        foreach (['紅の豚', '猫の恩返し', 'バケモノの子', '千と千尋の神隠し'] as $title) {
            $this->assertContains('アニメーション', $genres[$title], $title);
        }
        foreach (['国宝', 'トップガン マーヴェリック', 'はたらく細胞'] as $title) {
            $this->assertNotContains('アニメーション', $genres[$title], $title);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $movies
     */
    private function assertRankingFromRankOne(array $movies): void
    {
        $this->assertGreaterThanOrEqual(HistoryRecorder::MINIMUM_MOVIES, count($movies));
        $this->assertSame(1, $movies[0]['rank']);

        $ranks = array_column($movies, 'rank');
        $this->assertContains(100, $ranks);
        $this->assertContains(101, $ranks);
        $this->assertContains(150, $ranks);

        $rank101 = $movies[array_search(101, $ranks, true)];
        $this->assertSame('映画 妖怪ウォッチ 誕生の秘密だニャン!', $rank101['title']);
        foreach ($movies as $movie) {
            $this->assertGreaterThan(0, $movie['box_office']);
        }
    }

    private function smallWikitext(string $secondHeading): string
    {
        $table = static function (string $label, int $rank): string {
            return "{|class=\"wikitable sortable\"\n|-\n!順位\n!タイトル\n!興行収入\n|-\n!{$rank}\n|{$label}\n|10.0\n|}\n";
        };

        return "== 日本歴代興行収入ランキング ==\n"
            ."===総合ランキング===\n"
            ."====総合ランキング（第1位 - 第100位）====\n"
            ."説明文\n"
            .$table('総合1位', 1)."\n"
            .$secondHeading."\n"
            ."説明文\n"
            .$table('総合101位', 101)."\n"
            ."=== 邦画ランキング ===\n"
            .$table('邦画1位', 1)."\n"
            ."=== 洋画ランキング ===\n"
            ."====洋画ランキング（第1位 - 第100位）====\n"
            .$table('洋画1位', 1)."\n"
            ."====洋画ランキング（第101位以下）====\n"
            .$table('洋画101位', 101);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parse(string $wikitext): array
    {
        return $this->invoke($this->command(), 'parseWikipediaResponse', [
            'parse' => ['wikitext' => ['*' => $wikitext]],
        ]);
    }

    private function command(): FetchJapaneseBoxOffice
    {
        $command = new FetchJapaneseBoxOffice();
        $command->setLaravel($this->app);
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));

        $history = new ReflectionProperty(FetchJapaneseBoxOffice::class, 'history');
        $history->setValue($command, HistoryRecorder::fromBasePath($this->historyDir));

        return $command;
    }

    private function invoke(object $target, string $method, mixed ...$args): mixed
    {
        $reflection = new ReflectionMethod($target, $method);

        return $reflection->invoke($target, ...$args);
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $entry) {
            $path = $dir.'/'.$entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
