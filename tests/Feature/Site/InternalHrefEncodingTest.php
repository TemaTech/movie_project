<?php

namespace Tests\Feature\Site;

use App\Services\Site\InternalLinkChecker;
use App\Services\Site\UrlPath;
use Tests\TestCase;

class InternalHrefEncodingTest extends TestCase
{
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null && is_dir($this->dir)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    public function test_japanese_internal_hrefs_are_percent_encoded_like_the_sitemap_and_link_text_stays(): void
    {
        $conan = rawurlencode('名探偵コナン');
        $html = '<a href="/series/名探偵コナン/">名探偵コナン</a>'
            .'<a href=\'/series/global/アベンジャーズ-シリーズ/#top\'>アベンジャーズ シリーズ</a>'
            .'<a href="/series/ドラえもん/?page=2&amp;sort=rank">ドラえもん</a>';

        $this->assertSame(
            '<a href="/series/'.$conan.'/">名探偵コナン</a>'
            .'<a href=\'/series/global/'.rawurlencode('アベンジャーズ').'-'.rawurlencode('シリーズ').'/#top\'>アベンジャーズ シリーズ</a>'
            .'<a href="/series/'.rawurlencode('ドラえもん').'/?page=2&amp;sort=rank">ドラえもん</a>',
            UrlPath::encodeInternalHrefs($html),
        );
    }

    public function test_ascii_external_and_already_encoded_hrefs_are_left_alone(): void
    {
        $encoded = '/series/'.rawurlencode('名探偵コナン').'/';
        $html = '<a href="/movies/tmdb-1/">作品</a>'
            .'<a href="/series/global/Lilo-&amp;-Stitch-Live-Action-Collection/">Lilo</a>'
            .'<a href="https://ja.wikipedia.org/wiki/日本">外部</a>'
            .'<a href="//cdn.example/日本/">cdn</a>'
            .'<a href="'.$encoded.'">済み</a>'
            .'<link rel="canonical" href="https://mubiran.com'.$encoded.'">';

        $this->assertSame($html, UrlPath::encodeInternalHrefs($html));
        // 二度かけても変わらない（二重エンコードしない）
        $once = UrlPath::encodeInternalHrefs('<a href="/series/名探偵コナン/">x</a>');
        $this->assertSame($once, UrlPath::encodeInternalHrefs($once));
        $this->assertStringNotContainsString('%25', $once);
    }

    public function test_scripts_and_data_attributes_are_left_alone(): void
    {
        $html = '<script type="application/ld+json">{"x":"<a href=\\"/series/日本&x/\\">"}</script>'
            .'<script>const t = \'<a href="/series/ドラえもん/">\';</script>'
            .'<span data-href="/series/ドラえもん/">x</span>'
            .'<a href="/series/ドラえもん/">ドラえもん</a>';

        $out = UrlPath::encodeInternalHrefs($html);
        $this->assertStringContainsString('{"x":"<a href=\\"/series/日本&x/\\">"}</script>', $out);
        $this->assertStringContainsString('const t = \'<a href="/series/ドラえもん/">\';', $out);
        $this->assertStringContainsString('data-href="/series/ドラえもん/"', $out);
        $this->assertStringEndsWith('<a href="/series/'.rawurlencode('ドラえもん').'/">ドラえもん</a>', $out);
    }

    public function test_a_failing_regex_never_empties_the_page(): void
    {
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '10');
        try {
            $html = '<script>'.str_repeat('x', 5000).'</script><a href="/series/ドラえもん/">x</a>';
            $this->assertSame($html, UrlPath::encodeInternalHrefs($html));
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }
    }

    public function test_entities_in_japanese_hrefs_are_decoded_before_encoding_and_escaped_again(): void
    {
        // h() は「'」を &#039; にする。「#」をフラグメントと取り違えない。
        $this->assertSame(
            '<a href="/series/global/'.rawurlencode('ナタ').'&#039;s/">x</a>',
            UrlPath::encodeInternalHrefs('<a href="/series/global/ナタ&#039;s/">x</a>'),
        );
    }

    public function test_directory_rewrite_keeps_links_resolvable_by_the_link_checker(): void
    {
        $this->dir = sys_get_temp_dir().'/mubiran-href-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/series/名探偵コナン', 0777, true);
        file_put_contents($this->dir.'/index.html', '<a href="/series/名探偵コナン/">名探偵コナン</a><a href="/">home</a>');
        file_put_contents($this->dir.'/series/名探偵コナン/index.html', '<a href="/">home</a>');
        file_put_contents($this->dir.'/feed.xml', '<link>https://mubiran.com/series/名探偵コナン/</link>');

        $this->assertSame(1, UrlPath::encodeInternalHrefsInDirectory($this->dir));

        $index = (string) file_get_contents($this->dir.'/index.html');
        $this->assertStringContainsString('href="/series/'.rawurlencode('名探偵コナン').'/">名探偵コナン</a>', $index);
        $this->assertStringNotContainsString('href="/series/名探偵コナン/"', $index);
        // HTML 以外は触らない
        $this->assertStringContainsString('名探偵コナン', (string) file_get_contents($this->dir.'/feed.xml'));

        $result = InternalLinkChecker::scan($this->dir);
        $this->assertSame([], $result['missing']);
    }
}
