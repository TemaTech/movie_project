<?php

namespace App\Console\Commands;

use App\Console\Traits\ExportsSeriesPages;
use App\Console\Traits\FetchesTmdbMovieDetails;
use App\Console\Traits\SavesMovieImages;
use App\Models\GlobalMovie;
use App\Models\JapaneseMovie;
use App\Services\BoxOffice\Contracts\RegistryRepository;
use App\Services\BoxOffice\HistoryRecorder;
use App\Services\BoxOffice\Insights;
use App\Services\BoxOffice\MovieIdentity;
use App\Services\BoxOffice\ForecastMarket;
use App\Services\BoxOffice\ForecastRevision;
use App\Services\BoxOffice\OpeningForecast;
use App\Services\BoxOffice\TrendForecastChart;
use App\Services\BoxOffice\RankingRace;
use App\Services\BoxOffice\RegionalReleaseDate;
use App\Services\BoxOffice\TheatricalRun;
use App\Services\BoxOffice\TmdbRevenue;
use App\Services\News\BoxOfficeNewsMatcher;
use App\Services\News\YahooBoxOfficeNews;
use App\Services\Series\BrandCatalog;
use App\Services\Series\PopularSeriesLinks;
use App\Services\Series\RelatedMovies;
use App\Services\Series\SeriesCatalog;
use App\Services\Site\InternalLinkChecker;
use App\Services\Site\ShareImage;
use App\Services\Site\UrlPath;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ExportStaticSite extends Command
{
    use ExportsSeriesPages;
    use FetchesTmdbMovieDetails;
    use SavesMovieImages;

    protected $signature = 'site:export-static
                            {--output=dist : Export directory}
                            {--refresh-details : Re-fetch all TMDb detail files}
                            {--skip-news : Do not fetch box office news links}';

    protected $description = 'Export the movie rankings as a static site for Cloudflare Pages';

    /** @var array<string, list<array{key: string, title: string, points: list<array{at: string, boxOffice: int}>}>> */
    private array $activeSeries = ['japan' => [], 'global' => []];

    /** @var array<string, array{href: string, name: string}> */
    private array $seriesMovieLinks = [];

    /** @var array<string, array{href: string, name: string}> */
    private array $brandMovieLinks = [];

    /**
     * トップ（global）と /japan/（japan）に並べる人気シリーズ・ブランドへのリンク。
     *
     * @var array{global: list<array{name: string, href: string, kind: string}>, japan: list<array{name: string, href: string, kind: string}>}
     */
    private array $popularSeriesLinks = ['global' => [], 'japan' => []];

    /**
     * @var array{
     *     series: array<string, list<array<string, mixed>>>,
     *     brand: array<string, list<array<string, mixed>>>,
     *     rankingGlobal: list<array<string, mixed>>,
     *     rankingJapan: list<array<string, mixed>>
     * }
     */
    private array $relatedIndexes = [
        'series' => [],
        'brand' => [],
        'rankingGlobal' => [],
        'rankingJapan' => [],
    ];

    /**
     * 公開中作品の最終興行収入の予想（試算）。作品ID => OpeningForecast::compute の結果。
     * 設定（data/forecasts/japan.json・global.json）が無い・期限切れなら空。日本と世界の作品IDは重ならない。
     *
     * @var array<string, array<string, mixed>>
     */
    private array $forecasts = [];

    /**
     * 予想欄に入れるグラフ（figure）と「計算方法と出典」に足すグラフの説明（li）。作品ID => HTML。
     * 材料が足りない・壊れているときは入れない（予想欄と他のページはそのまま）。
     *
     * @var array<string, array{figure: string, details: string}>
     */
    private array $trendCharts = [];

    /**
     * 作品ID => 記録済みの累計そのもの（下方修正で消さない）。予想の見直しに使う。
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $recordedTotals = [];

    /** JS の PER_PAGE（resources/js/static-site.js）。画面のページ分割に使う。静的HTMLは全件を載せる。 */
    private const RANKING_PAGE_SIZE = 100;

    /** 作品ページの meta description の目安（日本語）。事実部分は切らず、あらすじだけ残りの枠に入れる。 */
    private const MOVIE_META_DESCRIPTION_LIMIT = 120;

    /** 予想欄がある作品ページの title・description に足す言葉。予想額は入れない。 */
    private const FORECAST_SEO_LABEL = '最終予想・推移';

    /** 予想は無いが「興収の推移」欄がある作品ページの title に足す言葉。 */
    private const TRAJECTORY_SEO_LABEL = '推移';

    /**
     * 日本ランキングを邦画・洋画で絞り込んだページ（/japan/hoga/ など）。
     * 分け方は Wikipedia の表の製作国（最初に書かれた国）が日本かどうか（movieData の origin）。
     * キーと名前は static-site.js の JAPAN_ORIGIN_PAGES と揃える。
     */
    private const JAPAN_ORIGIN_PAGES = [
        'hoga' => ['label' => '邦画', 'name' => '邦画 歴代興行収入ランキング（日本）'],
        'yoga' => ['label' => '洋画', 'name' => '洋画 歴代興行収入ランキング（日本）'],
    ];

    private ?ShareImage $shareImage = null;

    /** 興収が増えてから何日以内なら「今のペース」と言うか。 */
    private const CLIMBING_WITHIN_DAYS = 7;

    /** 追い抜きまでの日数を書く上限。先の話ほど外れるので、遠いときは書かない。 */
    private const OVERTAKE_PACE_MAX_DAYS = 14;

    /** 「1日あたりの伸び」の棒の段の高さと、棒の最大の長さ（グラフの単位）。 */
    private const CHART_PACE_HEIGHT = 88;

    private const CHART_PACE_BAR = 46.0;

    /** 推移がこの日数より長いときは、1本の棒を1週間以上にまとめる。 */
    private const CHART_PACE_DAILY_SPAN = 21;

    private const CHART_DOT_RADIUS = 3.2;

    private const CHART_DOT_LAST_RADIUS = 4.4;

    /** ラベルの縁取り（stroke-width の半分）。これが丸点に被ると点が見えなくなる。 */
    private const CHART_LABEL_STROKE = 2.0;

    /** @var list<string> */
    private const COMPARE_COLORS = [
        '#7dd3fc',
        '#c4b5fd',
        '#34d399',
        '#fb7185',
        '#cbd5e1',
        '#22d3ee',
        '#f472b6',
        '#a78bfa',
    ];

    public function handle(): int
    {
        $output = base_path($this->option('output'));
        $refreshDetails = (bool) $this->option('refresh-details');

        File::deleteDirectory($output);
        File::ensureDirectoryExists($output.'/data/details');

        $globalRankingQuery = GlobalMovie::query()->orderBy('box_office', 'desc');
        $globalExtraQuery = GlobalMovie::query()->orderBy('box_office', 'desc');
        if (Schema::hasColumn('global_movies', 'in_ranking')) {
            $globalRankingQuery->where('in_ranking', true);
            $globalExtraQuery->where('in_ranking', false);
        } else {
            $globalExtraQuery->whereRaw('0 = 1');
        }
        $globalModels = $globalRankingQuery->get();
        $globalExtraModels = $globalExtraQuery->get();
        $japanModels = JapaneseMovie::orderBy('box_office', 'desc')->get();

        $this->exportMovieDetails($globalModels, $output.'/data/details', $refreshDetails);
        $this->exportMovieDetails($globalExtraModels, $output.'/data/details', $refreshDetails);
        $this->exportMovieDetails($japanModels, $output.'/data/details', $refreshDetails);

        $global = $globalModels->values()
            ->map(fn (GlobalMovie $movie, int $index) => $this->movieData($movie, $index + 1, false, true))
            ->all();
        $globalExtras = $globalExtraModels->values()
            ->map(fn (GlobalMovie $movie) => $this->movieData($movie, null, false, false))
            ->all();
        $japan = $japanModels->values()
            ->map(fn (JapaneseMovie $movie, int $index) => $this->movieData($movie, $index + 1, true, true))
            ->all();

        $history = HistoryRecorder::fromConfig();
        [$global, $globalInsights] = $this->attachInsights('global', $global, $history);
        [$japan, $japanInsights] = $this->attachInsights('japan', $japan, $history);
        $this->attachForecasts($japan, ForecastMarket::Japan);
        $this->attachForecasts($global, ForecastMarket::Global);
        $japanInsights = $this->attachNowForecastBadges($japanInsights);
        $globalInsights = $this->attachNowForecastBadges($globalInsights);

        $this->activeSeries = [
            'global' => $this->buildActiveSeries($globalInsights, false),
            'japan' => $this->buildActiveSeries($japanInsights, true),
        ];

        if (! $this->option('skip-news')) {
            try {
                $this->attachBoxOfficeNews($global, $japan, $globalInsights, $japanInsights);
            } catch (\Throwable $exception) {
                Log::warning('Box office news was skipped', ['error' => $exception->getMessage()]);
                $this->warn('興行収入ニュースの取得に失敗したため、Newsボタンなしで書き出します: '.$exception->getMessage());
            }
        }

        $globalLastUpdated = $this->maxLastUpdated(GlobalMovie::class);
        $japanLastUpdated = $this->maxLastUpdated(JapaneseMovie::class);

        File::put($output.'/data/movies.json', json_encode([
            'generatedAt' => now('Asia/Tokyo')->toIso8601String(),
            'usdJpy' => $this->usdJpy(),
            'globalLastUpdated' => $globalLastUpdated,
            'japanLastUpdated' => $japanLastUpdated,
            'global' => $this->moviesForClientPayload($global),
            'japan' => $this->moviesForClientPayload($japan),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        $this->exportRedirects($output, $history);
        $this->exportLegacyMap($output, $history);

        $this->copyPublicAssets($output);
        $this->exportRobotsTxt($output);
        $japanSeries = SeriesCatalog::japan($japan);
        $worldSeries = SeriesCatalog::world($global, $globalExtras);
        $globalExtras = SeriesCatalog::markWithheldFilmsInIndexableSeries($globalExtras, $worldSeries);
        $japanBrands = BrandCatalog::japan($japan);
        $worldBrands = BrandCatalog::world($global);
        $this->hydrateSeriesMedia($japanSeries, $output.'/data/details');
        $this->hydrateSeriesMedia($worldSeries, $output.'/data/details');
        $storage = storage_path('app/public');
        if (File::isDirectory($storage)) {
            File::copyDirectory($storage, $output.'/storage');
        }
        $seriesMovieLinks = array_merge($worldSeries['movieLinks'], $japanSeries['movieLinks']);
        $this->seriesMovieLinks = $seriesMovieLinks;
        $this->brandMovieLinks = array_merge($worldBrands['movieLinks'], $japanBrands['movieLinks']);
        $this->popularSeriesLinks = [
            'global' => PopularSeriesLinks::pick($worldSeries, $worldBrands),
            'japan' => PopularSeriesLinks::pick($japanSeries, $japanBrands),
        ];

        $boardOnly = $this->boardOnlyMovies($globalInsights, $japanInsights, $global, $japan);
        $moviesById = $this->moviesById($global, $japan, $boardOnly);
        $nowJapanUpdatedAt = $this->nowUpdatedAt($japanInsights, $moviesById, $japanLastUpdated);
        $nowGlobalUpdatedAt = $this->nowUpdatedAt($globalInsights, $moviesById, $globalLastUpdated);
        $this->exportNowPlaying($output, $global, $japan, $globalInsights, $japanInsights, $nowJapanUpdatedAt, $nowGlobalUpdatedAt);
        $knownIds = $this->knownMovieIds($global, $japan, $boardOnly);
        foreach ($japanSeries['extraMovies'] as $extra) {
            $id = (string) ($extra['id'] ?? '');
            if ($id !== '' && ! isset($knownIds[$id])) {
                $knownIds[$id] = [
                    'revenue' => (string) ($extra['revenue'] ?? ''),
                    'rank' => null,
                ];
            }
        }
        $exportableIds = [];
        foreach ($knownIds as $id => $_) {
            $exportableIds[(string) $id] = true;
        }
        foreach ($globalExtras as $extra) {
            $id = (string) ($extra['id'] ?? '');
            if ($id !== '') {
                $exportableIds[$id] = true;
            }
        }
        $this->relatedIndexes = RelatedMovies::buildIndexes(
            array_merge($japanSeries['series'] ?? [], $worldSeries['series'] ?? []),
            array_merge($japanBrands['series'] ?? [], $worldBrands['series'] ?? []),
            $global,
            $japan,
            $exportableIds,
        );
        $this->exportMoviePages($output, collect($global), collect($japan), $knownIds);
        foreach ($boardOnly as $movie) {
            $this->writeMoviePage($output, $movie, ($movie['region'] ?? '') === 'japan', $knownIds);
        }
        foreach ($globalExtras as $movie) {
            $this->writeMoviePage($output, $movie, false, $knownIds);
        }
        foreach ($japanSeries['extraMovies'] as $movie) {
            $this->writeMoviePage($output, $movie, true, $knownIds);
        }
        $this->exportSeriesPages($output, $japanSeries, $worldSeries, $japanBrands);
        $this->exportSeriesPages($output, $worldSeries, $japanSeries, $worldBrands);
        $this->exportBrandPages($output, $japanBrands, $worldBrands);
        $this->exportBrandPages($output, $worldBrands, $japanBrands);
        $this->exportTrustPages($output);
        $this->exportNowPage($output, $globalInsights, $japanInsights, $nowJapanUpdatedAt, $nowGlobalUpdatedAt);
        $this->exportJapanRankingPage($output, $japan, $japanLastUpdated);
        $this->exportFeed(
            $output,
            $this->feedCandidates(
                $globalInsights,
                $japanInsights,
                $moviesById,
                [$japanSeries, $worldSeries, $japanBrands, $worldBrands],
                $nowJapanUpdatedAt,
                $nowGlobalUpdatedAt,
            ),
        );
        $this->exportSitemap(
            $output,
            $global,
            $japan,
            array_merge($boardOnly, $globalExtras, $japanSeries['extraMovies']),
            $globalLastUpdated,
            $japanLastUpdated,
            $globalInsights,
            $japanInsights,
            array_merge(
                $this->seriesSitemapEntries($japanSeries),
                $this->seriesSitemapEntries($worldSeries),
                $this->seriesSitemapEntries($japanBrands),
                $this->seriesSitemapEntries($worldBrands),
            ),
        );
        File::put($output.'/index.html', $this->indexHtml('/', $global, $globalLastUpdated));
        // HTML 内の日本語のサイト内リンクも、sitemap・canonical と同じパーセントエンコード表記にそろえる。
        UrlPath::encodeInternalHrefsInDirectory($output);

        $moviePageCount = count($global) + count($japan) + count($boardOnly) + count($globalExtras) + count($japanSeries['extraMovies']);
        $this->info("Static site exported to {$output}");
        $this->line('Global: '.count($global).' movies / Japan: '.count($japan).' movies');
        $this->line('Series: Japan '.count($japanSeries['series']).' / World '.count($worldSeries['series']));
        $this->line("Movie pages: {$moviePageCount}");
        $this->reportInternalLinks($output);

        return self::SUCCESS;
    }

    /**
     * 公開中の作品だけを対象に、Yahoo!ニュース上の興行収入記事を付ける。
     * 記事が無い作品には news を付けない。
     *
     * @param  list<array<string, mixed>>  $global
     * @param  list<array<string, mixed>>  $japan
     * @param  array<string, mixed>  $globalInsights
     * @param  array<string, mixed>  $japanInsights
     */
    private function attachBoxOfficeNews(array &$global, array &$japan, array &$globalInsights, array &$japanInsights): void
    {
        $targets = [];
        foreach ([$japanInsights, $globalInsights] as $insights) {
            foreach ($insights['board'] ?? [] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $this->pushNewsTarget($targets, (string) ($item['key'] ?? ''), (string) ($item['title'] ?? ''), null);
            }
        }
        foreach ([$japan, $global] as $movies) {
            foreach ($movies as $movie) {
                if (empty($movie['isActive'])) {
                    continue;
                }
                $this->pushNewsTarget(
                    $targets,
                    (string) ($movie['id'] ?? ''),
                    (string) ($movie['title'] ?? ''),
                    isset($movie['originalTitle']) ? (string) $movie['originalTitle'] : null,
                );
            }
        }

        $targets = array_slice($targets, 0, 40, true);
        if ($targets === []) {
            $this->line('興行収入ニュース: 対象の公開中作品はありません');

            return;
        }

        $found = (new YahooBoxOfficeNews(cachePath: storage_path('app/news-cache.json')))
            ->forMovies(array_values($targets));
        $byTitle = [];
        foreach ($targets as $target) {
            $items = $found[$target['key']] ?? [];
            if ($items === []) {
                continue;
            }
            $byTitle[BoxOfficeNewsMatcher::normalize($target['title'])] = $items;
        }

        $this->stampNews($global, $found, $byTitle, 'id');
        $this->stampNews($japan, $found, $byTitle, 'id');
        if (isset($globalInsights['board']) && is_array($globalInsights['board'])) {
            $this->stampNews($globalInsights['board'], $found, $byTitle, 'key');
        }
        if (isset($japanInsights['board']) && is_array($japanInsights['board'])) {
            $this->stampNews($japanInsights['board'], $found, $byTitle, 'key');
        }

        $placements = count(array_filter($global, fn (array $movie) => ! empty($movie['news'])))
            + count(array_filter($japan, fn (array $movie) => ! empty($movie['news'])));
        $this->info('興行収入ニュース: ランキング '.$placements.' 作品にリンクを付けました');
    }

    /**
     * @param  array<string, array{key: string, title: string, originalTitle: ?string}>  $targets
     */
    private function pushNewsTarget(array &$targets, string $key, string $title, ?string $originalTitle): void
    {
        $key = trim($key);
        $title = trim($title);
        if ($key === '' || $title === '' || isset($targets[$key])) {
            return;
        }
        if (count($targets) >= 40) {
            return;
        }
        $targets[$key] = [
            'key' => $key,
            'title' => $title,
            'originalTitle' => $originalTitle !== null && trim($originalTitle) !== '' ? trim($originalTitle) : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, list<array<string, mixed>>>  $found
     * @param  array<string, list<array<string, mixed>>>  $byTitle
     */
    private function stampNews(array &$rows, array $found, array $byTitle, string $keyField): void
    {
        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $key = (string) ($row[$keyField] ?? '');
            $titleKey = BoxOfficeNewsMatcher::normalize((string) ($row['title'] ?? ''));
            $items = $found[$key] ?? $byTitle[$titleKey] ?? [];
            if ($items !== []) {
                $rows[$index]['news'] = $items;
            }
        }
    }

    private function exportMovieDetails($movies, string $detailsDir, bool $refresh): void
    {
        $exported = 0;
        $skipped = 0;

        foreach ($movies as $movie) {
            if ($this->exportMovieDetail($movie->movie_id, $movie, $detailsDir, $refresh)) {
                $exported++;
            } else {
                $skipped++;
            }
        }

        $this->line("Details exported: {$exported} / skipped: {$skipped}");
    }

    private function maxLastUpdated(string $modelClass): ?string
    {
        $value = $modelClass::whereNotNull('last_updated')->max('last_updated');

        return $value
            ? Carbon::parse($value)->timezone('Asia/Tokyo')->format('Y-m-d H:i:s')
            : null;
    }

    private function genreMap(): array
    {
        return [
            'アニメーション' => 'アニメ',
            'サイエンスフィクション' => 'SF',
            'アニメ' => 'アニメーション',
            'SF' => 'サイエンスフィクション',
            '謎' => 'ミステリー',
            'ミステリー' => '謎',
            '犯罪' => 'サスペンス',
            'サスペンス' => '犯罪',
            '履歴' => '歴史',
            '歴史' => '履歴',
        ];
    }

    private function titleMap(): array
    {
        return [
            '哪吒之魔童闘海' => 'ナタ 魔童の大暴れ',
            '哪吒之魔童闹海' => 'ナタ 魔童の大暴れ',
        ];
    }

    private function movieData(GlobalMovie|JapaneseMovie $movie, ?int $rank, bool $isJapan, bool $inRanking = true): array
    {
        $releaseDate = $movie->release_date?->format('Y-m-d');
        $poster = $this->resolvePosterPath($movie);

        $rawGenres = is_array($movie->genres) ? $movie->genres : (json_decode((string) $movie->genres, true) ?: []);
        $genres = array_values(array_map(
            fn (string $genre) => $this->genreMap()[$genre] ?? $genre,
            $rawGenres,
        ));
        $isActive = (bool) $movie->is_active;
        if (! $isJapan && ! $movie->is_active && $releaseDate) {
            $release = Carbon::parse($releaseDate)->timezone('Asia/Tokyo')->startOfDay();
            $today = now('Asia/Tokyo')->startOfDay();
            $isActive = $release->lessThanOrEqualTo($today)
                && $release->greaterThanOrEqualTo($today->copy()->subMonths(6));
        }

        $usdJpy = $this->usdJpy();
        // 世界の興収は TMDB の値。明らかに小さすぎる値は、金額を出さずに「不明」と同じに扱う（並び・合計・サイトマップも 0 と同じ）。
        $boxOffice = $isJapan ? (int) $movie->box_office : TmdbRevenue::usdOrZero($movie->box_office);
        $knownAmount = $boxOffice > 0 && $boxOffice !== TmdbRevenue::PLACEHOLDER_USD;
        $revenueBillion = $isJapan
            ? number_format($boxOffice / 100000000, 1)
            : number_format($boxOffice * $usdJpy / 100000000, 1);

        $dbTitle = $movie->title;
        $title = $this->titleMap()[$dbTitle] ?? $dbTitle;

        return [
            'id' => $movie->movie_id,
            'slug' => $movie->movie_id,
            'tmdbId' => $movie->tmdb_id,
            'rank' => $rank,
            'inRanking' => $inRanking,
            'collectionId' => $movie->tmdb_collection_id ?? null,
            'collectionName' => $movie->tmdb_collection_name ?? null,
            'title' => $title,
            'originalTitle' => $movie->original_title,
            'releaseDate' => $releaseDate,
            'releaseYear' => $releaseDate ? (int) substr($releaseDate, 0, 4) : null,
            'releaseDatePrecision' => $movie->release_date_precision ?? null,
            'genres' => array_values($genres),
            'posterUrl' => $poster,
            'isActive' => $isActive,
            'isAnime' => in_array('アニメ', $rawGenres, true) || in_array('アニメーション', $rawGenres, true),
            'boxOffice' => $boxOffice,
            // TMDB に小さすぎる値があって金額を外した作品（元から 0 の作品とは分ける）
            'amountWithheld' => ! $isJapan && TmdbRevenue::isImplausiblySmall($movie->box_office),
            'revenueBillion' => $revenueBillion,
            'productionCountry' => $isJapan ? ($movie->production_country ?? '日本') : null,
            // 日本ランキングの邦画・洋画の別（JAPAN_ORIGIN_PAGES のキー）。共同製作は最初に書かれた国で分ける。
            'origin' => $isJapan ? (($movie->production_country ?? '日本') === '日本' ? 'hoga' : 'yoga') : null,
            'revenue' => $this->revenueLabel($boxOffice, $isJapan, $inRanking),
            // 金額が分からない作品に「0.0億円」と出さない
            'revenueYen' => $isJapan || ! $knownAmount ? null : Insights::formatAmount((int) round($boxOffice * $usdJpy), true),
            'analysis' => $movie->ai_analysis,
            'sourceUrl' => $movie->data_source_url,
            'updatedAt' => $movie->last_updated
                ? Carbon::parse($movie->last_updated)->timezone('Asia/Tokyo')->toAtomString()
                : null,
        ];
    }

    private function revenueLabel(int $boxOffice, bool $isJapan, bool $inRanking): string
    {
        if ($boxOffice <= 0 || $boxOffice === 1_000_000_000) {
            return $inRanking ? ($isJapan ? '0.0億円' : '0.00億ドル') : '不明';
        }

        return Insights::formatAmount($boxOffice, $isJapan);
    }

    private function resolvePosterPath(GlobalMovie|JapaneseMovie $movie): ?string
    {
        $poster = $movie->poster_path;

        if (empty($poster)) {
            $cachePath = storage_path("app/static-details/{$movie->movie_id}.json");
            if (File::exists($cachePath)) {
                $detail = json_decode(File::get($cachePath), true);
                $poster = is_array($detail) ? ($detail['poster_path'] ?? null) : null;
            }
        }

        if (empty($poster)) {
            return null;
        }

        if (str_starts_with($poster, 'posters/')) {
            return '/storage/'.$poster;
        }

        if (str_starts_with($poster, '/storage/') || str_starts_with($poster, 'storage/')) {
            $public = str_starts_with($poster, '/') ? $poster : '/'.$poster;
            $local = storage_path('app/public'.substr($public, strlen('/storage')));
            if (! File::exists($local)) {
                return null;
            }

            return $public;
        }

        if (str_starts_with($poster, 'http')) {
            return $poster;
        }

        return 'https://image.tmdb.org/t/p/w342'.$poster;
    }

    /**
     * @param  array<string, mixed>  $catalog
     */
    private function hydrateSeriesMedia(array &$catalog, string $detailsDir): void
    {
        $posters = [];
        $hydratedIds = [];
        foreach ($catalog['extraMovies'] ?? [] as $index => $movie) {
            if (! is_array($movie)) {
                continue;
            }
            $catalog['extraMovies'][$index] = $this->hydrateSeriesMovie($movie, $detailsDir);
            $id = (string) ($catalog['extraMovies'][$index]['id'] ?? '');
            if ($id !== '') {
                $posters[$id] = (string) ($catalog['extraMovies'][$index]['posterUrl'] ?? '');
                $hydratedIds[$id] = true;
            }
        }

        foreach ($catalog['series'] ?? [] as $seriesIndex => $series) {
            if (! is_array($series)) {
                continue;
            }
            foreach ($series['films'] ?? [] as $filmIndex => $film) {
                if (! is_array($film)) {
                    continue;
                }
                $id = (string) ($film['id'] ?? '');
                if ($id !== '' && ($posters[$id] ?? '') !== '') {
                    $catalog['series'][$seriesIndex]['films'][$filmIndex]['posterUrl'] = $posters[$id];
                }
                if ($id !== '' && isset($hydratedIds[$id])) {
                    continue;
                }
                if (($film['posterUrl'] ?? '') !== '' && File::exists($detailsDir.'/'.$id.'.json')) {
                    continue;
                }
                $hydrated = $this->hydrateSeriesMovie($this->seriesFilmAsMovie($film), $detailsDir);
                if (($hydrated['posterUrl'] ?? '') !== '') {
                    $catalog['series'][$seriesIndex]['films'][$filmIndex]['posterUrl'] = $hydrated['posterUrl'];
                }
                if (($hydrated['originalTitle'] ?? '') !== '' && ($film['originalTitle'] ?? '') === '') {
                    $catalog['series'][$seriesIndex]['films'][$filmIndex]['originalTitle'] = $hydrated['originalTitle'];
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $film
     * @return array<string, mixed>
     */
    private function seriesFilmAsMovie(array $film): array
    {
        return [
            'id' => $film['id'] ?? '',
            'slug' => $film['slug'] ?? ($film['id'] ?? ''),
            'title' => $film['title'] ?? '',
            'originalTitle' => $film['originalTitle'] ?? '',
            'tmdbId' => $film['tmdbId'] ?? null,
            'releaseDate' => $film['releaseDate'] ?? null,
            'releaseYear' => $film['releaseYear'] ?? null,
            'posterUrl' => $film['posterUrl'] ?? '',
            'genres' => $film['genres'] ?? [],
            'inRanking' => $film['inRanking'] ?? false,
        ];
    }

    /**
     * @param  array<string, mixed>  $movie
     * @return array<string, mixed>
     */
    private function hydrateSeriesMovie(array $movie, string $detailsDir): array
    {
        $id = (string) ($movie['id'] ?? '');
        if ($id === '') {
            return $movie;
        }

        $isExtra = str_starts_with($id, 'jp-series-');
        $detailsPath = $detailsDir.'/'.$id.'.json';
        $cachePath = storage_path("app/static-details/{$id}.json");
        $detail = $this->readReusableMovieDetail($cachePath) ?? $this->readReusableMovieDetail($detailsPath);

        if ($detail === null && ($isExtra || empty($movie['posterUrl']))) {
            $tmdbId = is_numeric($movie['tmdbId'] ?? null)
                ? (int) $movie['tmdbId']
                : MovieIdentity::tmdbIdFromKey($id);
            if ($tmdbId === null && $isExtra && empty($movie['posterUrl'])) {
                $year = is_numeric($movie['releaseYear'] ?? null) ? (int) $movie['releaseYear'] : null;
                $date = is_string($movie['releaseDate'] ?? null) ? (string) $movie['releaseDate'] : ($year ? sprintf('%04d-01-01', $year) : null);
                $tmdbId = $this->searchTmdbIdByTitle(
                    (string) ($movie['title'] ?? ''),
                    $date,
                    is_string($movie['originalTitle'] ?? null) ? (string) $movie['originalTitle'] : null
                );
            }
            if ($tmdbId) {
                $fetched = $this->fetchTmdbMovieDetail($tmdbId);
                if (is_array($fetched)) {
                    $detail = $this->slimTmdbDetail($fetched);
                }
            }
        }

        if ($detail === null && $isExtra) {
            $detail = $this->stubSeriesMovieDetail($movie);
        }

        if (is_array($detail)) {
            $existing = File::exists($detailsPath) ? json_decode(File::get($detailsPath), true) : null;
            $replacingRealWithStub = is_array($existing) && empty($existing['stub']) && ! empty($detail['stub']);
            if (! $replacingRealWithStub && empty($detail['stub'])) {
                $this->writeMovieDetailFiles($cachePath, $detailsDir, $id, $detail);
            } elseif (! $replacingRealWithStub) {
                File::ensureDirectoryExists($detailsDir);
                File::put($detailsPath, json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } elseif (is_array($existing)) {
                $detail = $existing;
            }
        }

        if (empty($movie['posterUrl']) && is_array($detail)) {
            $poster = $detail['poster_path'] ?? null;
            if (is_string($poster) && $poster !== '') {
                $movie['posterUrl'] = $this->publicPosterUrl($poster, $id);
            }
        }

        if (($movie['originalTitle'] ?? '') === '' && ! empty($detail['original_title'])) {
            $movie['originalTitle'] = $detail['original_title'];
        }

        return $movie;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readReusableMovieDetail(string $path): ?array
    {
        if (! File::exists($path)) {
            return null;
        }
        $decoded = json_decode(File::get($path), true);
        if (! is_array($decoded) || ! empty($decoded['stub'])) {
            return null;
        }
        if (isset($decoded['names_language']) && ! $this->cachedDetailIsReusable($decoded)) {
            return null;
        }

        return $decoded;
    }

    private function publicPosterUrl(string $poster, string $filenameBase): string
    {
        if (str_starts_with($poster, 'http') || str_starts_with($poster, '/storage/')) {
            return $poster;
        }
        if (str_starts_with($poster, 'storage/')) {
            return '/'.$poster;
        }
        if (str_starts_with($poster, 'posters/')) {
            return '/storage/'.$poster;
        }
        $saved = $this->downloadAndSaveImage($poster, $filenameBase);

        return $saved ? '/storage/'.$saved : '';
    }

    /**
     * @param  array<string, mixed>  $movie
     * @return array<string, mixed>
     */
    private function stubSeriesMovieDetail(array $movie): array
    {
        $genres = [];
        foreach (is_array($movie['genres'] ?? null) ? $movie['genres'] : [] as $genre) {
            if (is_string($genre) && $genre !== '') {
                $genres[] = ['name' => $genre];
            }
        }

        return [
            'stub' => true,
            'names_language' => 'ja-JP',
            'title' => (string) ($movie['title'] ?? ''),
            'original_title' => (string) ($movie['originalTitle'] ?? ''),
            'tagline' => '',
            'overview' => '',
            'poster_path' => null,
            'release_date' => $movie['releaseDate'] ?? null,
            'runtime' => null,
            'vote_average' => null,
            'budget' => 0,
            'revenue' => 0,
            'belongs_to_collection' => null,
            'production_countries' => [],
            'production_companies' => [],
            'genres' => $genres,
            'credits' => [
                'cast' => [],
                'crew' => [],
            ],
        ];
    }

    private function copyPublicAssets(string $output): void
    {
        foreach (['build', 'images'] as $directory) {
            $source = public_path($directory);
            if (File::isDirectory($source)) {
                File::copyDirectory($source, $output.'/'.$directory);
            }
        }

        foreach (['sw.js', 'favicon.ico', 'site.webmanifest', 'google84b5e42071a0a6f0.html'] as $file) {
            $source = public_path($file);
            if (File::exists($source)) {
                File::copy($source, $output.'/'.$file);
            }
        }

        $storage = storage_path('app/public');
        if (File::isDirectory($storage)) {
            File::copyDirectory($storage, $output.'/storage');
        }
    }

    private function robotsTxt(): string
    {
        $baseUrl = rtrim(config('app.url'), '/');

        return <<<TXT
User-agent: *
Allow: /data/movies.json
Allow: /data/now-playing.json
Allow: /

# サイトマップ
Sitemap: {$baseUrl}/sitemap.xml

# 検索エンジンにクロールしてほしくないディレクトリ
Disallow: /data/
TXT;
    }

    private function exportRobotsTxt(string $output): void
    {
        File::put($output.'/robots.txt', $this->robotsTxt());
    }

    private function usdJpy(): float
    {
        $rate = (float) config('box_office.usd_jpy', 150);

        return $rate > 0 ? $rate : 150.0;
    }

    private function usdJpyLabel(): string
    {
        return (string) (int) round($this->usdJpy());
    }

    /**
     * @param  list<array<string, mixed>>  $movies
     * @return list<array<string, mixed>>
     */
    private function moviesForClientPayload(array $movies): array
    {
        return array_map(function (array $movie) {
            unset($movie['pageHistory'], $movie['collectionId'], $movie['collectionName'], $movie['inRanking'], $movie['amountWithheld']);

            return $movie;
        }, $movies);
    }

    private function movieSlug(string $movieId): string
    {
        return $movieId;
    }

    /**
     * @param  list<array<string, mixed>>  $movies
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    private function attachInsights(string $region, array $movies, HistoryRecorder $history): array
    {
        $registry = $history->registry();
        $observationsByKey = $history->observations()->loadByKey($region);
        $registryMovies = $registry->movies();
        $now = now('Asia/Tokyo')->toDateTimeImmutable();
        if ($region === 'global') {
            [$movies, $registryMovies] = $this->reconcileGlobalRuns(
                $movies,
                $registry,
                $registryMovies,
                $observationsByKey,
                $now,
            );
        }

        $current = array_map(function (array $movie) use ($registry) {
            $canonical = $registry->resolveCanonicalKey((string) $movie['id']);

            return [
                'key' => $canonical,
                'title' => $movie['title'],
                'boxOffice' => $movie['boxOffice'],
                'isActive' => $movie['isActive'],
                'rank' => $movie['rank'],
                'releaseDate' => $movie['releaseDate'],
                'releaseDatePrecision' => $movie['releaseDatePrecision'] ?? null,
                'posterUrl' => $movie['posterUrl'] ?? null,
                'revenue' => $movie['revenue'] ?? null,
            ];
        }, $movies);

        $computed = Insights::compute(
            $region,
            $current,
            $observationsByKey,
            $registryMovies,
            $now,
        );

        foreach ($movies as $index => $movie) {
            $canonical = $registry->resolveCanonicalKey((string) $movie['id']);
            $insight = $computed['movies'][$canonical] ?? $computed['movies'][$movie['id']] ?? null;
            if (! $insight) {
                continue;
            }
            $movies[$index]['momentum'] = [
                'delta' => $insight['delta'],
                'deltaLabel' => $insight['deltaLabel'],
                'daysSincePrev' => $insight['daysSincePrev'],
                'dailyPaceLabel' => $insight['dailyPaceLabel'],
                'rankDelta' => $insight['rankDelta'],
                'rankDeltaLabel' => $insight['rankDeltaLabel'],
                'passedLabel' => $insight['passedLabel'],
                'hasHistory' => $insight['hasHistory'],
                'daysSinceRelease' => $insight['daysSinceRelease'],
            ];
            $this->recordedTotals[(string) $movie['id']] = array_values($observationsByKey[$canonical] ?? []);
            $movies[$index]['pageHistory'] = [
                'seriesKey' => $canonical,
                'sparkline' => $insight['sparkline'] ?? [],
                'milestones' => $insight['milestones'] ?? [],
                'nextMilestone' => $insight['nextMilestone'] ?? null,
                'nextToOvertake' => $insight['nextToOvertake'] ?? null,
                'periodGrowth' => $insight['periodGrowth'] ?? [],
                'releaseDate' => $insight['releaseDate'] ?? ($movie['releaseDate'] ?? null),
                'releaseDatePrecision' => $insight['releaseDatePrecision'] ?? ($movie['releaseDatePrecision'] ?? null),
                'grossIncreasedAt' => $insight['lastIncreaseAt'] ?? null,
                'dataChangedAt' => $this->observedDataChangedAt($observationsByKey[$canonical] ?? []),
            ];
        }

        foreach (['board', 'today', 'milestones'] as $bucket) {
            $computed[$bucket] = array_map(function (array $item) use ($movies) {
                $movie = collect($movies)->firstWhere('id', $item['key']) ?? [];

                return array_merge($item, [
                    'posterUrl' => $movie['posterUrl'] ?? null,
                    'slug' => $item['key'],
                    'revenue' => $movie['revenue'] ?? ($item['revenueLabel'] ?? null),
                ]);
            }, $computed[$bucket]);
        }

        return [$movies, $computed];
    }

    /**
     * 過去作品は、リバイバル開始後に累計興収が増えているときだけ公開中のままにする。
     *
     * @param  list<array<string, mixed>>  $movies
     * @param  array<string, array<string, mixed>>  $registryMovies
     * @param  array<string, list<array<string, mixed>>>  $observationsByKey
     * @return array{0: list<array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private function reconcileGlobalRuns(
        array $movies,
        RegistryRepository $registry,
        array $registryMovies,
        array $observationsByKey,
        \DateTimeImmutable $now,
    ): array {
        $boxOfficeByKey = [];
        foreach ($movies as $index => $movie) {
            $canonical = $registry->resolveCanonicalKey((string) $movie['id']);
            $boxOfficeByKey[$canonical] = (int) ($movie['boxOffice'] ?? 0);
            if (empty($movie['isActive'])) {
                continue;
            }
            $registryMovie = $registryMovies[$canonical] ?? [];
            $primary = $registryMovie['releaseDate'] ?? ($movie['releaseDate'] ?? null);
            $revival = $registryMovie['currentReleaseDate'] ?? null;
            $keep = TheatricalRun::storedRunIsCurrent(
                is_string($primary) ? $primary : null,
                is_string($revival) ? $revival : null,
                $observationsByKey[$canonical] ?? [],
                (int) ($movie['boxOffice'] ?? 0),
                $now,
            );
            if (! $keep) {
                $movies[$index]['isActive'] = false;
            }
        }

        foreach ($registryMovies as $key => $registryMovie) {
            if (empty($registryMovie['currentReleaseDate']) || ! is_string($registryMovie['currentReleaseDate'])) {
                continue;
            }
            $boxOffice = $boxOfficeByKey[$key] ?? null;
            if ($boxOffice === null) {
                $rows = $observationsByKey[$key] ?? [];
                $last = $rows === [] ? null : $rows[array_key_last($rows)];
                $boxOffice = (int) ($last['boxOffice'] ?? 0);
            }
            $primary = $registryMovie['releaseDate'] ?? null;
            $confirmed = TheatricalRun::confirmedRevivalDate(
                is_string($primary) ? $primary : null,
                $registryMovie['currentReleaseDate'],
                $observationsByKey[$key] ?? [],
                $boxOffice,
                $now,
            );
            if ($confirmed === null) {
                unset($registryMovies[$key]['currentReleaseDate']);
            }
        }

        return [$movies, $registryMovies];
    }

    /**
     * @param  array<string, mixed>  $globalInsights
     * @param  array<string, mixed>  $japanInsights
     * @param  list<array<string, mixed>>  $global
     * @param  list<array<string, mixed>>  $japan
     * @return list<array<string, mixed>>
     */
    private function boardOnlyMovies(array $globalInsights, array $japanInsights, array $global, array $japan): array
    {
        $known = [];
        foreach (array_merge($global, $japan) as $movie) {
            $known[$movie['id']] = true;
        }

        $extra = [];
        foreach (['global' => $globalInsights['board'] ?? [], 'japan' => $japanInsights['board'] ?? []] as $region => $board) {
            foreach ($board as $item) {
                $key = $item['key'] ?? null;
                if (! $key || isset($known[$key])) {
                    continue;
                }
                $known[$key] = true;
                $isJapan = $region === 'japan';
                $extra[] = [
                    'id' => $key,
                    'slug' => $key,
                    'title' => $item['title'] ?? $key,
                    'originalTitle' => null,
                    'rank' => $item['rank'] ?: '圏外',
                    'releaseDate' => $item['releaseDate'] ?? null,
                    'releaseDatePrecision' => $item['releaseDatePrecision'] ?? null,
                    'genres' => [],
                    'posterUrl' => $item['posterUrl'] ?? null,
                    'boxOffice' => $item['boxOffice'] ?? 0,
                    'revenue' => $item['revenueLabel'] ?? ($item['revenue'] ?? ''),
                    'revenueYen' => null,
                    'region' => $region,
                    'isActive' => true,
                    'momentum' => [
                        'delta' => $item['delta'] ?? null,
                        'deltaLabel' => $item['deltaLabel'] ?? null,
                        'daysSincePrev' => $item['daysSincePrev'] ?? null,
                        'dailyPaceLabel' => $item['dailyPaceLabel'] ?? null,
                        'rankDelta' => $item['rankDelta'] ?? null,
                        'rankDeltaLabel' => $item['rankDeltaLabel'] ?? null,
                        'passedLabel' => $item['passedLabel'] ?? null,
                        'hasHistory' => $item['hasHistory'] ?? false,
                        'daysSinceRelease' => $item['daysSinceRelease'] ?? null,
                    ],
                    'pageHistory' => [
                        'seriesKey' => $key,
                        'sparkline' => $item['sparkline'] ?? [],
                        'milestones' => $item['milestones'] ?? [],
                        'nextMilestone' => $item['nextMilestone'] ?? null,
                        'nextToOvertake' => $item['nextToOvertake'] ?? null,
                        'periodGrowth' => $item['periodGrowth'] ?? [],
                        'releaseDate' => $item['releaseDate'] ?? null,
                        'releaseDatePrecision' => $item['releaseDatePrecision'] ?? null,
                        'grossIncreasedAt' => $item['lastIncreaseAt'] ?? null,
                    ],
                ];
            }
        }

        return $extra;
    }

    private function exportNowPlaying(string $output, array $global, array $japan, array $globalInsights, array $japanInsights, ?string $nowJapanUpdatedAt = null, ?string $nowGlobalUpdatedAt = null): void
    {
        File::put($output.'/data/now-playing.json', json_encode([
            'generatedAt' => now('Asia/Tokyo')->toIso8601String(),
            'disclaimer' => $this->nowDisclaimer(),
            'japanSeoTitle' => $this->nowJapanSeoTitle($nowJapanUpdatedAt),
            'globalSeoTitle' => $this->nowGlobalSeoTitle($nowGlobalUpdatedAt),
            'japanLastUpdated' => $this->maxLastUpdated(JapaneseMovie::class),
            'globalLastUpdated' => $this->maxLastUpdated(GlobalMovie::class),
            'japan' => [
                'board' => $japanInsights['board'],
                'today' => $japanInsights['today'],
                'milestones' => $japanInsights['milestones'],
            ],
            'global' => [
                'board' => $globalInsights['board'],
                'today' => $globalInsights['today'],
                'milestones' => $globalInsights['milestones'],
                'disclaimer' => $this->nowDisclaimer(true),
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    private function exportRedirects(string $output, HistoryRecorder $history): void
    {
        $lines = [
            '/now /now/ 301',
            '/now/global /now/global/ 301',
        ];
        foreach ($history->registry()->redirects() as $rule) {
            $from = rtrim($rule['from'], '/');
            $to = $rule['to'];
            $lines[] = $from.' '.$to.' 301';
            $lines[] = $from.'/ '.$to.' 301';
        }

        File::put($output.'/_redirects', implode("\n", array_unique($lines))."\n");
    }

    private function exportLegacyMap(string $output, HistoryRecorder $history): void
    {
        $ids = [];
        $japanHashes = [];

        foreach ($history->registry()->movies() as $key => $movie) {
            foreach ($movie['legacyIds'] ?? [] as $legacyId) {
                $legacyId = (string) $legacyId;
                $ids[$legacyId] = $key;
                $fromSlug = str_starts_with($legacyId, 'global_')
                    ? substr($legacyId, strlen('global_'))
                    : $legacyId;
                $ids[$fromSlug] = $key;
                $hash = MovieIdentity::japanHashFromLegacyId($legacyId);
                if ($hash) {
                    $japanHashes[$hash] = $key;
                }
            }
        }

        File::put($output.'/data/legacy-map.json', json_encode([
            'ids' => $ids,
            'japanHashes' => $japanHashes,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    /**
     * フィードに載せる候補。公開中ランキング、最近更新された公開中作品、シリーズ・ブランドページ。
     * 実在・インデックス可否の確認は exportFeed で書き出し済み HTML に対して行う。
     *
     * @param  array<string, mixed>  $globalInsights
     * @param  array<string, mixed>  $japanInsights
     * @param  array<string, array<string, mixed>>  $moviesById
     * @param  list<array<string, mixed>>  $catalogs
     * @return list<array{path: string, date: ?string, kind: string, note: string}>
     */
    private function feedCandidates(
        array $globalInsights,
        array $japanInsights,
        array $moviesById,
        array $catalogs,
        ?string $nowJapanUpdatedAt,
        ?string $nowGlobalUpdatedAt,
    ): array {
        $candidates = [
            ['path' => '/now/', 'date' => $nowJapanUpdatedAt, 'kind' => 'now', 'note' => ''],
            ['path' => '/now/global/', 'date' => $nowGlobalUpdatedAt, 'kind' => 'now', 'note' => ''],
        ];

        $nowPlayingIds = [];
        $notes = [];
        foreach (array_merge($japanInsights['milestones'] ?? [], $globalInsights['milestones'] ?? []) as $milestone) {
            $key = is_array($milestone) ? (string) ($milestone['key'] ?? '') : '';
            if ($key !== '' && ! isset($notes[$key]) && ($milestone['label'] ?? '') !== '') {
                $notes[$key] = (string) $milestone['label'].'。';
            }
        }
        foreach (array_merge($japanInsights['board'] ?? [], $globalInsights['board'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $key = (string) ($item['slug'] ?? $item['key'] ?? '');
            if ($key === '' || isset($nowPlayingIds[$key])) {
                continue;
            }
            $nowPlayingIds[$key] = true;
            $movie = $moviesById[$key] ?? null;
            $date = is_array($movie) ? $this->movieAsOfTimestamp($movie) : null;
            $date ??= $this->clampAtomTimestamp($this->atomTimestamp($item['lastIncreaseAt'] ?? $item['lastChangeAt'] ?? null));
            $note = ($item['deltaLabel'] ?? '') !== '' ? '前回発表から'.$item['deltaLabel'].'。' : '';
            $candidates[] = [
                'path' => '/movies/'.$this->movieSlug($key).'/',
                'date' => $date,
                'kind' => 'movie',
                'note' => $note.($notes[$key] ?? ''),
            ];
        }

        foreach ($catalogs as $catalog) {
            $catalogLastmod = $this->seriesLastmodFallback($catalog);
            foreach ($catalog['series'] ?? [] as $series) {
                if (! is_array($series) || empty($series['path']) || empty($series['indexable']) || ! SeriesCatalog::hasListedFilms($series)) {
                    continue;
                }
                $hasNowPlaying = false;
                foreach ($series['films'] ?? [] as $film) {
                    if (is_array($film) && isset($nowPlayingIds[(string) ($film['id'] ?? '')])) {
                        $hasNowPlaying = true;
                        break;
                    }
                }
                $candidates[] = [
                    'path' => (string) $series['path'],
                    'date' => $this->seriesLastmod($series, $catalogLastmod),
                    'kind' => $hasNowPlaying ? 'series-now' : 'series',
                    'note' => '',
                ];
            }
        }

        return $candidates;
    }

    /**
     * 書き出し済みでインデックス可能なページだけを RSS 2.0 で載せる。返り値は最新項目の日時。
     * feed.xml 自体は sitemap.xml には載せない（ページではないため）。
     *
     * @param  list<array{path: string, date: ?string, kind: string, note: string}>  $candidates
     */
    private function exportFeed(string $output, array $candidates, int $limit = 20, int $movieLimit = 12): ?string
    {
        $baseUrl = rtrim(config('app.url'), '/');
        $byKind = ['now' => [], 'movie' => [], 'series-now' => [], 'series' => []];
        $seen = [];
        foreach ($candidates as $candidate) {
            $path = (string) ($candidate['path'] ?? '');
            $kind = (string) ($candidate['kind'] ?? '');
            $date = $this->clampAtomTimestamp($this->atomTimestamp($candidate['date'] ?? null));
            $link = $baseUrl.$path;
            // 同じ URL は最初の候補だけ載せる（item の重複を作らない）。
            if ($path === '' || ! isset($byKind[$kind]) || $date === null || isset($seen[$link])) {
                continue;
            }
            $page = $this->feedPageMeta($output, $baseUrl, $path);
            if ($page === null) {
                continue;
            }
            $seen[$link] = true;
            $byKind[$kind][] = [
                'title' => $page['title'],
                'link' => $link,
                'date' => $date,
                'body' => trim(($candidate['note'] ?? '').$page['description']),
            ];
        }

        $newestFirst = function (array $a, array $b): int {
            return strcmp($b['date'], $a['date']) ?: strcmp($a['link'], $b['link']);
        };
        foreach ($byKind as &$group) {
            usort($group, $newestFirst);
        }
        unset($group);

        $items = array_merge($byKind['now'], array_slice($byKind['movie'], 0, $movieLimit));
        $series = array_merge($byKind['series-now'], $byKind['series']);
        $items = array_merge($items, array_slice($series, 0, max(0, $limit - count($items))));
        $items = array_slice($items, 0, $limit);
        usort($items, $newestFirst);

        // 重複排除は上でエンコード前の URL で済ませ、出力だけパスをパーセントエンコードする。
        $entries = '';
        foreach ($items as $item) {
            $link = $this->encodeUrlPath($item['link']);
            $entries .= "    <item>\n"
                .'      <title>'.$this->h($item['title'])."</title>\n"
                .'      <link>'.$this->h($link)."</link>\n"
                .'      <guid isPermaLink="false">'.$this->h($link.'#'.$item['date'])."</guid>\n"
                .'      <pubDate>'.$this->h(Carbon::parse($item['date'])->toRfc2822String())."</pubDate>\n"
                .'      <description>'.$this->h($item['body'])."</description>\n"
                ."    </item>\n";
        }

        $now = now('Asia/Tokyo')->toRfc2822String();
        $eBase = $this->h($this->encodeUrlPath($baseUrl));
        File::put($output.'/feed.xml', <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
  <channel>
    <title>MUBIRAN 公開中の興行収入</title>
    <link>{$eBase}/now/</link>
    <description>公開中作品の興行収入の更新と、映画シリーズ・ブランドの累計興行収入ページの更新</description>
    <language>ja</language>
    <lastBuildDate>{$now}</lastBuildDate>
    <atom:link href="{$eBase}/feed.xml" rel="self" type="application/rss+xml"/>
{$entries}  </channel>
</rss>

XML);

        return $items === [] ? null : $items[0]['date'];
    }

    /**
     * sitemap.xml / feed.xml / canonical・og:url・JSON-LD 用に、URL のパス部分だけを UTF-8 でパーセントエンコードする。
     * スキーム・ホストと「/」はそのまま。すでに %XX になっている箇所は触らないので二重エンコードしない。
     * 「%」の後ろが16進2桁でないときだけ %25 にする。ASCII の安全な文字だけの URL は変わらない。
     */
    private function encodeUrlPath(string $url): string
    {
        return UrlPath::encode($url);
    }

    /**
     * 書き出し済み HTML から title / description を読む。存在しない・noindex・canonical 不一致のページは null。
     *
     * @return array{title: string, description: string}|null
     */
    private function feedPageMeta(string $output, string $baseUrl, string $path): ?array
    {
        if (! str_starts_with($path, '/') || ! str_ends_with($path, '/') || str_contains($path, '..')) {
            return null;
        }
        $file = $output.$path.'index.html';
        if (! File::isFile($file)) {
            return null;
        }
        $html = (string) File::get($file);
        $attr = function (string $pattern) use ($html): ?string {
            return preg_match($pattern, $html, $m) ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
        };
        $robots = $attr('/<meta name="robots" content="([^"]*)"/u');
        if ($robots === null || str_contains(strtolower($robots), 'noindex')) {
            return null;
        }
        // canonical は sitemap.xml と同じパーセントエンコード表記で出している。
        if ($attr('/<link rel="canonical" href="([^"]*)"/u') !== $this->encodeUrlPath($baseUrl.$path)) {
            return null;
        }
        $title = trim((string) $attr('/<title>([^<]*)<\/title>/u'));
        $title = trim((string) preg_replace('/\s*[|｜]\s*MUBIRAN$/u', '', $title));
        if ($title === '') {
            return null;
        }

        return [
            'title' => $title,
            'description' => trim((string) $attr('/<meta name="description" content="([^"]*)"/u')),
        ];
    }

    /**
     * @param  array<string, mixed>  $globalInsights
     * @param  array<string, mixed>  $japanInsights
     */
    private function exportNowPage(string $output, array $globalInsights, array $japanInsights, ?string $nowJapanUpdatedAt = null, ?string $nowGlobalUpdatedAt = null): void
    {
        File::ensureDirectoryExists($output.'/now/global');
        File::put($output.'/now/index.html', $this->indexHtml('/now/', [], null, $this->nowPayload($japanInsights, $nowJapanUpdatedAt)));
        File::put($output.'/now/global/index.html', $this->indexHtml('/now/global/', [], null, $this->nowPayload($globalInsights, $nowGlobalUpdatedAt, true)));
    }

    /**
     * @param  list<array<string, mixed>>  $japan
     */
    private function exportJapanRankingPage(string $output, array $japan, ?string $updatedAt): void
    {
        File::ensureDirectoryExists($output.'/japan');
        File::put($output.'/japan/index.html', $this->indexHtml('/japan/', $japan, $updatedAt));
        foreach (array_keys(self::JAPAN_ORIGIN_PAGES) as $origin) {
            File::ensureDirectoryExists($output.'/japan/'.$origin);
            File::put(
                $output.'/japan/'.$origin.'/index.html',
                $this->indexHtml('/japan/'.$origin.'/', $this->japanOriginMovies($japan, $origin), $updatedAt, null, count($japan)),
            );
        }
    }

    /**
     * 日本ランキングから邦画・洋画だけを抜き出し、順位を1から振り直す（JS の絞り込みと同じ順位）。
     *
     * @param  list<array<string, mixed>>  $japan
     * @return list<array<string, mixed>>
     */
    private function japanOriginMovies(array $japan, string $origin): array
    {
        $movies = array_values(array_filter($japan, fn (array $movie): bool => ($movie['origin'] ?? null) === $origin));
        foreach ($movies as $index => $movie) {
            $movies[$index]['rank'] = $index + 1;
        }

        return $movies;
    }

    /**
     * /japan/hoga/ のようなパスなら、JAPAN_ORIGIN_PAGES のキー。
     */
    private function japanOriginFromPath(string $path): ?string
    {
        if (preg_match('#^/japan/([a-z]+)/?$#', $path, $matches) !== 1) {
            return null;
        }

        return isset(self::JAPAN_ORIGIN_PAGES[$matches[1]]) ? $matches[1] : null;
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function movieHistoryHtml(array $movie, bool $isJapan): string
    {
        $sections = [$this->rankingRaceSection($movie, $isJapan)];

        $milestones = $this->milestonesHtml($movie, $isJapan);
        $trajectory = $this->trajectorySection($movie, $isJapan, $milestones);
        if ($trajectory !== '') {
            $sections[] = $trajectory;
        } elseif ($milestones !== '') {
            $sections[] = '<section class="movie-section"><h2>到達スピード</h2>'.$milestones.'</section>';
        }

        $html = implode('', $sections);
        if ($html === '') {
            return '';
        }

        return $html.'<p class="movie-data-note"><span>発表ベースの記録です。</span><span>チケット料金のインフレは未調整です。</span></p>';
    }

    /**
     * 大台を超えた日。グラフのすぐ上に出す。
     *
     * @param  array<string, mixed>  $movie
     */
    private function milestonesHtml(array $movie, bool $isJapan): string
    {
        $items = [];
        foreach ($movie['pageHistory']['milestones'] ?? [] as $milestone) {
            if (! is_array($milestone) || ! isset($milestone['threshold'])) {
                continue;
            }
            $amount = number_format((int) $milestone['threshold'] / 100_000_000).($isJapan ? '億円' : '億ドル');
            $days = $milestone['daysToReach'] ?? null;
            $items[] = '<li><strong>'.$this->h($amount).'</strong>'
                .($days !== null ? '公開'.(int) $days.'日目に突破' : '突破').'</li>';
        }

        return $items === [] ? '' : '<ul class="movie-milestones">'.implode('', $items).'</ul>';
    }

    /**
     * ランキングで前後にいる作品。ランキング外の作品は null。
     *
     * @param  array<string, mixed>  $movie
     * @return array{rows: list<array<string, mixed>>, passedCount: int}|null
     */
    private function rankingRace(array $movie, bool $isJapan): ?array
    {
        $delta = (int) ($movie['momentum']['delta'] ?? 0);
        $previous = $delta > 0 && $this->isClimbing($movie)
            ? (int) ($movie['boxOffice'] ?? 0) - $delta
            : null;

        return RankingRace::build(
            (string) ($movie['id'] ?? ''),
            $this->relatedIndexes[$isJapan ? 'rankingJapan' : 'rankingGlobal'] ?? [],
            $previous,
        );
    }

    /**
     * 公開中で、この1週間に興収が増えたか。古い伸びを「今のペース」として見せないための条件。
     *
     * @param  array<string, mixed>  $movie
     */
    private function isClimbing(array $movie): bool
    {
        $increasedAt = $movie['pageHistory']['grossIncreasedAt'] ?? null;
        if (empty($movie['isActive']) || ! is_string($increasedAt) || $increasedAt === '') {
            return false;
        }

        try {
            return Carbon::parse($increasedAt)->greaterThanOrEqualTo(now()->subDays(self::CLIMBING_WITHIN_DAYS));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 「順位の階段」。前後の作品をポスターで並べ、次に抜く作品との差を見せる。
     *
     * @param  array<string, mixed>  $movie
     */
    private function rankingRaceSection(array $movie, bool $isJapan): string
    {
        $next = $movie['pageHistory']['nextToOvertake'] ?? null;
        $hasNext = is_array($next) && ! empty($next['title']) && ! empty($next['remainingLabel']);
        $race = $this->rankingRace($movie, $isJapan);
        if (! $hasNext && $race === null) {
            return '';
        }

        $lead = '';
        if ($hasNext) {
            $lead = '<p class="movie-race-lead">あと<strong>'.$this->h((string) $next['remainingLabel']).'</strong>で'
                .'<a href="/movies/'.$this->h((string) ($next['key'] ?? '')).'/">『'.$this->h((string) $next['title']).'』</a>'
                .(is_numeric($next['rank'] ?? null) ? 'を抜いて第'.(int) $next['rank'].'位' : 'を抜く')
                .'</p>';
        }

        $notes = [];
        if (($race['passedCount'] ?? 0) > 0) {
            $notes[] = '前回の発表から'.$race['passedCount'].'作品を抜きました。';
        }
        $pace = $hasNext ? $this->overtakePaceText($movie, $next) : '';
        if ($pace !== '') {
            $notes[] = $pace;
        }

        return '<section class="movie-section movie-race">'
            .'<h2>'.($hasNext ? '次に抜く作品' : '歴代ランキングでの位置').'</h2>'
            .$lead
            .($notes !== [] ? '<p class="movie-race-note">'.$this->h(implode('', $notes)).'</p>' : '')
            .($race !== null ? $this->raceStepsHtml($race['rows'], $isJapan) : '')
            .'</section>';
    }

    /**
     * 今のペースで次の作品に届く時期。ペースは落ちていくので、近いときだけ書く。
     * 金額は最後に増えた日のものなので、そこから今日までの日数を引く。
     *
     * @param  array<string, mixed>  $movie
     * @param  array<string, mixed>  $next
     */
    private function overtakePaceText(array $movie, array $next): string
    {
        $momentum = is_array($movie['momentum'] ?? null) ? $movie['momentum'] : [];
        $delta = (int) ($momentum['delta'] ?? 0);
        $remaining = (int) ($next['remaining'] ?? 0);
        if ($delta <= 0 || $remaining <= 0 || empty($momentum['dailyPaceLabel']) || ! $this->isClimbing($movie)) {
            return '';
        }

        $interval = max(1, (int) ($momentum['daysSincePrev'] ?? 1));
        $elapsed = max(0, (int) floor(Carbon::parse($movie['pageHistory']['grossIncreasedAt'])->diffInDays(now())));
        $days = (int) ceil($remaining * $interval / $delta);
        if ($days <= max($interval, $elapsed)) {
            return 'この伸びが続けば、次の発表で追い抜きそうです。';
        }

        return $days - $elapsed <= self::OVERTAKE_PACE_MAX_DAYS
            ? $momentum['dailyPaceLabel'].'の今のペースなら、あと'.($days - $elapsed).'日ほどで追い抜きそうです。'
            : '';
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function raceStepsHtml(array $rows, bool $isJapan): string
    {
        $count = count($rows);
        $items = '';
        foreach ($rows as $index => $row) {
            $class = 'movie-step'
                .($row['isSelf'] ? ' is-self' : '')
                .($row['isPassed'] ? ' is-passed' : '')
                .($row['isFar'] ? ' is-far' : '');
            $title = $this->h($row['title']);
            $gap = Insights::formatAmount(abs($row['gap']), $isJapan);
            $gapLabel = match (true) {
                $row['isSelf'] => 'この作品',
                (float) $gap === 0.0 => 'ほぼ同じ',
                $row['isPassed'] => '抜いた',
                $row['gap'] > 0 => 'あと'.$gap,
                default => $gap.'下',
            };
            $body = $this->posterThumb($row['posterUrl'])
                .'<span class="movie-step-block">'
                .'<span class="movie-step-rank">'.$row['rank'].'<small>位</small></span>'
                .'<span class="movie-step-title">'.$title.'</span>'
                .'<span class="movie-step-revenue">'.$this->h((string) $row['revenue']).'</span>'
                .'<span class="movie-step-gap">'.$this->h($gapLabel).'</span>'
                .'</span>';
            $items .= '<li class="'.$class.'" style="--step:'.($count - 1 - $index).'"'.($row['isSelf'] ? ' aria-current="true"' : '').'>'
                .($row['isSelf'] ? '<span class="movie-step-link">'.$body.'</span>' : '<a class="movie-step-link" href="'.$this->h($row['href']).'">'.$body.'</a>')
                .'</li>';
        }

        return '<ol class="movie-steps">'.$items.'</ol>';
    }

    /** 作品名をすぐそばに文字で出す所で使う、飾りのポスター。 */
    private function posterThumb(?string $url): string
    {
        return $url
            ? '<img class="movie-thumb" src="'.$this->h($url).'" alt="" width="342" height="513" loading="lazy" decoding="async">'
            : '<span class="movie-thumb is-empty"></span>';
    }

    /**
     * 公開中の作品だけを比較対象にする。累計が大きい順。
     *
     * @param  array<string, mixed>  $insights
     * @return list<array{key: string, title: string, color: string, points: list<array{at: string, ts: int, day: int, boxOffice: int}>}>
     */
    private function buildActiveSeries(array $insights, bool $isJapan): array
    {
        $series = [];
        foreach ($insights['movies'] ?? [] as $key => $insight) {
            if (! is_array($insight) || empty($insight['isActive'])) {
                continue;
            }
            [$chartDate, $chartPrecision] = $this->chartOrigin($insight);
            $points = $this->chartRows(
                $insight['sparkline'] ?? [],
                $chartDate,
                $chartPrecision,
                $isJapan,
            );
            if (count($points) < 2 || ($points[0]['day'] ?? null) === null) {
                continue;
            }
            $series[] = [
                'key' => (string) $key,
                'title' => (string) ($insight['title'] ?? $key),
                'color' => '',
                'points' => $points,
            ];
        }

        usort($series, fn (array $a, array $b) => $this->lastChartValue($b['points']) <=> $this->lastChartValue($a['points']));
        foreach ($series as $index => $item) {
            $series[$index]['color'] = self::COMPARE_COLORS[$index % count(self::COMPARE_COLORS)];
        }

        return $series;
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function trajectorySection(array $movie, bool $isJapan, string $milestones = ''): string
    {
        $history = is_array($movie['pageHistory'] ?? null) ? $movie['pageHistory'] : [];
        $self = $this->chartRows(
            $history['sparkline'] ?? [],
            $history['releaseDate'] ?? ($movie['releaseDate'] ?? null),
            $history['releaseDatePrecision'] ?? ($movie['releaseDatePrecision'] ?? null),
            $isJapan,
        );
        $solo = $this->responsiveChart($self, [], $isJapan, 'solo', (string) ($movie['title'] ?? 'この作品'));
        if ($solo === '') {
            return '';
        }

        $fromRelease = ($self[0]['day'] ?? null) !== null;
        $soloZoomed = str_contains($solo, 'data-y-zoomed="1"');
        $soloPanel = '<div class="movie-chart-panel" data-chart="solo">'.$solo
            .$this->chartCaptionHtml($fromRelease, $soloZoomed).'</div>';
        $table = $this->trajectoryTable($self, $isJapan);

        $others = [];
        if (! empty($movie['isActive']) && $fromRelease) {
            $selfKey = (string) ($history['seriesKey'] ?? $movie['id'] ?? '');
            $selfTitle = (string) ($movie['title'] ?? '');
            foreach ($this->activeSeries[$isJapan ? 'japan' : 'global'] as $item) {
                if ($item['key'] === $selfKey || $item['title'] === $selfTitle) {
                    continue;
                }
                $others[] = $item;
            }
        }

        $compare = ($others === [] || ! $this->chartRangesOverlap($self, $others))
            ? ''
            : $this->responsiveChart($self, $others, $isJapan, 'compare', (string) ($movie['title'] ?? 'この作品'));
        if ($compare === '') {
            return '<section class="movie-section movie-trajectory"><h2>興収の推移</h2>'.$milestones.$soloPanel.$table.'</section>';
        }

        $legend = '<p class="movie-chart-legend"><span class="movie-chart-key is-self">'
            .$this->h((string) ($movie['title'] ?? 'この作品')).'</span>';
        foreach (array_slice($others, 0, 8) as $item) {
            $legend .= '<span class="movie-chart-key" style="--swatch:'.$this->h($item['color']).'">'
                .$this->h($item['title']).'</span>';
        }
        $legend .= '</p>';

        return '<section class="movie-section movie-trajectory">'
            .'<input class="movie-chart-mode" type="radio" name="chartMode" id="chartSolo" checked>'
            .'<input class="movie-chart-mode" type="radio" name="chartMode" id="chartCompare">'
            .'<div class="movie-chart-head"><h2>興収の推移</h2>'
            .'<span class="movie-chart-tabs">'
            .'<label for="chartSolo">この作品</label>'
            .'<label for="chartCompare">公開中と比較</label>'
            .'</span></div>'
            .$milestones
            .$soloPanel
            .'<div class="movie-chart-panel" data-chart="compare">'.$compare.$legend
            .$this->chartCaptionHtml(true, str_contains($compare, 'data-y-zoomed="1"'), true)
            .'</div>'.$table.'</section>';
    }

    /**
     * 同じグラフを広い画面用と狭い画面用の2つの縦横比で書き出し、CSS で片方だけ見せる。
     * 1つを縮めると、スマホで文字が読めなくなるか横スクロールが要るため。
     *
     * @param  list<array{at: string, ts: int, day: int|null, boxOffice: int}>  $self
     * @param  list<array{key: string, title: string, color: string, points: list<array{at: string, ts: int, day: int|null, boxOffice: int}>}>  $others
     */
    private function responsiveChart(array $self, array $others, bool $isJapan, string $id, string $selfTitle): string
    {
        return $this->chartSvg($self, $others, $isJapan, $id, $selfTitle)
            .$this->chartSvg($self, $others, $isJapan, $id.'-narrow', $selfTitle, true);
    }

    /**
     * グラフでは差が小さく見える変化も、日数と累計の対応で読めるようにする。
     *
     * @param  list<array{at: string, ts: int, day: int|null, boxOffice: int}>  $rows
     */
    private function trajectoryTable(array $rows, bool $isJapan): string
    {
        if (count($rows) < 2) {
            return '';
        }

        $fromRelease = $this->chartHasDays($rows);
        $origin = Carbon::createFromTimestamp((int) $rows[0]['ts'])->timezone('Asia/Tokyo')->startOfDay();
        $lines = [];
        $previous = null;
        $lastIndex = array_key_last($rows);
        $amounts = array_column($rows, 'boxOffice');
        $maxDelta = max(array_map(fn (int $next, int $before): int => $next - $before, array_slice($amounts, 1), array_slice($amounts, 0, -1)));

        foreach ($rows as $index => $row) {
            $at = Carbon::createFromTimestamp((int) $row['ts'])->timezone('Asia/Tokyo');
            if ($fromRelease) {
                $day = (int) $row['day'];
                $dayLabel = $this->chartDayAxisLabel($day) ?? '—';
            } else {
                $day = (int) floor(($at->copy()->startOfDay()->getTimestamp() - $origin->getTimestamp()) / 86400);
                $dayLabel = $day === 0 ? '初日' : $day.'日';
            }

            $bar = '';
            if ($previous === null) {
                $deltaLabel = '—';
                $deltaClass = '';
            } else {
                $delta = (int) $row['boxOffice'] - (int) $previous['boxOffice'];
                if ($delta > 0) {
                    $deltaLabel = Insights::formatDelta($delta, $isJapan);
                    $deltaClass = ' is-up';
                    $bar = '<span class="movie-chart-bar" style="width:'.sprintf('%.1f', $delta / $maxDelta * 100).'%"></span>';
                } elseif ($delta < 0) {
                    $deltaLabel = '—';
                    $deltaClass = '';
                } else {
                    $deltaLabel = '±0';
                    $deltaClass = '';
                }
            }

            $lines[] = '<tr'.($index === $lastIndex ? ' class="is-latest"' : '').'>'
                .'<th scope="row">'.$this->h($at->format('Y/n/j')).'</th>'
                .'<td>'.$this->h($dayLabel).'</td>'
                .'<td class="is-amount">'.$this->h(Insights::formatAmount((int) $row['boxOffice'], $isJapan)).'</td>'
                .'<td class="is-delta'.$deltaClass.'">'.$this->h($deltaLabel).$bar.'</td>'
                .'</tr>';
            $previous = $row;
        }

        $body = implode('', array_reverse($lines));

        return '<details class="movie-records"><summary>発表ごとの記録（'.count($rows).'回分）</summary>'
            .'<div class="movie-chart-table-wrap">'
            .'<table class="movie-chart-table">'
            .'<caption>増分は前回発表との差。</caption>'
            .'<thead><tr>'
            .'<th scope="col">発表日</th>'
            .'<th scope="col">'.($fromRelease ? '公開日数' : '経過日数').'</th>'
            .'<th scope="col">累計</th>'
            .'<th scope="col">増分</th>'
            .'</tr></thead><tbody>'.$body.'</tbody></table></div></details>';
    }

    /**
     * @param  list<array{at?: string, boxOffice?: int}>  $points
     */
    private function trajectorySvg(array $points, bool $isJapan, ?string $releaseDate = null): string
    {
        return $this->chartSvg($this->chartRows($points, $releaseDate, $releaseDate ? 'day' : null, $isJapan), [], $isJapan, 'test');
    }

    /**
     * @param  list<array{at: string, ts: int, day: int|null, boxOffice: int}>  $self
     * @param  list<array{key: string, title: string, color: string, points: list<array{at: string, ts: int, day: int|null, boxOffice: int}>}>  $others
     */
    private function chartSvg(array $self, array $others, bool $isJapan, string $id, string $selfTitle = '', bool $narrow = false): string
    {
        if (count($self) < 2) {
            return '';
        }

        $selfValues = array_column($self, 'boxOffice');
        if (min($selfValues) === max($selfValues)) {
            return '';
        }

        $useDays = $this->chartHasDays($self);
        foreach ($others as $other) {
            if (! $this->chartHasDays($other['points'])) {
                return '';
            }
        }

        $peak = max($selfValues);
        $floor = min($selfValues);
        if ($useDays) {
            $days = array_map(fn (array $row) => (int) $row['day'], $self);
            foreach ($others as $other) {
                $days = array_merge($days, array_map(fn (array $row) => (int) $row['day'], $other['points']));
                $peak = max($peak, max(array_column($other['points'], 'boxOffice')));
                $floor = min($floor, min(array_column($other['points'], 'boxOffice')));
            }
            $xMin = $others === [] ? min(array_map(fn (array $row) => (int) $row['day'], $self)) : 0;
            $xMax = max($days);
        } else {
            $xs = array_column($self, 'ts');
            foreach ($others as $other) {
                $xs = array_merge($xs, array_column($other['points'], 'ts'));
                $peak = max($peak, max(array_column($other['points'], 'boxOffice')));
                $floor = min($floor, min(array_column($other['points'], 'boxOffice')));
            }
            $xMin = min($xs);
            $xMax = max($xs);
        }
        if ($xMax === $xMin) {
            $xMax = $xMin + 1;
        }

        [$yMin, $yMax, $yTicks, $yZoomed] = $this->chartYDomain($floor, $peak, $isJapan);
        $yTickLabels = array_map(
            fn (float $tick): string => $this->chartAxisAmount($tick, $isJapan),
            $yTicks,
        );

        $width = $narrow ? 320 : 640;
        // 線グラフの高さ。棒があるときは、その下に棒の段を足す
        $lineHeight = $narrow ? 230 : 236;
        $paces = $others === [] ? $this->chartPaces($self) : [];
        $height = $lineHeight + ($paces === [] ? 0 : self::CHART_PACE_HEIGHT);
        $padL = $narrow ? 40.0 : 62.0;
        foreach ($yTickLabels as $label) {
            $padL = max($padL, $this->chartLabelWidth($label) + ($narrow ? 12 : 16));
        }
        $padR = $narrow ? 10 : 18;
        $padT = 28;
        $padB = 36;
        $plotW = $width - $padL - $padR;
        $plotH = $lineHeight - $padT - $padB;
        $baseY = $padT + $plotH;
        $xRight = $padL + $plotW;
        $xPos = fn (int|float $x): float => $padL + (($x - $xMin) / ($xMax - $xMin)) * $plotW;
        $yPos = function (int|float $value) use ($padT, $plotH, $yMin, $yMax): float {
            $span = $yMax - $yMin;
            if ($span <= 0.0) {
                return $padT + $plotH / 2;
            }

            return $padT + (1 - (($value - $yMin) / $span)) * $plotH;
        };
        $xOf = fn (array $row): float => $xPos($useDays ? (int) $row['day'] : (int) $row['ts']);

        $guides = '';
        foreach ($yTicks as $index => $threshold) {
            $gy = $yPos($threshold);
            $guides .= sprintf(
                '<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" class="movie-chart-guide"/>',
                $padL,
                $gy,
                $xRight,
                $gy,
            );
            $guides .= '<text x="'.sprintf('%.1f', $padL - 8).'" y="'.sprintf('%.1f', $gy + 3.5)
                .'" text-anchor="end" class="movie-chart-guide-label">'
                .$this->h($yTickLabels[$index]).'</text>';
        }

        $othersSvg = '';
        foreach ($others as $index => $other) {
            $color = $other['color'] ?: self::COMPARE_COLORS[$index % count(self::COMPARE_COLORS)];
            $points = [];
            foreach ($other['points'] as $row) {
                $points[] = sprintf('%.1f,%.1f', $xOf($row), $yPos($row['boxOffice']));
            }
            $othersSvg .= '<g class="movie-chart-other-g" style="color:'.$this->h($color).'">'
                .'<polyline class="movie-chart-other-hit" points="'.implode(' ', $points).'"/>'
                .'<polyline class="movie-chart-other" points="'.implode(' ', $points).'"/>'
                .'</g>';
        }

        $coords = [];
        $dots = '';
        foreach ($self as $row) {
            $px = $xOf($row);
            $py = $yPos($row['boxOffice']);
            $coords[] = sprintf('%.1f,%.1f', $px, $py);
            $dots .= sprintf('<circle cx="%.1f" cy="%.1f" r="%.1f" class="movie-chart-dot"/>', $px, $py, self::CHART_DOT_RADIUS);
        }
        $valueLabels = ($others === [] && count($self) <= 12)
            ? $this->chartValueLabels($self, $xOf, $yPos, $padL, $plotW, $width, $lineHeight, $isJapan)
            : '';
        $lastRow = $self[array_key_last($self)];
        $lastX = $xOf($lastRow);
        $lastY = $yPos($lastRow['boxOffice']);
        $dots .= sprintf('<circle cx="%.1f" cy="%.1f" r="%.1f" class="movie-chart-dot is-last"/>', $lastX, $lastY, self::CHART_DOT_LAST_RADIUS);

        $polyline = implode(' ', $coords);
        $area = 'M '.sprintf('%.1f,%.1f', $xOf($self[0]), $baseY)
            .' L '.$polyline
            .' L '.sprintf('%.1f,%.1f', $lastX, $baseY).' Z';

        $announceDates = $others === [];
        $xTicks = $announceDates
            ? $this->chartAnnouncementTicks($self, $useDays, $xOf, $padL, $xRight)
            : $this->chartXTicks($self, $others, $useDays);
        $axis = '<line x1="'.sprintf('%.1f', $padL).'" y1="'.sprintf('%.1f', $baseY)
            .'" x2="'.sprintf('%.1f', $xRight).'" y2="'.sprintf('%.1f', $baseY).'" class="movie-chart-baseline"/>';
        foreach ($xTicks as $tick) {
            $tx = $xPos($tick['x']);
            $anchor = 'middle';
            if ($tx <= $padL + 8) {
                $anchor = 'start';
            } elseif ($tx >= $xRight - 8) {
                $anchor = 'end';
            }
            $axis .= '<text x="'.sprintf('%.1f', $tx).'" y="'.($height - 10).'" text-anchor="'.$anchor.'" class="movie-chart-axis">'
                .$this->h($tick['label']).'</text>';
        }

        $fillId = 'chartFill-'.$this->h($id);
        $defs = '<defs><linearGradient id="'.$fillId.'" x1="0" y1="0" x2="0" y2="1">'
            .'<stop offset="0%" stop-color="#FFD700" stop-opacity="0.32"/>'
            .'<stop offset="100%" stop-color="#FFD700" stop-opacity="0"/>'
            .'</linearGradient></defs>';

        $chartClass = $others === [] ? 'movie-chart' : 'movie-chart is-compare';
        $aria = $yZoomed
            ? '興行収入の推移。縦軸は0からではなく、変化が見える範囲に拡大'
            : '興行収入の推移';
        if ($paces !== []) {
            $aria .= '。下の棒は1日あたりの伸び';
        }
        $svg = '<svg class="'.$chartClass.'" viewBox="0 0 '.$width.' '.$height.'" role="img" aria-label="'.$aria.'">'
            .$defs
            .$guides
            .'<path class="movie-chart-area" fill="url(#'.$fillId.')" d="'.$area.'"/>'
            .$othersSvg
            .'<polyline class="movie-chart-line" pathLength="1" points="'.$polyline.'"/>'
            .$dots
            .$valueLabels
            .$this->chartPaceSvg($paces, $xOf, $baseY, $padL, $isJapan)
            .$axis
            .'</svg>';

        $hits = $this->chartHitsHtml($self, $others, $selfTitle, $isJapan, $useDays, $announceDates, $xOf, $yPos, $width, $height);
        $zoomAttr = $yZoomed ? ' data-y-zoomed="1"' : '';

        return '<div class="movie-chart-frame '.($narrow ? 'is-narrow' : 'is-wide').'"'.$zoomAttr.'>'.$svg.$hits.'</div>';
    }

    /**
     * 発表と発表の間の、1日あたりの伸び。発表の間隔がばらばらでも勢いを比べられるよう、日数で割る。
     * 発表が続いた1〜2日だけ棒が跳ね上がらないよう、長い推移では1週間以上をまとめて1本にする。
     * 下方修正から戻っただけの分は、伸びに数えない。比べる相手が無い（2本未満の）ときは空。
     *
     * @param  list<array{at: string, ts: int, day: int|null, boxOffice: int}>  $rows
     * @return list<array{from: array<string, mixed>, to: array<string, mixed>, perDay: float}>
     */
    private function chartPaces(array $rows): array
    {
        if (count($rows) < 3) {
            return [];
        }

        $daysBetween = fn (array $from, array $to): int => max(1, (int) round((
            Carbon::createFromTimestamp((int) $to['ts'])->timezone('Asia/Tokyo')->startOfDay()->getTimestamp()
            - Carbon::createFromTimestamp((int) $from['ts'])->timezone('Asia/Tokyo')->startOfDay()->getTimestamp()
        ) / 86400));
        $lastRow = $rows[array_key_last($rows)];
        $minDays = $daysBetween($rows[0], $lastRow) > self::CHART_PACE_DAILY_SPAN ? 7 : 1;

        // 棒の区切りにする発表。最後の区切りから終わりまでが短すぎるときは、最後の棒に含める
        $edges = [$rows[0]];
        foreach (array_slice($rows, 1) as $row) {
            if ($daysBetween($edges[array_key_last($edges)], $row) >= $minDays) {
                $edges[] = $row;
            }
        }
        if ($edges[array_key_last($edges)]['ts'] !== $lastRow['ts']) {
            if (count($edges) > 1) {
                array_pop($edges);
            }
            $edges[] = $lastRow;
        }

        $paces = [];
        $peak = (int) $edges[0]['boxOffice'];
        for ($index = 1; $index < count($edges); $index++) {
            $gain = (int) $edges[$index]['boxOffice'] - $peak;
            $peak = max($peak, (int) $edges[$index]['boxOffice']);
            if ($gain > 0) {
                $paces[] = [
                    'from' => $edges[$index - 1],
                    'to' => $edges[$index],
                    'perDay' => $gain / $daysBetween($edges[$index - 1], $edges[$index]),
                ];
            }
        }

        return count($paces) >= 2 ? $paces : [];
    }

    /**
     * 「1日あたりの伸び」の棒。区切りの発表から次の区切りまでの幅に描き、上の線の傾きと見比べられるようにする。
     *
     * @param  list<array{from: array<string, mixed>, to: array<string, mixed>, perDay: float}>  $paces
     * @param  callable(array<string, mixed>): float  $xOf
     */
    private function chartPaceSvg(array $paces, callable $xOf, float $lineBaseY, float $padL, bool $isJapan): string
    {
        if ($paces === []) {
            return '';
        }

        $baseY = $lineBaseY + self::CHART_PACE_HEIGHT;
        $max = max(array_column($paces, 'perDay'));
        $last = array_key_last($paces);
        $bars = '';
        foreach ($paces as $index => $pace) {
            $x1 = $xOf($pace['from']);
            $x2 = $xOf($pace['to']);
            $inset = min(1.5, ($x2 - $x1) / 6);
            $barHeight = max(1.0, $pace['perDay'] / $max * self::CHART_PACE_BAR);
            $bars .= sprintf(
                '<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" class="movie-chart-pace%s"/>',
                $x1 + $inset,
                $baseY - $barHeight,
                max(0.5, $x2 - $x1 - $inset * 2),
                $barHeight,
                $index === $last ? ' is-last' : '',
            );
            $amount = $this->chartShortAmount((int) round($pace['perDay']), $isJapan);
            $label = '+'.$amount;
            // 「+」は半角で細いので、数字1つ分として足す
            if (preg_match('/[1-9]/', $label) === 1 && $x2 - $x1 >= $this->chartLabelWidth($amount) + 6.2) {
                $bars .= '<text x="'.sprintf('%.1f', ($x1 + $x2) / 2).'" y="'.sprintf('%.1f', $baseY - $barHeight - 5)
                    .'" text-anchor="middle" class="movie-chart-pace-label">'.$this->h($label).'</text>';
            }
        }

        return '<text x="'.sprintf('%.1f', $padL).'" y="'.sprintf('%.1f', $lineBaseY + 20).'" class="movie-chart-axis">1日あたりの伸び</text>'
            .'<line x1="'.sprintf('%.1f', $padL).'" y1="'.sprintf('%.1f', $baseY).'" x2="'.sprintf('%.1f', $xOf($paces[$last]['to'])).'" y2="'.sprintf('%.1f', $baseY).'" class="movie-chart-baseline"/>'
            .$bars;
    }

    /**
     * @param  list<array{at: string, ts: int, day: int|null, boxOffice: int}>  $self
     * @param  list<array{title: string, color: string, points: list<array{at: string, ts: int, day: int|null, boxOffice: int}>}>  $others
     * @param  callable(array<string, mixed>): float  $xOf
     * @param  callable(int): float  $yPos
     */
    private function chartHitsHtml(
        array $self,
        array $others,
        string $selfTitle,
        bool $isJapan,
        bool $useDays,
        bool $announceDates,
        callable $xOf,
        callable $yPos,
        int $width,
        int $height,
    ): string {
        $hits = '';
        $series = array_merge(
            [['title' => $selfTitle !== '' ? $selfTitle : 'この作品', 'color' => '#FFD700', 'points' => $self, 'self' => true]],
            array_map(fn (array $item) => $item + ['self' => false], $others),
        );
        foreach ($series as $item) {
            foreach ($item['points'] as $row) {
                $left = $xOf($row) / $width * 100;
                $top = $yPos($row['boxOffice']) / $height * 100;
                $dayLabel = $announceDates
                    ? $this->chartHitDateLabel($row)
                    : ($useDays
                        ? ($this->chartOpenDayPhrase(isset($row['day']) ? (int) $row['day'] : null) ?? $this->chartTsLabel((int) $row['ts']))
                        : $this->chartTsLabel((int) $row['ts']));
                $amount = Insights::formatAmount((int) $row['boxOffice'], $isJapan);
                $title = (string) $item['title'];
                $line = $item['self']
                    ? '累計 '.$amount
                    : '『'.$title.'』 '.$amount;
                // 端の点の吹き出しは画面の外へ出ないよう内側へ寄せる
                $edge = $left < 30 ? ' is-start' : ($left > 70 ? ' is-end' : '');
                $hits .= '<button type="button" class="movie-chart-hit'.($item['self'] ? ' is-self' : '').$edge.'" style="left:'
                    .sprintf('%.2f', $left).'%;--hit-top:'.sprintf('%.2f', $top).'%;--hit-color:'.$this->h((string) $item['color'])
                    .'" aria-label="'.$this->h($dayLabel.' '.$line).'">'
                    .'<span class="movie-chart-vline"></span>'
                    .'<span class="movie-chart-tip"><strong>'.$this->h($dayLabel).'</strong>'
                    .'<span>'.$this->h($line).'</span></span></button>';
            }
        }

        return '<div class="movie-chart-hits">'.$hits.'</div>';
    }

    /**
     * グラフを指やマウスでなぞると、いちばん近い発表の吹き出しを出す。点が詰まった所は1つずつ押せないため。
     * 「公開中と比較」は線が重なるので縦の近さも見る。動かない環境では、点を1つずつ押す今までの操作が残る。
     */
    private function chartTraceScript(): string
    {
        return <<<'HTML'
<script>
document.querySelectorAll('.movie-chart-hits').forEach(function (area) {
  var hits = Array.prototype.slice.call(area.children);
  var both = hits.some(function (hit) { return !hit.classList.contains('is-self'); });
  var active = null;
  function show(hit) {
    if (hit === active) return;
    if (active) active.classList.remove('is-active');
    active = hit;
    if (active) active.classList.add('is-active');
  }
  function trace(event) {
    var box = area.getBoundingClientRect();
    var best = null;
    var min = Infinity;
    hits.forEach(function (hit) {
      var dx = event.clientX - box.left - parseFloat(hit.style.left) / 100 * box.width;
      var dy = both ? event.clientY - box.top - parseFloat(hit.style.getPropertyValue('--hit-top')) / 100 * box.height : 0;
      var distance = dx * dx + dy * dy;
      if (distance < min) { min = distance; best = hit; }
    });
    show(best);
  }
  area.classList.add('is-traced');
  area.addEventListener('pointerdown', trace);
  area.addEventListener('pointermove', trace);
  area.addEventListener('pointercancel', function () { show(null); });
  area.addEventListener('pointerleave', function (event) { if (event.pointerType === 'mouse') show(null); });
  area.addEventListener('focusin', function (event) { show(event.target); });
  area.addEventListener('focusout', function () { show(null); });
  document.addEventListener('pointerdown', function (event) { if (!area.contains(event.target)) show(null); });
});
</script>
HTML;
    }

    /**
     * @return list<array{at: string, ts: int, day: int|null, boxOffice: int}>
     */
    private function chartRows(mixed $points, ?string $releaseDate = null, ?string $precision = null, bool $isJapan = false): array
    {
        if (! is_array($points)) {
            return [];
        }

        $rows = [];
        foreach ($points as $point) {
            if (! is_array($point) || ! isset($point['boxOffice'], $point['at'])) {
                continue;
            }
            try {
                $at = Carbon::parse((string) $point['at'])->timezone('Asia/Tokyo');
            } catch (\Throwable) {
                continue;
            }
            $rows[] = [
                'at' => (string) $point['at'],
                'ts' => $at->getTimestamp(),
                'day' => $this->chartDayNumber($releaseDate, $precision, $at),
                'boxOffice' => (int) $point['boxOffice'],
            ];
        }

        usort($rows, fn (array $a, array $b) => $a['ts'] <=> $b['ts']);

        return $this->collapseSameChartAmounts($this->collapseSameChartDates($rows), $isJapan);
    }

    /**
     * @param  list<array{at: string, ts: int, day: int|null, boxOffice: int}>  $rows
     * @return list<array{at: string, ts: int, day: int|null, boxOffice: int}>
     */
    private function collapseSameChartDates(array $rows): array
    {
        $byDay = [];
        foreach ($rows as $row) {
            $day = Carbon::createFromTimestamp((int) $row['ts'])->timezone('Asia/Tokyo')->format('Y-m-d');
            $previous = $byDay[$day] ?? null;
            if ($previous === null
                || (int) $row['ts'] > (int) $previous['ts']
                || ((int) $row['ts'] === (int) $previous['ts'] && (int) $row['boxOffice'] > (int) $previous['boxOffice'])
            ) {
                $byDay[$day] = $row;
            }
        }

        $collapsed = array_values($byDay);
        usort($collapsed, fn (array $a, array $b) => $a['ts'] <=> $b['ts']);

        return $collapsed;
    }

    /**
     * @param  list<array{at: string, ts: int, day: int|null, boxOffice: int}>  $rows
     * @return list<array{at: string, ts: int, day: int|null, boxOffice: int}>
     */
    private function collapseSameChartAmounts(array $rows, bool $isJapan): array
    {
        $collapsed = [];
        foreach ($rows as $row) {
            $previous = $collapsed === [] ? null : $collapsed[array_key_last($collapsed)];
            if ($previous && $this->chartShortAmount((int) $previous['boxOffice'], $isJapan) === $this->chartShortAmount((int) $row['boxOffice'], $isJapan)) {
                continue;
            }
            $collapsed[] = $row;
        }

        return $collapsed;
    }

    /**
     * グラフの公開日数は、リバイバルではなく作品の初公開日を起点にする。
     * 「公開当日」は実際の公開日と一致する点だけに付ける。
     *
     * @param  array<string, mixed>  $insight
     * @return array{0: ?string, 1: ?string}
     */
    private function chartOrigin(array $insight): array
    {
        return [$insight['releaseDate'] ?? null, $insight['releaseDatePrecision'] ?? null];
    }

    /**
     * 公開中比較は、公開からの日数が重なる作品同士だけにする。
     * 初公開から数年後に観測が始まった過去作を、新作の公開当日と並べない。
     *
     * @param  list<array{day: int|null}>  $self
     * @param  list<array{points: list<array{day: int|null}>}>  $others
     */
    private function chartRangesOverlap(array $self, array $others): bool
    {
        $selfRange = $this->chartDayRange($self);
        if ($selfRange === null) {
            return false;
        }

        foreach ($others as $other) {
            $otherRange = $this->chartDayRange($other['points'] ?? []);
            if ($otherRange === null) {
                continue;
            }
            if ($selfRange[0] <= $otherRange[1] && $otherRange[0] <= $selfRange[1]) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{day: int|null}>  $rows
     * @return array{0: int, 1: int}|null
     */
    private function chartDayRange(array $rows): ?array
    {
        $days = [];
        foreach ($rows as $row) {
            if ($row['day'] === null) {
                continue;
            }
            $days[] = (int) $row['day'];
        }
        if ($days === []) {
            return null;
        }

        return [min($days), max($days)];
    }

    private function chartDayNumber(?string $releaseDate, ?string $precision, Carbon $at): ?int
    {
        if (! $releaseDate || ($precision !== null && $precision !== 'day')) {
            return null;
        }

        try {
            $released = Carbon::parse($releaseDate)->timezone('Asia/Tokyo')->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        return (int) floor(($at->copy()->startOfDay()->getTimestamp() - $released->getTimestamp()) / 86400);
    }

    private function chartOpenDayPhrase(?int $day): ?string
    {
        if ($day === null || $day < 0) {
            return null;
        }

        return $day === 0 ? '公開当日' : '公開'.$day.'日';
    }

    private function chartDayAxisLabel(?int $day): ?string
    {
        if ($day === null || $day < 0) {
            return null;
        }

        return $day === 0 ? '当日' : $day.'日';
    }

    /**
     * @param  list<array{day: int|null}>  $rows
     */
    private function chartHasDays(array $rows): bool
    {
        foreach ($rows as $row) {
            if ($row['day'] === null) {
                return false;
            }
        }

        return $rows !== [];
    }

    /**
     * @param  list<array{at: string, ts: int, day: int|null, boxOffice: int}>  $self
     * @param  list<array{points: list<array{at: string, ts: int, day: int|null, boxOffice: int}>}>  $others
     * @return list<array{x: int, label: string}>
     */
    private function chartXTicks(array $self, array $others, bool $useDays): array
    {
        $values = [];
        foreach (array_merge([$self], array_column($others, 'points')) as $rows) {
            foreach ($rows as $row) {
                $values[] = $useDays ? (int) $row['day'] : (int) $row['ts'];
            }
        }
        $values = array_values(array_unique($values));
        sort($values);
        if ($values === []) {
            return [];
        }

        $picked = $this->spaceChartTicks($values);

        $ticks = [];
        foreach ($picked as $value) {
            $ticks[] = [
                'x' => $value,
                'label' => $useDays
                    ? ($this->chartDayAxisLabel($value) ?? $value.'日')
                    : $this->chartTsLabel($value),
            ];
        }

        return $ticks;
    }

    /**
     * 単体グラフの横軸は発表日。点ごとに日付を置き、ラベルが隣と重なるものだけ省く。
     *
     * @param  list<array{at: string, ts: int, day: int|null, boxOffice: int}>  $rows
     * @param  callable(array<string, mixed>): float  $xOf
     * @return list<array{x: int, label: string}>
     */
    private function chartAnnouncementTicks(array $rows, bool $useDays, callable $xOf, float $padL, float $xRight): array
    {
        if ($rows === []) {
            return [];
        }

        $withYear = $this->chartDatesSpanYears($rows);
        $candidates = [];
        foreach ($rows as $row) {
            $px = $xOf($row);
            $anchor = 'middle';
            if ($px <= $padL + 8) {
                $anchor = 'start';
            } elseif ($px >= $xRight - 8) {
                $anchor = 'end';
            }
            $label = $this->chartAnnouncementLabel((int) $row['ts'], $withYear);
            $candidates[] = [
                'x' => $useDays ? (int) $row['day'] : (int) $row['ts'],
                'label' => $label,
                'rect' => $this->chartLabelRect($px, 0, $this->chartLabelWidth($label), $anchor),
            ];
        }

        $last = count($candidates) - 1;
        $chosen = [0 => $candidates[0]];
        $placed = [$candidates[0]['rect']];
        if ($last > 0) {
            $chosen[$last] = $candidates[$last];
            $placed[] = $candidates[$last]['rect'];
        }
        for ($index = 1; $index < $last; $index++) {
            if ($this->chartRectsOverlap($candidates[$index]['rect'], $placed, 8)) {
                continue;
            }
            $chosen[$index] = $candidates[$index];
            $placed[] = $candidates[$index]['rect'];
        }
        ksort($chosen);

        $ticks = [];
        foreach ($chosen as $item) {
            $ticks[] = ['x' => $item['x'], 'label' => $item['label']];
        }

        return $ticks;
    }

    /**
     * @param  list<array{ts: int}>  $rows
     */
    private function chartDatesSpanYears(array $rows): bool
    {
        $first = Carbon::createFromTimestamp((int) $rows[0]['ts'])->timezone('Asia/Tokyo')->year;
        $last = Carbon::createFromTimestamp((int) $rows[array_key_last($rows)]['ts'])->timezone('Asia/Tokyo')->year;

        return $first !== $last;
    }

    private function chartAnnouncementLabel(int $ts, bool $withYear): string
    {
        return Carbon::createFromTimestamp($ts)
            ->timezone('Asia/Tokyo')
            ->format($withYear ? 'Y/n/j' : 'n/j');
    }

    /**
     * @param  array{ts: int, day: int|null}  $row
     */
    private function chartHitDateLabel(array $row): string
    {
        $label = $this->chartAnnouncementLabel((int) $row['ts'], true);
        if ($row['day'] === null) {
            return $label;
        }

        $open = $this->chartOpenDayPhrase(isset($row['day']) ? (int) $row['day'] : null);
        if ($open === null) {
            return $label;
        }

        return $label.'（'.$open.'）';
    }

    /**
     * 横軸ラベルが重ならないよう、値の間隔を空けて選ぶ。両端は必ず残す。
     *
     * @param  list<int>  $sorted
     * @return list<int>
     */
    private function spaceChartTicks(array $sorted, int $maxTicks = 6): array
    {
        if (count($sorted) <= 2) {
            return $sorted;
        }

        $first = $sorted[0];
        $last = $sorted[array_key_last($sorted)];
        $span = max(1, $last - $first);
        $minGap = $span / max(3, $maxTicks - 1);

        $picked = [$first];
        foreach (array_slice($sorted, 1, -1) as $value) {
            if (count($picked) >= $maxTicks - 1) {
                break;
            }
            if ($value - $picked[array_key_last($picked)] >= $minGap) {
                $picked[] = $value;
            }
        }

        $prev = $picked[array_key_last($picked)];
        if ($last - $prev < $minGap && count($picked) > 1) {
            $picked[array_key_last($picked)] = $last;
        } elseif ($last !== $prev) {
            $picked[] = $last;
        }

        return array_values(array_unique($picked));
    }

    /**
     * 累計が上の方に固まっているときは、0からの余白を省いて変化の幅に縦軸を寄せる。
     * 公開直後から大きく伸びる作品は、これまでのどおり 0 を下端にする。
     *
     * @return array{0: float, 1: float, 2: list<float>, 3: bool}
     */
    private function chartYDomain(int $floor, int $peak, bool $isJapan): array
    {
        $zeroMax = (float) max(1, (int) ceil($peak * 1.12));
        $span = $peak - $floor;
        $occupancy = $span / $zeroMax;
        if ($floor <= 0 || $occupancy >= 0.5) {
            $ticks = array_map('floatval', $this->chartYTicks((int) $zeroMax, $isJapan));

            return [0.0, $zeroMax, $ticks, false];
        }

        $unit = 100_000_000.0;
        $scale = $this->chartZoomScale($floor / $unit, $peak / $unit);

        return [
            $scale['min'] * $unit,
            $scale['max'] * $unit,
            array_map(fn (float $oku): float => $oku * $unit, $scale['ticks']),
            true,
        ];
    }

    /**
     * @return array{min: float, max: float, ticks: list<float>}
     */
    private function chartZoomScale(float $minOku, float $maxOku): array
    {
        $span = max(0.01, $maxOku - $minOku);
        $paddedMin = max(0.0, $minOku - $span * 0.18);
        $paddedMax = $maxOku + $span * 0.28;
        $rough = max(0.01, ($paddedMax - $paddedMin) / 4);
        $exponent = (int) floor(log10($rough));
        $magnitude = 10.0 ** $exponent;
        $best = null;

        foreach ([1.0, 2.0, 2.5, 5.0] as $base) {
            foreach ([$magnitude / 10, $magnitude, $magnitude * 10] as $mag) {
                $step = $base * $mag;
                if ($step <= 0.0 || $step >= ($paddedMax - $paddedMin)) {
                    continue;
                }
                $domainMin = $this->chartRoundOku(floor(($paddedMin + 1e-9) / $step) * $step);
                $domainMax = $this->chartRoundOku(ceil(($paddedMax - 1e-9) / $step) * $step);
                if ($domainMax <= $domainMin) {
                    $domainMax = $this->chartRoundOku($domainMin + $step);
                }
                if ($domainMin > $minOku - $span * 0.05) {
                    $domainMin = $this->chartRoundOku(max(0.0, $domainMin - $step));
                }
                if ($domainMax < $maxOku + $span * 0.1) {
                    $domainMax = $this->chartRoundOku($domainMax + $step);
                }
                $ticks = $this->chartTicksInclusive($domainMin, $domainMax, $step);
                $count = count($ticks);
                if ($count < 2 || $count > 8) {
                    continue;
                }
                $domainSpan = max(0.01, $domainMax - $domainMin);
                $slackPenalty = ($domainSpan > $span * 2.4 || $domainSpan < $span * 1.2) ? 2 : 0;
                $countPenalty = ($count < 3 || $count > 6) ? 3 : 0;
                $rank = [$slackPenalty, $countPenalty, abs($count - 4), $this->chartStepDecimals($step), -$step];
                if ($best === null || $rank < $best['rank']) {
                    $best = [
                        'rank' => $rank,
                        'min' => $domainMin,
                        'max' => $domainMax,
                        'ticks' => $ticks,
                    ];
                }
            }
        }

        if ($best === null) {
            return [
                'min' => $paddedMin,
                'max' => $paddedMax,
                'ticks' => [$this->chartRoundOku($minOku), $this->chartRoundOku($maxOku)],
            ];
        }

        return [
            'min' => $best['min'],
            'max' => $best['max'],
            'ticks' => $best['ticks'],
        ];
    }

    /**
     * @return list<float>
     */
    private function chartTicksInclusive(float $domainMin, float $domainMax, float $step): array
    {
        $first = (int) round($domainMin / $step);
        $last = (int) round($domainMax / $step);
        $ticks = [];
        for ($i = $first; $i <= $last; $i++) {
            $ticks[] = $this->chartRoundOku($i * $step);
        }

        return $ticks;
    }

    private function chartStepDecimals(float $step): int
    {
        $rounded = round($step, 6);
        if (abs($rounded - round($rounded)) < 1e-6) {
            return 0;
        }
        if (abs($rounded * 10 - round($rounded * 10)) < 1e-6) {
            return 1;
        }

        return 2;
    }

    private function chartRoundOku(float $oku): float
    {
        return round($oku, 4);
    }

    /**
     * @return list<int>
     */
    private function chartYTicks(int $yMax, bool $isJapan): array
    {
        $oku = $yMax / 100_000_000;
        if ($isJapan) {
            $step = $oku > 120 ? 50.0 : ($oku > 40 ? 20.0 : 10.0);
        } else {
            $step = $oku > 20 ? 5.0 : ($oku > 8 ? 2.0 : 1.0);
        }

        $ticks = [0];
        for ($value = $step; $value <= $oku + 0.001; $value += $step) {
            $ticks[] = (int) round($value * 100_000_000);
        }

        return $ticks;
    }

    private function chartCaptionHtml(bool $fromRelease, bool $zoomed, bool $compare = false): string
    {
        $text = $this->chartCaption($fromRelease, $zoomed, $compare);

        return $text === '' ? '' : '<p class="movie-chart-caption">'.$text.'</p>';
    }

    private function chartCaption(bool $fromRelease, bool $zoomed, bool $compare = false): string
    {
        $zoom = $zoomed ? '縦軸は変化が見える範囲に拡大しています。' : '';
        if ($compare) {
            return '公開日数を揃えて比較しています。'.$zoom;
        }
        if ($fromRelease) {
            return $zoom;
        }

        return '横軸は最初の観測からの日数です。'.$zoom;
    }

    /**
     * @return array{0: float, 1: 'start'|'middle'|'end'}
     */
    private function chartPointLabelPlacement(float $px, float $padL, float $plotW): array
    {
        if ($px <= $padL + 24) {
            return [$px + 8, 'start'];
        }
        if ($px >= $padL + $plotW * 0.82) {
            return [$px, 'end'];
        }

        return [$px, 'middle'];
    }

    /**
     * 点のすぐ上を優先し、丸点に乗るときは下、さらに上下へずらす。
     *
     * @return list<array{0: float, 1: float, 2: 'start'|'middle'|'end'}>
     */
    private function chartPointLabelCandidates(float $py, float $labelX, string $anchor): array
    {
        $candidates = [];
        foreach ([$py - 10, $py + 21, $py - 24, $py + 34] as $y) {
            $candidates[] = [$labelX, $y, $anchor];
        }

        return $candidates;
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $rect
     * @param  list<array{0: float, 1: float, 2: float}>  $dots
     */
    private function chartLabelHitsDots(array $rect, array $dots): bool
    {
        $x1 = $rect[0] - self::CHART_LABEL_STROKE;
        $y1 = $rect[1] - self::CHART_LABEL_STROKE;
        $x2 = $rect[2] + self::CHART_LABEL_STROKE;
        $y2 = $rect[3] + self::CHART_LABEL_STROKE;

        foreach ($dots as [$px, $py, $radius]) {
            $nearestX = min(max($px, $x1), $x2);
            $nearestY = min(max($py, $y1), $y2);
            $dx = $px - $nearestX;
            $dy = $py - $nearestY;
            $limit = $radius + self::CHART_LABEL_STROKE;
            if (($dx * $dx + $dy * $dy) < ($limit * $limit)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 点が近いときの数字は、上下にずらしても重なるものだけ省く。両端の数字は残す。
     * 縁取りが丸点に被る位置は使わない。
     *
     * @param  list<array{at: string, ts: int, day: int|null, boxOffice: int}>  $rows
     * @param  callable(array<string, mixed>): float  $xOf
     * @param  callable(int|float): float  $yPos
     */
    private function chartValueLabels(
        array $rows,
        callable $xOf,
        callable $yPos,
        float $padL,
        float $plotW,
        int $width,
        int $height,
        bool $isJapan,
    ): string {
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'px' => $xOf($row),
                'py' => $yPos((int) $row['boxOffice']),
                'text' => $this->chartShortAmount((int) $row['boxOffice'], $isJapan),
            ];
        }

        $last = count($items) - 1;
        $dots = [];
        foreach ($items as $index => $item) {
            $dots[] = [
                $item['px'],
                $item['py'],
                $index === $last ? self::CHART_DOT_LAST_RADIUS : self::CHART_DOT_RADIUS,
            ];
        }
        $order = [$last];
        if ($last > 0) {
            $order[] = 0;
        }
        for ($index = 1; $index < $last; $index++) {
            $order[] = $index;
        }

        $placed = [];
        $chosen = [];
        foreach ($order as $index) {
            $item = $items[$index];
            $labelWidth = $this->chartLabelWidth($item['text']) + 6;
            [$labelX, $anchor] = $this->chartPointLabelPlacement($item['px'], $padL, $plotW);
            $fit = null;
            $clearOfDots = null;
            foreach ($this->chartPointLabelCandidates($item['py'], $labelX, $anchor) as [$x, $y, $candidateAnchor]) {
                if ($y < 12 || $y > $height - 18) {
                    continue;
                }
                $rect = $this->chartLabelRect($x, $y, $labelWidth, $candidateAnchor);
                if ($rect[0] < -2 || $rect[2] > $width + 2 || $this->chartLabelHitsDots($rect, $dots)) {
                    continue;
                }
                if ($this->chartRectsOverlap($rect, $placed, 8)) {
                    if ($clearOfDots === null) {
                        $clearOfDots = [$x, $y, $candidateAnchor, $rect];
                    }

                    continue;
                }
                $fit = [$x, $y, $candidateAnchor, $rect];
                break;
            }
            if ($fit === null && ($index === 0 || $index === $last)) {
                $fit = $clearOfDots;
            }
            if ($fit === null && ($index === 0 || $index === $last)) {
                $y = max(12.0, $item['py'] - 10);
                $fit = [$labelX, $y, $anchor, $this->chartLabelRect($labelX, $y, $labelWidth, $anchor)];
            }
            if ($fit === null) {
                continue;
            }
            $placed[] = $fit[3];
            $chosen[$index] = $fit;
        }

        ksort($chosen);
        $svg = '';
        foreach ($chosen as $index => $fit) {
            $svg .= '<text x="'.sprintf('%.1f', $fit[0]).'" y="'.sprintf('%.1f', $fit[1])
                .'" text-anchor="'.$fit[2].'" class="movie-chart-point-label">'
                .$this->h($items[$index]['text']).'</text>';
        }

        return $svg;
    }

    private function chartLabelWidth(string $text): float
    {
        $width = 0.0;
        $length = mb_strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($text, $i, 1);
            $width += preg_match('/[0-9.,]/', $char) === 1 ? 6.2 : 10.5;
        }

        return $width;
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function chartLabelRect(float $x, float $y, float $width, string $anchor): array
    {
        if ($anchor === 'start') {
            $x1 = $x;
        } elseif ($anchor === 'end') {
            $x1 = $x - $width;
        } else {
            $x1 = $x - $width / 2;
        }

        return [$x1, $y - 12, $x1 + $width, $y];
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $rect
     * @param  list<array{0: float, 1: float, 2: float, 3: float}>  $placed
     */
    private function chartRectsOverlap(array $rect, array $placed, float $gap): bool
    {
        foreach ($placed as $other) {
            if ($rect[0] < $other[2] + $gap
                && $other[0] < $rect[2] + $gap
                && $rect[1] < $other[3] + $gap
                && $other[1] < $rect[3] + $gap) {
                return true;
            }
        }

        return false;
    }

    private function chartAxisAmount(int|float $amount, bool $isJapan): string
    {
        $formatted = $this->chartFormatOku($amount / 100_000_000);

        return $isJapan
            ? $formatted.'億円'
            : $formatted.'億ドル';
    }

    private function chartFormatOku(float $oku): string
    {
        $rounded = round($oku, 2);
        if (abs($rounded - round($rounded)) < 0.001) {
            return number_format((int) round($rounded));
        }
        if (abs($rounded - round($rounded, 1)) < 0.001) {
            return number_format(round($rounded, 1), 1);
        }

        return number_format($rounded, 2);
    }

    private function chartShortAmount(int $amount, bool $isJapan): string
    {
        $oku = $amount / 100_000_000;

        return $isJapan
            ? rtrim(rtrim(number_format($oku, 1), '0'), '.').'億'
            : number_format($oku, 2).'億';
    }

    /**
     * @param  list<array{at: string, ts: int, boxOffice: int}>  $rows
     */
    private function lastChartValue(array $rows): int
    {
        return $rows === [] ? 0 : (int) $rows[array_key_last($rows)]['boxOffice'];
    }

    private function chartTsLabel(int $ts): string
    {
        return Carbon::createFromTimestamp($ts)->timezone('Asia/Tokyo')->format('n/j');
    }

    /**
     * @param  array<string, true|array<string, mixed>>  $knownIds
     */
    private function exportMoviePages(string $output, $global, $japan, array $knownIds = []): void
    {
        foreach ($global->values()->all() as $movie) {
            $this->writeMoviePage($output, $movie, false, $knownIds);
        }

        foreach ($japan->values()->all() as $movie) {
            $this->writeMoviePage($output, $movie, true, $knownIds);
        }
    }

    /**
     * @param  array<string, mixed>  $movie
     * @param  array<string, true|array<string, mixed>>  $knownIds
     */
    private function writeMoviePage(string $output, array $movie, bool $isJapan, array $knownIds = []): void
    {
        $slug = $this->movieSlug($movie['id']);
        $dir = $output.'/movies/'.$slug;
        File::ensureDirectoryExists($dir);
        File::put($dir.'/index.html', $this->moviePageHtml($movie, $isJapan, $output, $knownIds));
    }

    private function loadExportedDetail(string $output, string $movieId): ?array
    {
        $paths = [
            $output.'/data/details/'.$movieId.'.json',
            storage_path('app/static-details/'.$movieId.'.json'),
        ];

        foreach ($paths as $path) {
            if (! File::exists($path)) {
                continue;
            }

            $detail = json_decode(File::get($path), true);

            return is_array($detail) ? $detail : null;
        }

        return null;
    }

    private function formatReleaseDate(?string $date): string
    {
        if (! $date) {
            return '-';
        }

        try {
            return Carbon::parse($date)->format('Y年n月j日');
        } catch (\Throwable) {
            return $date;
        }
    }

    private function absoluteUrl(?string $url): string
    {
        $baseUrl = rtrim(config('app.url'), '/');

        if (empty($url)) {
            return $baseUrl.'/images/android-chrome-512x512.png';
        }

        if (str_starts_with($url, 'http')) {
            return $url;
        }

        return $baseUrl.(str_starts_with($url, '/') ? $url : '/'.$url);
    }

    private function h(?string $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function viteEntry(): array
    {
        $manifestPath = public_path('build/manifest.json');
        if (! File::exists($manifestPath)) {
            throw new \RuntimeException('Vite assets are missing. Run npm run build before site:export-static.');
        }

        $manifest = json_decode(File::get($manifestPath), true, flags: JSON_THROW_ON_ERROR);
        $entry = $manifest['resources/js/static-site.js'] ?? null;
        if (! $entry) {
            throw new \RuntimeException('Static site Vite entry was not found in the manifest.');
        }

        return $entry;
    }

    private function viteStyles(): string
    {
        $entry = $this->viteEntry();

        return collect($entry['css'] ?? [])
            ->map(fn (string $file) => '<link rel="stylesheet" href="/build/'.e($file).'">')
            ->implode("\n    ");
    }

    private function viteScript(): string
    {
        return '/build/'.e($this->viteEntry()['file']);
    }

    /**
     * @param  list<array<string, mixed>>  $global
     * @param  list<array<string, mixed>>  $japan
     * @param  list<array<string, mixed>>  $boardOnly
     * @param  array<string, mixed>  $globalInsights
     * @param  array<string, mixed>  $japanInsights
     */
    private function exportSitemap(
        string $output,
        array $global,
        array $japan,
        array $boardOnly = [],
        ?string $globalLastUpdated = null,
        ?string $japanLastUpdated = null,
        array $globalInsights = [],
        array $japanInsights = [],
        array $seriesUrls = [],
    ): void {
        $baseUrl = rtrim(config('app.url'), '/');
        $moviesById = $this->moviesById($global, $japan, $boardOnly);

        $urls = [[
            'loc' => "{$baseUrl}/",
            'lastmod' => $this->latestMovieAsOfTimestamp($global, $globalLastUpdated),
            'changefreq' => 'daily',
            'priority' => '1.0',
        ], [
            'loc' => "{$baseUrl}/japan/",
            'lastmod' => $this->latestMovieAsOfTimestamp($japan, $japanLastUpdated),
            'changefreq' => 'daily',
            'priority' => '0.9',
        ]];
        foreach (array_keys(self::JAPAN_ORIGIN_PAGES) as $origin) {
            $urls[] = [
                'loc' => "{$baseUrl}/japan/{$origin}/",
                'lastmod' => $this->latestMovieAsOfTimestamp($this->japanOriginMovies($japan, $origin), $japanLastUpdated),
                'changefreq' => 'daily',
                'priority' => '0.8',
            ];
        }
        array_push($urls, [
            'loc' => "{$baseUrl}/now/",
            'lastmod' => $this->nowUpdatedAt($japanInsights, $moviesById, $japanLastUpdated),
            'changefreq' => 'daily',
            'priority' => '0.8',
        ], [
            'loc' => "{$baseUrl}/now/global/",
            'lastmod' => $this->nowUpdatedAt($globalInsights, $moviesById, $globalLastUpdated),
            'changefreq' => 'daily',
            'priority' => '0.8',
        ], [
            'loc' => "{$baseUrl}/about/",
            'lastmod' => null,
            'changefreq' => 'monthly',
            'priority' => '0.3',
        ], [
            'loc' => "{$baseUrl}/privacy/",
            'lastmod' => null,
            'changefreq' => 'monthly',
            'priority' => '0.3',
        ]);

        foreach ($seriesUrls as $seriesUrl) {
            if (is_array($seriesUrl) && isset($seriesUrl['loc'])) {
                $urls[] = $seriesUrl;
            }
        }

        foreach (array_merge($global, $japan, $boardOnly) as $movie) {
            if (! SeriesCatalog::movieIsIndexable($movie)) {
                continue;
            }
            $urls[] = [
                'loc' => "{$baseUrl}/movies/".$this->movieSlug($movie['id']).'/',
                'lastmod' => $this->movieAsOfTimestamp($movie),
                'changefreq' => 'weekly',
                'priority' => '0.6',
            ];
        }

        $body = '';
        foreach ($urls as $url) {
            $lastmod = is_string($url['lastmod'] ?? null) ? $this->clampAtomTimestamp($url['lastmod']) : null;
            $body .= "    <url>\n";
            $body .= '        <loc>'.$this->h($this->encodeUrlPath((string) $url['loc']))."</loc>\n";
            if (is_string($lastmod) && $lastmod !== '') {
                $body .= '        <lastmod>'.$this->h($lastmod)."</lastmod>\n";
            }
            $body .= '        <changefreq>'.$url['changefreq']."</changefreq>\n";
            $body .= '        <priority>'.$url['priority']."</priority>\n";
            $body .= "    </url>\n";
        }

        File::put($output.'/sitemap.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            ."<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            .$body
            ."</urlset>\n");
    }

    private function formatRankValue(mixed $rank): string
    {
        return is_numeric($rank) ? '第'.$rank.'位' : (string) ($rank ?? '圏外');
    }

    /**
     * シリーズ展開の圏外作品は「日本/世界ランキング圏外」ではなくシリーズ名を title に使う。
     * 本文の順位表示は変えない。
     *
     * @param  array<string, mixed>  $movie
     */
    private function movieSeoTitleQualifier(array $movie, bool $isJapan, string $rankLabel, string $rankValue): string
    {
        $inRanking = ($movie['inRanking'] ?? true) && is_numeric($movie['rank'] ?? null);
        if ($inRanking) {
            return $rankLabel.$rankValue;
        }
        $seriesName = $this->seriesNameForMovieSeo($movie);
        if ($seriesName !== '') {
            return $this->seriesSeoParenthetical($seriesName);
        }

        return $rankLabel.$rankValue;
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function seriesNameForMovieSeo(array $movie): string
    {
        $id = (string) ($movie['id'] ?? '');
        $link = $id !== '' ? ($this->seriesMovieLinks[$id] ?? null) : null;
        if (is_array($link) && ($link['name'] ?? '') !== '') {
            return (string) $link['name'];
        }
        foreach (['seriesName', 'collectionName'] as $key) {
            if (is_string($movie[$key] ?? null) && $movie[$key] !== '') {
                return $movie[$key];
            }
        }

        return '';
    }

    /**
     * sitemap / JSON-LD 共通の W3C 日時。解釈できない値は使わない。
     */
    private function atomTimestamp(mixed $raw): ?string
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->timezone('Asia/Tokyo')->toAtomString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * sitemap lastmod と JSON-LD dateModified はビルド時点より後にしない。
     */
    private function clampAtomTimestamp(?string $at): ?string
    {
        if ($at === null || $at === '') {
            return null;
        }

        $now = now('Asia/Tokyo')->toAtomString();

        return strcmp($at, $now) > 0 ? $now : $at;
    }

    /**
     * 興収が増えた日を優先し、無ければ最終取得日時を「時点」として使う。
     * JSON-LD dateModified と sitemap lastmod の単一のソース。公開日は使わない。
     *
     * @param  array<string, mixed>  $movie
     */
    private function movieAsOfTimestamp(array $movie): ?string
    {
        $history = is_array($movie['pageHistory'] ?? null) ? $movie['pageHistory'] : [];
        foreach ([
            $history['grossIncreasedAt'] ?? null,
            $movie['updatedAt'] ?? null,
        ] as $raw) {
            $at = $this->clampAtomTimestamp($this->atomTimestamp($raw));
            if ($at !== null) {
                return $at;
            }
        }

        return null;
    }

    /**
     * 記録した興収の値が最後に変わった観測日時。一度も変わっていなければ最初の観測日時（その時点から同じ値）。
     * DB の last_updated は取得のたびに更新されるので、数値が変わったかどうかはこちらで判断する。
     *
     * @param  list<array<string, mixed>>  $observations
     */
    private function observedDataChangedAt(array $observations): ?string
    {
        $rows = array_values(array_filter(
            $observations,
            fn (mixed $row): bool => is_array($row) && is_string($row['observedAt'] ?? null) && $row['observedAt'] !== '',
        ));
        usort($rows, fn (array $a, array $b): int => strcmp((string) $a['observedAt'], (string) $b['observedAt']));

        $changedAt = null;
        $previous = null;
        foreach ($rows as $row) {
            $amount = (int) ($row['boxOffice'] ?? 0);
            if ($previous === null || $amount !== $previous) {
                $changedAt = (string) $row['observedAt'];
            }
            $previous = $amount;
        }

        return $changedAt;
    }

    /**
     * シリーズ・ブランドページ（feed の pubDate、sitemap の lastmod、JSON-LD の dateModified）に使う、
     * 作品の数値が最後に変わった日時。興収が増えた日、無ければ記録上で値が変わった日（変わっていなければ最初の記録日）。
     * DB の updatedAt（取得のたびに更新される）は使わない。記録が無い作品は null。
     *
     * @param  array<string, mixed>  $movie
     */
    private function movieDataChangedTimestamp(array $movie): ?string
    {
        $history = is_array($movie['pageHistory'] ?? null) ? $movie['pageHistory'] : [];
        foreach ([
            $history['grossIncreasedAt'] ?? null,
            $history['dataChangedAt'] ?? null,
        ] as $raw) {
            $at = $this->clampAtomTimestamp($this->atomTimestamp($raw));
            if ($at !== null) {
                return $at;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  ...$groups
     * @return array<string, array<string, mixed>>
     */
    private function moviesById(array ...$groups): array
    {
        $byId = [];
        foreach ($groups as $movies) {
            foreach ($movies as $movie) {
                $id = $movie['id'] ?? null;
                if (is_string($id) && $id !== '') {
                    $byId[$id] = $movie;
                }
            }
        }

        return $byId;
    }

    /**
     * @param  array<string, mixed>  $insights
     * @return list<array<string, mixed>>
     */
    private function insightItems(array $insights): array
    {
        $items = [];
        foreach (['board', 'today', 'milestones'] as $bucket) {
            foreach ($insights[$bucket] ?? [] as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
        }

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, array<string, mixed>>  $moviesById
     * @return list<array<string, mixed>>
     */
    private function moviesForInsightItems(array $items, array $moviesById): array
    {
        $movies = [];
        foreach ($items as $item) {
            $key = $item['key'] ?? $item['slug'] ?? $item['id'] ?? null;
            if (is_string($key) && isset($moviesById[$key])) {
                $movies[] = $moviesById[$key];

                continue;
            }

            $movies[] = [
                'updatedAt' => is_string($item['lastChangeAt'] ?? null) ? $item['lastChangeAt'] : null,
                'pageHistory' => [
                    'grossIncreasedAt' => $item['lastIncreaseAt'] ?? $item['reachedAt'] ?? null,
                ],
            ];
        }

        return $movies;
    }

    /**
     * @param  list<array<string, mixed>>  $movies
     */
    private function latestMovieAsOfTimestamp(array $movies, ?string $datasetUpdated = null): ?string
    {
        $latest = null;
        foreach ($movies as $movie) {
            $at = $this->movieAsOfTimestamp($movie);
            if ($at !== null && ($latest === null || strcmp($at, $latest) > 0)) {
                $latest = $at;
            }
        }

        return $latest ?? $this->clampAtomTimestamp($this->atomTimestamp($datasetUpdated));
    }

    /**
     * 世界ページの revenueYen は固定レートの円換算であり、日本興収ではない。スニペットには出さない。
     *
     * @param  array<string, mixed>  $movie
     * @param  array<string, true|array<string, mixed>>  $knownIds
     */
    private function siblingDescriptionClause(array $movie, bool $isJapan, array $knownIds): ?string
    {
        $tmdbId = MovieIdentity::tmdbIdFromKey((string) ($movie['id'] ?? ''));
        if ($tmdbId === null) {
            return null;
        }

        $siblingId = $isJapan ? 'tmdb-'.$tmdbId : 'jp-tmdb-'.$tmdbId;
        $info = $knownIds[$siblingId] ?? null;
        if (! is_array($info)) {
            return null;
        }

        $revenue = trim((string) ($info['revenue'] ?? ''));
        if ($revenue === '') {
            return null;
        }

        $market = $isJapan ? '世界興収' : '日本興収';
        $rankLabel = $isJapan ? '世界ランキング' : '日本ランキング';

        return $market.'は'.$revenue.'（'.$rankLabel.$this->formatRankValue($info['rank'] ?? null).'）。';
    }

    /**
     * @param  array<string, mixed>  $movie
     * @param  array<string, true|array<string, mixed>>  $knownIds
     */
    private function movieMetaDescription(
        array $movie,
        bool $isJapan,
        string $title,
        ?string $releaseDate,
        string $overview,
        array $knownIds,
        bool $hasForecast = false,
    ): string {
        $market = $isJapan ? '日本興収' : '世界興収';
        $rankLabel = $isJapan ? '日本ランキング' : '世界ランキング';
        $revenue = (string) ($movie['revenue'] ?? '');
        if ($revenue === '') {
            $revenue = '不明';
        }
        $rankBit = is_numeric($movie['rank'] ?? null)
            ? '（'.$rankLabel.$this->formatRankValue($movie['rank']).'）'
            : '';
        $lead = $title.'の'.$market.'は'.$revenue.$rankBit.'。';

        $releaseLabel = $this->formatReleaseDate($releaseDate);
        if ($releaseLabel !== '-') {
            $lead .= $releaseLabel.'公開。';
        }

        $asOf = $this->formatRankingDate($this->movieAsOfTimestamp($movie));
        if ($asOf !== null) {
            $lead .= $asOf.'時点。';
        }

        if ($hasForecast) {
            $lead .= self::FORECAST_SEO_LABEL.'（ムビランの試算）を掲載。';
        }

        $sibling = $this->siblingDescriptionClause($movie, $isJapan, $knownIds);
        if ($sibling !== null) {
            $lead .= $sibling;
        }

        $overview = trim($overview);
        if ($overview === '') {
            return $lead;
        }

        $room = self::MOVIE_META_DESCRIPTION_LIMIT - mb_strlen($lead);
        if ($room < 12) {
            return $lead;
        }

        if (mb_strlen($overview) <= $room) {
            return $lead.$overview;
        }

        return $lead.mb_substr($overview, 0, $room - 1).'…';
    }

    /**
     * @param  array<string, mixed>  $movie
     * @return array<string, mixed>|null
     */
    private function movieBoxOfficeJsonLd(array $movie, bool $isJapan): ?array
    {
        if (! $this->hasKnownBoxOffice($movie, $isJapan)) {
            return null;
        }

        return [
            '@type' => 'MonetaryAmount',
            'currency' => $isJapan ? 'JPY' : 'USD',
            'value' => (int) $movie['boxOffice'],
        ];
    }

    /**
     * 作品の興収が分かっているか。世界（TMDB の米ドル）は小さすぎる値と仮の値を不明とみなす。
     *
     * @param  array<string, mixed>  $movie
     */
    private function hasKnownBoxOffice(array $movie, bool $isJapan): bool
    {
        $amount = $movie['boxOffice'] ?? 0;

        return $isJapan ? (int) $amount > 0 : TmdbRevenue::isPlausible($amount);
    }

    /**
     * @param  array<string, mixed>  $movie
     * @return array<string, mixed>
     */
    private function movieJsonLd(
        array $movie,
        bool $isJapan,
        string $title,
        string $originalTitle,
        string $overview,
        ?string $releaseDate,
        string $pageUrl,
        string $ogImage,
        ?string $siblingUrl,
    ): array {
        $node = [
            '@type' => 'Movie',
            'name' => $title,
            'alternateName' => $originalTitle !== '' ? $originalTitle : null,
            'datePublished' => $releaseDate ?: null,
            'dateModified' => $this->movieAsOfTimestamp($movie),
            'description' => $overview !== '' ? $overview : null,
            'url' => $pageUrl,
            'image' => $ogImage,
            'inLanguage' => 'ja',
            'sameAs' => $siblingUrl,
            'boxOffice' => $this->movieBoxOfficeJsonLd($movie, $isJapan),
        ];

        return array_filter($node, fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @param  array<string, mixed>  $movie
     * @param  array<string, true|array<string, mixed>>  $knownIds
     */
    private function moviePageHtml(array $movie, bool $isJapan, string $output, array $knownIds = []): string
    {
        $baseUrl = rtrim(config('app.url'), '/');
        $detail = $this->loadExportedDetail($output, $movie['id']) ?? [];
        $slug = $this->movieSlug($movie['id']);
        $pageUrl = $this->encodeUrlPath("{$baseUrl}/movies/{$slug}/");
        $homeUrl = $baseUrl.($isJapan ? '/japan/' : '/');
        $siblingPath = $this->siblingMoviePath($movie, $isJapan, $knownIds);
        $siblingUrl = $siblingPath ? $baseUrl.$siblingPath : null;

        $title = $movie['title'];
        $originalTitle = $detail['original_title'] ?? $movie['originalTitle'] ?? '';
        $overview = $detail['overview'] ?? '';
        [$storedReleaseDate, $storedPrecision] = RegionalReleaseDate::stored($movie);
        $releaseDate = RegionalReleaseDate::displayed(
            $storedReleaseDate,
            $storedPrecision,
            is_string($detail['release_date'] ?? null) ? $detail['release_date'] : null,
            $isJapan,
        );
        $rankLabel = $isJapan ? '日本ランキング' : '世界ランキング';
        $rankValue = $this->formatRankValue($movie['rank'] ?? null);
        $titleQualifier = $this->movieSeoTitleQualifier($movie, $isJapan, $rankLabel, $rankValue);
        // 予想欄がある作品は「最終予想・推移」、推移欄だけの作品は「推移」を足す。予想額は公式の数字と誤解されないよう title・description に入れない。
        $hasForecast = $this->movieHasForecast($movie);
        $titleBit = match (true) {
            $hasForecast => '・'.self::FORECAST_SEO_LABEL,
            $this->trajectorySection($movie, $isJapan) !== '' => '・'.self::TRAJECTORY_SEO_LABEL,
            default => '',
        };
        $pageTitle = "{$title} の興行収入 {$movie['revenue']}{$titleBit} | {$titleQualifier} - MUBIRAN";
        $robots = SeriesCatalog::movieIsIndexable($movie) ? 'index, follow' : 'noindex, follow';
        $description = $this->movieMetaDescription($movie, $isJapan, $title, $releaseDate, $overview, $knownIds, $hasForecast);

        $keywords = implode(',', array_filter([
            $title,
            $originalTitle,
            '興行収入',
            '映画',
            $isJapan ? '日本映画' : '洋画',
            ...($movie['genres'] ?? []),
        ]));

        $ogImage = $this->absoluteUrl($movie['posterUrl']);
        $shareImage = $this->shareImageUrl($movie, $isJapan, $output, $slug);
        // 大きさを書いておくと、初めて共有されたときから大きなカードで出る
        $shareImageMeta = $shareImage === null ? '' : '<meta property="og:image:width" content="'.ShareImage::WIDTH.'">'
            ."\n    ".'<meta property="og:image:height" content="'.ShareImage::HEIGHT.'">'."\n    ";
        $styles = $this->viteStyles();

        $subtitle = ($originalTitle && $originalTitle !== $title)
            ? '<p class="movie-original-title">'.$this->h($originalTitle).'</p>'
            : '';

        $posterHtml = $movie['posterUrl']
            ? '<div class="movie-poster-frame"><img src="'.$this->h($this->absoluteUrl($movie['posterUrl'])).'" alt="'.$this->h($title).'" class="movie-poster" width="342" height="513" fetchpriority="high"></div>'
            : '';
        // 作品ごとの色を出すため、同じポスターを大きくぼかして上部の背景に敷く
        $backdropHtml = $movie['posterUrl']
            ? '<div class="movie-backdrop" aria-hidden="true"><img src="'.$this->h($this->absoluteUrl($movie['posterUrl'])).'" alt=""></div>'
            : '';

        $jsonLd = json_encode([
            '@context' => 'https://schema.org',
            '@graph' => [
                [
                    '@type' => 'BreadcrumbList',
                    'itemListElement' => [
                        [
                            '@type' => 'ListItem',
                            'position' => 1,
                            'item' => ['@id' => "{$baseUrl}/", 'name' => 'ホーム'],
                        ],
                        [
                            '@type' => 'ListItem',
                            'position' => 2,
                            'item' => ['@id' => $pageUrl, 'name' => $title],
                        ],
                    ],
                ],
                $this->movieJsonLd(
                    $movie,
                    $isJapan,
                    $title,
                    $originalTitle,
                    $overview,
                    $releaseDate,
                    $pageUrl,
                    $ogImage,
                    $siblingUrl,
                ),
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);

        $eDescription = $this->h($description);
        $eKeywords = $this->h($keywords);
        $ePageUrl = $this->h($pageUrl);
        $ePageTitle = $this->h($pageTitle);
        $eOgImage = $this->h($shareImage ?? $ogImage);
        $eTitle = $this->h($title);
        $eRankLabel = $this->h($rankLabel);
        $eRankValue = $this->h($rankValue);
        $eRevenue = $this->h($movie['revenue']);
        // 世界の興収が不明な作品は revenueYen が null（movieData）。換算も「不明」と出す。
        $eRevenueYen = $this->h($isJapan
            ? ($movie['revenue'] ?? '-')
            : ($movie['revenueYen'] ?? ($this->hasKnownBoxOffice($movie, false) ? '-' : '不明')));
        $yenRow = $isJapan ? '' : "<div><dt>日本換算</dt><dd>{$eRevenueYen}</dd></div>\n            ";
        $eReleaseDate = $this->h($this->formatReleaseDate($releaseDate));
        $history = is_array($movie['pageHistory'] ?? null) ? $movie['pageHistory'] : [];
        $increasedAt = is_string($history['grossIncreasedAt'] ?? null) ? $history['grossIncreasedAt'] : null;
        $increasedOn = $this->formatRankingDate($increasedAt);
        $increasedRow = $increasedOn !== null
            ? '<div><dt>興行が増えた日</dt><dd>'.$this->h($increasedOn).'</dd></div>'."\n            "
            : '';
        $growthRow = $this->heroGrowthRow($movie);
        $eHomeUrl = $this->h($homeUrl);
        $footerInner = $this->siteFooterInnerHtml();
        $historyHtml = $this->movieHistoryHtml($movie, $isJapan);
        $forecastHtml = $this->movieForecastHtml($movie);
        $heading = $this->h($title.'の興行収入');
        $backParts = [];
        if (! empty($movie['isActive'])) {
            $nowPath = $isJapan ? '/now/' : '/now/global/';
            $backParts[] = '<a href="'.$this->h($nowPath).'">公開中の動向</a>';
        }
        // ランキングに載っている作品は、一覧のその行まで戻る（static-site.js の revealLinkedMovie が「#」を読む）
        $rowHash = ($movie['inRanking'] ?? true) && is_numeric($movie['rank'] ?? null) ? '#'.rawurlencode($slug) : '';
        $backParts[] = '<a href="'.$eHomeUrl.$this->h($rowHash).'">'.$eRankLabel.'</a>';
        $seriesLink = $this->seriesMovieLinks[(string) ($movie['id'] ?? '')] ?? null;
        $brandLink = $this->brandMovieLinks[(string) ($movie['id'] ?? '')] ?? null;
        $seriesHtml = '';
        if (is_array($seriesLink) && ($seriesLink['href'] ?? '') !== '') {
            $seriesHtml = '<p class="movie-series-link">シリーズ: <a href="'.$this->h((string) $seriesLink['href']).'">'.$this->h((string) $seriesLink['name']).'</a></p>';
        }
        if (is_array($brandLink) && ($brandLink['href'] ?? '') !== '') {
            $seriesHtml .= '<p class="movie-series-link">ブランド: <a href="'.$this->h((string) $brandLink['href']).'">'.$this->h((string) $brandLink['name']).'</a></p>';
        }
        $relatedHtml = $this->relatedMoviesHtml(RelatedMovies::pick($movie, [
            'series' => $this->relatedIndexes['series'],
            'brand' => $this->relatedIndexes['brand'],
            // 順位が近い作品は「順位の階段」に出ているので、関連作品では繰り返さない
            'ranking' => match (true) {
                $this->rankingRace($movie, $isJapan) !== null => [],
                $isJapan => $this->relatedIndexes['rankingJapan'] ?? [],
                default => $this->relatedIndexes['rankingGlobal'] ?? [],
            },
        ]));
        $siblingRow = $siblingPath ? $this->heroSiblingRow($movie, $isJapan, $siblingPath, $knownIds) : '';
        // 上部に成績ごと出せるときは、同じリンクを下で繰り返さない
        if ($siblingPath && $siblingRow === '') {
            $backParts[] = '<a href="'.$this->h($siblingPath).'">'.($isJapan ? '世界ランキングの同作品' : '日本ランキングの同作品').'</a>';
        }
        $backHtml = '<nav class="movie-back-link" aria-label="ほかのページ">'.implode('', $backParts).'</nav>';
        $chartScript = str_contains($historyHtml, 'movie-chart-hits') ? $this->chartTraceScript() : '';
        $relatedLink = $siblingUrl
            ? '<link rel="related" href="'.$this->h($siblingUrl).'">'."\n    "
            : '';

        return <<<HTML
<!doctype html>
<html lang="ja">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{$eDescription}">
    <meta name="keywords" content="{$eKeywords}">
    <meta name="robots" content="{$robots}">
    <meta name="author" content="ムビラン">
    <meta name="language" content="ja">
    <link rel="canonical" href="{$ePageUrl}">
    {$relatedLink}<title>{$ePageTitle}</title>
    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <link rel="icon" type="image/png" sizes="32x32" href="/images/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/images/favicon-16x16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/images/apple-touch-icon.png">
    <link rel="manifest" href="/site.webmanifest">
    <meta name="theme-color" content="#2c3e50">
    <meta property="og:title" content="{$ePageTitle}">
    <meta property="og:description" content="{$eDescription}">
    <meta property="og:type" content="video.movie">
    <meta property="og:url" content="{$ePageUrl}">
    <meta property="og:image" content="{$eOgImage}">
    {$shareImageMeta}    <meta property="og:locale" content="ja_JP">
    <meta property="og:site_name" content="MUBIRAN - 映画興行収入ランキング">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{$ePageTitle}">
    <meta name="twitter:description" content="{$eDescription}">
    <meta name="twitter:image" content="{$eOgImage}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;700&family=Oswald:wght@400;700&display=swap" rel="stylesheet">
    {$styles}
    <script type="application/ld+json">{$jsonLd}</script>
  </head>
  <body class="movie-page">
    <header>
      <a href="/" class="logo-link" aria-label="MUBIRAN トップ"><img src="/images/logo.png" alt="MUBIRAN" class="logo-img"></a>
    </header>
    {$backdropHtml}
    <main class="container movie-page-main">
      <nav class="movie-breadcrumb" aria-label="パンくずリスト">
        <a href="/">ホーム</a>
        <span aria-hidden="true">›</span>
        <span>{$eTitle}</span>
      </nav>
      <article>
        <div class="movie-hero">
          {$posterHtml}
          <div class="movie-hero-body">
            <h1 class="movie-page-title">{$heading}</h1>
            {$subtitle}
          </div>
          <dl class="movie-hero-stats">
            <div><dt>{$eRankLabel}</dt><dd>{$eRankValue}</dd></div>
            <div><dt>興行収入</dt><dd>{$eRevenue}</dd></div>
            {$growthRow}{$siblingRow}{$yenRow}{$increasedRow}<div><dt>公開日</dt><dd>{$eReleaseDate}</dd></div>
          </dl>
        </div>
        {$historyHtml}
        {$forecastHtml}
        {$seriesHtml}
        {$relatedHtml}
      </article>
      {$backHtml}
    </main>
    <footer>
      <div class="container">
        {$footerInner}
      </div>
    </footer>
    {$chartScript}
  </body>
</html>
HTML;
    }

    /**
     * SNS で共有したときの横長画像を書き出して、その URL を返す。作れないときは null（ポスターのまま出す）。
     * 中身が変わったら SNS 側に取り直してもらえるよう、URL に内容の印を付ける。
     *
     * @param  array<string, mixed>  $movie
     */
    private function shareImageUrl(array $movie, bool $isJapan, string $output, string $slug): ?string
    {
        $path = (string) parse_url((string) ($movie['posterUrl'] ?? ''), PHP_URL_PATH);
        if (! str_starts_with($path, '/storage/')) {
            return null;
        }

        $history = is_array($movie['pageHistory'] ?? null) ? $movie['pageHistory'] : [];
        $asOf = ! empty($movie['isActive']) && is_string($history['grossIncreasedAt'] ?? null)
            ? $this->formatRankingDate($history['grossIncreasedAt'])
            : null;
        $file = $output.'/share/'.$slug.'.jpg';
        try {
            $written = ($this->shareImage ??= new ShareImage)->write(
                $output.$path,
                (string) $movie['title'],
                is_numeric($movie['rank'] ?? null) ? ($isJapan ? '日本' : '世界').'ランキング '.$this->formatRankValue($movie['rank']) : '',
                (string) ($movie['revenue'] ?? ''),
                $asOf ? $asOf.'時点' : '',
                $file,
            );
        } catch (\Throwable $exception) {
            Log::warning('Share image was skipped', ['id' => $slug, 'error' => $exception->getMessage()]);
            $written = false;
        }

        return $written
            ? rtrim(config('app.url'), '/').$this->encodeUrlPath('/share/'.$slug.'.jpg').'?v='.substr((string) md5_file($file), 0, 8)
            : null;
    }

    /**
     * もう片方のランキング（世界の作品なら日本、日本の作品なら世界）での興収と順位。その作品ページへのリンクにする。
     * 興収が分からないときは空。圏外のときは興収だけを出す。
     *
     * @param  array<string, mixed>  $movie
     * @param  array<string, true|array<string, mixed>>  $knownIds
     */
    private function heroSiblingRow(array $movie, bool $isJapan, string $siblingPath, array $knownIds): string
    {
        $info = $knownIds[basename($siblingPath)] ?? null;
        $revenue = is_array($info) ? trim((string) ($info['revenue'] ?? '')) : '';
        // 「不明」や「0億円」は成績として出さない
        if (preg_match('/[1-9]/', $revenue) !== 1) {
            return '';
        }

        $rank = is_numeric($info['rank'] ?? null)
            ? ' <small>'.$this->h(($isJapan ? '世界' : '日本').'ランキング'.$this->formatRankValue($info['rank'])).'</small>'
            : '';

        return '<div class="movie-hero-sibling"><dt>'.($isJapan ? '世界では' : '日本では').'</dt><dd><a href="'
            .$this->h($siblingPath).'">'.$this->h($revenue).$rank."</a></dd></div>\n            ";
    }

    /**
     * 累計のすぐ下に出す、前回の発表からの伸びと1週間の順位の動き。
     *
     * @param  array<string, mixed>  $movie
     */
    private function heroGrowthRow(array $movie): string
    {
        $momentum = is_array($movie['momentum'] ?? null) ? $movie['momentum'] : [];
        // 上映が終わった作品の伸びや、ゼロに見える伸びは出さない
        if (empty($movie['isActive']) || empty($momentum['deltaLabel']) || preg_match('/[1-9]/', (string) $momentum['deltaLabel']) !== 1) {
            return '';
        }

        $days = (int) ($momentum['daysSincePrev'] ?? 0);
        $label = $this->h((string) $momentum['deltaLabel'])
            .($days > 0 ? '<small>前回の発表から'.$days.'日で</small>' : '');
        if (! empty($momentum['rankDeltaLabel'])) {
            $label .= '<small>1週間で'.$this->h((string) $momentum['rankDeltaLabel']).'</small>';
        }

        return '<div class="movie-hero-growth"><dt>前回からの伸び</dt><dd>'.$label.'</dd></div>'."\n            ";
    }

    /**
     * data/forecasts/ の予想（日本は japan.json、世界は global.json）を同じ市場のランキングの行に結び付ける。
     * ランキングの順位・金額は変えず、ランキングの行に出す短い印（forecastBadge）だけを足す。
     * 設定が読めない・期限切れ・作品がランキングに無いときは何もしない。
     *
     * @param  list<array<string, mixed>>  $movies
     */
    private function attachForecasts(array &$movies, ForecastMarket $market, ?string $configPath = null): void
    {
        $forecasts = [];
        $trendCharts = [];
        $marked = $movies;
        try {
            $configs = OpeningForecast::load($configPath, $market);
            foreach ($movies as $index => $movie) {
                $id = (string) ($movie['id'] ?? '');
                if ($id === '' || ! isset($configs[$id])) {
                    continue;
                }
                // 表示用の sparkline は、最新の値が誤って低いと過去の週が消えるので、記録そのものを渡す。
                $auto = $this->recordedTotals[$id] ?? $movie['pageHistory']['sparkline'] ?? [];
                $auto = is_array($auto) ? array_values($auto) : [];
                $forecast = OpeningForecast::compute($configs[$id], $movies, null, $market, $auto);
                if ($forecast === null) {
                    if ($this->output !== null) {
                        $this->warn('最終予想 '.($configs[$id]['title'] ?? $id).': 出していません（期限切れ・材料不足・累計が'.ForecastRevision::MAX_SILENT_DAYS.'日より長く増えていない、のどれか）');
                    }

                    continue;
                }
                $forecasts[$id] = $forecast;
                $this->reportForecast($forecast);
                $chart = $this->trendChart($id, $configs[$id], $forecast, $movies, $movie);
                if ($chart !== null) {
                    $trendCharts[$id] = $chart;
                }
                $marked[$index]['forecastBadge'] = [
                    'label' => '予想あり',
                    'href' => '/movies/'.$this->movieSlug($id).'/#forecast',
                ];
            }
        } catch (\Throwable $exception) {
            Log::warning('Box office forecast was skipped', ['market' => $market->value, 'error' => $exception->getMessage()]);
            $this->warn('興行収入の予想（試算）を作れなかったため、予想欄なしで書き出します: '.$exception->getMessage());

            return;
        }

        $movies = $marked;
        $this->forecasts = array_merge($this->forecasts, $forecasts);
        $this->trendCharts = array_merge($this->trendCharts, $trendCharts);
    }

    /**
     * 予想がいまいくらで、最初の予想からどう変わったかをビルドのログに残す。
     *
     * @param  array<string, mixed>  $forecast
     */
    private function reportForecast(array $forecast): void
    {
        if ($this->output === null) {
            return;
        }
        $range = fn (array $scenarios): string => TrendForecastChart::roundedRange((int) $scenarios['low']['amount'], (int) $scenarios['high']['amount']).$forecast['market']->unit();
        $revision = $forecast['revision'];
        $this->line('最終予想 '.$forecast['title'].': 約'.$range($forecast['scenarios'])
            .($revision !== null ? '（'.$revision['date'].'までの実績で見直し。最初の予想は約'.$range($forecast['initialScenarios']).'）' : '（最初の予想のまま）'));
    }

    /**
     * 推移グラフを作る。自動の値は記録済みの履歴（日本は Wikipedia、世界は TMDB の掲載値。pageHistory.sparkline）から読む。
     * 失敗したら null。グラフを省くだけで、予想欄とビルドは続ける。
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $forecast
     * @param  list<array<string, mixed>>  $movies
     * @param  array<string, mixed>  $movie
     * @return array{figure: string, details: string}|null
     */
    private function trendChart(string $id, array $config, array $forecast, array $movies, array $movie): ?array
    {
        if (! is_array($config['trend'] ?? null)) {
            return null;
        }
        try {
            $history = is_array($movie['pageHistory'] ?? null) ? $movie['pageHistory'] : [];
            $auto = is_array($history['sparkline'] ?? null) ? array_values($history['sparkline']) : [];
            // 見出しの予想と同じ値から描く（誤記とみて予想で使わなかった値は、グラフにも出さない）。
            $auto = $forecast['autoPoints'] ?? $auto;
            $model = TrendForecastChart::build($config['trend'], $forecast, $movies, $auto);

            return [
                'figure' => TrendForecastChart::html($model),
                'details' => TrendForecastChart::detailsItems($model),
            ];
        } catch (\Throwable $exception) {
            Log::warning('Box office trend chart was skipped', ['movieId' => $id, 'error' => $exception->getMessage()]);
            if ($this->output !== null) {
                $this->warn("興行収入の推移グラフ（{$id}）を作れなかったため、グラフなしで書き出します: ".$exception->getMessage());
            }

            return null;
        }
    }

    /**
     * @param  list<mixed>  $sources
     */
    private function forecastSourceLinks(array $sources): string
    {
        $links = [];
        foreach ($sources as $source) {
            if (! is_array($source)) {
                continue;
            }
            $url = (string) ($source['url'] ?? '');
            if (! str_starts_with($url, 'https://')) {
                continue;
            }
            $name = (string) ($source['name'] ?? $url);
            $links[] = '<a href="'.$this->h($url).'" target="_blank" rel="noreferrer">'.$this->h($name).'</a>';
        }

        return implode('、', $links);
    }

    /**
     * 作品ページに予想欄（id="forecast"）が出るか。movieForecastHtml と同じ条件。
     *
     * @param  array<string, mixed>  $movie
     */
    private function movieHasForecast(array $movie): bool
    {
        return is_array($this->forecasts[(string) ($movie['id'] ?? '')] ?? null);
    }

    /**
     * /now/ の作品欄から作品ページの予想欄へ飛ぶ印を、予想がある作品にだけ付ける。
     * now-playing.json（JS 描画）と静的 HTML の両方がこの forecastBadge を使う。
     *
     * @param  array<string, mixed>  $insights
     * @return array<string, mixed>
     */
    private function attachNowForecastBadges(array $insights): array
    {
        foreach (['board', 'today', 'milestones'] as $bucket) {
            foreach (is_array($insights[$bucket] ?? null) ? $insights[$bucket] : [] as $index => $item) {
                $key = is_array($item) ? (string) ($item['slug'] ?? $item['key'] ?? '') : '';
                if ($key === '' || ! is_array($this->forecasts[$key] ?? null)) {
                    continue;
                }
                $insights[$bucket][$index]['forecastBadge'] = [
                    'label' => '最終予想',
                    'href' => '/movies/'.$this->movieSlug($key).'/#forecast',
                ];
            }
        }

        return $insights;
    }

    /**
     * 作品ページの「最終興行収入はどこまで伸びる？」欄。予想が無い作品は空文字。
     * 見えるのは見出し・結論の1行・グラフ・注記1行だけ。計算方法と出典は <details> に畳む。
     *
     * @param  array<string, mixed>  $movie
     */
    private function movieForecastHtml(array $movie): string
    {
        $id = (string) ($movie['id'] ?? '');
        $forecast = $this->forecasts[$id] ?? null;
        if (! is_array($forecast)) {
            return '';
        }

        $chart = $this->trendCharts[$id] ?? null;
        $until = $this->formatRankingDate((string) $forecast['showUntil']);

        return '<section class="movie-section movie-forecast" id="forecast" aria-labelledby="forecast-heading">'
            .'<h2 id="forecast-heading">最終興行収入はどこまで伸びる？（ムビランの予想）</h2>'
            .'<p class="movie-forecast-headline">'.$this->forecastHeadline($forecast).'</p>'
            .(is_array($chart) ? $chart['figure'] : '')
            .'<p class="movie-forecast-note">※過去のヒット作の伸び方をもとにした試算で、公式の数字ではありません</p>'
            .'<details class="movie-forecast-details"><summary>計算方法と出典</summary>'
            .'<ul class="movie-forecast-points">'
            .$this->forecastDetailsItems($forecast)
            .(is_array($chart) ? $chart['details'] : '')
            .($until !== null ? '<li>この欄は'.$this->h($until).'まで表示します。</li>' : '')
            .'</ul></details>'
            .'</section>';
    }

    /**
     * 結論の1行（HTML）。例: 「約290〜340億円の見込み。日本歴代3〜4位くらい」。金額だけ大きく見せる。
     * 金額はグラフと同じ丸め方（TrendForecastChart::roundedRange）。順位は低め・高めの予想どおりの順位。
     *
     * @param  array<string, mixed>  $forecast
     */
    private function forecastHeadline(array $forecast): string
    {
        $low = $forecast['scenarios']['low'];
        $high = $forecast['scenarios']['high'];
        $market = $forecast['market'];
        $amount = '約'.TrendForecastChart::roundedRange((int) $low['amount'], (int) $high['amount']).$market->unit();
        $best = (int) $high['rank'];
        $worst = (int) $low['rank'];
        $rank = $best === $worst ? $best.'位' : $best.'〜'.$worst.'位';

        return '<strong>'.$this->h($amount).'</strong>の見込み。<span>'.$this->h($market->label().'歴代'.$rank).'くらい</span>';
    }

    /**
     * 「計算方法と出典」の箇条書き（予想の計算の部分）。
     *
     * @param  array<string, mixed>  $forecast
     */
    private function forecastDetailsItems(array $forecast): string
    {
        $market = $forecast['market'];
        $money = fn (mixed $value): string => $this->h(TrendForecastChart::oku((int) $value, $market));
        $latest = $forecast['latest'];
        $baseLabel = (string) ($latest['amountLabel'] ?? TrendForecastChart::oku((int) $latest['amount'], $market));
        $announced = $this->formatRankingDate((string) ($latest['announcedOn'] ?? ''));
        $announcedText = trim(($announced ?? '').' '.(string) ($latest['announcedBy'] ?? '').'発表');
        $count = count($forecast['comparables']);
        $basis = $forecast['basisLabel'] !== '' ? '（'.$this->h($forecast['basisLabel']).'）' : '';

        $q = $forecast['quantiles'];
        $scenarios = [];
        foreach (['low' => '低め', 'mid' => '中央', 'high' => '高め'] as $key => $label) {
            $scenario = $forecast['initialScenarios'][$key];
            $scenarios[] = $label.' 約'.$money($scenario['amount'])
                .'（'.$this->h(number_format((float) $scenario['multiplier'], 2)).'倍・'.$this->h((string) $scenario['rank']).'位）';
        }

        $groups = [];
        foreach ($forecast['groups'] as $group) {
            $groups[] = $this->h((string) $group['label']).' '.$group['count'].'本: '
                .number_format((float) $group['min'], 2).'〜'.number_format((float) $group['max'], 2).'倍';
        }

        $baseKey = $forecast['baseKey'];
        $similar = $forecast['similar'];
        // 伸び方で選んだときは、選ぶのに使った最初の週末の額も並べる。
        // 途中経過で見直したときは、見直しの倍率に使った2週目までの額も並べる。
        $revision = $forecast['revision'];
        $amountKeys = $similar !== null || $revision !== null ? ['openingAmount', 'secondWeekendAmount'] : [$baseKey];
        $comparableItem = function (array $row) use ($market, $money, $amountKeys, $revision): string {
            $steps = [];
            $sources = [];
            foreach ($amountKeys as $key) {
                if (! isset($row[$key])) {
                    continue;
                }
                $steps[] = $market->shortLabel($key).$money($row[$key]);
                $sources = array_merge($sources, (array) ($row[str_replace('Amount', 'Sources', $key)] ?? []));
            }

            return '<li>'.$this->h((string) $row['title'])
                .(isset($row['year']) ? '（'.$this->h((string) $row['year']).'）' : '').': '
                .implode(' → ', $steps).' → 最終'.$money($row['finalAmount'])
                .'（'.$this->h(number_format((float) $row['multiplier'], 2)).'倍。'
                .($revision !== null && ($again = ForecastRevision::multiplier($row)) !== null ? '見直しの倍率'.$this->h(number_format($again, 2)).'倍。' : '')
                .$this->forecastSourceLinks(array_merge($sources, (array) ($row['finalSources'] ?? []))).'）</li>';
        };
        $comparables = implode('', array_map($comparableItem, $forecast['comparables']));

        $selection = '';
        $dissimilar = '';
        if ($similar !== null) {
            $all = $count + count($similar['dissimilar']);
            $range = TrendForecastChart::roundedRange((int) $similar['allScenarios']['low']['amount'], (int) $similar['allScenarios']['high']['amount']);
            $selection = '<li>似た過去作の選び方: '.($basis !== '' ? $this->h($forecast['basisLabel']).'（'.$all.'本）' : $all.'本').'のうち、最初の週末から2回目の週末までの伸びが'
                .$this->h((string) $similar['maxGrowth']).'倍以下だった'.$count.'本です'
                .($similar['growth'] !== null ? '（この作品は'.$this->h(number_format($similar['growth'], 2)).'倍）' : '').'。'
                .$all.'本すべてで計算すると約'.$this->h($range.$market->unit()).'になります。'.$this->h($similar['note']).'</li>';
            $basis = '';
            if ($similar['dissimilar'] !== []) {
                $dissimilar = '<li>伸び方が違うため使わなかった作品（'.count($similar['dissimilar']).'本）<ul>'
                    .implode('', array_map($comparableItem, $similar['dissimilar'])).'</ul></li>';
            }
        }

        $excludedByCategory = [];
        foreach ($forecast['excluded'] as $row) {
            $category = trim((string) ($row['category'] ?? '')) ?: '使わなかった作品';
            $sources = $this->forecastSourceLinks((array) ($row['sources'] ?? []));
            $excludedByCategory[$category][] = $this->h((string) ($row['title'] ?? '')).($sources !== '' ? '（'.$sources.'）' : '');
        }
        $excluded = '';
        foreach ($excludedByCategory as $category => $titles) {
            $excluded .= '<li>'.$this->h($category).': '.implode('、', $titles).'</li>';
        }

        $revised = '';
        $prefix = '';
        if ($revision !== null) {
            $prefix = '最初の予想の';
            $now = [];
            foreach (['low' => '低め', 'mid' => '中央', 'high' => '高め'] as $key => $label) {
                $scenario = $forecast['scenarios'][$key];
                $now[] = $label.' 約'.$money($scenario['amount']).'（'.$this->h(number_format((float) $scenario['multiplier'], 2)).'倍・'.$this->h((string) $scenario['rank']).'位）';
            }
            $revised = '<li>いまの予想: 公開後の実績で見直したものです。'.$this->h((string) $this->formatRankingDate($revision['date'])).'時点の累計'.$money($revision['amount'])
                .'に、直近1週間の伸び'.$money($revision['weekGain']).($revision['weeks'] > 1 ? '（'.$revision['weeks'].'週間分の伸びからの見積もり）' : '').'×過去作の倍率を足しました。倍率は、過去作'.count($revision['multipliers'])
                .'本の「2週目のあとに伸びた額÷2週目の1週間の伸び」です。累計が更新されるたびに計算し直します。</li>'
                .'<li>いまの予想の結果: '.implode('、', $now).'。低め・中央・高めは倍率のいちばん小さい値・中央値・いちばん大きい値。</li>';
        }

        if ($forecast['raisedTo'] !== null) {
            $revised .= '<li>計算した額が最新の累計'.$money($forecast['raisedTo']).'を下回った分は、その累計まで引き上げて表示しています。</li>';
        }

        return $revised.'<li>'.$prefix.'計算: '.$this->h((string) ($latest['periodLabel'] ?? $market->baseLabel($baseKey))).'の興収'.$this->h($baseLabel)
            .'（'.$this->h($announcedText).'。'.$this->forecastSourceLinks((array) ($latest['sources'] ?? [])).'）に、'
            .'似た過去作'.$count.'本'.$basis.'の「最終興収÷'.$market->baseLabel($baseKey).'」の倍率を掛けました。</li>'
            .$selection
            .'<li>'.$prefix.'結果: '.implode('、', $scenarios).'。低め・中央・高めは'.$count.'本の倍率の'
            .$this->h($this->forecastQuantileLabel($q['low'])).'・'.$this->h($this->forecastQuantileLabel($q['mid'])).'・'.$this->h($this->forecastQuantileLabel($q['high'])).'。'
            .($forecast['quantileNote'] !== '' ? $this->h($forecast['quantileNote']) : '').'</li>'
            .($groups !== [] ? '<li>倍率の幅: '.implode('、', $groups).'</li>' : '')
            .'<li>順位: このサイトの'.$market->label().'ランキングの現在の金額と比べた順位です（この作品自身は除く）。ランキング本体の順位と金額は公表値のままです。</li>'
            .'<li>比べた作品（'.$count.'本）<ul>'.$comparables.'</ul></li>'
            .$dissimilar
            .($excluded !== '' ? '<li>外した作品<ul>'.$excluded.'</ul></li>' : '');
    }

    /** 分位点の読み方。0.5=中央値、0.25=下位25%点、0.75=上位25%点。 */
    private function forecastQuantileLabel(float $q): string
    {
        if (abs($q - 0.5) < 1e-9) {
            return '中央値';
        }
        $percent = fn (float $value): string => rtrim(rtrim(number_format($value * 100, 1), '0'), '.');

        return $q < 0.5 ? '下位'.$percent($q).'%点' : '上位'.$percent(1 - $q).'%点';
    }

    /**
     * ランキングの行と /now/ の作品欄（JS 無効時の静的 HTML）に付ける短い印。予想がある作品だけ。
     *
     * @param  array<string, mixed>  $movie
     */
    private function forecastBadgeHtml(array $movie): string
    {
        $badge = $movie['forecastBadge'] ?? null;
        if (! is_array($badge) || ($badge['href'] ?? '') === '') {
            return '';
        }

        return ' <a class="ranking-static-forecast" href="'.$this->h((string) $badge['href']).'">'.$this->h((string) ($badge['label'] ?? '')).'</a>';
    }

    /**
     * @param  list<array{id: string, title: string, href: string, revenue: ?string, posterUrl: ?string}>  $related
     */
    private function relatedMoviesHtml(array $related): string
    {
        if ($related === []) {
            return '';
        }

        $items = [];
        foreach ($related as $item) {
            $title = $this->h((string) $item['title']);
            $href = $this->h((string) $item['href']);
            $revenue = trim((string) ($item['revenue'] ?? ''));
            $items[] = '<li><a href="'.$href.'">'.$this->posterThumb($item['posterUrl'] ?? null)
                .'<span class="movie-related-title">'.$title.'</span></a>'
                .($revenue !== '' ? '<span class="movie-related-revenue">'.$this->h($revenue).'</span>' : '')
                .'</li>';
        }

        return '<section class="movie-section movie-related"><h2>関連作品</h2><ul class="movie-related-list">'.implode('', $items).'</ul></section>';
    }

    private function reportInternalLinks(string $output): void
    {
        $result = InternalLinkChecker::scan($output);
        $this->line('Internal links: '.$result['unique'].' unique across '.$result['scanned'].' HTML files');
        if ($result['missing'] === []) {
            return;
        }

        $this->warn(count($result['missing']).' broken internal link(s) (warning only):');
        foreach ($result['missing'] as $row) {
            $this->line('  '.$row['href'].'  (from '.$row['from'].')');
        }
    }

    private function exportTrustPages(string $output): void
    {
        File::ensureDirectoryExists($output.'/about');
        File::ensureDirectoryExists($output.'/privacy');

        File::put($output.'/about/index.html', $this->aboutPageHtml());
        File::put($output.'/privacy/index.html', $this->privacyPageHtml());
        File::put($output.'/404.html', $this->notFoundPageHtml());
    }

    private function siteFooterInnerHtml(): string
    {
        $year = $this->h((string) now('Asia/Tokyo')->year);
        $usdJpy = $this->usdJpyLabel();
        $wikiUrl = 'https://ja.wikipedia.org/wiki/'.rawurlencode('日本歴代興行成績上位の映画一覧');
        $ccUrl = 'https://creativecommons.org/licenses/by-sa/4.0/deed.ja';

        return <<<HTML
        <p class="site-footer-links"><a href="/series/">シリーズ興行収入</a> · <a href="/now/">公開中の動向</a> · <a href="/about/">このサイトについて</a> · <a href="/privacy/">プライバシーポリシー</a> · <a href="/feed.xml">RSS</a></p>
        <p>&copy; {$year} MUBIRAN. All rights reserved.</p>
        <p class="site-footer-attr">
            <a class="tmdb-attr" href="https://www.themoviedb.org/" target="_blank" rel="noreferrer">
                <img src="/images/tmdb-logo.svg" alt="The Movie Database (TMDB)" class="tmdb-logo" width="80" height="10">
            </a>
            日本の歴代興行収入は Wikipedia『<a href="{$wikiUrl}" target="_blank" rel="noreferrer">日本歴代興行成績上位の映画一覧</a>』（<a href="{$ccUrl}" target="_blank" rel="noreferrer">CC BY-SA 4.0</a>）を出典としています。
        </p>
        <p class="site-footer-disclaimer">This website uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.</p>
        <p class="site-footer-disclaimer">世界興収の円換算は 1ドル={$usdJpy}円の概算です。</p>
HTML;
    }

    private function contentPageHtml(
        string $path,
        string $pageTitle,
        string $metaDescription,
        string $breadcrumbLabel,
        string $heading,
        string $bodyHtml,
        string $robots = 'index, follow',
    ): string {
        $baseUrl = rtrim(config('app.url'), '/');
        $canonical = $this->encodeUrlPath($baseUrl.$path);
        $ogImage = $baseUrl.'/images/android-chrome-512x512.png';
        $styles = $this->viteStyles();

        $ePageTitle = $this->h($pageTitle);
        $eDescription = $this->h($metaDescription);
        $eCanonical = $this->h($canonical);
        $eOgImage = $this->h($ogImage);
        $eBreadcrumb = $this->h($breadcrumbLabel);
        $eHeading = $this->h($heading);
        $footer = $this->siteFooterInnerHtml();

        return <<<HTML
<!doctype html>
<html lang="ja">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{$eDescription}">
    <meta name="robots" content="{$robots}">
    <meta name="author" content="ムビラン">
    <meta name="language" content="ja">
    <link rel="canonical" href="{$eCanonical}">
    <title>{$ePageTitle}</title>
    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <link rel="icon" type="image/png" sizes="32x32" href="/images/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/images/favicon-16x16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/images/apple-touch-icon.png">
    <link rel="manifest" href="/site.webmanifest">
    <meta name="theme-color" content="#2c3e50">
    <meta property="og:title" content="{$ePageTitle}">
    <meta property="og:description" content="{$eDescription}">
    <meta property="og:type" content="website">
    <meta property="og:url" content="{$eCanonical}">
    <meta property="og:image" content="{$eOgImage}">
    <meta property="og:locale" content="ja_JP">
    <meta property="og:site_name" content="MUBIRAN - 映画興行収入ランキング">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{$ePageTitle}">
    <meta name="twitter:description" content="{$eDescription}">
    <meta name="twitter:image" content="{$eOgImage}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;700&family=Oswald:wght@400;700&display=swap" rel="stylesheet">
    {$styles}
  </head>
  <body class="content-page">
    <header>
      <a href="/" class="logo-link" aria-label="MUBIRAN トップ"><img src="/images/logo.png" alt="MUBIRAN" class="logo-img"></a>
    </header>
    <main class="container content-page-main">
      <nav class="content-breadcrumb" aria-label="パンくずリスト">
        <a href="/">ホーム</a>
        <span aria-hidden="true">›</span>
        <span>{$eBreadcrumb}</span>
      </nav>
      <article class="content-article">
        <h1 class="content-page-title">{$eHeading}</h1>
        {$bodyHtml}
      </article>
    </main>
    <footer>
      <div class="container">
        {$footer}
      </div>
    </footer>
  </body>
</html>
HTML;
    }

    private function aboutPageHtml(): string
    {
        $contactEmail = $this->h((string) config('app.contact_email'));
        $usdJpy = $this->h($this->usdJpyLabel());
        $wikiUrl = 'https://ja.wikipedia.org/wiki/'.rawurlencode('日本歴代興行成績上位の映画一覧');
        $ccUrl = 'https://creativecommons.org/licenses/by-sa/4.0/deed.ja';
        $body = <<<HTML
        <section class="content-section">
          <h2>MUBIRAN（ムビラン）とは</h2>
          <p>MUBIRANは、世界と日本の映画興行収入ランキングをわかりやすく掲載する情報サイトです。歴代ヒット作の興行成績に加え、公開中作品の伸びや順位変動も追えます。</p>
        </section>
        <section class="content-section">
          <h2>公開中の動向について</h2>
          <p>日本の興行収入は配給会社の発表ベースで更新されるため、毎日数字が動くわけではありません。当サイトは発表のたびに記録し、前回発表からの伸び・1日あたりのペース・順位変動を表示します。チケット料金のインフレは未調整です。</p>
        </section>
        <section class="content-section">
          <h2>掲載データについて</h2>
          <p>興行収入・作品情報は、主に以下の公開データをもとに整理・掲載しています。</p>
          <ul>
            <li>世界の作品情報・ポスター: <a href="https://www.themoviedb.org/" target="_blank" rel="noreferrer">TMDB（The Movie Database）</a></li>
            <li>日本の歴代興行収入: Wikipedia『<a href="{$wikiUrl}" target="_blank" rel="noreferrer">日本歴代興行成績上位の映画一覧</a>』（<a href="{$ccUrl}" target="_blank" rel="noreferrer">CC BY-SA 4.0</a>）</li>
          </ul>
          <p class="tmdb-about-logo"><a href="https://www.themoviedb.org/" target="_blank" rel="noreferrer"><img src="/images/tmdb-logo.svg" alt="The Movie Database (TMDB)" class="tmdb-logo" width="120" height="16"></a></p>
          <p>This website uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.</p>
          <p>日本の興行収入は配給会社の発表ベースです。公開中作品の数字は毎日は動きません。世界興収の円換算は 1ドル={$usdJpy}円の概算です。チケット料金のインフレは未調整です。</p>
          <p>表示内容は参考情報であり、公式の興行成績と異なる場合があります。</p>
        </section>
        <section class="content-section">
          <h2>データの更新</h2>
          <p>ランキングデータは毎日自動で更新されます。作品詳細やポスター画像も、定期的に再取得・反映されます。</p>
        </section>
        <section class="content-section">
          <h2>AI分析について</h2>
          <p>一部の作品には、興行成績や話題性をもとにしたAIによる解説文を掲載しています。これらは自動生成された参考情報であり、事実確認済みの評論ではありません。</p>
        </section>
        <section class="content-section">
          <h2>免責事項</h2>
          <p>本サイトの情報は正確性の確保に努めていますが、その完全性・最新性を保証するものではありません。掲載内容を利用したことによって生じた損害について、当サイトは一切の責任を負いません。</p>
        </section>
        <section class="content-section">
          <h2>お問い合わせ</h2>
          <p>掲載内容の修正依頼やお問い合わせは、<a href="mailto:{$contactEmail}">{$contactEmail}</a> までご連絡ください。</p>
        </section>
        <p class="content-back-link"><a href="/">ランキングトップへ戻る</a></p>
HTML;

        return $this->contentPageHtml(
            '/about/',
            'このサイトについて | MUBIRAN',
            'MUBIRAN（ムビラン）は世界・日本の映画興行収入ランキングを掲載するサイトです。データの出典、更新頻度、免責事項をご案内します。',
            'このサイトについて',
            'このサイトについて',
            $body,
        );
    }

    private function privacyPageHtml(): string
    {
        $updated = now('Asia/Tokyo')->format('Y年n月j日');
        $eUpdated = $this->h($updated);
        $contactEmail = $this->h((string) config('app.contact_email'));
        $body = <<<HTML
        <p class="content-updated">最終更新日: {$eUpdated}</p>
        <section class="content-section">
          <h2>基本方針</h2>
          <p>MUBIRAN（以下「当サイト」）は、利用者のプライバシーを尊重し、個人情報の保護に努めます。本ポリシーは、当サイトの利用に関する情報の取り扱いについて説明するものです。</p>
        </section>
        <section class="content-section">
          <h2>収集する情報</h2>
          <p>当サイトは、利用者が自ら入力しない限り、氏名・住所・電話番号などの個人を特定できる情報を収集しません。ただし、ホスティング事業者（Cloudflare）やアクセス解析の仕組みにより、以下の情報が自動的に記録される場合があります。</p>
          <ul>
            <li>IPアドレス</li>
            <li>ブラウザの種類・バージョン</li>
            <li>アクセス日時・参照元URL</li>
            <li>閲覧したページのURL</li>
          </ul>
        </section>
        <section class="content-section">
          <h2>Cookie・ローカルストレージ</h2>
          <p>当サイトでは、表示の利便性向上のため Service Worker を利用することがあります。これらのデータは端末内にのみ保存され、広告配信や第三者への販売には使用しません。</p>
        </section>
        <section class="content-section">
          <h2>第三者サービス</h2>
          <p>当サイトは、以下の外部サービスを利用しています。各サービスにおけるデータの取り扱いについては、それぞれのプライバシーポリシーをご確認ください。</p>
          <ul>
            <li><a href="https://www.cloudflare.com/privacypolicy/" target="_blank" rel="noreferrer">Cloudflare</a>（ホスティング・CDN）</li>
            <li><a href="https://www.themoviedb.org/privacy-policy" target="_blank" rel="noreferrer">TMDb</a>（映画データ・画像）</li>
            <li><a href="https://policies.google.com/privacy" target="_blank" rel="noreferrer">Google</a>（フォント配信）</li>
          </ul>
        </section>
        <section class="content-section">
          <h2>外部リンク</h2>
          <p>当サイトからリンクされている第三者のウェブサイトについて、当サイトはその内容やプライバシー慣行に関して責任を負いません。</p>
        </section>
        <section class="content-section">
          <h2>お問い合わせ</h2>
          <p>本ポリシーに関するお問い合わせは、<a href="mailto:{$contactEmail}">{$contactEmail}</a> までご連絡ください。</p>
        </section>
        <p class="content-back-link"><a href="/">ランキングトップへ戻る</a></p>
HTML;

        return $this->contentPageHtml(
            '/privacy/',
            'プライバシーポリシー | MUBIRAN',
            'MUBIRAN（ムビラン）のプライバシーポリシーです。収集する情報、Cookie、第三者サービスについて説明します。',
            'プライバシーポリシー',
            'プライバシーポリシー',
            $body,
        );
    }

    private function notFoundPageHtml(): string
    {
        $body = <<<'HTML'
        <p class="content-lead">お探しのページは見つかりませんでした。URLが変更されたか、削除された可能性があります。</p>
        <p class="content-back-link"><a href="/">ランキングトップへ戻る</a></p>
        <script>
        (function () {
          var path = location.pathname.replace(/\/+$/, '');
          var prefix = '/movies/';
          if (path.indexOf(prefix) !== 0) return;
          var slug = decodeURIComponent(path.slice(prefix.length));
          if (!slug || slug.indexOf('/') !== -1) return;
          var global = slug.match(/^(\d{3})_(\d+)$/);
          if (global) {
            location.replace('/movies/tmdb-' + global[2] + '/');
            return;
          }
          var japan = slug.match(/^jp_\d{3}_([0-9a-f]{8})$/);
          fetch('/data/legacy-map.json').then(function (response) {
            return response.ok ? response.json() : null;
          }).then(function (map) {
            if (!map) return;
            var key = (map.ids && map.ids[slug]) || (japan && map.japanHashes && map.japanHashes[japan[1]]);
            if (key && key !== slug) {
              location.replace('/movies/' + encodeURIComponent(key) + '/');
            }
          }).catch(function () {});
        })();
        </script>
HTML;

        return $this->contentPageHtml(
            '/404.html',
            'ページが見つかりません | MUBIRAN',
            'お探しのページは見つかりませんでした。',
            '404',
            'ページが見つかりません',
            $body,
            'noindex, follow',
        );
    }

    private function formatRankingDate(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->timezone('Asia/Tokyo')->format('Y年n月j日');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $movies
     */
    private function rankingIntro(array $movies, ?string $updatedAt): string
    {
        $updated = $this->formatRankingDate($updatedAt);
        $top = $movies[0] ?? null;
        $hasTop = is_array($top) && ($top['title'] ?? '') !== '' && ($top['revenue'] ?? '') !== '';
        if (! $hasTop) {
            $text = '興行収入の高い順に掲載しています';
            if ($updated) {
                $text .= '（'.$updated.'更新）';
            }

            return $text.'。';
        }

        $text = '1位は『'.$top['title'].'』の'.$top['revenue'];
        if ($updated) {
            $text .= '（'.$updated.'更新）';
        }

        return $text.'。';
    }

    /**
     * @param  list<array<string, mixed>>  $global
     * @param  list<array<string, mixed>>  $japan
     * @param  list<array<string, mixed>>  $boardOnly
     * @return array<string, array{revenue: string, rank: mixed}>
     */
    private function knownMovieIds(array $global, array $japan, array $boardOnly): array
    {
        $knownIds = [];
        foreach (array_merge($global, $japan, $boardOnly) as $movie) {
            $id = (string) ($movie['id'] ?? '');
            if ($id === '') {
                continue;
            }

            $knownIds[$id] = [
                'revenue' => (string) ($movie['revenue'] ?? ''),
                'rank' => $movie['rank'] ?? null,
            ];
        }

        return $knownIds;
    }

    /**
     * @param  array<string, mixed>  $movie
     * @param  array<string, true|array<string, mixed>>  $knownIds
     */
    private function siblingMoviePath(array $movie, bool $isJapan, array $knownIds): ?string
    {
        $tmdbId = MovieIdentity::tmdbIdFromKey((string) ($movie['id'] ?? ''));
        if ($tmdbId === null) {
            return null;
        }

        $sibling = $isJapan ? 'tmdb-'.$tmdbId : 'jp-tmdb-'.$tmdbId;
        if (! isset($knownIds[$sibling])) {
            return null;
        }

        return '/movies/'.$sibling.'/';
    }

    private function nowDisclaimer(bool $isGlobal = false): string
    {
        return $isGlobal
            ? '世界の興行収入は集計サイトの更新ベースです。伸びは前回の更新との差です。'
            : '日本の興行収入は配給会社の発表ベースです。数字は毎日は動きません。伸びは前回の発表との差です。';
    }

    /**
     * @param  array<string, mixed>  $insights
     * @return array{board: list<array<string, mixed>>, today: list<array<string, mixed>>, milestones: list<array<string, mixed>>, disclaimer: string}
     */
    private function nowPayload(array $insights, ?string $updatedAt = null, bool $isGlobal = false): array
    {
        return [
            'board' => is_array($insights['board'] ?? null) ? $insights['board'] : [],
            'today' => is_array($insights['today'] ?? null) ? $insights['today'] : [],
            'milestones' => is_array($insights['milestones'] ?? null) ? $insights['milestones'] : [],
            'disclaimer' => $this->nowDisclaimer($isGlobal),
            'updatedAt' => $updatedAt,
        ];
    }

    /**
     * /now/ のデータ時点。sitemap の /now/ lastmod と同じ値（公開中作品の最新の興収時点、無ければデータセット更新日）。
     *
     * @param  array<string, mixed>  $insights
     * @param  array<string, array<string, mixed>>  $moviesById
     */
    private function nowUpdatedAt(array $insights, array $moviesById, ?string $datasetUpdated): ?string
    {
        return $this->latestMovieAsOfTimestamp(
            $this->moviesForInsightItems($this->insightItems($insights), $moviesById),
            $datasetUpdated,
        );
    }

    /**
     * 「M月D日更新」。データ時点（日本時間）を使い、無ければビルド時点の日本時間。
     */
    private function nowUpdatedDateLabel(?string $updatedAt): string
    {
        $at = null;
        if (is_string($updatedAt) && $updatedAt !== '') {
            try {
                $at = Carbon::parse($updatedAt)->timezone('Asia/Tokyo');
            } catch (\Throwable) {
                $at = null;
            }
        }
        $at ??= now('Asia/Tokyo');

        return $at->format('n月j日').'更新';
    }

    private function nowJapanSeoName(): string
    {
        return '最新 映画興行収入ランキング（日本・公開中）';
    }

    private function nowJapanSeoTitle(?string $updatedAt): string
    {
        return $this->nowJapanSeoName().'｜'.$this->nowUpdatedDateLabel($updatedAt);
    }

    private function nowJapanSeoDescription(?string $updatedAt): string
    {
        $date = $this->nowUpdatedDateLabel($updatedAt);

        return '【'.$date.'】日本で公開中の映画の最新興行収入ランキング。週末興行など配給会社の発表をもとに、累計興収と前回発表からの伸び、1日あたりのペース、10億円・100億円などの節目到達をまとめ、作品ごとの推移グラフとあわせて毎日チェックできます。';
    }

    private function nowGlobalSeoName(): string
    {
        return '最新 映画興行収入ランキング（世界・公開中）';
    }

    private function nowGlobalSeoTitle(?string $updatedAt): string
    {
        return $this->nowGlobalSeoName().'｜'.$this->nowUpdatedDateLabel($updatedAt);
    }

    private function nowGlobalSeoDescription(?string $updatedAt): string
    {
        $date = $this->nowUpdatedDateLabel($updatedAt);

        return '【'.$date.'】世界で公開中の映画の最新興行収入ランキング。集計サイトの世界興収をもとに、累計興収と前回更新からの伸び、1日あたりのペース、10億ドルなどの節目到達や歴代順位の変化をまとめ、話題作の勢いを毎日チェックできます。';
    }

    /**
     * 検索エンジンと JS 無効時向けの本文を、アプリ描画まで画面に出さない。
     * html.js が付くのはインラインスクリプトが動いたときだけなので、JS 無効時は一覧が見える。
     */
    private function rankingFallbackGuard(): string
    {
        return <<<'HTML'
<script>document.documentElement.classList.add('js')</script>
<style>html.js .ranking-static,html.js .now-static{display:none}</style>
HTML;
    }

    /**
     * @param  list<array<string, mixed>>  $movies
     */
    private function rankingSeoName(bool $isJapan, ?string $origin = null): string
    {
        if ($isJapan && $origin !== null && isset(self::JAPAN_ORIGIN_PAGES[$origin])) {
            return self::JAPAN_ORIGIN_PAGES[$origin]['name'];
        }

        return $isJapan ? '日本の歴代映画興行収入ランキング' : '世界の歴代映画興行収入ランキング';
    }

    /**
     * 「【2026年最新】」の年。ランキングのデータ更新日（日本時間）の年で、無ければビルド時点の年。
     */
    private function rankingSeoYear(?string $updatedAt): int
    {
        if (is_string($updatedAt) && $updatedAt !== '') {
            try {
                // formatRankingDate（画面と description の更新日）と同じ読み方にして、年と日付をずらさない。
                return Carbon::parse($updatedAt)->timezone('Asia/Tokyo')->year;
            } catch (\Throwable) {
                // ビルド時点の年を使う
            }
        }

        return now('Asia/Tokyo')->year;
    }

    /**
     * /・/japan/・/japan/hoga/ などの title。日付は入れず年だけにする（日付は description と画面に出す）。
     * 日本は掲載件数を「TOP200」のように付ける。件数はデータの実件数。
     *
     * @param  list<array<string, mixed>>  $movies
     */
    private function rankingSeoTitle(array $movies, bool $isJapan, ?string $updatedAt, ?string $origin = null): string
    {
        $count = count($movies);
        $top = $isJapan && $count > 0 ? 'TOP'.$count : '';

        return $this->rankingSeoName($isJapan, $origin).$top.'【'.$this->rankingSeoYear($updatedAt).'年最新】｜MUBIRAN';
    }

    /**
     * ランキング表の下の出典・集計基準・更新日の注記。文言とリンク先は /about/ に合わせる。
     */
    private function rankingSourceNoteHtml(bool $isJapan, ?string $updatedAt, ?string $origin = null): string
    {
        $wikiUrl = 'https://ja.wikipedia.org/wiki/'.rawurlencode('日本歴代興行成績上位の映画一覧');
        $ccUrl = 'https://creativecommons.org/licenses/by-sa/4.0/deed.ja';
        $tmdbLink = '<a href="https://www.themoviedb.org/" target="_blank" rel="noreferrer">TMDB（The Movie Database）</a>';

        if ($isJapan) {
            $basis = match ($origin) {
                'hoga' => '集計の基準: 日本国内の歴代興行収入（円）の上位作品のうち、製作国が日本の作品。',
                'yoga' => '集計の基準: 日本国内の歴代興行収入（円）の上位作品のうち、製作国が日本以外の作品。共同製作は最初に書かれた国で分けています。',
                default => '集計の基準: 日本国内の歴代興行収入（円）。邦画・洋画を含みます。',
            };
            $source = '出典: 日本の歴代興行収入は Wikipedia『<a href="'.$this->h($wikiUrl).'" target="_blank" rel="noreferrer">日本歴代興行成績上位の映画一覧</a>』（<a href="'.$this->h($ccUrl).'" target="_blank" rel="noreferrer">CC BY-SA 4.0</a>）。作品情報・ポスターは '.$tmdbLink.'。';
        } else {
            $basis = '集計の基準: 全世界の累計興行収入（米ドル）。';
            $source = '出典: 興行収入・作品情報・ポスターは '.$tmdbLink.'。';
        }

        $updated = $this->formatRankingDate($updatedAt);
        $last = ($updated ? 'データ更新日: '.$this->h($updated).' · ' : '').'<a href="/about/">このサイトについて</a>';

        return '<aside class="ranking-static-source" aria-label="出典と集計の基準">'
            .'<p><small>'.$basis.'</small></p>'
            .'<p><small>'.$source.'</small></p>'
            .'<p><small>This website uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.</small></p>'
            .'<p><small>'.$last.'</small></p>'
            .'</aside>';
    }

    private function rankingStaticHtml(array $movies, bool $isJapan, ?string $updatedAt, ?string $origin = null, ?int $japanTotal = null): string
    {
        $heading = $this->rankingSeoName($isJapan, $origin);
        $intro = ($origin !== null ? $this->japanOriginLead($origin, count($movies), $japanTotal) : '')
            .$this->rankingIntro($movies, $updatedAt);
        $otherHref = $isJapan ? '/' : '/japan/';
        $otherLabel = $this->rankingSeoName(! $isJapan);
        // 日本ランキング・邦画・洋画のページどうしを通常のリンクでつなぐ（今いるページは除く）
        $japanLinks = '';
        if ($isJapan) {
            if ($origin !== null) {
                $japanLinks .= '<a href="/japan/">'.$this->h($this->rankingSeoName(true)).'</a> · ';
            }
            foreach (self::JAPAN_ORIGIN_PAGES as $key => $page) {
                if ($key !== $origin) {
                    $japanLinks .= '<a href="/japan/'.$key.'/">'.$this->h($page['label'].'ランキング').'</a> · ';
                }
            }
        }
        $items = '';
        foreach ($movies as $movie) {
            $slug = $this->movieSlug((string) ($movie['slug'] ?? $movie['id'] ?? ''));
            if ($slug === '') {
                continue;
            }
            $items .= '<li><span class="ranking-static-rank">'.$this->h((string) ($movie['rank'] ?? '')).'</span> '
                .'<a href="/movies/'.$this->h($slug).'/">'.$this->h((string) ($movie['title'] ?? '')).'</a> '
                .$this->forecastBadgeHtml($movie)
                .'<span class="ranking-static-revenue">'.$this->h((string) ($movie['revenue'] ?? '')).'</span></li>'."\n";
        }

        return '<main class="container ranking-static">'
            .'<h1 class="page-title">'.$this->h($heading).'</h1>'
            .'<p class="ranking-static-intro">'.$this->h($intro).'</p>'
            .'<ol class="ranking-static-list">'."\n".$items.'</ol>'
            .$this->rankingSourceNoteHtml($isJapan, $updatedAt, $origin)
            .'<p class="ranking-static-switch">'.$japanLinks.'<a href="'.$this->h($otherHref).'">'.$this->h($otherLabel).'</a>'
            .' · <a href="'.($isJapan ? '/now/' : '/now/global/').'">公開中の興行収入</a>'
            .' · <a href="/series/">シリーズ興行収入</a></p>'
            .$this->popularSeriesHtml($isJapan)
            .'</main>';
    }

    /**
     * 人気シリーズ・ブランドへのリンク欄。JS 描画側（static-site.js の popularSeriesHtml）と同じマークアップ。
     */
    private function popularSeriesHtml(bool $isJapan): string
    {
        $links = $this->popularSeriesLinks[$isJapan ? 'japan' : 'global'] ?? [];
        if ($links === []) {
            return '';
        }
        $items = [];
        foreach ($links as $link) {
            $items[] = '<a href="'.$this->h($link['href']).'">'.$this->h($link['name']).'</a>';
        }
        $allHref = $isJapan ? '/series/' : '/series/global/';

        return '<nav class="popular-series" aria-label="人気のシリーズ・ブランド">'
            .'<h2 class="popular-series-title">人気のシリーズ・ブランド</h2>'
            .'<p class="popular-series-links">'.implode(' · ', $items)
            .' （<a href="'.$this->h($allHref).'">すべてのシリーズ</a>）</p>'
            .'</nav>';
    }

    /**
     * JS がランキング画面を描き直すときに同じ欄を出せるよう、両地域分を JSON で埋め込む。
     */
    private function popularSeriesJsonScript(): string
    {
        if (($this->popularSeriesLinks['global'] ?? []) === [] && ($this->popularSeriesLinks['japan'] ?? []) === []) {
            return '';
        }
        $strip = fn (array $links): array => array_map(
            fn (array $link): array => ['name' => $link['name'], 'href' => $link['href']],
            $links
        );
        $json = json_encode([
            'global' => $strip($this->popularSeriesLinks['global'] ?? []),
            'japan' => $strip($this->popularSeriesLinks['japan'] ?? []),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

        return '<script type="application/json" id="popular-series">'.$json.'</script>';
    }

    /**
     * @param  list<array<string, mixed>>  $movies
     */
    private function rankingItemListJson(array $movies, bool $isJapan, ?string $origin = null): string
    {
        $baseUrl = rtrim(config('app.url'), '/');
        $elements = [];
        foreach ($movies as $offset => $movie) {
            $slug = $this->movieSlug((string) ($movie['slug'] ?? $movie['id'] ?? ''));
            $title = (string) ($movie['title'] ?? '');
            if ($slug === '' || $title === '') {
                continue;
            }
            $elements[] = [
                '@type' => 'ListItem',
                'position' => is_numeric($movie['rank'] ?? null) ? (int) $movie['rank'] : $offset + 1,
                'name' => $title,
                'url' => $baseUrl.'/movies/'.$slug.'/',
            ];
        }

        if ($elements === []) {
            return '';
        }

        $json = json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'name' => $this->rankingSeoName($isJapan, $origin),
            'itemListElement' => $elements,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);

        return '<script type="application/ld+json">'.$json.'</script>';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function nowStaticHtml(array $payload, bool $isGlobal): string
    {
        $heading = $isGlobal ? '公開中映画の勢い（世界）' : '公開中映画の勢い（日本）';
        $lead = $isGlobal
            ? '世界興行収入の動きを記録しています。数字は集計サイトの更新ベースです。'
            : '日本の興行収入は配給会社の発表ベース。発表のたびに、伸びとペースを記録しています。';
        $otherHref = $isGlobal ? '/now/' : '/now/global/';
        $otherLabel = $isGlobal ? '公開中映画の勢い（日本）' : '公開中映画の勢い（世界）';
        $board = is_array($payload['board'] ?? null) ? $payload['board'] : [];
        $moving = [];
        $waiting = [];
        foreach ($board as $movie) {
            if (! is_array($movie)) {
                continue;
            }
            if (($movie['delta'] ?? null) !== null) {
                $moving[] = $movie;
            } else {
                $waiting[] = $movie;
            }
        }
        $moving = $this->sortNowBoard($moving, 'delta');
        usort($waiting, fn (array $left, array $right) => ((int) ($right['boxOffice'] ?? 0)) <=> ((int) ($left['boxOffice'] ?? 0)));
        $hero = $moving[0] ?? null;
        $rest = $hero === null ? $moving : array_values(array_filter($moving, fn (array $movie) => $movie !== $hero));

        $sections = '<p class="now-lead">'.$this->h($lead).'</p>';
        if (is_array($hero)) {
            $sections .= $this->nowHeroHtml($hero);
        }
        if ($rest !== []) {
            $sections .= '<h2 class="now-section-title">伸びている作品</h2>'
                .'<section class="now-board" aria-label="伸びている作品">'
                .implode('', array_map(fn (array $movie) => $this->nowCardHtml($movie), $rest))
                .'</section>';
        } elseif ($hero === null && $board !== []) {
            $sections .= '<p class="now-quiet now-board-empty">いまは次の発表待ちです。数字が動いた作品がここに並びます。</p>';
        }
        if ($board === []) {
            $sections .= '<p class="now-quiet now-board-empty">いま公開中として追跡している作品はありません。データが入り次第ここに並びます。</p>';
        }
        if ($waiting !== []) {
            $sections .= '<section class="now-waiting" aria-label="次の発表待ち">'
                .'<h2 class="now-section-title">次の発表待ち</h2>'
                .'<ul class="now-waiting-list">'
                .implode('', array_map(fn (array $movie) => $this->nowWaitingHtml($movie), $waiting))
                .'</ul></section>';
        }
        $sections .= $this->nowTimelineHtml($payload);
        $sections .= '<p class="now-disclaimer">'.$this->h((string) ($payload['disclaimer'] ?? $this->nowDisclaimer($isGlobal))).'</p>';

        return '<main class="container now-static">'
            .'<h1 class="page-title now-page-title">'.$this->h($heading).'</h1>'
            .'<div class="now-page">'.$sections.'</div>'
            .'<p class="ranking-static-switch"><a href="'.$this->h($otherHref).'">'.$this->h($otherLabel).'</a></p>'
            .'</main>';
    }

    /**
     * @param  list<array<string, mixed>>  $movies
     * @return list<array<string, mixed>>
     */
    private function sortNowBoard(array $movies, string $sort = 'delta'): array
    {
        usort($movies, function (array $left, array $right) use ($sort): int {
            return match ($sort) {
                'pace' => ((float) ($right['dailyPace'] ?? -1)) <=> ((float) ($left['dailyPace'] ?? -1)),
                'total' => ((int) ($right['boxOffice'] ?? 0)) <=> ((int) ($left['boxOffice'] ?? 0)),
                'rank' => ((int) ($right['rankDelta'] ?? -999)) <=> ((int) ($left['rankDelta'] ?? -999)),
                'days' => ((int) ($left['daysSinceRelease'] ?? 9999)) <=> ((int) ($right['daysSinceRelease'] ?? 9999)),
                default => ((float) ($right['delta'] ?? -1)) <=> ((float) ($left['delta'] ?? -1)),
            };
        });

        return $movies;
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function nowMovieHref(array $movie): string
    {
        $slug = (string) ($movie['slug'] ?? $movie['key'] ?? $movie['id'] ?? '');

        return $slug === '' ? '' : '/movies/'.$this->h($slug).'/';
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function nowTitleLink(array $movie): string
    {
        $href = $this->nowMovieHref($movie);
        $title = $this->h((string) ($movie['title'] ?? ''));
        if ($href === '') {
            return $title;
        }

        return '<a href="'.$href.'">'.$title.'</a>';
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function nowPosterDiv(array $movie, string $className): string
    {
        $url = (string) ($movie['posterUrl'] ?? '');
        if ($url === '') {
            return '<div class="'.$this->h($className).' now-poster-empty"></div>';
        }

        return '<div class="'.$this->h($className).'" style="background-image:url(\''.$this->h($url).'\')"></div>';
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function nowPeriodLine(array $movie): string
    {
        $items = is_array($movie['periodGrowth'] ?? null) ? $movie['periodGrowth'] : [];
        if ($items === []) {
            return '';
        }
        $spans = [];
        foreach ($items as $item) {
            if (! is_array($item) || ($item['label'] ?? '') === '') {
                continue;
            }
            $spans[] = '<span>'.$this->h((string) $item['label']).'</span>';
        }

        return $spans === [] ? '' : '<p class="now-period">'.implode('', $spans).'</p>';
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function nowMilestoneText(array $movie): string
    {
        $next = is_array($movie['nextMilestone'] ?? null) ? $movie['nextMilestone'] : null;
        if ($next === null || ($next['label'] ?? '') === '' || ($next['remainingLabel'] ?? '') === '') {
            return '';
        }

        return $next['label'].'まで あと'.$next['remainingLabel'];
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function nowDaysSinceReleaseText(array $movie): string
    {
        $days = $movie['daysSinceRelease'] ?? null;
        if ($days === null) {
            return '';
        }
        $revivalDate = is_string($movie['currentReleaseDate'] ?? null) && $movie['currentReleaseDate'] !== ''
            ? $movie['currentReleaseDate']
            : null;

        return Insights::daysSinceReleaseLabel((int) $days, $revivalDate) ?? '';
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function nowContextText(array $movie): string
    {
        $parts = [];
        $daysLabel = $this->nowDaysSinceReleaseText($movie);
        if ($daysLabel !== '') {
            $parts[] = $daysLabel;
        }
        if (! empty($movie['rank'])) {
            $parts[] = '歴代'.(int) $movie['rank'].'位';
        }
        if (! empty($movie['rankDeltaLabel'])) {
            $parts[] = (string) $movie['rankDeltaLabel'];
        }

        return implode('・', $parts);
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function nowHeroHtml(array $movie): string
    {
        $href = $this->nowMovieHref($movie);
        $backdrop = ($movie['posterUrl'] ?? '') !== ''
            ? '<div class="now-hero-backdrop" style="background-image:url(\''.$this->h((string) $movie['posterUrl']).'\')"></div>'
            : '';
        $milestone = $this->nowMilestoneText($movie);
        $stats = '';
        if (! empty($movie['dailyPaceLabel'])) {
            $stats .= '<div class="now-hero-stat"><span>ペース</span><strong>'.$this->h((string) $movie['dailyPaceLabel']).'</strong></div>';
        }
        $stats .= '<div class="now-hero-stat"><span>累計</span><strong>'.$this->h((string) ($movie['revenueLabel'] ?? $movie['revenue'] ?? '')).'</strong></div>';
        if ($milestone !== '') {
            $stats .= '<div class="now-hero-stat now-hero-milestone"><span>次の節目</span><strong>'.$this->h($milestone).'</strong></div>';
        }
        $deltaSmall = ! empty($movie['daysSincePrev'])
            ? ' '.$this->h((string) $movie['daysSincePrev']).'日ぶりの発表'
            : ' 前回発表から';
        $context = $this->nowContextText($movie);
        $passed = ! empty($movie['passedLabel'])
            ? '<p class="now-hero-passed">'.$this->h((string) $movie['passedLabel']).'</p>'
            : '';

        return '<section class="now-hero"'.($href !== '' ? ' data-movie-id="'.$this->h((string) ($movie['key'] ?? '')).'"' : '').'>'
            .$backdrop
            .'<div class="now-hero-inner">'
            .$this->nowPosterDiv($movie, 'now-hero-poster')
            .'<div class="now-hero-body">'
            .'<p class="now-hero-tag">今いちばん伸びている</p>'
            .'<div class="now-hero-title-row"><h2 class="now-hero-title">'.$this->nowTitleLink($movie).'</h2>'.$this->forecastBadgeHtml($movie).'</div>'
            .'<p class="now-hero-delta">'.$this->h((string) ($movie['deltaLabel'] ?? '')).'<small>'.$deltaSmall.'</small></p>'
            .$this->nowPeriodLine($movie)
            .'<div class="now-hero-stats">'.$stats.'</div>'
            .$passed
            .($context !== '' ? '<p class="now-hero-context">'.$this->h($context).'</p>' : '')
            .'</div></div></section>';
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function nowCardHtml(array $movie): string
    {
        $href = $this->nowMovieHref($movie);
        $milestone = $this->nowMilestoneText($movie);
        $context = $this->nowContextText($movie);
        $deltaSmall = ! empty($movie['daysSincePrev'])
            ? '<small> '.$this->h((string) $movie['daysSincePrev']).'日ぶりの発表</small>'
            : '';
        $pace = ! empty($movie['dailyPaceLabel'])
            ? '<span class="now-stat">ペース '.$this->h((string) $movie['dailyPaceLabel']).'</span>'
            : '';
        $passed = ! empty($movie['passedLabel'])
            ? '<p class="now-passed">'.$this->h((string) $movie['passedLabel']).'</p>'
            : '';
        $spark = $this->nowSparklineSvg(array_slice(is_array($movie['sparkline'] ?? null) ? $movie['sparkline'] : [], -16));

        return '<article class="now-card"'.($href !== '' ? ' data-movie-id="'.$this->h((string) ($movie['key'] ?? '')).'"' : '').'>'
            .$this->nowPosterDiv($movie, 'now-poster')
            .'<div class="now-card-body">'
            .'<div class="now-card-top"><h3 class="now-title">'.$this->nowTitleLink($movie).'</h3>'.$this->forecastBadgeHtml($movie).'</div>'
            .'<p class="now-card-delta">'.$this->h((string) ($movie['deltaLabel'] ?? '')).$deltaSmall.'</p>'
            .$this->nowPeriodLine($movie)
            .'<div class="now-card-stats">'
            .$pace
            .'<span class="now-stat">累計 '.$this->h((string) ($movie['revenueLabel'] ?? $movie['revenue'] ?? '')).'</span>'
            .($milestone !== '' ? '<span class="now-stat now-stat-milestone">'.$this->h($milestone).'</span>' : '')
            .'</div>'
            .$passed
            .'<div class="now-card-foot"><span class="now-context">'.$this->h($context).'</span>'.$spark.'</div>'
            .'</div></article>';
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    private function nowWaitingHtml(array $movie): string
    {
        $period = [];
        foreach (is_array($movie['periodGrowth'] ?? null) ? $movie['periodGrowth'] : [] as $item) {
            if (is_array($item) && ($item['label'] ?? '') !== '') {
                $period[] = (string) $item['label'];
            }
        }
        $meta = array_filter([
            '累計 '.($movie['revenueLabel'] ?? $movie['revenue'] ?? ''),
            $period === [] ? null : implode(' · ', $period),
            $this->nowDaysSinceReleaseText($movie) ?: null,
            ! empty($movie['lastObservedAt']) ? $this->formatNowDate((string) $movie['lastObservedAt']).'記録' : '',
        ]);

        return '<li class="now-waiting-row" data-movie-id="'.$this->h((string) ($movie['key'] ?? '')).'">'
            .$this->nowPosterDiv($movie, 'now-waiting-poster')
            .'<div class="now-waiting-body">'
            .'<div class="now-waiting-title-row"><span class="now-waiting-title">'.$this->nowTitleLink($movie).'</span>'.$this->forecastBadgeHtml($movie).'</div>'
            .'<span class="now-waiting-meta">'.$this->h(implode('・', $meta)).'</span>'
            .'</div>'
            .'<span class="now-waiting-status">次の発表待ち</span>'
            .'</li>';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function nowTimelineHtml(array $payload): string
    {
        $items = [];
        foreach (is_array($payload['today'] ?? null) ? $payload['today'] : [] as $movie) {
            if (! is_array($movie) || empty($movie['deltaLabel'])) {
                continue;
            }
            $items[] = [
                'at' => (string) ($movie['lastChangeAt'] ?? $movie['lastObservedAt'] ?? ''),
                'type' => 'delta',
                'title' => (string) ($movie['title'] ?? ''),
                'text' => $movie['deltaLabel'].(! empty($movie['dailyPaceLabel']) ? '（'.$movie['dailyPaceLabel'].'のペース）' : ''),
            ];
        }
        foreach (is_array($payload['milestones'] ?? null) ? $payload['milestones'] : [] as $milestone) {
            if (! is_array($milestone)) {
                continue;
            }
            $items[] = [
                'at' => (string) ($milestone['reachedAt'] ?? ''),
                'type' => 'milestone',
                'title' => (string) ($milestone['title'] ?? ''),
                'text' => (string) ($milestone['label'] ?? '').(isset($milestone['daysToReach']) && $milestone['daysToReach'] !== null
                    ? '（公開'.(int) $milestone['daysToReach'].'日目）'
                    : ''),
            ];
        }
        usort($items, fn (array $left, array $right) => strcmp($right['at'], $left['at']));
        $items = array_slice($items, 0, 10);
        if ($items === []) {
            $list = '<p class="now-quiet">直近の発表・節目の到達はまだありません。</p>';
        } else {
            $rows = '';
            foreach ($items as $item) {
                $rows .= '<li class="now-timeline-item now-timeline-'.$this->h($item['type']).'">'
                    .'<span class="now-timeline-date">'.$this->h($this->formatNowDate($item['at'])).'</span>'
                    .'<span class="now-timeline-text"><strong>'.$this->h($item['title']).'</strong> '.$this->h($item['text']).'</span>'
                    .'</li>';
            }
            $list = '<ul>'.$rows.'</ul>';
        }

        return '<section class="now-timeline" aria-label="最近の動き"><h2>最近の動き</h2>'.$list.'</section>';
    }

    /**
     * @param  list<array<string, mixed>>  $points
     */
    private function nowSparklineSvg(array $points): string
    {
        if (count($points) < 2) {
            return '';
        }
        $values = array_map(fn (array $point) => (float) ($point['boxOffice'] ?? 0), $points);
        $min = min($values);
        $max = max($values);
        $span = max(1, $max - $min);
        $width = 84;
        $height = 28;
        $last = count($values) - 1;
        $coords = [];
        foreach ($values as $index => $value) {
            $x = $last === 0 ? 0.0 : ($index / $last) * $width;
            $y = $height - (($value - $min) / $span) * ($height - 4) - 2;
            $coords[] = sprintf('%.1f,%.1f', $x, $y);
        }

        return '<svg class="now-sparkline" viewBox="0 0 '.$width.' '.$height.'" width="'.$width.'" height="'.$height.'" aria-hidden="true">'
            .'<polyline fill="none" stroke="currentColor" stroke-width="2" points="'.implode(' ', $coords).'"/>'
            .'</svg>';
    }

    private function formatNowDate(?string $iso): string
    {
        if ($iso === null || $iso === '') {
            return '';
        }
        try {
            return Carbon::parse($iso)->timezone('Asia/Tokyo')->format('n/j');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function nowItemListJson(array $payload, bool $isGlobal): string
    {
        $baseUrl = rtrim(config('app.url'), '/');
        $elements = [];
        foreach (is_array($payload['board'] ?? null) ? $payload['board'] : [] as $offset => $movie) {
            if (! is_array($movie)) {
                continue;
            }
            $slug = (string) ($movie['slug'] ?? $movie['key'] ?? '');
            $title = (string) ($movie['title'] ?? '');
            if ($slug === '' || $title === '') {
                continue;
            }
            $elements[] = [
                '@type' => 'ListItem',
                'position' => $offset + 1,
                'name' => $title,
                'url' => $baseUrl.'/movies/'.$slug.'/',
            ];
        }
        if ($elements === []) {
            return '';
        }

        $json = json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'name' => $isGlobal ? $this->nowGlobalSeoName() : $this->nowJapanSeoName(),
            'itemListElement' => $elements,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);

        return '<script type="application/ld+json">'.$json.'</script>';
    }

    /**
     * @param  list<array<string, mixed>>  $rankingMovies
     * @param  array<string, mixed>|null  $nowPayload
     * @return array{title: string, description: string, canonical: string, jsonLd: string, appHtml: string}
     */
    private function indexMeta(string $path, array $rankingMovies = [], ?string $rankingUpdated = null, ?array $nowPayload = null, ?int $japanTotal = null): array
    {
        $baseUrl = rtrim(config('app.url'), '/');
        $canonical = $this->encodeUrlPath($baseUrl.($path === '/' ? '/' : rtrim($path, '/').'/'));
        $isNowGlobal = $path === '/now/global' || $path === '/now/global/';
        $isNow = str_starts_with($path, '/now');
        $origin = $this->japanOriginFromPath($path);
        $isJapanRanking = $path === '/japan' || $path === '/japan/' || $origin !== null;
        $isRanking = ! $isNow && ($path === '/' || $isJapanRanking);
        $nowPayload ??= ['board' => [], 'today' => [], 'milestones' => [], 'disclaimer' => $this->nowDisclaimer($isNowGlobal)];

        if ($isNowGlobal) {
            $nowUpdatedAt = is_string($nowPayload['updatedAt'] ?? null) ? $nowPayload['updatedAt'] : null;
            $title = $this->nowGlobalSeoTitle($nowUpdatedAt);
            $description = $this->nowGlobalSeoDescription($nowUpdatedAt);
        } elseif ($isNow) {
            $nowUpdatedAt = is_string($nowPayload['updatedAt'] ?? null) ? $nowPayload['updatedAt'] : null;
            $title = $this->nowJapanSeoTitle($nowUpdatedAt);
            $description = $this->nowJapanSeoDescription($nowUpdatedAt);
        } elseif ($origin !== null) {
            $title = $this->rankingSeoTitle($rankingMovies, true, $rankingUpdated, $origin);
            $description = $this->japanOriginLead($origin, count($rankingMovies), $japanTotal)
                .$this->rankingIntro($rankingMovies, $rankingUpdated);
        } elseif ($isJapanRanking) {
            $title = $this->rankingSeoTitle($rankingMovies, true, $rankingUpdated);
            $description = '日本の歴代映画興行収入ランキング（邦画・洋画）。'.$this->rankingIntro($rankingMovies, $rankingUpdated);
        } else {
            $title = $this->rankingSeoTitle($rankingMovies, false, $rankingUpdated);
            $description = '世界の歴代映画興行収入ランキング。'.$this->rankingIntro($rankingMovies, $rankingUpdated);
        }

        return [
            'title' => $title,
            'description' => $description,
            'canonical' => $canonical,
            'jsonLd' => $isRanking
                ? $this->rankingItemListJson($rankingMovies, $isJapanRanking, $origin)
                : ($isNow ? $this->nowItemListJson($nowPayload, $isNowGlobal) : ''),
            'appHtml' => $isRanking
                ? $this->rankingStaticHtml($rankingMovies, $isJapanRanking, $rankingUpdated, $origin, $japanTotal)
                : ($isNow ? $this->nowStaticHtml($nowPayload, $isNowGlobal) : ''),
        ];
    }

    /**
     * 邦画・洋画ページの説明の書き出し。日本の歴代ランキングの上位から抜き出した一覧だと分かるようにする。
     */
    private function japanOriginLead(string $origin, int $count, ?int $japanTotal): string
    {
        $label = self::JAPAN_ORIGIN_PAGES[$origin]['label'];
        $lead = '日本で公開された'.$label.'の歴代興行収入ランキング。';
        if ($japanTotal !== null && $japanTotal > 0) {
            $lead .= '日本の歴代上位'.$japanTotal.'作品のうち'.$label.$count.'作品。';
        }

        return $lead;
    }

    /**
     * @param  list<array<string, mixed>>  $rankingMovies
     * @param  array<string, mixed>|null  $nowPayload
     */
    private function indexHtml(string $path = '/', array $rankingMovies = [], ?string $rankingUpdated = null, ?array $nowPayload = null, ?int $japanTotal = null): string
    {
        $styles = $this->viteStyles();
        $script = $this->viteScript();
        $meta = $this->indexMeta($path, $rankingMovies, $rankingUpdated, $nowPayload, $japanTotal);
        $title = $this->h($meta['title']);
        $description = $this->h($meta['description']);
        $canonical = $this->h($meta['canonical']);
        $keywords = $this->h('映画,興行収入,ランキング,売上,日本映画,世界の映画,最新,ムビラン,ボックスオフィス,映画統計,映画データ,映画売上,興行成績,映画ランキング,最新映画,公開中');
        $ogImage = $this->h(rtrim(config('app.url'), '/').'/images/android-chrome-512x512.png');
        $jsonLd = $meta['jsonLd'];
        $appHtml = $meta['appHtml'];
        $boot = $this->rankingFallbackGuard();
        $popularSeries = $this->popularSeriesJsonScript();

        return <<<HTML
<!doctype html>
<html lang="ja">
  <head>
    <meta charset="utf-8">
    {$boot}
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{$description}">
    <meta name="keywords" content="{$keywords}">
    <meta name="robots" content="index, follow">
    <meta name="author" content="ムビラン">
    <meta name="language" content="ja">
    <link rel="canonical" href="{$canonical}">
    <title>{$title}</title>
    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <link rel="icon" type="image/png" sizes="32x32" href="/images/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/images/favicon-16x16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/images/apple-touch-icon.png">
    <link rel="manifest" href="/site.webmanifest">
    <meta name="theme-color" content="#2c3e50">
    <meta property="og:title" content="{$title}">
    <meta property="og:description" content="{$description}">
    <meta property="og:type" content="website">
    <meta property="og:url" content="{$canonical}">
    <meta property="og:image" content="{$ogImage}">
    <meta property="og:locale" content="ja_JP">
    <meta property="og:site_name" content="MUBIRAN - 映画興行収入ランキング">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{$title}">
    <meta name="twitter:description" content="{$description}">
    <meta name="twitter:image" content="{$ogImage}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;700&family=Oswald:wght@400;700&display=swap" rel="stylesheet">
    {$styles}
    {$jsonLd}
  </head>
  <body>
    <div id="app" aria-live="polite">{$appHtml}</div>
    {$popularSeries}
    <script>
      document.addEventListener('click', function (event) {
        var node = event.target;
        if (node && node.nodeType !== 1) node = node.parentElement;
        if (!node || !node.closest) return;
        var link = node.closest('#app a[href^="/movies/"]');
        if (!link || event.button !== 0) return;
        if (link.closest('.now-hero, .now-card, .now-waiting-row')) return;
        event.preventDefault();
      }, true);
    </script>
    <script type="module" src="{$script}" onerror="document.documentElement.classList.remove('js')"></script>
    <script>
      if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => {
          navigator.serviceWorker.register('/sw.js').catch(() => {});
        });
      }
    </script>
  </body>
</html>
HTML;
    }
}
