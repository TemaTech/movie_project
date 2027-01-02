<?php

namespace Tests\Feature\BoxOffice;

use App\Console\Commands\ExportStaticSite;
use ReflectionMethod;
use Tests\TestCase;

class RankingNowLinkTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://mubiran.com']);
        $dir = public_path('build');
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        if (! is_file($dir.'/manifest.json')) {
            file_put_contents($dir.'/manifest.json', json_encode([
                'resources/js/static-site.js' => ['file' => 'assets/static-site-test.js', 'css' => ['assets/static-site-test.css']],
            ]));
        }
    }

    public function test_rankings_link_statically_to_the_now_page_of_the_same_region(): void
    {
        $movies = [['id' => 'tmdb-1', 'slug' => 'tmdb-1', 'rank' => 1, 'title' => '作品1', 'revenue' => '1億円']];
        $command = $this->app->make(ExportStaticSite::class);
        $index = new ReflectionMethod(ExportStaticSite::class, 'indexHtml');
        $index->setAccessible(true);

        $top = $index->invoke($command, '/', $movies, null);
        $japan = $index->invoke($command, '/japan/', $movies, null);

        // 歴代ランキングと公開中・シリーズの切り替えの行に、同じ地域の公開中ページを並べる
        $this->assertStringContainsString(
            '<p class="ranking-static-switch"><a href="/japan/">日本の歴代映画興行収入ランキング</a> · <a href="/now/global/">公開中の興行収入</a> · <a href="/series/">シリーズ興行収入</a></p>',
            $top,
        );
        $this->assertStringContainsString(
            '<p class="ranking-static-switch"><a href="/japan/hoga/">邦画ランキング</a> · <a href="/japan/yoga/">洋画ランキング</a> · <a href="/">世界の歴代映画興行収入ランキング</a> · <a href="/now/">公開中の興行収入</a> · <a href="/series/">シリーズ興行収入</a></p>',
            $japan,
        );
        // 邦画・洋画のページからは、日本ランキングともう一方へ戻れる
        $this->assertStringContainsString(
            '<p class="ranking-static-switch"><a href="/japan/">日本の歴代映画興行収入ランキング</a> · <a href="/japan/yoga/">洋画ランキング</a> · <a href="/">世界の歴代映画興行収入ランキング</a> · <a href="/now/">公開中の興行収入</a> · <a href="/series/">シリーズ興行収入</a></p>',
            $index->invoke($command, '/japan/hoga/', $movies, null),
        );
    }
}
