<?php

namespace Tests\Feature\BoxOffice;

use App\Console\Commands\ExportStaticSite;
use App\Models\GlobalMovie;
use App\Models\JapaneseMovie;
use App\Services\Series\SeriesCatalog;
use Carbon\Carbon;
use ReflectionMethod;
use Tests\TestCase;

class SeoExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureViteManifest();
    }

    public function test_ranking_fallback_stays_available_without_javascript(): void
    {
        $guard = $this->invoke('rankingFallbackGuard');

        $this->assertStringContainsString("document.documentElement.classList.add('js')", $guard);
        $this->assertStringContainsString('html.js .ranking-static,html.js .now-static{display:none}', $guard);
        $this->assertStringNotContainsString('hidden', $this->invoke('rankingStaticHtml', $this->movies(1), false, null));
    }

    public function test_ranking_html_lists_every_ranked_movie_with_links(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $html = $this->invoke('rankingStaticHtml', $this->movies(101), false, '2026-10-24T12:00:00+09:00');
        $json = $this->invoke('rankingItemListJson', $this->movies(101), false);

        $this->assertStringContainsString('<h1 class="page-title">世界の歴代映画興行収入ランキング</h1>', $html);
        $this->assertStringContainsString('1位は『作品1』の1億円（2026年10月24日更新）。', $html);
        $this->assertStringContainsString('href="/movies/movie-1/"', $html);
        $this->assertStringContainsString('href="/movies/movie-100/"', $html);
        $this->assertStringContainsString('href="/movies/movie-101/"', $html);
        $this->assertStringContainsString('href="/japan/">日本の歴代映画興行収入ランキング', $html);
        $this->assertStringContainsString('https://mubiran.com/movies/movie-101/', $json);
    }

    public function test_japan_and_world_rankings_have_separate_canonicals(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $movies = $this->movies(1);

        $japan = $this->invoke('indexMeta', '/japan/', $movies, '2026-10-24T12:00:00+09:00');
        $this->assertSame('日本の歴代映画興行収入ランキングTOP1【2026年最新】｜MUBIRAN', $japan['title']);
        $this->assertSame('https://mubiran.com/japan/', $japan['canonical']);
        $this->assertStringContainsString('日本の歴代映画興行収入ランキング（邦画・洋画）。1位は『作品1』の1億円（2026年10月24日更新）。', $japan['description']);
        $this->assertStringContainsString('<h1 class="page-title">日本の歴代映画興行収入ランキング</h1>', $japan['appHtml']);
        $this->assertStringContainsString('href="/">世界の歴代映画興行収入ランキング', $japan['appHtml']);
        $this->assertStringContainsString('ItemList', $japan['jsonLd']);
        $this->assertStringContainsString('https://mubiran.com/movies/movie-1/', $japan['jsonLd']);

        $world = $this->invoke('indexMeta', '/', $movies, '2026-10-24T12:00:00+09:00');
        $this->assertSame('世界の歴代映画興行収入ランキング【2026年最新】｜MUBIRAN', $world['title']);
        $this->assertSame('世界の歴代映画興行収入ランキング。1位は『作品1』の1億円（2026年10月24日更新）。', $world['description']);
        $this->assertSame('https://mubiran.com/', $world['canonical']);
        $this->assertStringContainsString('href="/movies/movie-1/"', $world['appHtml']);
    }

    public function test_ranking_titles_use_the_data_year_and_the_real_count_without_a_date(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        Carbon::setTestNow('2027-01-01T10:00:00+09:00');
        try {
            // データ更新日の年を使う（ビルドが年をまたいでも更新日が前年なら前年）
            $japan = $this->invoke('indexMeta', '/japan/', $this->movies(200), '2026-12-31 22:00:00');
            $this->assertSame('日本の歴代映画興行収入ランキングTOP200【2026年最新】｜MUBIRAN', $japan['title']);
            $this->assertStringNotContainsString('月', $japan['title']);
            $this->assertStringNotContainsString('日本映画', $japan['title'].$japan['description'].$japan['appHtml'].$japan['jsonLd']);
            $this->assertStringContainsString('（2026年12月31日更新）', $japan['description']);

            $this->assertSame(
                '日本の歴代映画興行収入ランキングTOP187【2027年最新】｜MUBIRAN',
                $this->invoke('indexMeta', '/japan/', $this->movies(187), '2027-01-01 03:00:00')['title'],
            );
            // 更新日が無ければビルド時点の年
            $this->assertSame(
                '世界の歴代映画興行収入ランキング【2027年最新】｜MUBIRAN',
                $this->invoke('indexMeta', '/', $this->movies(3), null)['title'],
            );
            $this->assertSame(
                '日本の歴代映画興行収入ランキング【2027年最新】｜MUBIRAN',
                $this->invoke('indexMeta', '/japan/', [], null)['title'],
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_ranking_pages_use_the_same_name_in_title_og_twitter_h1_and_json_ld(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        foreach (['/japan/' => '日本', '/' => '世界'] as $path => $region) {
            $html = $this->invoke('indexHtml', $path, $this->movies(2), '2026-12-11 22:01:00');
            $name = $region.'の歴代映画興行収入ランキング';
            $title = $path === '/japan/' ? $name.'TOP2【2026年最新】｜MUBIRAN' : $name.'【2026年最新】｜MUBIRAN';

            $this->assertStringContainsString('<title>'.$title.'</title>', $html);
            $this->assertStringContainsString('<meta property="og:title" content="'.$title.'">', $html);
            $this->assertStringContainsString('<meta name="twitter:title" content="'.$title.'">', $html);
            $this->assertStringContainsString('<h1 class="page-title">'.$name.'</h1>', $html);
            $this->assertSame($name, $this->jsonLd($html)['name']);
            $this->assertStringNotContainsString('映画興行収入ランキング | MUBIRAN', $html);
        }
    }

    public function test_japan_origin_pages_are_written_as_their_own_static_pages(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $japan = [
            ['id' => 'jp-1', 'slug' => 'jp-1', 'rank' => 1, 'title' => '邦画1', 'revenue' => '400.0億円', 'origin' => 'hoga'],
            ['id' => 'jp-2', 'slug' => 'jp-2', 'rank' => 2, 'title' => '洋画1', 'revenue' => '270.0億円', 'origin' => 'yoga'],
            ['id' => 'jp-3', 'slug' => 'jp-3', 'rank' => 3, 'title' => '邦画2', 'revenue' => '200.0億円', 'origin' => 'hoga'],
        ];
        $output = sys_get_temp_dir().'/mubiran-japan-'.bin2hex(random_bytes(4));
        mkdir($output);

        try {
            $this->invoke('exportJapanRankingPage', $output, $japan, '2027-01-02 15:13:02');
            $hoga = (string) file_get_contents($output.'/japan/hoga/index.html');
            $yoga = (string) file_get_contents($output.'/japan/yoga/index.html');
            $parent = (string) file_get_contents($output.'/japan/index.html');
        } finally {
            foreach (['/japan/hoga', '/japan/yoga', '/japan'] as $sub) {
                @unlink($output.$sub.'/index.html');
                @rmdir($output.$sub);
            }
            @rmdir($output);
        }

        $title = '邦画 歴代興行収入ランキング（日本）TOP2【2027年最新】｜MUBIRAN';
        $this->assertStringContainsString('<title>'.$title.'</title>', $hoga);
        $this->assertStringContainsString('<meta property="og:title" content="'.$title.'">', $hoga);
        $this->assertStringContainsString('<meta name="twitter:title" content="'.$title.'">', $hoga);
        $this->assertStringContainsString('<link rel="canonical" href="https://mubiran.com/japan/hoga/">', $hoga);
        $this->assertStringContainsString('<meta property="og:url" content="https://mubiran.com/japan/hoga/">', $hoga);
        $this->assertStringContainsString('<h1 class="page-title">邦画 歴代興行収入ランキング（日本）</h1>', $hoga);
        $this->assertSame(
            '日本で公開された邦画の歴代興行収入ランキング。日本の歴代上位3作品のうち邦画2作品。1位は『邦画1』の400.0億円（2027年1月2日更新）。',
            $this->metaDescription($hoga),
        );
        $this->assertSame($this->metaDescription($hoga), $this->ogDescription($hoga));
        // JS なしでも邦画だけが、1位から振り直した順位で読める
        $this->assertStringContainsString('<span class="ranking-static-rank">2</span> <a href="/movies/jp-3/">邦画2</a>', $hoga);
        $this->assertStringNotContainsString('/movies/jp-2/', $this->bodyHtml($hoga));
        $this->assertStringContainsString('製作国が日本の作品', $hoga);

        $list = $this->jsonLd($hoga);
        $this->assertSame('ItemList', $list['@type']);
        $this->assertSame('邦画 歴代興行収入ランキング（日本）', $list['name']);
        $this->assertSame([[1, '邦画1'], [2, '邦画2']], array_map(
            fn (array $item): array => [$item['position'], $item['name']],
            $list['itemListElement'],
        ));

        $this->assertStringContainsString('<title>洋画 歴代興行収入ランキング（日本）TOP1【2027年最新】｜MUBIRAN</title>', $yoga);
        $this->assertStringContainsString('<link rel="canonical" href="https://mubiran.com/japan/yoga/">', $yoga);
        $this->assertStringContainsString('<span class="ranking-static-rank">1</span> <a href="/movies/jp-2/">洋画1</a>', $yoga);
        $this->assertStringContainsString('日本の歴代上位3作品のうち洋画1作品。', $this->metaDescription($yoga));

        // /japan/ は変えず、新しいページへの通常のリンクを足す
        $this->assertStringContainsString('<title>日本の歴代映画興行収入ランキングTOP3【2027年最新】｜MUBIRAN</title>', $parent);
        $this->assertStringContainsString('<link rel="canonical" href="https://mubiran.com/japan/">', $parent);
        $this->assertStringContainsString('<a href="/japan/hoga/">邦画ランキング</a>', $parent);
        $this->assertStringContainsString('<a href="/japan/yoga/">洋画ランキング</a>', $parent);
    }

    public function test_movie_data_splits_japan_ranking_by_production_country(): void
    {
        $origins = [];
        foreach (['日本', 'アメリカ', 'イギリス', '中国', null] as $country) {
            $movie = new JapaneseMovie([
                'movie_id' => 'jp-x',
                'title' => '作品',
                'box_office' => 10_000_000_000,
                'genres' => [],
                'is_active' => false,
            ]);
            $movie->production_country = $country;
            $origins[] = $this->invoke('movieData', $movie, 1, true, true)['origin'];
        }

        $this->assertSame(['hoga', 'yoga', 'yoga', 'yoga', 'hoga'], $origins);
        $global = new GlobalMovie(['movie_id' => 'tmdb-1', 'title' => '作品', 'box_office' => 2_000_000_000, 'genres' => [], 'is_active' => false]);
        $this->assertNull($this->invoke('movieData', $global, 1, false, true)['origin']);
    }

    public function test_ranking_pages_show_sources_basis_and_update_date_below_the_list(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $wikiUrl = 'https://ja.wikipedia.org/wiki/'.rawurlencode('日本歴代興行成績上位の映画一覧');

        $japan = $this->invoke('rankingStaticHtml', $this->movies(2), true, '2026-12-11 22:01:00');
        $note = substr($japan, (int) strpos($japan, '</ol>'));
        $this->assertStringContainsString('<aside class="ranking-static-source"', $note);
        $this->assertStringContainsString('集計の基準: 日本国内の歴代興行収入（円）。邦画・洋画を含みます。', $note);
        $this->assertStringContainsString('Wikipedia『<a href="'.$wikiUrl.'" target="_blank" rel="noreferrer">日本歴代興行成績上位の映画一覧</a>』', $note);
        $this->assertStringContainsString('<a href="https://creativecommons.org/licenses/by-sa/4.0/deed.ja" target="_blank" rel="noreferrer">CC BY-SA 4.0</a>', $note);
        $this->assertStringContainsString('<a href="https://www.themoviedb.org/" target="_blank" rel="noreferrer">TMDB（The Movie Database）</a>', $note);
        $this->assertStringContainsString('This website uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.', $note);
        $this->assertStringContainsString('データ更新日: 2026年12月11日', $note);
        $this->assertStringContainsString('<a href="/about/">このサイトについて</a>', $note);
        // 更新日は intro（description）と同じ値
        $this->assertStringContainsString('（2026年12月11日更新）', $japan);

        $world = $this->invoke('rankingStaticHtml', $this->movies(2), false, '2026-12-11 22:03:00');
        $note = substr($world, (int) strpos($world, '</ol>'));
        $this->assertStringContainsString('集計の基準: 全世界の累計興行収入（米ドル）。', $note);
        $this->assertStringContainsString('出典: 興行収入・作品情報・ポスターは <a href="https://www.themoviedb.org/"', $note);
        $this->assertStringContainsString('This website uses TMDB and the TMDB APIs', $note);
        $this->assertStringContainsString('データ更新日: 2026年12月11日', $note);
        $this->assertStringContainsString('<a href="/about/">このサイトについて</a>', $note);
        $this->assertStringNotContainsString('Wikipedia', $world);

        // 更新日が無いときは日付だけ出さない
        $undated = $this->invoke('rankingStaticHtml', $this->movies(1), false, null);
        $this->assertStringNotContainsString('データ更新日', $undated);
        $this->assertStringContainsString('<a href="/about/">このサイトについて</a>', $undated);
    }

    public function test_now_pages_embed_the_same_movies_users_see(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $payload = [
            'board' => [[
                'key' => 'jp-tmdb-1',
                'slug' => 'jp-tmdb-1',
                'title' => '公開中作品',
                'delta' => 340_000_000,
                'deltaLabel' => '+3.4億円',
                'revenueLabel' => '184.9億円',
                'boxOffice' => 18_490_000_000,
                'daysSincePrev' => 7,
                'dailyPaceLabel' => '1日0.5億円',
                'rank' => 12,
                'daysSinceRelease' => 99,
                'periodGrowth' => [['label' => '1週間で+3.4億円']],
                'sparkline' => [
                    ['at' => '2026-10-01T00:00:00+09:00', 'boxOffice' => 18_000_000_000],
                    ['at' => '2026-10-24T00:00:00+09:00', 'boxOffice' => 18_490_000_000],
                ],
            ], [
                'key' => 'jp-tmdb-2',
                'slug' => 'jp-tmdb-2',
                'title' => '発表待ち作品',
                'delta' => null,
                'revenueLabel' => '10.0億円',
                'boxOffice' => 1_000_000_000,
                'daysSinceRelease' => 5,
            ]],
            'today' => [],
            'milestones' => [],
            'disclaimer' => '日本の興行収入は配給会社の発表ベースです。数字は毎日は動きません。伸びは前回の発表との差です。',
        ];
        $now = $this->invoke('indexMeta', '/now/', [], null, $payload);

        $this->assertStringStartsWith('最新 映画興行収入ランキング（日本・公開中）｜', $now['title']);
        $this->assertMatchesRegularExpression('/｜\d{1,2}月\d{1,2}日更新$/u', $now['title']);
        $this->assertStringContainsString('now-static', $now['appHtml']);
        $this->assertStringContainsString('<h1 class="page-title now-page-title">公開中映画の勢い（日本）</h1>', $now['appHtml']);
        $this->assertStringContainsString('href="/movies/jp-tmdb-1/"', $now['appHtml']);
        $this->assertStringContainsString('href="/movies/jp-tmdb-2/"', $now['appHtml']);
        $this->assertStringContainsString('公開中作品', $now['appHtml']);
        $this->assertStringContainsString('+3.4億円', $now['appHtml']);
        $this->assertStringContainsString('発表待ち作品', $now['appHtml']);
        $this->assertStringContainsString('href="/now/global/"', $now['appHtml']);
        $this->assertStringContainsString('ItemList', $now['jsonLd']);
        $this->assertStringContainsString('https://mubiran.com/movies/jp-tmdb-1/', $now['jsonLd']);
        $this->assertStringNotContainsString('世界の歴代映画興行収入ランキング', $now['appHtml']);
    }

    public function test_now_pages_label_revival_days_as_re_release(): void
    {
        $payload = [
            'board' => [[
                'key' => 'tmdb-1',
                'slug' => 'tmdb-1',
                'title' => '通常作品',
                'delta' => 1_000_000,
                'deltaLabel' => '+100万ドル',
                'revenueLabel' => '1.00億ドル',
                'boxOffice' => 100_000_000,
                'daysSinceRelease' => 12,
            ], [
                'key' => 'tmdb-2',
                'slug' => 'tmdb-2',
                'title' => '再上映作品',
                'delta' => 2_000_000,
                'deltaLabel' => '+200万ドル',
                'revenueLabel' => '29.00億ドル',
                'boxOffice' => 2_900_000_000,
                'daysSinceRelease' => 52,
                'currentReleaseDate' => '2026-09-25',
            ], [
                'key' => 'tmdb-3',
                'slug' => 'tmdb-3',
                'title' => '発表待ちの再上映',
                'delta' => null,
                'revenueLabel' => '28.00億ドル',
                'boxOffice' => 2_800_000_000,
                'daysSinceRelease' => 40,
                'currentReleaseDate' => '2026-09-25',
            ], [
                'key' => 'tmdb-4',
                'slug' => 'tmdb-4',
                'title' => '発表待ちの通常作品',
                'delta' => null,
                'revenueLabel' => '10.0億円',
                'boxOffice' => 1_000_000_000,
                'daysSinceRelease' => 5,
            ]],
            'today' => [],
            'milestones' => [],
            'disclaimer' => '',
        ];

        foreach ([true, false] as $isGlobal) {
            $html = $this->invoke('nowStaticHtml', $payload, $isGlobal);
            $this->assertStringContainsString('公開12日目', $html);
            $this->assertStringContainsString('再上映52日目', $html);
            $this->assertStringContainsString('再上映40日目', $html);
            $this->assertStringContainsString('公開5日目', $html);
            $this->assertStringNotContainsString('公開52日目', $html);
            $this->assertStringNotContainsString('公開40日目', $html);
            $this->assertStringNotContainsString('再上映12日目', $html);
            $this->assertStringNotContainsString('再上映5日目', $html);
        }
    }

    public function test_robots_allows_ranking_json_without_crawl_delay(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $robots = $this->invoke('robotsTxt');

        $this->assertStringContainsString('Allow: /data/movies.json', $robots);
        $this->assertStringContainsString('Allow: /data/now-playing.json', $robots);
        $this->assertStringContainsString('Disallow: /data/', $robots);
        $this->assertStringContainsString('Sitemap: https://mubiran.com/sitemap.xml', $robots);
        $this->assertStringNotContainsString('Disallow: /storage/', $robots);
        $this->assertStringNotContainsString('Crawl-delay', $robots);
    }

    public function test_movie_page_points_to_the_other_ranking_of_the_same_film(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $html = $this->invoke('moviePageHtml', [
            'id' => 'tmdb-19995',
            'title' => 'アバター',
            'revenue' => '29.24億ドル',
            'revenueYen' => '4386億円',
            'rank' => 2,
            'updatedAt' => '2026-10-24T03:00:00+09:00',
            'posterUrl' => '',
            'genres' => [],
        ], false, sys_get_temp_dir(), ['tmdb-19995' => true, 'jp-tmdb-19995' => true]);

        $this->assertStringContainsString('rel="related"', $html);
        $this->assertStringContainsString('https://mubiran.com/movies/jp-tmdb-19995/', $html);
        $this->assertStringContainsString('<a href="/movies/jp-tmdb-19995/">日本ランキングの同作品</a>', $html);
        $this->assertStringContainsString('"sameAs":"https://mubiran.com/movies/jp-tmdb-19995/"', $html);
        $this->assertStringNotContainsString('世界ランキングの同作品', $html);
        $this->assertStringContainsString('日本ランキングの同作品', $html);
    }

    public function test_movie_page_shows_the_result_in_the_other_ranking_near_the_top(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $movie = [
            'id' => 'tmdb-19995',
            'title' => 'アバター',
            'revenue' => '29.24億ドル',
            'revenueYen' => '4386億円',
            'rank' => 2,
            'updatedAt' => '2026-10-24T03:00:00+09:00',
            'posterUrl' => '',
            'genres' => [],
        ];
        $page = fn (array $sibling): string => $this->invoke('moviePageHtml', $movie, false, sys_get_temp_dir(), [
            'tmdb-19995' => ['revenue' => '29.24億ドル', 'rank' => 2],
            'jp-tmdb-19995' => $sibling,
        ]);

        $ranked = $page(['revenue' => '159.0億円', 'rank' => 20]);
        $this->assertStringContainsString(
            '<dt>日本では</dt><dd><a href="/movies/jp-tmdb-19995/">159.0億円 <small>日本ランキング第20位</small></a></dd>',
            $ranked,
        );
        $this->assertStringNotContainsString('日本ランキングの同作品', $ranked);

        $unranked = $page(['revenue' => '9.8億円', 'rank' => null]);
        $this->assertStringContainsString('<dd><a href="/movies/jp-tmdb-19995/">9.8億円</a></dd>', $unranked);

        // 興収が分からないときは、成績の行を出さず下のリンクだけにする
        $unknown = $page(['revenue' => '不明', 'rank' => null]);
        $this->assertStringNotContainsString('movie-hero-sibling', $unknown);
        $this->assertStringContainsString('日本ランキングの同作品', $unknown);
    }

    public function test_movie_page_links_back_to_its_own_row_in_the_ranking(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $page = fn (array $movie, bool $isJapan): string => $this->invoke('moviePageHtml', $movie + [
            'title' => '作品',
            'revenue' => '10億円',
            'updatedAt' => '2026-10-24T03:00:00+09:00',
            'posterUrl' => '',
            'genres' => [],
        ], $isJapan, sys_get_temp_dir());

        $this->assertStringContainsString(
            '<a href="https://mubiran.com/#tmdb-14161">世界ランキング</a>',
            $page(['id' => 'tmdb-14161', 'rank' => 121], false),
        );
        $this->assertStringContainsString(
            '<a href="https://mubiran.com/japan/#jp-tmdb-1573">日本ランキング</a>',
            $page(['id' => 'jp-tmdb-1573', 'rank' => 185], true),
        );
        // 圏外の作品は一覧に行が無いので、先頭へ戻る
        $this->assertStringContainsString(
            '<a href="https://mubiran.com/">世界ランキング</a>',
            $page(['id' => 'tmdb-707', 'rank' => null], false),
        );
        $this->assertStringContainsString(
            '<a href="https://mubiran.com/">世界ランキング</a>',
            $page(['id' => 'tmdb-707', 'rank' => 300, 'inRanking' => false], false),
        );
    }

    public function test_japan_movie_page_shows_the_stored_japanese_release_date(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $dir = sys_get_temp_dir().'/mubiran-jp-date-'.bin2hex(random_bytes(4));
        mkdir($dir.'/data/details', 0777, true);
        file_put_contents($dir.'/data/details/jp-tmdb-1084244.json', json_encode([
            'title' => 'トイ・ストーリー５',
            'original_title' => 'Toy Story 5',
            'release_date' => '2026-06-17',
        ], JSON_UNESCAPED_UNICODE));

        try {
            $html = $this->invoke('moviePageHtml', [
                'id' => 'jp-tmdb-1084244',
                'title' => 'トイ・ストーリー5',
                'originalTitle' => 'Toy Story 5',
                'revenue' => '130.4億円',
                'revenueYen' => null,
                'rank' => 34,
                'releaseDate' => '2026-06-17',
                'releaseDatePrecision' => 'day',
                'pageHistory' => [
                    'releaseDate' => '2026-07-03',
                    'releaseDatePrecision' => 'day',
                ],
                'updatedAt' => '2026-10-14T21:00:00+09:00',
                'posterUrl' => '',
                'genres' => [],
            ], true, $dir);
        } finally {
            @unlink($dir.'/data/details/jp-tmdb-1084244.json');
            @rmdir($dir.'/data/details');
            @rmdir($dir.'/data');
            @rmdir($dir);
        }

        $this->assertStringContainsString('<dt>公開日</dt><dd>2026年7月3日</dd>', $html);
        $this->assertStringNotContainsString('2026年6月17日', $html);
        $this->assertStringContainsString('"datePublished":"2026-07-03"', $html);
        $this->assertStringContainsString('2026年7月3日公開。', $html);
    }

    public function test_global_movie_page_keeps_the_tmdb_primary_release_date(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $dir = sys_get_temp_dir().'/mubiran-global-date-'.bin2hex(random_bytes(4));
        mkdir($dir.'/data/details', 0777, true);
        file_put_contents($dir.'/data/details/tmdb-1084244.json', json_encode([
            'title' => 'トイ・ストーリー５',
            'original_title' => 'Toy Story 5',
            'release_date' => '2026-06-17',
        ], JSON_UNESCAPED_UNICODE));

        try {
            $html = $this->invoke('moviePageHtml', [
                'id' => 'tmdb-1084244',
                'title' => 'トイ・ストーリー５',
                'originalTitle' => 'Toy Story 5',
                'revenue' => '11.48億ドル',
                'revenueYen' => '1,722.0億円',
                'rank' => 36,
                'releaseDate' => '2026-07-03',
                'releaseDatePrecision' => 'day',
                'updatedAt' => '2026-10-12T03:00:00+09:00',
                'posterUrl' => '',
                'genres' => [],
            ], false, $dir);
        } finally {
            @unlink($dir.'/data/details/tmdb-1084244.json');
            @rmdir($dir.'/data/details');
            @rmdir($dir.'/data');
            @rmdir($dir);
        }

        $this->assertStringContainsString('<dt>公開日</dt><dd>2026年6月17日</dd>', $html);
        $this->assertStringNotContainsString('2026年7月3日', $html);
    }

    public function test_movie_page_shows_the_last_day_box_office_increased(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $html = $this->invoke('moviePageHtml', [
            'id' => 'endgame',
            'title' => 'エンドゲーム',
            'revenue' => '29.39億ドル',
            'revenueYen' => '4408.5億円',
            'rank' => 1,
            'updatedAt' => '2026-10-24T03:00:00+09:00',
            'pageHistory' => [
                'grossIncreasedAt' => '2026-10-22T03:00:00+09:00',
            ],
            'posterUrl' => '',
            'genres' => [],
        ], false, sys_get_temp_dir());

        $this->assertMatchesRegularExpression(
            '/<dt>興行収入<\/dt><dd>29\.39億ドル<\/dd><\/div>\s*<div><dt>日本換算<\/dt><dd>4408\.5億円<\/dd><\/div>\s*<div><dt>興行が増えた日<\/dt><dd>2026年10月22日<\/dd>/',
            $html,
        );
        $this->assertStringNotContainsString('最終更新', $html);
        $this->assertStringNotContainsString('2026年10月24日', $html);
        $this->assertStringNotContainsString(
            '興行が増えた日',
            $this->invoke('moviePageHtml', [
                'id' => 'undated',
                'title' => '日付なし',
                'revenue' => '1億円',
                'revenueYen' => null,
                'rank' => 2,
                'updatedAt' => '2026-10-24T03:00:00+09:00',
                'posterUrl' => '',
                'genres' => [],
            ], true, sys_get_temp_dir()),
        );
    }

    public function test_sitemap_uses_data_dates_and_keeps_the_url_set(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        Carbon::setTestNow('2026-11-14T12:00:00+09:00');
        $dir = sys_get_temp_dir().'/mubiran-sitemap-'.bin2hex(random_bytes(4));
        mkdir($dir);

        $global = [[
            'id' => 'tmdb-299534',
            'updatedAt' => '2026-10-29T03:00:00+09:00',
            'pageHistory' => [
                'grossIncreasedAt' => '2026-10-28T03:00:00+09:00',
            ],
        ]];
        $japan = [[
            'id' => 'jp-tmdb-280',
            'origin' => 'yoga',
            'updatedAt' => '2026-08-31T21:00:00+09:00',
        ], [
            'id' => 'jp-tmdb-1545621',
            'origin' => 'hoga',
        ]];
        $boardOnly = [[
            'id' => 'jp-board-only',
            'pageHistory' => [
                'grossIncreasedAt' => '2026-09-15T12:00:00+09:00',
            ],
        ]];
        $japanInsights = [
            'board' => [
                ['key' => 'jp-tmdb-280'],
                ['key' => 'jp-board-only'],
            ],
            'today' => [[
                'key' => 'jp-tmdb-280',
                'lastChangeAt' => '2026-08-31T21:00:00+09:00',
            ]],
            'milestones' => [],
        ];
        $globalInsights = [
            'board' => [['key' => 'tmdb-299534']],
            'today' => [],
            'milestones' => [[
                'key' => 'tmdb-299534',
                'reachedAt' => '2026-10-20T03:00:00+09:00',
            ]],
        ];

        try {
            $this->invoke(
                'exportSitemap',
                $dir,
                $global,
                $japan,
                $boardOnly,
                '2026-10-29 03:00:00',
                '2026-08-31 21:00:00',
                $globalInsights,
                $japanInsights,
            );
            $xml = file_get_contents($dir.'/sitemap.xml');
            $this->invoke(
                'exportSitemap',
                $dir,
                $global,
                $japan,
                $boardOnly,
                '2026-10-29 03:00:00',
                '2026-08-31 21:00:00',
                $globalInsights,
                $japanInsights,
            );
            $xmlAgain = file_get_contents($dir.'/sitemap.xml');
        } finally {
            Carbon::setTestNow();
            @unlink($dir.'/sitemap.xml');
            @rmdir($dir);
        }

        $this->assertIsString($xml);
        $this->assertSame($xml, $xmlAgain);
        $this->assertStringNotContainsString('2026-11-14', $xml);

        $entries = $this->sitemapEntries($xml);
        $this->assertSame([
            'https://mubiran.com/',
            'https://mubiran.com/japan/',
            'https://mubiran.com/japan/hoga/',
            'https://mubiran.com/japan/yoga/',
            'https://mubiran.com/now/',
            'https://mubiran.com/now/global/',
            'https://mubiran.com/about/',
            'https://mubiran.com/privacy/',
            'https://mubiran.com/movies/tmdb-299534/',
            'https://mubiran.com/movies/jp-tmdb-280/',
            'https://mubiran.com/movies/jp-tmdb-1545621/',
            'https://mubiran.com/movies/jp-board-only/',
        ], array_keys($entries));

        $this->assertSame('2026-10-28T03:00:00+09:00', $entries['https://mubiran.com/']);
        $this->assertSame('2026-08-31T21:00:00+09:00', $entries['https://mubiran.com/japan/']);
        $this->assertSame('2026-09-15T12:00:00+09:00', $entries['https://mubiran.com/now/']);
        $this->assertSame('2026-10-28T03:00:00+09:00', $entries['https://mubiran.com/now/global/']);
        // feed.xml はページではないので sitemap.xml に載せない。
        $this->assertArrayNotHasKey('https://mubiran.com/feed.xml', $entries);
        $this->assertStringNotContainsString('feed.xml', $xml);
        $this->assertNull($entries['https://mubiran.com/about/']);
        $this->assertNull($entries['https://mubiran.com/privacy/']);
        $this->assertSame('2026-10-28T03:00:00+09:00', $entries['https://mubiran.com/movies/tmdb-299534/']);
        $this->assertSame('2026-08-31T21:00:00+09:00', $entries['https://mubiran.com/movies/jp-tmdb-280/']);
        $this->assertNull($entries['https://mubiran.com/movies/jp-tmdb-1545621/']);
        $this->assertSame('2026-09-15T12:00:00+09:00', $entries['https://mubiran.com/movies/jp-board-only/']);
        $this->assertNull($this->invoke('movieAsOfTimestamp', []));
    }

    public function test_movie_lastmod_and_date_modified_are_never_in_the_future(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        Carbon::setTestNow('2026-11-14T12:00:00+09:00');
        $dir = sys_get_temp_dir().'/mubiran-future-lastmod-'.bin2hex(random_bytes(4));
        mkdir($dir);

        $futureMovie = [
            'id' => 'jp-series-future',
            'title' => '未公開',
            'revenue' => '不明',
            'boxOffice' => 0,
            'rank' => null,
            'inRanking' => false,
            'releaseDate' => '2027-03-05',
            'updatedAt' => '2027-03-05T00:00:00+09:00',
            'posterUrl' => '',
            'genres' => [],
        ];
        $released = [
            'id' => 'tmdb-299534',
            'updatedAt' => '2026-10-01T03:00:00+09:00',
            'releaseDate' => '2019-04-24',
        ];

        try {
            $this->invoke('exportSitemap', $dir, [$released], [], [$futureMovie]);
            $xml = (string) file_get_contents($dir.'/sitemap.xml');
            $html = $this->invoke('moviePageHtml', $futureMovie, true, sys_get_temp_dir());
            $clamped = $this->invoke('movieAsOfTimestamp', $futureMovie);
        } finally {
            Carbon::setTestNow();
            @unlink($dir.'/sitemap.xml');
            @rmdir($dir);
        }

        $now = '2026-11-14T12:00:00+09:00';
        $this->assertSame($now, $clamped);
        $this->assertSame($now, $this->movieJsonLd($html)['dateModified']);
        preg_match_all('#<lastmod>(.*?)</lastmod>#', $xml, $matches);
        foreach ($matches[1] as $lastmod) {
            $this->assertLessThanOrEqual($now, $lastmod);
        }
        $this->assertStringNotContainsString('2027-03-05T00:00:00+09:00', $xml);
        $this->assertNull($this->invoke('movieAsOfTimestamp', [
            'releaseDate' => '2031-12-17',
        ]));
    }

    public function test_sitemap_movie_lastmod_matches_json_ld_date_modified(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $cases = [
            [
                'id' => 'tmdb-299534',
                'isJapan' => false,
                'movie' => [
                    'id' => 'tmdb-299534',
                    'title' => 'アベンジャーズ／エンドゲーム',
                    'revenue' => '29.42億ドル',
                    'revenueYen' => '4,413.3億円',
                    'rank' => 1,
                    'updatedAt' => '2026-10-29T03:00:00+09:00',
                    'pageHistory' => [
                        'grossIncreasedAt' => '2026-10-28T03:00:00+09:00',
                    ],
                    'posterUrl' => '',
                    'genres' => [],
                ],
            ],
            [
                'id' => 'jp-tmdb-280',
                'isJapan' => true,
                'movie' => [
                    'id' => 'jp-tmdb-280',
                    'title' => 'ターミネーター2',
                    'revenue' => '87.9億円',
                    'revenueYen' => null,
                    'rank' => 81,
                    'posterUrl' => '',
                    'genres' => [],
                ],
            ],
            [
                'id' => 'jp-tmdb-1545621',
                'isJapan' => true,
                'movie' => [
                    'id' => 'jp-tmdb-1545621',
                    'title' => '名探偵コナン ハイウェイの堕天使',
                    'revenue' => '137.0億円',
                    'revenueYen' => null,
                    'rank' => 28,
                    'updatedAt' => '2026-08-31T21:00:00+09:00',
                    'posterUrl' => '',
                    'genres' => [],
                ],
            ],
        ];

        $dir = sys_get_temp_dir().'/mubiran-sitemap-ld-'.bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            $this->invoke('exportSitemap', $dir, [
                $cases[0]['movie'],
            ], [
                $cases[1]['movie'],
                $cases[2]['movie'],
            ]);
            $entries = $this->sitemapEntries((string) file_get_contents($dir.'/sitemap.xml'));

            foreach ($cases as $case) {
                $html = $this->invoke(
                    'moviePageHtml',
                    $case['movie'],
                    $case['isJapan'],
                    sys_get_temp_dir(),
                );
                $movieLd = $this->movieJsonLd($html);
                $loc = 'https://mubiran.com/movies/'.$case['id'].'/';
                if (isset($movieLd['dateModified'])) {
                    $this->assertSame($movieLd['dateModified'], $entries[$loc]);
                    $this->assertSame($movieLd['dateModified'], $this->invoke('movieAsOfTimestamp', $case['movie']));
                } else {
                    $this->assertNull($entries[$loc]);
                }
            }
        } finally {
            @unlink($dir.'/sitemap.xml');
            @rmdir($dir);
        }
    }

    public function test_world_movie_meta_leads_with_world_gross_not_yen_conversion(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $dir = $this->detailDir('tmdb-299534', [
            'title' => 'アベンジャーズ／エンドゲーム',
            'original_title' => 'Avengers: Endgame',
            'release_date' => '2019-04-24',
            'overview' => '破格のメガヒットによって映画史を塗り替え続ける「アベンジャーズ」シリーズが、この春ついに完結。',
        ]);

        try {
            $html = $this->invoke('moviePageHtml', [
                'id' => 'tmdb-299534',
                'title' => 'アベンジャーズ／エンドゲーム',
                'originalTitle' => 'Avengers: Endgame',
                'revenue' => '29.42億ドル',
                'revenueYen' => '4,413.3億円',
                'boxOffice' => 2_942_000_000,
                'rank' => 1,
                'releaseDate' => '2019-04-24',
                'releaseDatePrecision' => 'day',
                'updatedAt' => '2026-10-29T03:00:00+09:00',
                'pageHistory' => [
                    'grossIncreasedAt' => '2026-10-28T03:00:00+09:00',
                ],
                'posterUrl' => '',
                'genres' => [],
            ], false, $dir, [
                'tmdb-299534' => ['revenue' => '29.42億ドル', 'rank' => 1],
                'jp-tmdb-299534' => ['revenue' => '61.3億円', 'rank' => 150],
            ]);
        } finally {
            $this->removeDetailDir($dir);
        }

        $meta = $this->metaDescription($html);
        $this->assertSame($meta, $this->ogDescription($html));
        $this->assertSame($meta, $this->twitterDescription($html));
        $this->assertStringStartsWith(
            'アベンジャーズ／エンドゲームの世界興収は29.42億ドル（世界ランキング第1位）。2019年4月24日公開。2026年10月28日時点。日本興収は61.3億円（日本ランキング第150位）。',
            $meta,
        );
        $this->assertStringNotContainsString('4,413.3億円', $meta);
        $this->assertStringNotContainsString('日本換算', $meta);
        $this->assertLessThanOrEqual(120, mb_strlen($meta));

        $body = $this->bodyHtml($html);
        $this->assertStringContainsString('<dt>日本換算</dt><dd>4,413.3億円</dd>', $body);
        $this->assertStringContainsString('<dt>興行収入</dt><dd>29.42億ドル</dd>', $body);
        $this->assertStringNotContainsString('name="description"', $body);

        $movieLd = $this->movieJsonLd($html);
        $this->assertSame('Movie', $movieLd['@type']);
        $this->assertSame('2019-04-24', $movieLd['datePublished']);
        $this->assertSame('2026-10-28T03:00:00+09:00', $movieLd['dateModified']);
        $this->assertSame([
            '@type' => 'MonetaryAmount',
            'currency' => 'USD',
            'value' => 2_942_000_000,
        ], $movieLd['boxOffice']);
        $this->assertSame('https://mubiran.com/movies/jp-tmdb-299534/', $movieLd['sameAs']);
        $this->assertSame(
            '破格のメガヒットによって映画史を塗り替え続ける「アベンジャーズ」シリーズが、この春ついに完結。',
            $movieLd['description'],
        );
        $this->assertContains('BreadcrumbList', array_column($this->jsonLd($html)['@graph'], '@type'));
    }

    public function test_japan_movie_meta_leads_with_japan_gross_and_omits_missing_fields(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $dir = $this->detailDir('jp-tmdb-280', [
            'title' => 'ターミネーター2',
            'original_title' => 'Terminator 2: Judgment Day',
            'release_date' => '1991-08-24',
        ]);

        try {
            $html = $this->invoke('moviePageHtml', [
                'id' => 'jp-tmdb-280',
                'title' => 'ターミネーター2',
                'originalTitle' => 'Terminator 2: Judgment Day',
                'revenue' => '87.9億円',
                'revenueYen' => null,
                'boxOffice' => 8_790_000_000,
                'rank' => 81,
                'releaseDate' => '1991-08-24',
                'releaseDatePrecision' => 'day',
                'posterUrl' => '',
                'genres' => [],
            ], true, $dir);
        } finally {
            $this->removeDetailDir($dir);
        }

        $meta = $this->metaDescription($html);
        $this->assertSame(
            'ターミネーター2の日本興収は87.9億円（日本ランキング第81位）。1991年8月24日公開。',
            $meta,
        );
        $this->assertStringNotContainsString('世界興収', $meta);
        $this->assertStringNotContainsString('原題:', $meta);

        $movieLd = $this->movieJsonLd($html);
        $this->assertSame([
            '@type' => 'MonetaryAmount',
            'currency' => 'JPY',
            'value' => 8_790_000_000,
        ], $movieLd['boxOffice']);
        $this->assertSame('1991-08-24', $movieLd['datePublished']);
        $this->assertArrayNotHasKey('dateModified', $movieLd);
        $this->assertArrayNotHasKey('sameAs', $movieLd);
        $this->assertStringNotContainsString('日本換算', $this->bodyHtml($html));
    }

    public function test_thin_movie_page_keeps_a_short_factual_description(): void
    {
        config(['app.url' => 'https://mubiran.com']);
        $dir = $this->detailDir('jp-tmdb-1545621', [
            'title' => '名探偵コナン ハイウェイの堕天使',
        ]);

        try {
            $html = $this->invoke('moviePageHtml', [
                'id' => 'jp-tmdb-1545621',
                'title' => '名探偵コナン ハイウェイの堕天使',
                'revenue' => '137.0億円',
                'revenueYen' => null,
                'boxOffice' => 13_700_000_000,
                'rank' => 28,
                'updatedAt' => '2026-10-14T21:00:00+09:00',
                'posterUrl' => '',
                'genres' => [],
            ], true, $dir);
        } finally {
            $this->removeDetailDir($dir);
        }

        $this->assertSame(
            '名探偵コナン ハイウェイの堕天使の日本興収は137.0億円（日本ランキング第28位）。2026年10月14日時点。',
            $this->metaDescription($html),
        );
        $this->assertSame('JPY', $this->movieJsonLd($html)['boxOffice']['currency']);
        $this->assertSame('2026-10-14T21:00:00+09:00', $this->movieJsonLd($html)['dateModified']);
        $this->assertArrayNotHasKey('datePublished', $this->movieJsonLd($html));
    }

    public function test_movie_page_does_not_round_small_box_office_to_zero(): void
    {
        config(['app.url' => 'https://mubiran.com', 'box_office.usd_jpy' => 150]);
        $html = $this->globalExtraMoviePage('tmdb-1', '小さな公開の作品', 250_000);

        $this->assertStringContainsString('<title>小さな公開の作品 の興行収入 25万ドル | 世界ランキング圏外 - MUBIRAN</title>', $html);
        $this->assertStringContainsString('<dt>興行収入</dt><dd>25万ドル</dd>', $html);
        $this->assertStringContainsString('<dt>日本換算</dt><dd>0.4億円</dd>', $html);
        $this->assertStringContainsString('25万ドル', $this->metaDescription($html));
        $this->assertSame(250_000, $this->movieJsonLd($html)['boxOffice']['value'] ?? null);
        $this->assertStringNotContainsString('0.00億ドル', $html);
        $this->assertStringNotContainsString('0.0億円', $html);
    }

    public function test_movie_page_hides_implausibly_small_tmdb_box_office(): void
    {
        config(['app.url' => 'https://mubiran.com', 'box_office.usd_jpy' => 150]);
        // TMDB に入っていた『ライオン・キング3 ハクナ・マタタ』（ビデオ発売）の世界興収。シリーズに入っている
        $html = $this->globalExtraMoviePage('tmdb-11430', 'ライオン・キング3 ハクナ・マタタ', 1_465, true);

        $this->assertStringContainsString('<title>ライオン・キング3 ハクナ・マタタ の興行収入 不明 | 世界ランキング圏外 - MUBIRAN</title>', $html);
        $this->assertStringContainsString('<dt>興行収入</dt><dd>不明</dd>', $html);
        $this->assertStringContainsString('<dt>日本換算</dt><dd>不明</dd>', $html);
        $this->assertStringStartsWith('ライオン・キング3 ハクナ・マタタの世界興収は不明。', $this->metaDescription($html));
        $this->assertSame($this->metaDescription($html), $this->ogDescription($html));
        $this->assertSame($this->metaDescription($html), $this->twitterDescription($html));
        $this->assertArrayNotHasKey('boxOffice', $this->movieJsonLd($html));
        // 金額は出さないが、作品情報・シリーズ・関連作品があるので検索には残す
        $this->assertStringContainsString('<meta name="robots" content="index, follow">', $html);
        foreach (['1,465', '1465', '22万円', '0.0億円', '0.00億ドル'] as $amount) {
            $this->assertStringNotContainsString($amount, $html);
        }

        // 検索に出すシリーズページに載っていなければ、ほかの金額不明の圏外作品と同じく検索から外す
        $alone = $this->globalExtraMoviePage('tmdb-11430', 'ライオン・キング3 ハクナ・マタタ', 1_465);
        $this->assertStringContainsString('<meta name="robots" content="noindex, follow">', $alone);
    }

    public function test_sitemap_keeps_series_films_whose_tmdb_box_office_was_withheld(): void
    {
        config(['app.url' => 'https://mubiran.com', 'box_office.usd_jpy' => 150]);
        $command = $this->app->make(ExportStaticSite::class);
        $ranking = [];
        $extras = [];
        // [TMDB の値, シリーズ, ランキング]: 小さすぎる値・2作のシリーズ / 小さすぎる値・シリーズなし /
        // 小さすぎる値・1作だけのシリーズ（シリーズページは検索に出さない）/ 元から 0（ライオン・キング2 と同じ）/ 仮の値 / 小さな公開
        foreach ([
            'tmdb-8587' => [763_455_561, 94032, true],
            'tmdb-11430' => [1_465, 94032, false],
            'tmdb-2' => [1_465, null, false],
            'tmdb-4' => [1_465, 555, false],
            'tmdb-9732' => [0, 94032, false],
            'tmdb-3' => [1_000_000_000, 94032, false],
            'tmdb-1' => [250_000, null, false],
        ] as $id => [$usd, $collection, $inRanking]) {
            $movie = new GlobalMovie([
                'movie_id' => $id,
                'title' => $id,
                'box_office' => $usd,
                'release_date' => '2004-02-10',
                'genres' => [],
                'is_active' => false,
            ]);
            $movie->tmdb_collection_id = $collection;
            $movie->tmdb_collection_name = 'コレクション'.$collection;
            $data = $this->invoke('movieData', $movie, $inRanking ? 133 : null, false, $inRanking);
            if ($inRanking) {
                $ranking[] = $data;
            } else {
                $extras[] = $data;
            }
        }
        // 書き出しと同じく、シリーズを組んでから「検索に出すシリーズページに載っているか」の印を付ける
        $extras = SeriesCatalog::markWithheldFilmsInIndexableSeries($extras, SeriesCatalog::world($ranking, $extras));
        $output = sys_get_temp_dir().'/mubiran-sitemap-'.bin2hex(random_bytes(4));
        mkdir($output);

        try {
            $reflection = new ReflectionMethod(ExportStaticSite::class, 'exportSitemap');
            $reflection->invoke($command, $output, [], [], $extras);
            $entries = $this->sitemapEntries((string) file_get_contents($output.'/sitemap.xml'));
        } finally {
            @unlink($output.'/sitemap.xml');
            @rmdir($output);
        }

        $this->assertArrayHasKey('https://mubiran.com/movies/tmdb-11430/', $entries);
        $this->assertArrayHasKey('https://mubiran.com/movies/tmdb-1/', $entries);
        $this->assertArrayNotHasKey('https://mubiran.com/movies/tmdb-2/', $entries);
        $this->assertArrayNotHasKey('https://mubiran.com/movies/tmdb-4/', $entries);
        $this->assertArrayNotHasKey('https://mubiran.com/movies/tmdb-9732/', $entries);
        $this->assertArrayNotHasKey('https://mubiran.com/movies/tmdb-3/', $entries);
    }

    public function test_world_series_keeps_films_whose_tmdb_box_office_was_withheld_as_unknown(): void
    {
        config(['box_office.usd_jpy' => 150]);
        $films = [];
        foreach ([
            [8587, 'ライオン・キング', 763_455_561, true],
            [11430, 'ライオン・キング3 ハクナ・マタタ', 1_465, false],
            [9732, 'ライオン・キング2 シンバズ・プライド', 0, false],
        ] as [$tmdbId, $title, $usd, $inRanking]) {
            $movie = new GlobalMovie([
                'movie_id' => 'tmdb-'.$tmdbId,
                'tmdb_id' => $tmdbId,
                'title' => $title,
                'box_office' => $usd,
                'release_date' => '2004-02-10',
                'genres' => [],
                'is_active' => false,
            ]);
            $movie->tmdb_collection_id = 94032;
            $movie->tmdb_collection_name = 'The Lion King Collection';
            $films[] = $this->invoke('movieData', $movie, $inRanking ? 133 : null, false, $inRanking);
        }

        $catalog = SeriesCatalog::world([$films[0]], [$films[1], $films[2]]);
        $series = $catalog['series'][0];

        // 金額を外した作品は「不明」で残し、元から 0 の作品は今までどおり出さない
        $this->assertSame(['tmdb-8587', 'tmdb-11430'], array_column($series['films'], 'id'));
        $this->assertSame(0, $series['films'][1]['boxOffice']);
        $this->assertSame('不明', $series['films'][1]['revenue']);
        $this->assertSame(2, $series['filmCount']);
        $this->assertSame(1, $series['knownCount']);
        // 合計に小さすぎる値を足さない
        $this->assertSame(763_455_561, $series['totalUsd']);
        $this->assertSame('不明1作を除く', SeriesCatalog::excludedUnknownNote($series));
        $this->assertTrue($series['indexable']);
        $this->assertArrayHasKey('tmdb-11430', $catalog['movieLinks']);
        $this->assertArrayNotHasKey('tmdb-9732', $catalog['movieLinks']);
        $this->assertTrue(SeriesCatalog::filmHasDisplayableAmount($series['films'][1]));
    }

    /**
     * 世界ランキング圏外の作品（シリーズで足した作品）を、書き出しと同じく movieData から作品ページにする。
     */
    private function globalExtraMoviePage(string $id, string $title, int $usd, bool $inIndexableSeries = false): string
    {
        $dir = $this->detailDir($id, ['title' => $title, 'release_date' => '2004-02-10']);
        try {
            $model = new GlobalMovie([
                'movie_id' => $id,
                'title' => $title,
                'box_office' => $usd,
                'release_date' => '2004-02-10',
                'genres' => [],
                'is_active' => false,
                'last_updated' => '2026-12-28 03:00:00',
            ]);
            $movie = $this->invoke('movieData', $model, null, false, false);
            if (! empty($movie['amountWithheld'])) {
                $movie['inIndexableSeries'] = $inIndexableSeries;
            }

            return $this->invoke('moviePageHtml', $movie, false, $dir);
        } finally {
            $this->removeDetailDir($dir);
        }
    }

    public function test_movie_meta_appends_synopsis_only_within_the_character_budget(): void
    {
        $leadMovie = [
            'id' => 'tmdb-1',
            'title' => '短い題',
            'revenue' => '1.00億ドル',
            'rank' => 2,
            'releaseDate' => '2024-01-01',
            'updatedAt' => '2026-01-02T00:00:00+09:00',
        ];
        $longOverview = str_repeat('あらすじ', 80);
        $description = $this->invoke(
            'movieMetaDescription',
            $leadMovie,
            false,
            '短い題',
            '2024-01-01',
            $longOverview,
            [],
        );

        $this->assertSame(120, mb_strlen($description));
        $this->assertStringEndsWith('…', $description);
        $this->assertStringStartsWith('短い題の世界興収は1.00億ドル（世界ランキング第2位）。2024年1月1日公開。2026年1月2日時点。', $description);
        $this->assertStringNotContainsString('日本換算', $description);
        $this->assertStringNotContainsString('日本興収', $description);

        $short = $this->invoke(
            'movieMetaDescription',
            $leadMovie,
            false,
            '短い題',
            '2024-01-01',
            '短いあらすじ。',
            [],
        );
        $this->assertStringEndsWith('短いあらすじ。', $short);
        $this->assertSame($short, $this->invoke(
            'movieMetaDescription',
            $leadMovie,
            false,
            '短い題',
            '2024-01-01',
            '短いあらすじ。',
            ['jp-tmdb-1' => true],
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function movies(int $count): array
    {
        $movies = [];
        for ($index = 1; $index <= $count; $index++) {
            $movies[] = [
                'id' => 'movie-'.$index,
                'slug' => 'movie-'.$index,
                'rank' => $index,
                'title' => '作品'.$index,
                'revenue' => '1億円',
                'genres' => ['ドラマ'],
            ];
        }

        return $movies;
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        $reflection = new ReflectionMethod(ExportStaticSite::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($this->app->make(ExportStaticSite::class), ...$arguments);
    }

    /**
     * @return array<string, string|null>
     */
    private function sitemapEntries(string $xml): array
    {
        preg_match_all(
            '#<url>\s*<loc>(.*?)</loc>(?:\s*<lastmod>(.*?)</lastmod>)?\s*<changefreq>.*?</changefreq>\s*<priority>.*?</priority>\s*</url>#s',
            $xml,
            $matches,
            PREG_SET_ORDER,
        );
        $this->assertNotSame([], $matches);

        $entries = [];
        foreach ($matches as $match) {
            $lastmod = $match[2] ?? '';
            $entries[html_entity_decode($match[1], ENT_QUOTES | ENT_XML1, 'UTF-8')] = $lastmod === '' ? null : $lastmod;
        }

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function detailDir(string $movieId, array $detail): string
    {
        $dir = sys_get_temp_dir().'/mubiran-seo-'.bin2hex(random_bytes(4));
        mkdir($dir.'/data/details', 0777, true);
        file_put_contents(
            $dir.'/data/details/'.$movieId.'.json',
            json_encode($detail, JSON_UNESCAPED_UNICODE),
        );

        return $dir;
    }

    private function removeDetailDir(string $dir): void
    {
        @unlink($dir.'/data/details/'.basename(str_replace('\\', '/', $dir)));
        foreach (glob($dir.'/data/details/*.json') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir.'/data/details');
        @rmdir($dir.'/data');
        @rmdir($dir);
    }

    private function ensureViteManifest(): void
    {
        $dir = public_path('build');
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $path = $dir.'/manifest.json';
        if (! is_file($path)) {
            file_put_contents($path, json_encode([
                'resources/js/static-site.js' => [
                    'file' => 'assets/static-site-test.js',
                    'css' => ['assets/static-site-test.css'],
                ],
            ]));
        }
    }

    private function metaDescription(string $html): string
    {
        $this->assertSame(1, preg_match('/<meta name="description" content="([^"]*)">/', $html, $matches));

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function ogDescription(string $html): string
    {
        $this->assertSame(1, preg_match('/<meta property="og:description" content="([^"]*)">/', $html, $matches));

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function twitterDescription(string $html): string
    {
        $this->assertSame(1, preg_match('/<meta name="twitter:description" content="([^"]*)">/', $html, $matches));

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function bodyHtml(string $html): string
    {
        $this->assertSame(1, preg_match('/<body\b[^>]*>(.*)<\/body>/s', $html, $matches));

        return $matches[1];
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonLd(string $html): array
    {
        $this->assertSame(1, preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches));
        $decoded = json_decode($matches[1], true);
        $this->assertIsArray($decoded);
        $this->assertSame(JSON_ERROR_NONE, json_last_error());

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function movieJsonLd(string $html): array
    {
        foreach ($this->jsonLd($html)['@graph'] ?? [] as $node) {
            if (is_array($node) && ($node['@type'] ?? null) === 'Movie') {
                return $node;
            }
        }

        $this->fail('Movie JSON-LD was not found');
    }
}
