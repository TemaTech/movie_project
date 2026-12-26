<?php

namespace Tests\Feature\Site;

use App\Console\Commands\ExportStaticSite;
use App\Services\Site\ShareImage;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class ShareImageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/mubiran-share-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir.'/storage/posters');
        $poster = imagecreatetruecolor(342, 513);
        imagefilledrectangle($poster, 0, 0, 342, 513, imagecolorallocate($poster, 40, 90, 160));
        imagejpeg($poster, $this->dir.'/storage/posters/tmdb-1.jpg');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function page(array $movie): string
    {
        config(['app.url' => 'https://mubiran.com']);

        return (new ReflectionMethod(ExportStaticSite::class, 'moviePageHtml'))->invoke(
            $this->app->make(ExportStaticSite::class),
            $movie + [
                'id' => 'tmdb-1',
                'title' => 'アベンジャーズ／ドゥームズデイ',
                'revenue' => '12.53億ドル',
                'rank' => 30,
                'updatedAt' => '2026-12-25T03:00:00+09:00',
                'posterUrl' => '/storage/posters/tmdb-1.jpg',
                'genres' => [],
            ],
            false,
            $this->dir,
        );
    }

    public function test_movie_page_uses_a_wide_share_image(): void
    {
        $html = $this->page([]);

        $file = $this->dir.'/share/tmdb-1.jpg';
        $this->assertFileExists($file);
        $this->assertSame([1200, 630, IMAGETYPE_JPEG], array_slice(getimagesize($file), 0, 3));
        $url = 'https://mubiran.com/share/tmdb-1.jpg?v='.substr(md5_file($file), 0, 8);
        $this->assertStringContainsString('<meta property="og:image" content="'.$url.'">', $html);
        $this->assertStringContainsString('<meta property="og:image:width" content="1200">', $html);
        $this->assertStringContainsString('<meta property="og:image:height" content="630">', $html);
        $this->assertStringContainsString('<meta name="twitter:image" content="'.$url.'">', $html);
        // 検索エンジン向けの作品画像は、今までどおりポスター
        $this->assertStringContainsString('"image":"https://mubiran.com/storage/posters/tmdb-1.jpg"', $html);
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    #[DataProvider('undrawable')]
    public function test_falls_back_to_the_poster_when_the_image_cannot_be_drawn(array $movie, string $expected): void
    {
        $html = $this->page($movie);

        $this->assertStringContainsString('<meta property="og:image" content="'.$expected.'">', $html);
        $this->assertStringNotContainsString('og:image:width', $html);
        $this->assertFileDoesNotExist($this->dir.'/share/tmdb-1.jpg');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function undrawable(): array
    {
        $poster = 'https://mubiran.com/storage/posters/tmdb-1.jpg';

        return [
            'フォントに無い字' => [['title' => '唐探番外·王者归来'], $poster],
            '興収が不明' => [['revenue' => '不明'], $poster],
            'ポスターのファイルが無い' => [['posterUrl' => '/storage/posters/none.jpg'], 'https://mubiran.com/storage/posters/none.jpg'],
            'ポスターが無い作品' => [['posterUrl' => ''], 'https://mubiran.com/images/android-chrome-512x512.png'],
        ];
    }

    public function test_long_titles_are_wrapped_inside_three_lines(): void
    {
        $lines = fn (string $title): array => (new ReflectionMethod(ShareImage::class, 'titleLines'))->invoke(new ShareImage, $title);

        $this->assertSame(['アベンジャーズ／', 'ドゥームズデイ'], $lines('アベンジャーズ／ドゥームズデイ')[0]);
        // 最後の行に1文字だけ残さない
        $this->assertSame(['映画ちいかわ 人魚の島のひみつ'], $lines('映画ちいかわ 人魚の島のひみつ')[0]);
        [$long] = $lines(str_repeat('とても長い題名の作品', 12));
        $this->assertCount(3, $long);
        $this->assertStringEndsWith('…', $long[2]);
    }
}
