<?php

namespace Tests\Feature\BoxOffice;

use App\Console\Commands\ExportStaticSite;
use Carbon\Carbon;
use ReflectionMethod;
use Tests\TestCase;

class NowTitleFeedExportTest extends TestCase
{
    private ?string $dir = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://mubiran.com']);
        $this->ensureViteManifest();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->dir !== null) {
            $this->removeTree($this->dir);
            $this->dir = null;
        }
        parent::tearDown();
    }

    public function test_now_page_title_and_description_use_the_data_date_in_japan_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06T10:00:00+09:00'));
        // UTC 12/4 22:30 は日本時間 12/5 07:30。
        $html = $this->invoke('indexHtml', '/now/', [], null, $this->nowPayload('2026-12-04T22:30:00+00:00'));

        $title = '最新 映画興行収入ランキング（日本・公開中）｜12月5日更新';
        $this->assertStringContainsString('<title>'.$title.'</title>', $html);
        $this->assertStringContainsString('<meta property="og:title" content="'.$title.'">', $html);
        $this->assertStringContainsString('<meta name="twitter:title" content="'.$title.'">', $html);

        $description = $this->metaContent($html, 'name="description"');
        $this->assertSame($description, $this->metaContent($html, 'property="og:description"'));
        $this->assertSame($description, $this->metaContent($html, 'name="twitter:description"'));
        $this->assertStringStartsWith('【12月5日更新】', $description);
        foreach (['最新', '公開中', '週末興行', '興行収入ランキング'] as $word) {
            $this->assertStringContainsString($word, $description);
        }
        $length = mb_strlen($description);
        $this->assertGreaterThanOrEqual(110, $length);
        $this->assertLessThanOrEqual(130, $length);

        // JSON-LD の名前は title と同じ文言。h1・canonical は変えない。
        $this->assertStringContainsString('"name":"最新 映画興行収入ランキング（日本・公開中）"', $html);
        $this->assertStringContainsString('<h1 class="page-title now-page-title">公開中映画の勢い（日本）</h1>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://mubiran.com/now/">', $html);
    }

    public function test_now_page_falls_back_to_the_build_date_in_japan_time(): void
    {
        // UTC 12/5 16:00 = 日本時間 12/6 01:00
        Carbon::setTestNow(Carbon::parse('2026-12-05T16:00:00+00:00'));
        $meta = $this->invoke('indexMeta', '/now/', [], null, $this->nowPayload(null));

        $this->assertSame('最新 映画興行収入ランキング（日本・公開中）｜12月6日更新', $meta['title']);
        $this->assertStringStartsWith('【12月6日更新】', $meta['description']);
    }

    public function test_now_global_page_title_and_description_use_the_data_date_like_the_japan_page(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06T10:00:00+09:00'));
        $payload = ['disclaimer' => '世界の興行収入は集計サイトの更新ベースです。'] + $this->nowPayload('2026-12-04T22:30:00+00:00');
        $html = $this->invoke('indexHtml', '/now/global/', [], null, $payload);

        $title = '最新 映画興行収入ランキング（世界・公開中）｜12月5日更新';
        $this->assertStringContainsString('<title>'.$title.'</title>', $html);
        $this->assertStringContainsString('<meta property="og:title" content="'.$title.'">', $html);
        $this->assertStringContainsString('<meta name="twitter:title" content="'.$title.'">', $html);

        $description = $this->metaContent($html, 'name="description"');
        $this->assertSame($description, $this->metaContent($html, 'property="og:description"'));
        $this->assertSame($description, $this->metaContent($html, 'name="twitter:description"'));
        $this->assertStringStartsWith('【12月5日更新】', $description);
        foreach (['最新', '世界', '公開中', '興行収入ランキング'] as $word) {
            $this->assertStringContainsString($word, $description);
        }
        $this->assertStringNotContainsString('配給会社', $description);
        $length = mb_strlen($description);
        $this->assertGreaterThanOrEqual(110, $length);
        $this->assertLessThanOrEqual(130, $length);

        $this->assertStringContainsString('"name":"最新 映画興行収入ランキング（世界・公開中）"', $html);
        $this->assertStringContainsString('<h1 class="page-title now-page-title">公開中映画の勢い（世界）</h1>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://mubiran.com/now/global/">', $html);
    }

    public function test_now_global_page_without_data_date_falls_back_to_the_build_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05T16:00:00+00:00'));
        $meta = $this->invoke('indexMeta', '/now/global/', [], null, $this->nowPayload(null));

        $this->assertSame('最新 映画興行収入ランキング（世界・公開中）｜12月6日更新', $meta['title']);
    }

    public function test_now_pages_show_the_disclaimer_of_their_own_region(): void
    {
        $global = $this->invoke('nowPayload', ['board' => [], 'today' => [], 'milestones' => []], '2026-12-04T22:30:00+00:00', true);
        $japan = $this->invoke('nowPayload', ['board' => [], 'today' => [], 'milestones' => []], null);

        $this->assertSame('2026-12-04T22:30:00+00:00', $global['updatedAt']);
        $this->assertStringStartsWith('世界の興行収入は集計サイト', $global['disclaimer']);
        $this->assertStringNotContainsString('日本', $global['disclaimer']);
        $this->assertStringStartsWith('日本の興行収入は配給会社', $japan['disclaimer']);

        $globalHtml = $this->invoke('indexHtml', '/now/global/', [], null, $global);
        $this->assertStringContainsString('<p class="now-disclaimer">'.$global['disclaimer'].'</p>', $globalHtml);
        $this->assertStringNotContainsString('日本の興行収入は配給会社の発表ベースです', $globalHtml);
        // データが無くても世界のページには世界の注記を出す
        $this->assertStringContainsString($global['disclaimer'], $this->invoke('indexHtml', '/now/global/'));
    }

    public function test_now_playing_json_carries_the_global_title_and_disclaimer(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06T10:00:00+09:00'));
        // 更新日時の読み出しに作品テーブルを使う（中身は空でよい）
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $dir = $this->makeOutputDir();
        mkdir($dir.'/data');
        $insights = ['board' => [], 'today' => [], 'milestones' => []];
        $this->invoke('exportNowPlaying', $dir, [], [], $insights, $insights, '2026-12-04T22:30:00+00:00', '2026-12-03T22:30:00+00:00');

        $json = json_decode((string) file_get_contents($dir.'/data/now-playing.json'), true);
        $this->assertSame('最新 映画興行収入ランキング（日本・公開中）｜12月5日更新', $json['japanSeoTitle']);
        $this->assertSame('最新 映画興行収入ランキング（世界・公開中）｜12月4日更新', $json['globalSeoTitle']);
        $this->assertStringStartsWith('日本の興行収入は配給会社', $json['disclaimer']);
        $this->assertStringStartsWith('世界の興行収入は集計サイト', $json['global']['disclaimer']);
    }

    public function test_now_updated_at_prefers_the_latest_gross_increase_of_now_playing_movies(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06T10:00:00+09:00'));
        $insights = [
            'board' => [['key' => 'jp-tmdb-1'], ['key' => 'jp-tmdb-2']],
            'today' => [],
            'milestones' => [],
        ];
        $moviesById = [
            'jp-tmdb-1' => ['pageHistory' => ['grossIncreasedAt' => '2026-11-30T12:00:00+09:00']],
            'jp-tmdb-2' => ['pageHistory' => ['grossIncreasedAt' => '2026-12-01T09:00:00+09:00']],
        ];

        $this->assertSame(
            '2026-12-01T09:00:00+09:00',
            $this->invoke('nowUpdatedAt', $insights, $moviesById, '2026-12-05 03:00:00'),
        );
        $this->assertSame(
            '2026-12-05T03:00:00+09:00',
            $this->invoke('nowUpdatedAt', ['board' => [], 'today' => [], 'milestones' => []], [], '2026-12-05T03:00:00+09:00'),
        );
    }

    public function test_feed_lists_only_written_indexable_pages_with_absolute_urls_and_dates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05T12:00:00+09:00'));
        $dir = $this->makeOutputDir();
        $this->writePage($dir, '/now/', '最新 映画興行収入ランキング（日本・公開中）｜12月5日更新', '公開中の説明');
        $this->writePage($dir, '/now/global/', '最新 映画興行収入ランキング（世界・公開中）｜12月4日更新', '世界の説明');
        $this->writePage($dir, '/movies/jp-tmdb-1/', '作品A &amp; B（日本）| MUBIRAN', '作品Aの説明');
        $this->writePage($dir, '/movies/jp-tmdb-3/', '薄い作品 | MUBIRAN', '薄い', 'noindex, follow');
        $this->writePage($dir, '/movies/jp-tmdb-4/', '別URL作品 | MUBIRAN', '別', 'index, follow', 'https://mubiran.com/movies/other/');
        $this->writePage($dir, '/series/conan/', '名探偵コナン映画 歴代興行収入ランキング | MUBIRAN', 'コナンの説明');
        $this->writePage($dir, '/series/brand/ghibli/', 'スタジオジブリ作品 興行収入 | MUBIRAN', 'ジブリの説明');

        $latest = $this->invoke('exportFeed', $dir, [
            ['path' => '/now/', 'date' => '2026-12-05T03:00:00+09:00', 'kind' => 'now', 'note' => ''],
            ['path' => '/now/global/', 'date' => '2026-12-04T03:00:00+09:00', 'kind' => 'now', 'note' => ''],
            ['path' => '/movies/jp-tmdb-1/', 'date' => '2026-12-01T09:00:00+09:00', 'kind' => 'movie', 'note' => '前回発表から+3.4億円。'],
            ['path' => '/movies/jp-tmdb-2/', 'date' => '2026-12-01T09:00:00+09:00', 'kind' => 'movie', 'note' => ''], // 未書き出し
            ['path' => '/movies/jp-tmdb-3/', 'date' => '2026-12-01T09:00:00+09:00', 'kind' => 'movie', 'note' => ''], // noindex
            ['path' => '/movies/jp-tmdb-4/', 'date' => '2026-12-01T09:00:00+09:00', 'kind' => 'movie', 'note' => ''], // canonical 不一致
            ['path' => '/series/conan/', 'date' => '2026-11-20T00:00:00+09:00', 'kind' => 'series-now', 'note' => ''],
            ['path' => '/series/brand/ghibli/', 'date' => '2026-12-31T00:00:00+09:00', 'kind' => 'series', 'note' => ''], // 未来日時は丸める
            ['path' => '/series/no-date/', 'date' => null, 'kind' => 'series', 'note' => ''],
        ]);

        $this->assertSame('2026-12-05T12:00:00+09:00', $latest);
        $xml = file_get_contents($dir.'/feed.xml');
        $feed = $this->parseFeed($xml);

        $this->assertSame('https://mubiran.com/feed.xml', (string) $feed->channel->children('http://www.w3.org/2005/Atom')->link->attributes()->href);
        $links = [];
        foreach ($feed->channel->item as $item) {
            $links[] = (string) $item->link;
            $this->assertNotSame('', (string) $item->title);
            $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC2822, (string) $item->pubDate));
            $this->assertSame('false', (string) $item->guid->attributes()->isPermaLink);
        }
        $this->assertSame([
            'https://mubiran.com/series/brand/ghibli/',
            'https://mubiran.com/now/',
            'https://mubiran.com/now/global/',
            'https://mubiran.com/movies/jp-tmdb-1/',
            'https://mubiran.com/series/conan/',
        ], $links);

        $movie = $feed->channel->item[3];
        $this->assertSame('作品A & B（日本）', (string) $movie->title);
        $this->assertSame('前回発表から+3.4億円。作品Aの説明', (string) $movie->description);
        $this->assertSame('Tue, 01 Dec 2026 09:00:00 +0900', (string) $movie->pubDate);
        $this->assertSame('Sat, 05 Dec 2026 12:00:00 +0900', (string) $feed->channel->item[0]->pubDate);
    }

    public function test_feed_links_percent_encode_japanese_paths_once(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05T12:00:00+09:00'));
        $dir = $this->makeOutputDir();
        $this->writePage($dir, '/now/', '公開中 | MUBIRAN', '公開中の説明');
        $this->writePage($dir, '/series/名探偵コナン/', '名探偵コナン映画 | MUBIRAN', 'コナンの説明');

        $this->invoke('exportFeed', $dir, [
            ['path' => '/now/', 'date' => '2026-12-05T03:00:00+09:00', 'kind' => 'now', 'note' => ''],
            ['path' => '/series/名探偵コナン/', 'date' => '2026-12-01T00:00:00+09:00', 'kind' => 'series', 'note' => ''],
            // 同じページの重複候補はエンコード前の URL で除かれる
            ['path' => '/series/名探偵コナン/', 'date' => '2026-12-02T00:00:00+09:00', 'kind' => 'series-now', 'note' => ''],
        ]);

        $xml = (string) file_get_contents($dir.'/feed.xml');
        $encoded = 'https://mubiran.com/series/%E5%90%8D%E6%8E%A2%E5%81%B5%E3%82%B3%E3%83%8A%E3%83%B3/';
        $feed = $this->parseFeed($xml);
        $links = [];
        foreach ($feed->channel->item as $item) {
            $links[] = (string) $item->link;
        }

        $this->assertSame(['https://mubiran.com/now/', $encoded], $links);
        $this->assertSame($encoded.'#2026-12-01T00:00:00+09:00', (string) $feed->channel->item[1]->guid);
        $this->assertSame('https://mubiran.com/now/', (string) $feed->channel->link);
        $this->assertStringNotContainsString('%25', $xml);
        $this->assertStringNotContainsString('<link>https://mubiran.com/series/名探偵', $xml);
        // タイトルと説明の日本語はそのまま
        $this->assertSame('名探偵コナン映画', (string) $feed->channel->item[1]->title);
    }

    public function test_url_path_encoding_keeps_host_slashes_ascii_and_existing_escapes(): void
    {
        $encoded = 'https://mubiran.com/series/%E5%90%8D%E6%8E%A2%E5%81%B5%E3%82%B3%E3%83%8A%E3%83%B3/';

        $this->assertSame($encoded, $this->invoke('encodeUrlPath', 'https://mubiran.com/series/名探偵コナン/'));
        // すでにエンコード済みの値は変えない（二重エンコードしない）
        $this->assertSame($encoded, $this->invoke('encodeUrlPath', $encoded));
        $this->assertSame($encoded, $this->invoke('encodeUrlPath', $this->invoke('encodeUrlPath', 'https://mubiran.com/series/名探偵コナン/')));
        // 一部だけエンコード済みでも、残りだけをエンコードする
        $this->assertSame($encoded, $this->invoke('encodeUrlPath', 'https://mubiran.com/series/%E5%90%8D探偵コナン/'));
        // ASCII の URL は変えない
        foreach ([
            'https://mubiran.com/',
            'https://mubiran.com/now/global/',
            'https://mubiran.com/movies/jp-tmdb-1/',
            'https://mubiran.com/series/global/brand/mcu/',
            'https://mubiran.com/feed.xml',
            'http://localhost:8000/series/a-b_c.d~e/',
        ] as $ascii) {
            $this->assertSame($ascii, $this->invoke('encodeUrlPath', $ascii));
        }
        // 英数字と記号の混じったパス、半端な % と空白
        $this->assertSame(
            'https://mubiran.com/series/global/'.rawurlencode('戦狼').'-Collection/',
            $this->invoke('encodeUrlPath', 'https://mubiran.com/series/global/戦狼-Collection/'),
        );
        $this->assertSame('https://mubiran.com/a%25b%20c/', $this->invoke('encodeUrlPath', 'https://mubiran.com/a%b c/'));
        // ホストは変えない
        $this->assertStringStartsWith('https://mubiran.com/', $this->invoke('encodeUrlPath', 'https://mubiran.com/ドラえもん/'));
    }

    public function test_feed_items_never_repeat_a_url(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05T12:00:00+09:00'));
        $dir = $this->makeOutputDir();
        $this->writePage($dir, '/now/', '最新 映画興行収入ランキング（日本・公開中）｜12月5日更新', '公開中の説明');
        $this->writePage($dir, '/now/global/', '最新 映画興行収入ランキング（世界・公開中）｜12月4日更新', '世界の説明');
        $this->writePage($dir, '/movies/jp-tmdb-1/', '作品A | MUBIRAN', '作品Aの説明');
        $this->writePage($dir, '/series/conan/', 'コナン | MUBIRAN', 'コナンの説明');

        $this->invoke('exportFeed', $dir, [
            ['path' => '/now/', 'date' => '2026-12-05T03:00:00+09:00', 'kind' => 'now', 'note' => ''],
            ['path' => '/now/global/', 'date' => '2026-12-04T03:00:00+09:00', 'kind' => 'now', 'note' => ''],
            ['path' => '/now/', 'date' => '2026-12-05T06:00:00+09:00', 'kind' => 'now', 'note' => ''],
            ['path' => '/now/', 'date' => '2026-12-05T06:00:00+09:00', 'kind' => 'series', 'note' => ''],
            ['path' => '/movies/jp-tmdb-1/', 'date' => '2026-12-01T09:00:00+09:00', 'kind' => 'movie', 'note' => ''],
            ['path' => '/movies/jp-tmdb-1/', 'date' => '2026-12-02T09:00:00+09:00', 'kind' => 'movie', 'note' => ''],
            ['path' => '/series/conan/', 'date' => '2026-11-20T00:00:00+09:00', 'kind' => 'series-now', 'note' => ''],
            ['path' => '/series/conan/', 'date' => '2026-11-20T00:00:00+09:00', 'kind' => 'series', 'note' => ''],
        ]);

        $feed = $this->parseFeed(file_get_contents($dir.'/feed.xml'));
        $links = [];
        foreach ($feed->channel->item as $item) {
            $links[] = (string) $item->link;
        }

        $this->assertCount(4, $links);
        $this->assertSame($links, array_values(array_unique($links)));
        $this->assertSame(1, count(array_keys($links, 'https://mubiran.com/now/', true)));
        // チャンネル自体の <link> は /now/ のまま（item とは別物）
        $this->assertSame('https://mubiran.com/now/', (string) $feed->channel->link);
    }

    public function test_feed_holds_about_twenty_items_with_movies_capped_and_series_filling_the_rest(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05T12:00:00+09:00'));
        $dir = $this->makeOutputDir();
        $candidates = [];
        foreach (['/now/', '/now/global/'] as $path) {
            $this->writePage($dir, $path, 'now '.$path, 'd');
            $candidates[] = ['path' => $path, 'date' => '2026-12-05T03:00:00+09:00', 'kind' => 'now', 'note' => ''];
        }
        for ($i = 1; $i <= 30; $i++) {
            $path = '/movies/jp-tmdb-'.$i.'/';
            $this->writePage($dir, $path, '作品'.$i, 'd');
            $candidates[] = ['path' => $path, 'date' => sprintf('2026-11-%02dT00:00:00+09:00', $i), 'kind' => 'movie', 'note' => ''];
        }
        for ($i = 1; $i <= 15; $i++) {
            $path = '/series/s'.$i.'/';
            $this->writePage($dir, $path, 'シリーズ'.$i, 'd');
            $candidates[] = ['path' => $path, 'date' => sprintf('2026-10-%02dT00:00:00+09:00', $i), 'kind' => $i <= 2 ? 'series-now' : 'series', 'note' => ''];
        }

        $this->invoke('exportFeed', $dir, $candidates);
        $feed = $this->parseFeed(file_get_contents($dir.'/feed.xml'));
        $links = array_map(fn ($item) => (string) $item->link, iterator_to_array($feed->channel->item, false));

        $this->assertCount(20, $links);
        $this->assertCount(20, array_unique($links));
        $this->assertCount(12, array_filter($links, fn ($link) => str_contains($link, '/movies/')));
        $this->assertCount(6, array_filter($links, fn ($link) => str_contains($link, '/series/')));
        // 最近更新された作品が優先される
        $this->assertContains('https://mubiran.com/movies/jp-tmdb-30/', $links);
        $this->assertNotContains('https://mubiran.com/movies/jp-tmdb-18/', $links);
        // 公開中作品を含むシリーズが先に入る
        $this->assertContains('https://mubiran.com/series/s1/', $links);
        $this->assertContains('https://mubiran.com/series/s2/', $links);
        $this->assertContains('https://mubiran.com/series/s15/', $links);
        $this->assertNotContains('https://mubiran.com/series/s3/', $links);
    }

    public function test_feed_candidates_cover_now_pages_now_playing_movies_and_indexable_series(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05T12:00:00+09:00'));
        $japanInsights = [
            'board' => [
                ['key' => 'jp-tmdb-1', 'slug' => 'jp-tmdb-1', 'deltaLabel' => '+3.4億円'],
                ['key' => 'jp-board-only', 'slug' => 'jp-board-only', 'lastIncreaseAt' => '2026-11-28T00:00:00+09:00'],
            ],
            'today' => [],
            'milestones' => [['key' => 'jp-tmdb-1', 'label' => '100億円突破', 'reachedAt' => '2026-12-01T09:00:00+09:00']],
        ];
        $globalInsights = ['board' => [['key' => 'tmdb-9', 'slug' => 'tmdb-9']], 'today' => [], 'milestones' => []];
        $moviesById = [
            'jp-tmdb-1' => ['id' => 'jp-tmdb-1', 'pageHistory' => ['grossIncreasedAt' => '2026-12-01T09:00:00+09:00']],
            'tmdb-9' => ['id' => 'tmdb-9', 'updatedAt' => '2026-12-02T03:00:00+09:00'],
        ];
        $catalog = ['region' => 'japan', 'series' => [
            ['slug' => 'a', 'path' => '/series/a/', 'indexable' => true, 'films' => [
                ['id' => 'jp-tmdb-1', 'releaseDate' => '2026-10-01', 'pageHistory' => ['grossIncreasedAt' => '2026-12-01T09:00:00+09:00']],
            ]],
            ['slug' => 'b', 'path' => '/series/b/', 'indexable' => false, 'films' => [['id' => 'x', 'releaseDate' => '2020-01-01']]],
            // updatedAt（DB の取得日時。毎回のビルドで新しくなる）ではなく、記録上で数値が変わった日を使う。
            ['slug' => 'c', 'path' => '/series/c/', 'indexable' => true, 'films' => [
                ['id' => 'y', 'releaseDate' => '2020-01-01', 'updatedAt' => '2026-12-05T03:00:00+09:00', 'pageHistory' => ['grossIncreasedAt' => null, 'dataChangedAt' => '2026-11-01T00:00:00+09:00']],
            ]],
        ]];

        $candidates = $this->invoke(
            'feedCandidates',
            $globalInsights,
            $japanInsights,
            $moviesById,
            [$catalog],
            '2026-12-01T09:00:00+09:00',
            '2026-12-02T03:00:00+09:00',
        );
        $byPath = [];
        foreach ($candidates as $candidate) {
            $byPath[$candidate['path']] = $candidate;
        }

        $this->assertSame(['/now/', '/now/global/', '/movies/jp-tmdb-1/', '/movies/jp-board-only/', '/movies/tmdb-9/', '/series/a/', '/series/c/'], array_keys($byPath));
        $this->assertSame('前回発表から+3.4億円。100億円突破。', $byPath['/movies/jp-tmdb-1/']['note']);
        $this->assertSame('2026-12-01T09:00:00+09:00', $byPath['/movies/jp-tmdb-1/']['date']);
        $this->assertSame('2026-11-28T00:00:00+09:00', $byPath['/movies/jp-board-only/']['date']);
        $this->assertSame('2026-12-02T03:00:00+09:00', $byPath['/movies/tmdb-9/']['date']);
        $this->assertSame('series-now', $byPath['/series/a/']['kind']);
        $this->assertSame('series', $byPath['/series/c/']['kind']);
        $this->assertSame('2026-11-01T00:00:00+09:00', $byPath['/series/c/']['date']);
    }

    public function test_unchanged_world_series_keep_their_old_date_instead_of_the_build_time(): void
    {
        // ビルド時点。DB の updatedAt（last_updated）は取得のたびにこの時刻へ更新される。
        $build = '2026-12-19T12:24:35+09:00';
        Carbon::setTestNow(Carbon::parse($build));
        $old = fn (string $id, ?string $changedAt) => [
            'id' => $id,
            'releaseDate' => '2012-10-26',
            'updatedAt' => $build,
            'pageHistory' => ['grossIncreasedAt' => null, 'dataChangedAt' => $changedAt],
        ];
        $world = ['region' => 'global', 'indexPath' => '/series/global/', 'retrievedAt' => null, 'series' => [
            ['slug' => '007', 'path' => '/series/global/007-シリーズ/', 'indexable' => true, 'films' => [
                $old('tmdb-37724', '2026-08-15T03:40:40+09:00'),
                $old('tmdb-206647', '2026-08-15T03:40:40+09:00'),
            ]],
            ['slug' => 'avengers', 'path' => '/series/global/アベンジャーズ-シリーズ/', 'indexable' => true, 'films' => [
                $old('tmdb-299534', '2026-09-02T03:40:40+09:00'),
            ]],
            // 本当に数値が増えたシリーズ
            ['slug' => 'zootopia', 'path' => '/series/global/zootopia/', 'indexable' => true, 'films' => [
                $old('tmdb-269149', '2026-08-15T03:40:40+09:00'),
                ['id' => 'tmdb-1084242', 'releaseDate' => '2025-11-26', 'updatedAt' => $build, 'pageHistory' => ['grossIncreasedAt' => '2026-12-18T21:00:00+09:00']],
            ]],
            // ランキング外の作品だけで記録が無いシリーズは、他のシリーズの日付を借りない
            ['slug' => 'extras', 'path' => '/series/global/extras/', 'indexable' => true, 'films' => [
                ['id' => 'tmdb-1', 'releaseDate' => '1990-01-01', 'updatedAt' => $build],
            ]],
        ]];
        $brands = ['region' => 'global', 'kind' => 'brand', 'indexPath' => '/series/global/brand/', 'retrievedAt' => null, 'series' => [
            ['slug' => 'mcu', 'path' => '/series/global/brand/mcu/', 'indexable' => true, 'films' => [
                $old('tmdb-299534', '2026-09-02T03:40:40+09:00'),
            ]],
        ]];

        $candidates = $this->invoke('feedCandidates', [], [], [], [$world, $brands], null, null);
        $dates = [];
        foreach ($candidates as $candidate) {
            $dates[$candidate['path']] = $candidate['date'];
        }

        $this->assertSame('2026-08-15T03:40:40+09:00', $dates['/series/global/007-シリーズ/']);
        $this->assertSame('2026-09-02T03:40:40+09:00', $dates['/series/global/アベンジャーズ-シリーズ/']);
        $this->assertSame('2026-09-02T03:40:40+09:00', $dates['/series/global/brand/mcu/']);
        $this->assertSame('2026-12-18T21:00:00+09:00', $dates['/series/global/zootopia/']);
        $this->assertNull($dates['/series/global/extras/']);
        $this->assertNotContains(Carbon::parse($build)->toAtomString(), $dates);

        // 書き出した feed では、本当に増えたシリーズが先頭に来る
        $dir = $this->makeOutputDir();
        foreach (array_keys($dates) as $path) {
            $this->writePage($dir, $path, $path.' | MUBIRAN', '説明');
        }
        $this->invoke('exportFeed', $dir, $candidates);
        $feed = $this->parseFeed((string) file_get_contents($dir.'/feed.xml'));
        $this->assertSame('https://mubiran.com/series/global/zootopia/', (string) $feed->channel->item[0]->link);
        $this->assertSame('Fri, 18 Dec 2026 21:00:00 +0900', (string) $feed->channel->item[0]->pubDate);
        $pubDates = [];
        foreach ($feed->channel->item as $item) {
            $pubDates[] = (string) $item->pubDate;
        }
        $this->assertNotContains('Sat, 19 Dec 2026 12:24:35 +0900', $pubDates);
        $this->assertCount(4, $pubDates, '日付の無いシリーズは載せない');
    }

    public function test_observed_data_changed_at_is_the_last_value_change_or_the_first_record(): void
    {
        $row = fn (string $at, int $amount, bool $correction = false) => array_filter([
            'observedAt' => $at,
            'boxOffice' => $amount,
            'correction' => $correction ?: null,
        ], fn ($value) => $value !== null);

        // 一度も変わっていない → 最初の記録日（取得のたびに新しくならない）
        $this->assertSame('2026-08-15T03:40:40+09:00', $this->invoke('observedDataChangedAt', [
            $row('2026-09-01T03:00:00+09:00', 100),
            $row('2026-08-15T03:40:40+09:00', 100),
            $row('2026-12-19T03:00:00+09:00', 100),
        ]));
        // 値が変わった最後の日（下方修正も数値の変更として扱う）
        $this->assertSame('2026-10-01T03:00:00+09:00', $this->invoke('observedDataChangedAt', [
            $row('2026-08-15T03:40:40+09:00', 100),
            $row('2026-09-01T03:00:00+09:00', 120),
            $row('2026-10-01T03:00:00+09:00', 110, true),
            $row('2026-12-19T03:00:00+09:00', 110),
        ]));
        $this->assertNull($this->invoke('observedDataChangedAt', []));
    }

    /**
     * @return array<string, mixed>
     */
    private function nowPayload(?string $updatedAt): array
    {
        return [
            'board' => [[
                'key' => 'jp-tmdb-1',
                'slug' => 'jp-tmdb-1',
                'title' => '公開中作品',
                'delta' => 340_000_000,
                'deltaLabel' => '+3.4億円',
                'revenueLabel' => '184.9億円',
                'boxOffice' => 18_490_000_000,
            ]],
            'today' => [],
            'milestones' => [],
            'disclaimer' => '日本の興行収入は配給会社の発表ベースです。',
            'updatedAt' => $updatedAt,
        ];
    }

    private function parseFeed(string $xml): \SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $feed = simplexml_load_string($xml);
        libxml_use_internal_errors($previous);
        $this->assertInstanceOf(\SimpleXMLElement::class, $feed, 'feed.xml must be well-formed XML');
        $this->assertSame('rss', $feed->getName());
        $this->assertSame('2.0', (string) $feed['version']);
        $this->assertNotSame('', (string) $feed->channel->title);
        $this->assertSame('https://mubiran.com/now/', (string) $feed->channel->link);
        $this->assertNotSame('', (string) $feed->channel->description);

        return $feed;
    }

    private function writePage(
        string $dir,
        string $path,
        string $title,
        string $description,
        string $robots = 'index, follow',
        ?string $canonical = null,
    ): void {
        // 書き出し側と同じく、canonical はパーセントエンコード表記。
        $canonical ??= 'https://mubiran.com'.implode('/', array_map('rawurlencode', explode('/', $path)));
        mkdir($dir.$path, 0777, true);
        file_put_contents($dir.$path.'index.html', <<<HTML
<!doctype html>
<html lang="ja"><head>
    <meta name="description" content="{$description}">
    <meta name="robots" content="{$robots}">
    <link rel="canonical" href="{$canonical}">
    <title>{$title}</title>
</head><body></body></html>
HTML);
    }

    private function makeOutputDir(): string
    {
        $this->dir = sys_get_temp_dir().'/mubiran-feed-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);

        return $this->dir;
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private function metaContent(string $html, string $attribute): string
    {
        $this->assertSame(1, preg_match('/<meta '.preg_quote($attribute, '/').' content="([^"]*)">/u', $html, $matches));

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        $reflection = new ReflectionMethod(ExportStaticSite::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($this->app->make(ExportStaticSite::class), ...$arguments);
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
}
