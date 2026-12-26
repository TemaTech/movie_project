<?php

namespace App\Services\Site;

use GdImage;

/**
 * 作品ページを SNS で共有したときに出る横長の画像（1200×630 の JPEG）。
 * ポスター・作品名・順位・累計を1枚にまとめる。縦長のポスターをそのまま渡すと上下が切れるため。
 * ポスターや GD が無い、フォントに無い文字があるなど、作れないときは false を返す（呼び出し側はポスターのまま出す）。
 */
class ShareImage
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    private const MARGIN = 48;

    private const POSTER_W = 356;

    private const POSTER_H = 534;

    /** 文字の左端。ポスターの右に余白を置く。 */
    private const TEXT_X = 456;

    private const TEXT_W = self::WIDTH - self::TEXT_X - self::MARGIN;

    /** 行頭に置かない文字。 */
    private const NO_LINE_START = '、。，．・：；！？!?,.:;)）]」』】〉》〜～ーァィゥェォッャュョぁぃぅぇぉっゃゅょ／/…';

    private string $textFont;

    private string $numberFont;

    /** @var array<string, bool> */
    private array $glyphs = [];

    private ?string $missing = null;

    public function __construct(?string $fontDir = null)
    {
        $fontDir ??= resource_path('fonts');
        $this->textFont = $fontDir.'/NotoSansJP-Bold.otf';
        $this->numberFont = $fontDir.'/Oswald-Bold.ttf';
    }

    /**
     * @param  string  $rank  例「世界ランキング 第30位」。圏外なら空
     * @param  string  $revenue  例「12.53億ドル」
     * @param  string  $note  例「2026年12月25日時点」。無ければ空
     */
    public function write(string $posterPath, string $title, string $rank, string $revenue, string $note, string $outputPath): bool
    {
        if (! function_exists('imagettftext') || ! is_file($this->textFont) || ! is_file($this->numberFont)
            || preg_match('/^([\d.,]*[1-9][\d.,]*)(\D+)$/u', $revenue, $amount) !== 1
            || $title === '' || ! $this->canDraw($title.$rank.$amount[2].$note)
            || ! is_file($posterPath)) {
            return false;
        }

        $poster = @imagecreatefromstring((string) file_get_contents($posterPath));
        if ($poster === false) {
            return false;
        }

        $image = $this->backdrop($poster);
        $top = self::MARGIN;
        imagecopyresampled(
            $image, $poster, self::MARGIN, $top, 0, 0,
            self::POSTER_W, self::POSTER_H, imagesx($poster), imagesy($poster),
        );

        $white = imagecolorallocate($image, 255, 255, 255);
        $gray = imagecolorallocate($image, 200, 200, 205);
        $gold = imagecolorallocate($image, 255, 215, 0);

        [$lines, $size] = $this->titleLines($title);
        $lineHeight = (int) round($size * 1.38);
        $rankHeight = $rank === '' ? 0 : 64;
        // 作品名・順位・累計のまとまりを、下の1行を除いた高さの中央に置く
        $y = $top + (int) round((self::POSTER_H - 60 - count($lines) * $lineHeight - $rankHeight - 170) / 2);
        foreach ($lines as $line) {
            $this->text($image, $this->textFont, $size, self::TEXT_X, $y + $size, $white, $line);
            $y += $lineHeight;
        }
        if ($rank !== '') {
            $this->text($image, $this->textFont, 32, self::TEXT_X, $y + 50, $gray, $rank);
            $y += $rankHeight;
        }

        $numberSize = 150;
        while ($numberSize > 60 && $this->amountWidth($amount[1], $amount[2], $numberSize) > self::TEXT_W) {
            $numberSize -= 2;
        }
        $baseline = $y + 160;
        $x = self::TEXT_X + $this->text($image, $this->numberFont, $numberSize, self::TEXT_X, $baseline, $gold, $amount[1]) + 8;
        $this->text($image, $this->textFont, (int) round($numberSize * 0.62), $x, $baseline, $gold, $amount[2]);

        $bottom = $top + self::POSTER_H - 4;
        $site = 'MUBIRAN';
        $this->text($image, $this->numberFont, 36, self::WIDTH - self::MARGIN - $this->width($this->numberFont, 36, $site), $bottom, $gold, $site);
        if ($note !== '') {
            $this->text($image, $this->textFont, 24, self::TEXT_X, $bottom, $gray, $note);
        }

        if (! is_dir(dirname($outputPath))) {
            mkdir(dirname($outputPath), 0755, true);
        }

        return imagejpeg($image, $outputPath, 84);
    }

    /**
     * ポスターをぼかして暗くした背景。小さく縮めてぼかしてから引き伸ばすと、速くて滑らかになる。
     */
    private function backdrop(GdImage $poster): GdImage
    {
        $width = imagesx($poster);
        $height = min(imagesy($poster), (int) round($width * self::HEIGHT / self::WIDTH));
        $small = imagecreatetruecolor(60, 32);
        imagecopyresampled($small, $poster, 0, 0, 0, (int) ((imagesy($poster) - $height) / 3), 60, 32, $width, $height);
        for ($i = 0; $i < 12; $i++) {
            imagefilter($small, IMG_FILTER_GAUSSIAN_BLUR);
        }
        // 一度に伸ばすと升目が見えるので、途中の大きさでもう一度ぼかす
        $middle = imagescale($small, 300, 158, IMG_BILINEAR_FIXED);
        for ($i = 0; $i < 6; $i++) {
            imagefilter($middle, IMG_FILTER_GAUSSIAN_BLUR);
        }
        $image = imagescale($middle, self::WIDTH, self::HEIGHT, IMG_BILINEAR_FIXED);
        imagefilledrectangle($image, 0, 0, self::WIDTH, self::HEIGHT, imagecolorallocatealpha($image, 8, 8, 10, 38));

        return $image;
    }

    /**
     * 作品名を最大3行に収める。入らないときは文字を小さくし、それでも長ければ末尾を「…」にする。
     *
     * @return array{0: list<string>, 1: int}
     */
    private function titleLines(string $title): array
    {
        foreach ([52, 46, 40, 36] as $size) {
            $lines = $this->wrap($title, $size);
            // 最後の行に1〜2文字だけ残るときも、小さくして詰める
            $orphan = count($lines) > 1 && mb_strlen($lines[array_key_last($lines)]) <= 2 && $size > 36;
            if (! $orphan && count($lines) <= ($size >= 46 ? 2 : 3)) {
                return [$lines, $size];
            }
        }

        $lines = array_slice($lines, 0, 3);
        while ($this->width($this->textFont, $size, $lines[2].'…') > self::TEXT_W) {
            $lines[2] = mb_substr($lines[2], 0, -1);
        }
        $lines[2] .= '…';

        return [$lines, $size];
    }

    /**
     * カタカナと英数字の語は途中で切らずに折り返す。
     *
     * @return list<string>
     */
    private function wrap(string $title, int $size): array
    {
        preg_match_all('/[ァ-ヺー]+|[\p{Latin}\p{Nd}\'’&+-]+|./u', $title, $matches);
        $words = [];
        foreach ($matches[0] as $word) {
            if ($words !== [] && mb_strpos(self::NO_LINE_START, mb_substr($word, 0, 1)) !== false && mb_strlen($word) === 1
                || $words !== [] && preg_match('/[「『（(【]$/u', $words[array_key_last($words)]) === 1) {
                $words[array_key_last($words)] .= $word;
            } else {
                $words[] = $word;
            }
        }

        $lines = [''];
        foreach ($words as $word) {
            $last = array_key_last($lines);
            if ($lines[$last] === '' || $this->width($this->textFont, $size, $lines[$last].$word) <= self::TEXT_W) {
                $lines[$last] .= $word;
            } else {
                $lines[$last] = rtrim($lines[$last]);
                $lines[] = ltrim($word);
            }
            // 1語だけで行からはみ出すときは、文字で切る
            $last = array_key_last($lines);
            while ($this->width($this->textFont, $size, $lines[$last]) > self::TEXT_W && mb_strlen($lines[$last]) > 1) {
                $head = $lines[$last];
                while ($this->width($this->textFont, $size, $head) > self::TEXT_W && mb_strlen($head) > 1) {
                    $head = mb_substr($head, 0, -1);
                }
                $lines[] = mb_substr($lines[$last], mb_strlen($head));
                $lines[$last] = $head;
                $last++;
            }
        }

        return array_values(array_filter($lines, fn (string $line): bool => $line !== ''));
    }

    private function amountWidth(string $number, string $unit, int $size): int
    {
        return $this->width($this->numberFont, $size, $number) + 8 + $this->width($this->textFont, (int) round($size * 0.62), $unit);
    }

    /**
     * 文字を描き、進んだ幅を返す。GD の大きさはポイントなので px から直す。
     */
    private function text(GdImage $image, string $font, int $px, int $x, int $baseline, int $color, string $text): int
    {
        imagettftext($image, $px * 0.75, 0, $x, $baseline, $color, $font, $text);

        return $this->width($font, $px, $text);
    }

    private function width(string $font, int $px, string $text): int
    {
        $box = imagettfbbox($px * 0.75, 0, $font, $text);

        return $box === false ? 0 : $box[2] - min(0, $box[0]);
    }

    /**
     * フォントに無い文字は四角で描かれてしまうので、「無い文字」の形と比べて確かめる。
     */
    private function canDraw(string $text): bool
    {
        foreach (array_unique(mb_str_split($text)) as $char) {
            $this->glyphs[$char] ??= trim($char) === '' || $this->glyphBitmap($char) !== $this->missingGlyph();
            if (! $this->glyphs[$char]) {
                return false;
            }
        }

        return true;
    }

    private function missingGlyph(): string
    {
        return $this->missing ??= $this->glyphBitmap("\u{E000}");
    }

    private function glyphBitmap(string $char): string
    {
        $image = imagecreate(40, 40);
        imagecolorallocate($image, 0, 0, 0);
        $white = imagecolorallocate($image, 255, 255, 255);
        imagettftext($image, 20, 0, 4, 30, $white, $this->textFont, $char);
        ob_start();
        imagepng($image, null, 0);

        return (string) ob_get_clean();
    }
}
