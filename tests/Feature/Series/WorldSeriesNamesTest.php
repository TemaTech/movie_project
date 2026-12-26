<?php

namespace Tests\Feature\Series;

use App\Console\Commands\ExportStaticSite;
use App\Services\Series\BrandCatalog;
use App\Services\Series\PopularSeriesLinks;
use App\Services\Series\SeriesCatalog;
use App\Services\Series\WorldSeriesNames;
use ReflectionMethod;
use Tests\TestCase;

class WorldSeriesNamesTest extends TestCase
{
    public function test_english_and_chinese_collection_names_get_japanese_display_names_but_keep_their_urls(): void
    {
        $catalog = SeriesCatalog::world([
            $this->film('tmdb-402431', 'ウィキッド ふたりの魔女', 764_205_567, 132, 968080, 'Wicked Collection'),
            $this->film('tmdb-967941', 'ウィキッド 永遠の約束', 540_000_000, 180, 968080, 'Wicked Collection'),
            $this->film('tmdb-502356', 'ザ・スーパーマリオブラザーズ・ムービー', 1_360_000_000, 40, 1434561, 'The Super Mario Collection'),
            $this->film('tmdb-1', 'ザ・スーパーマリオギャラクシー・ムービー', 900_000_000, 90, 1434561, 'The Super Mario Collection'),
            $this->film('tmdb-615656', 'ナタ～魔童降臨～', 742_000_000, 140, 1449595, '哪吒（系列）'),
            $this->film('tmdb-980477', 'ナタ 魔童の大暴れ', 2_200_000_000, 8, 1449595, '哪吒（系列）'),
            // 対応表に無いものは TMDB の名前のまま
            $this->film('tmdb-671', 'ハリー・ポッターと賢者の石', 974_755_371, 60, 1241, 'ハリー・ポッター シリーズ'),
            $this->film('tmdb-672', 'ハリー・ポッターと秘密の部屋', 879_000_000, 70, 1241, 'ハリー・ポッター シリーズ'),
        ]);
        $bySlug = array_column($catalog['series'], null, 'slug');

        $this->assertSame('ウィキッド シリーズ', $bySlug['wicked-collection']['name']);
        $this->assertSame('/series/global/wicked-collection/', $bySlug['wicked-collection']['path']);
        $this->assertSame('スーパーマリオ シリーズ', $bySlug['the-super-mario-collection']['name']);
        $this->assertSame('/series/global/the-super-mario-collection/', $bySlug['the-super-mario-collection']['path']);
        $this->assertSame('ナタ シリーズ', $bySlug['哪吒系列']['name']);
        $this->assertSame('/series/global/哪吒系列/', $bySlug['哪吒系列']['path']);
        $this->assertSame('ハリー・ポッター シリーズ', $bySlug['ハリーポッター-シリーズ']['name']);

        // 作品ページの「シリーズ」リンクの文言も日本語、リンク先は同じ
        $this->assertSame(
            ['href' => '/series/global/wicked-collection/', 'name' => 'ウィキッド シリーズ'],
            $catalog['movieLinks']['tmdb-402431'],
        );

        // 人気シリーズ欄にも日本語名で選ばれるようになる
        $popular = array_column(PopularSeriesLinks::pick($catalog, BrandCatalog::world([])), 'name');
        $this->assertContains('ナタ シリーズ', $popular);
        $this->assertContains('ウィキッド シリーズ', $popular);
        foreach ($popular as $name) {
            $this->assertDoesNotMatchRegularExpression('/Collection|系列/u', $name);
        }

        // 見出し・title にも英語のコレクション名が残らない
        config(['app.url' => 'https://mubiran.com']);
        $title = $this->invoke('seriesSeoTitle', $bySlug['wicked-collection'], false);
        $this->assertStringStartsWith('ウィキッド シリーズ映画 歴代興行収入ランキング（全2作・', $title);
        $this->assertStringNotContainsString('Collection', $title);
    }

    public function test_every_mapped_name_is_japanese_and_unmapped_ids_keep_the_tmdb_name(): void
    {
        $this->assertSame('トワイライト シリーズ', WorldSeriesNames::display(33514, 'Twilight Collection'));
        $this->assertSame('Some Collection', WorldSeriesNames::display(990001, 'Some Collection'));

        $names = (new \ReflectionClassConstant(WorldSeriesNames::class, 'NAMES'))->getValue();
        $this->assertGreaterThanOrEqual(18, count($names));
        foreach ($names as $id => $name) {
            $this->assertIsInt($id);
            $this->assertMatchesRegularExpression('/[\p{Hiragana}\p{Katakana}\p{Han}]/u', $name);
            $this->assertStringEndsWith(' シリーズ', $name);
            $this->assertDoesNotMatchRegularExpression('/Collection|系列/u', $name);
        }
        $this->assertSame(count($names), count(array_unique($names)), '表示名は重複させない');
    }

    /**
     * @return array<string, mixed>
     */
    private function film(string $id, string $title, int $boxOffice, int $rank, int $collectionId, string $collectionName): array
    {
        return [
            'id' => $id,
            'slug' => $id,
            'tmdbId' => (int) substr($id, 5),
            'title' => $title,
            'originalTitle' => $title,
            'rank' => $rank,
            'inRanking' => true,
            'boxOffice' => $boxOffice,
            'revenue' => 'x',
            'releaseYear' => 2020,
            'releaseDate' => '2020-01-01',
            'posterUrl' => '',
            'genres' => [],
            'collectionId' => $collectionId,
            'collectionName' => $collectionName,
        ];
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        $reflection = new ReflectionMethod(ExportStaticSite::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($this->app->make(ExportStaticSite::class), ...$arguments);
    }
}
