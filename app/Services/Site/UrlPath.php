<?php

namespace App\Services\Site;

/**
 * URL のパスを sitemap・canonical と同じパーセントエンコード表記にそろえる。
 */
class UrlPath
{
    /**
     * パス部分の日本語などをパーセントエンコードする。ホスト・クエリ・フラグメントは変えない。
     * すでに %XX になっている所はそのまま（二重エンコードしない）。
     */
    public static function encode(string $url): string
    {
        if (! preg_match('#^([A-Za-z][A-Za-z0-9+.\-]*://[^/?\#]*)?([^?\#]*)(.*)$#s', $url, $m)) {
            return $url;
        }
        $path = (string) preg_replace_callback(
            "/%(?![0-9A-Fa-f]{2})|[^A-Za-z0-9\\-._~!$&'()*+,;=:@\\/%]/",
            fn (array $match): string => rawurlencode($match[0]),
            $m[2],
        );

        return $m[1].$path.$m[3];
    }

    /**
     * HTML 内のサイト内リンク（href="/..."）のうち、日本語などを含むものをエンコードする。
     * 見た目（リンク文言）は変えない。外部リンクと「//」始まり、<script> の中（JSON・JS の文字列）は触らない。
     */
    public static function encodeInternalHrefs(string $html): string
    {
        $result = preg_replace_callback(
            '/(<script\b.*?<\/script\s*>)|(?<![\w-])href\s*=\s*(["\'])(\/(?!\/)[^"\']*)\2/is',
            function (array $match): string {
                if (($match[1] ?? '') !== '') {
                    return $match[0];
                }
                $raw = $match[3];
                if (! preg_match('/[^\x00-\x7F]/', $raw)) {
                    return $match[0];
                }
                // 属性値は &amp; や &#039; を含むので、デコードしてからエンコードし、同じ規則で戻す。
                $decoded = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $encoded = htmlspecialchars(self::encode($decoded), ENT_QUOTES, 'UTF-8');

                return 'href='.$match[2].$encoded.$match[2];
            },
            $html,
        );

        // 大きな <script> で正規表現が上限に達したときは、ページを壊さないよう元のまま返す。
        return is_string($result) ? $result : $html;
    }

    /**
     * 書き出し先の全 HTML のサイト内リンクをエンコードする。書き換えたファイル数を返す。
     */
    public static function encodeInternalHrefsInDirectory(string $dir): int
    {
        if (! is_dir($dir)) {
            return 0;
        }
        $changed = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile() || strtolower($file->getExtension()) !== 'html') {
                continue;
            }
            $path = $file->getPathname();
            $html = (string) file_get_contents($path);
            $encoded = self::encodeInternalHrefs($html);
            if ($encoded !== $html) {
                file_put_contents($path, $encoded);
                $changed++;
            }
        }

        return $changed;
    }
}
