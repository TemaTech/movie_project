<?php

namespace App\Services\Series;

use App\Services\BoxOffice\Insights;

class SeriesCatalog
{
    /**
     * @param  list<array<string, mixed>>  $rankingMovies
     * @return array{series: list<array<string, mixed>>, movieLinks: array<string, array{href: string, name: string}>, extraMovies: list<array<string, mixed>>, retrievedAt: ?string}
     */
    public static function japan(array $rankingMovies): array
    {
        $snapshot = JapanSeriesSnapshot::load();
        $seriesRows = JapanSeriesSnapshot::series();
        $claimed = [];
        $movieLinks = [];
        $extraMovies = [];
        $built = [];

        $retrievedAt = is_string($snapshot['retrievedAt'] ?? null) ? $snapshot['retrievedAt'] : null;
        foreach ($seriesRows as $row) {
            $row['retrievedAt'] = $retrievedAt;
            $page = self::buildJapanSeries($row, $rankingMovies, $claimed, $extraMovies);
            if (! self::hasListedFilms($page)) {
                continue;
            }
            $built[] = $page;
            foreach ($page['films'] as $film) {
                $id = (string) ($film['id'] ?? '');
                if ($id !== '') {
                    $claimed[$id] = true;
                    $movieLinks[$id] = [
                        'href' => '/series/'.$page['slug'].'/',
                        'name' => $page['name'],
                    ];
                }
            }
        }

        usort($built, fn (array $a, array $b) => ($b['totalYen'] ?? 0) <=> ($a['totalYen'] ?? 0));

        $keptIds = [];
        foreach ($built as $page) {
            foreach ($page['films'] as $film) {
                $id = (string) ($film['id'] ?? '');
                if ($id !== '') {
                    $keptIds[$id] = true;
                }
            }
        }
        $uniqueExtras = [];
        foreach ($extraMovies as $movie) {
            $id = (string) ($movie['id'] ?? '');
            if ($id !== '' && isset($keptIds[$id]) && ! isset($uniqueExtras[$id])) {
                $uniqueExtras[$id] = $movie;
            }
        }
        $extraMovies = array_values($uniqueExtras);

        return [
            'region' => 'japan',
            'indexPath' => '/series/',
            'retrievedAt' => is_string($snapshot['retrievedAt'] ?? null) ? $snapshot['retrievedAt'] : null,
            'sourceUrl' => $snapshot['sourceUrl'] ?? JapanSeriesWikipediaParser::SOURCE_URL,
            'licenseUrl' => $snapshot['licenseUrl'] ?? 'https://creativecommons.org/licenses/by-sa/4.0/deed.ja',
            'series' => $built,
            'movieLinks' => $movieLinks,
            'extraMovies' => $extraMovies,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rankingMovies
     * @param  list<array<string, mixed>>  $extraMovies
     * @return array{series: list<array<string, mixed>>, movieLinks: array<string, array{href: string, name: string}>, extraMovies: list<array<string, mixed>>}
     */
    public static function world(array $rankingMovies, array $extraMovies = []): array
    {
        $byCollection = [];
        foreach (array_merge($rankingMovies, $extraMovies) as $movie) {
            $collectionId = $movie['collectionId'] ?? null;
            $collectionName = trim((string) ($movie['collectionName'] ?? ''));
            if (! is_numeric($collectionId) || (int) $collectionId <= 0 || $collectionName === '') {
                continue;
            }
            $collectionId = (int) $collectionId;
            $byCollection[$collectionId]['name'] = $collectionName;
            $byCollection[$collectionId]['id'] = $collectionId;
            $byCollection[$collectionId]['films'][] = $movie;
        }

        $usedSlugs = [];
        $built = [];
        $movieLinks = [];

        foreach ($byCollection as $collection) {
            $films = self::sortFilmsByBoxOffice(self::dedupeFilms($collection['films'] ?? []));

            // URL は TMDB の名前から作ったまま。表示名だけ日本語にする。
            $slug = SeriesSlug::unique((string) $collection['name'], $usedSlugs, (int) $collection['id']);
            $usedSlugs[] = $slug;
            $displayName = WorldSeriesNames::display((int) $collection['id'], (string) $collection['name']);
            $total = 0;
            $known = 0;
            $withheldCount = 0;
            $rows = [];
            foreach ($films as $film) {
                $yenOrUsd = (int) ($film['boxOffice'] ?? 0);
                $unreleased = self::filmIsUnreleased($film);
                $hasFigure = ! $unreleased && $yenOrUsd > 0 && $yenOrUsd !== 1_000_000_000;
                // TMDB の小さすぎる値で金額を外した作品は、「不明」としてシリーズに残す（合計には入れない）
                $withheld = ! $unreleased && ! $hasFigure && ! empty($film['amountWithheld']);
                if (! $hasFigure && ! $withheld) {
                    continue;
                }
                if ($hasFigure) {
                    $total += $yenOrUsd;
                    $known++;
                } else {
                    $withheldCount++;
                }
                $inRanking = ($film['inRanking'] ?? true) && is_numeric($film['rank'] ?? null) && (int) $film['rank'] <= 200;
                $rows[] = [
                    'id' => $film['id'] ?? null,
                    'slug' => $film['slug'] ?? ($film['id'] ?? null),
                    'tmdbId' => $film['tmdbId'] ?? null,
                    'title' => $film['title'] ?? '',
                    'originalTitle' => $film['originalTitle'] ?? '',
                    'releaseYear' => $film['releaseYear'] ?? null,
                    'releaseDate' => $film['releaseDate'] ?? null,
                    'boxOffice' => $hasFigure ? $yenOrUsd : 0,
                    'amountWithheld' => $withheld,
                    'revenue' => $film['revenue'] ?? null,
                    'revenueBillion' => $film['revenueBillion'] ?? null,
                    'revenueYen' => $film['revenueYen'] ?? null,
                    'rank' => $inRanking ? ($film['rank'] ?? null) : null,
                    'metric' => 'box_office',
                    'kind' => 'theatrical',
                    'href' => isset($film['id']) ? '/movies/'.$film['id'].'/' : null,
                    'inRanking' => $inRanking,
                    'posterUrl' => $film['posterUrl'] ?? '',
                    'genres' => is_array($film['genres'] ?? null) ? $film['genres'] : [],
                    'isActive' => (bool) ($film['isActive'] ?? false),
                    'unreleased' => false,
                    'productionCountry' => $film['productionCountry'] ?? null,
                    'updatedAt' => $film['updatedAt'] ?? null,
                    'pageHistory' => is_array($film['pageHistory'] ?? null) ? $film['pageHistory'] : [],
                ];
                if (! empty($film['id'])) {
                    $movieLinks[(string) $film['id']] = [
                        'href' => '/series/global/'.$slug.'/',
                        'name' => $displayName,
                    ];
                }
            }

            if ($rows === []) {
                continue;
            }

            $totalUsd = $total > 0 ? $total : null;
            $built[] = [
                'slug' => $slug,
                'name' => $displayName,
                'path' => '/series/global/'.$slug.'/',
                'region' => 'global',
                'collectionId' => $collection['id'],
                'filmCount' => count($rows),
                'knownCount' => $known,
                // 合計に入れていない「不明」の作品の数（合計のそばに「不明1作を除く」と出す）
                'excludedUnknownCount' => $withheldCount,
                'totalYen' => null,
                'totalUsd' => $totalUsd,
                'reportedTotalYen' => null,
                'hasRentals' => false,
                'indexable' => self::isIndexable(count($rows), $known, $totalUsd),
                'films' => $rows,
            ];
        }

        usort($built, fn (array $a, array $b) => ($b['totalUsd'] ?? 0) <=> ($a['totalUsd'] ?? 0));

        return [
            'region' => 'global',
            'indexPath' => '/series/global/',
            'retrievedAt' => null,
            'sourceUrl' => 'https://www.themoviedb.org/',
            'licenseUrl' => null,
            'series' => $built,
            'movieLinks' => $movieLinks,
            'extraMovies' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array<string, mixed>>  $rankingMovies
     * @param  array<string, true>  $claimed
     * @param  list<array<string, mixed>>  $extraMovies
     * @return array<string, mixed>
     */
    private static function buildJapanSeries(array $row, array $rankingMovies, array &$claimed, array &$extraMovies): array
    {
        $wikiFilms = is_array($row['films'] ?? null) ? $row['films'] : [];
        $films = [];

        foreach ($wikiFilms as $wikiFilm) {
            if (SeriesFilmMatcher::isNonFilmRowTitle((string) ($wikiFilm['title'] ?? ''))) {
                continue;
            }
            if (($wikiFilm['kind'] ?? 'theatrical') === 'theatrical' || in_array($wikiFilm['kind'] ?? '', ['compilation', 'crossover'], true)) {
                $matchResult = SeriesFilmMatcher::matchAll($wikiFilm, $rankingMovies);
                $matched = $matchResult['matches'][0] ?? null;
                if ($matched && isset($matched['id']) && isset($claimed[(string) $matched['id']])) {
                    $matched = null;
                }
                $films[] = self::japanFilmRow($row, $wikiFilm, $matched, $extraMovies);
                if ($matched && isset($matched['id'])) {
                    $claimed[(string) $matched['id']] = true;
                }
            }
        }

        $films = self::sortFilmsByBoxOffice(self::disambiguateDuplicateTitles(self::dedupeFilms($films)));
        $reported = is_numeric($row['reportedTotalYen'] ?? null) ? (int) $row['reportedTotalYen'] : null;
        $films = self::allocateReportedRemainder($films, $reported);
        $films = array_values(array_filter($films, fn (array $film): bool => self::filmHasDisplayableAmount($film)));
        $titlesById = [];
        foreach ($films as $film) {
            $id = (string) ($film['id'] ?? '');
            if ($id !== '') {
                $titlesById[$id] = (string) ($film['title'] ?? '');
            }
        }
        foreach ($extraMovies as &$extra) {
            if (($extra['seriesSlug'] ?? null) !== ($row['slug'] ?? null)) {
                continue;
            }
            $extraId = (string) ($extra['id'] ?? '');
            if ($extraId !== '' && isset($titlesById[$extraId])) {
                $extra['title'] = $titlesById[$extraId];
            }
            foreach ($films as $film) {
                if ((string) ($film['id'] ?? '') !== $extraId) {
                    continue;
                }
                if (! empty($film['unreleased']) || empty($film['boxOffice'])) {
                    break;
                }
                $yen = (int) $film['boxOffice'];
                $extra['boxOffice'] = $yen;
                $extra['revenue'] = Insights::formatAmount($yen, true);
                $extra['indexable'] = true;
                break;
            }
        }
        unset($extra);

        $sumBoxOffice = 0;
        $sumRentals = 0;
        $known = 0;
        $hasRentals = false;
        foreach ($films as $film) {
            $known++;
            if (($film['metric'] ?? '') === JapanBoxOfficeAmount::METRIC_DISTRIBUTOR_RENTALS) {
                $sumRentals += (int) $film['boxOffice'];
                $hasRentals = true;
            } else {
                $sumBoxOffice += (int) $film['boxOffice'];
            }
        }

        $totalYen = $sumBoxOffice > 0 ? $sumBoxOffice : null;

        return [
            'slug' => $row['slug'],
            'name' => $row['name'],
            'path' => '/series/'.$row['slug'].'/',
            'region' => 'japan',
            'wikipediaUrl' => $row['wikipediaUrl'] ?? null,
            'startYear' => $row['startYear'] ?? null,
            'notes' => $row['notes'] ?? null,
            'filmCount' => count($films),
            'knownCount' => $known,
            'excludedUnknownCount' => 0,
            'totalYen' => $totalYen,
            'sumBoxOfficeYen' => $sumBoxOffice > 0 ? $sumBoxOffice : null,
            'sumRentalsYen' => $sumRentals > 0 ? $sumRentals : null,
            'reportedTotalYen' => $reported,
            'hasRentals' => $hasRentals,
            'indexable' => self::isIndexable(count($films), $known, $totalYen),
            'films' => $films,
        ];
    }

    /**
     * @param  array<string, mixed>  $series
     * @param  array<string, mixed>  $wikiFilm
     * @param  array<string, mixed>|null  $matched
     * @param  list<array<string, mixed>>  $extraMovies
     * @return array<string, mixed>
     */
    private static function japanFilmRow(array $series, array $wikiFilm, ?array $matched, array &$extraMovies): array
    {
        $title = SeriesFilmMatcher::displayTitle((string) ($wikiFilm['title'] ?? ''));
        $year = $wikiFilm['releaseYear'] ?? null;
        $wikiYen = is_numeric($wikiFilm['boxOfficeYen'] ?? null) ? (int) $wikiFilm['boxOfficeYen'] : null;
        $metric = (string) ($wikiFilm['metric'] ?? JapanBoxOfficeAmount::METRIC_BOX_OFFICE);
        $inRanking = false;
        $rank = null;
        $id = null;
        $href = null;
        $releaseDate = $wikiFilm['releaseDate'] ?? null;
        $boxOffice = $wikiYen;
        $updatedAt = is_string($series['retrievedAt'] ?? null) ? $series['retrievedAt'].'T00:00:00+09:00' : null;
        $pageHistory = [];

        $posterUrl = '';
        $originalTitle = (string) ($wikiFilm['wikipediaTitle'] ?? '');
        $genres = [];
        $isActive = false;
        $tmdbId = null;
        $revenueBillion = null;
        $productionCountry = '日本';

        if ($matched) {
            $id = (string) ($matched['id'] ?? '');
            $href = $id !== '' ? '/movies/'.$id.'/' : null;
            $rank = is_numeric($matched['rank'] ?? null) ? (int) $matched['rank'] : null;
            $inRanking = $rank !== null && $rank <= 200;
            $title = SeriesFilmMatcher::displayTitle((string) ($matched['title'] ?? $title));
            $releaseDate = $matched['releaseDate'] ?? $releaseDate;
            $year = $matched['releaseYear'] ?? $year;
            $posterUrl = (string) ($matched['posterUrl'] ?? '');
            $originalTitle = (string) ($matched['originalTitle'] ?? $originalTitle);
            $genres = is_array($matched['genres'] ?? null) ? $matched['genres'] : [];
            $isActive = (bool) ($matched['isActive'] ?? false);
            $tmdbId = is_numeric($matched['tmdbId'] ?? null) ? (int) $matched['tmdbId'] : null;
            $revenueBillion = $matched['revenueBillion'] ?? null;
            $productionCountry = (string) ($matched['productionCountry'] ?? $productionCountry);
            $updatedAt = is_string($matched['updatedAt'] ?? null) ? $matched['updatedAt'] : $updatedAt;
            $pageHistory = is_array($matched['pageHistory'] ?? null) ? $matched['pageHistory'] : [];
            if (is_numeric($matched['boxOffice'] ?? null) && (int) $matched['boxOffice'] > 0) {
                $boxOffice = (int) $matched['boxOffice'];
                $metric = JapanBoxOfficeAmount::METRIC_BOX_OFFICE;
            }
        } else {
            $id = self::extraJapanId($title, $year);
            $href = '/movies/'.$id.'/';
            $extraMovies[] = [
                'id' => $id,
                'slug' => $id,
                'title' => $title,
                'rank' => null,
                'inRanking' => false,
                'revenue' => $boxOffice ? Insights::formatAmount((int) $boxOffice, true) : '不明',
                'boxOffice' => $boxOffice ?? 0,
                'releaseDate' => $releaseDate,
                'releaseYear' => $year,
                'releaseDatePrecision' => $releaseDate ? 'day' : ($year ? 'year' : null),
                'posterUrl' => '',
                'genres' => [],
                'originalTitle' => $originalTitle,
                'productionCountry' => $productionCountry,
                'updatedAt' => $updatedAt,
                'seriesSlug' => $series['slug'] ?? null,
                'seriesName' => $series['name'] ?? null,
                'indexable' => is_numeric($boxOffice) && (int) $boxOffice > 0 && ! self::filmIsUnreleased([
                    'releaseDate' => $releaseDate,
                    'releaseYear' => $year,
                ]),
            ];
        }

        $unreleased = self::filmIsUnreleased([
            'releaseDate' => $releaseDate,
            'releaseYear' => $year,
        ]);
        if ($unreleased) {
            $boxOffice = null;
            $inRanking = false;
            $rank = null;
            $isActive = false;
        }

        return [
            'id' => $id,
            'slug' => $id,
            'tmdbId' => $tmdbId,
            'title' => $title,
            'originalTitle' => $originalTitle,
            'releaseYear' => $year,
            'releaseDate' => $releaseDate,
            'boxOffice' => $boxOffice,
            'revenue' => $unreleased
                ? '公開予定'
                : ($boxOffice ? Insights::formatAmount((int) $boxOffice, true) : '不明'),
            'revenueBillion' => $unreleased ? null : $revenueBillion,
            'rank' => $inRanking ? $rank : null,
            'metric' => $metric,
            'kind' => $wikiFilm['kind'] ?? 'theatrical',
            'unclear' => ! empty($wikiFilm['unclear']) && $boxOffice === null && ! $unreleased,
            'href' => $href,
            'inRanking' => $inRanking,
            'posterUrl' => $posterUrl,
            'genres' => $genres,
            'isActive' => $isActive,
            'unreleased' => $unreleased,
            'productionCountry' => $productionCountry,
            'updatedAt' => $updatedAt,
            'pageHistory' => $pageHistory,
        ];
    }

    /**
     * 同一シリーズ内の重複を TMDB id、なければ正規化タイトル+公開年でまとめる。
     * 歴代ランキングの行を優先し、興収・ポスターがある方を残す。
     *
     * @param  list<array<string, mixed>>  $films
     * @return list<array<string, mixed>>
     */
    public static function dedupeFilms(array $films): array
    {
        $kept = [];
        $indexByKey = [];
        foreach ($films as $film) {
            if (! is_array($film)) {
                continue;
            }
            $keys = SeriesFilmMatcher::dedupeKeys($film);
            $existingIndex = null;
            foreach ($keys as $key) {
                if (isset($indexByKey[$key])) {
                    $existingIndex = $indexByKey[$key];
                    break;
                }
            }
            if ($existingIndex === null) {
                foreach ($kept as $index => $existing) {
                    if (SeriesFilmMatcher::isSameFilm($existing, $film)) {
                        $existingIndex = $index;
                        break;
                    }
                }
            }
            if ($existingIndex === null) {
                $kept[] = $film;
                $index = count($kept) - 1;
                foreach ($keys as $key) {
                    $indexByKey[$key] = $index;
                }

                continue;
            }

            $existing = $kept[$existingIndex];
            $preferred = self::filmQualityScore($film) > self::filmQualityScore($existing) ? $film : $existing;
            $other = $preferred === $film ? $existing : $film;
            $kept[$existingIndex] = self::mergeFilmFields($preferred, $other);
            foreach (SeriesFilmMatcher::dedupeKeys($kept[$existingIndex]) as $key) {
                $indexByKey[$key] = $existingIndex;
            }
        }

        return array_values($kept);
    }

    /**
     * 同一シリーズ内で表示タイトルが衝突するときだけ公開年を付ける。
     *
     * @param  list<array<string, mixed>>  $films
     * @return list<array<string, mixed>>
     */
    public static function disambiguateDuplicateTitles(array $films): array
    {
        $counts = [];
        foreach ($films as $film) {
            $key = SeriesFilmMatcher::identityCompact((string) ($film['title'] ?? ''));
            if ($key !== '') {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        foreach ($films as &$film) {
            $key = SeriesFilmMatcher::identityCompact((string) ($film['title'] ?? ''));
            if ($key === '' || ($counts[$key] ?? 0) < 2) {
                continue;
            }
            $year = SeriesFilmMatcher::year($film);
            if ($year === null) {
                continue;
            }
            $title = SeriesFilmMatcher::displayTitle((string) ($film['title'] ?? ''));
            if (! str_contains($title, (string) $year)) {
                $film['title'] = $title.' ('.$year.')';
            }
        }
        unset($film);

        return $films;
    }

    /**
     * @param  array<string, mixed>  $film
     */
    private static function filmQualityScore(array $film): int
    {
        $score = 0;
        $rank = $film['rank'] ?? null;
        $inRanking = ! empty($film['inRanking'])
            || (is_numeric($rank) && (int) $rank > 0 && (int) $rank <= 200);
        if ($inRanking) {
            $score += 1000;
            if (is_numeric($rank)) {
                $score += max(0, 200 - (int) $rank);
            }
        }
        $boxOffice = (int) ($film['boxOffice'] ?? $film['boxOfficeYen'] ?? 0);
        if ($boxOffice > 0 && $boxOffice !== 1_000_000_000) {
            $score += 200;
        }
        if (trim((string) ($film['posterUrl'] ?? '')) !== '') {
            $score += 50;
        }
        if (SeriesFilmMatcher::tmdbId($film) !== null) {
            $score += 20;
        }
        $id = (string) ($film['id'] ?? '');
        if ($id !== '' && ! str_starts_with($id, 'jp-series-')) {
            $score += 10;
        }

        return $score;
    }

    /**
     * @param  array<string, mixed>  $preferred
     * @param  array<string, mixed>  $other
     * @return array<string, mixed>
     */
    private static function mergeFilmFields(array $preferred, array $other): array
    {
        foreach ($other as $key => $value) {
            if (! array_key_exists($key, $preferred) || self::isBlankFilmValue($preferred[$key] ?? null)) {
                if (! self::isBlankFilmValue($value)) {
                    $preferred[$key] = $value;
                }
            }
        }
        $preferredBox = (int) ($preferred['boxOffice'] ?? 0);
        $otherBox = (int) ($other['boxOffice'] ?? 0);
        if ($preferredBox <= 0 && $otherBox > 0 && $otherBox !== 1_000_000_000) {
            $preferred['boxOffice'] = $other['boxOffice'];
            if (isset($other['metric'])) {
                $preferred['metric'] = $other['metric'];
            }
        }

        return $preferred;
    }

    private static function isBlankFilmValue(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [] || $value === false;
    }

    /**
     * 興収がある作品を高い順、配給収入のみ・不明は末尾。興収と配収は比べない。
     *
     * @param  list<array<string, mixed>>  $films
     * @return list<array<string, mixed>>
     */
    public static function sortFilmsByBoxOffice(array $films): array
    {
        usort($films, function (array $a, array $b): int {
            $groupA = self::displayGroup($a);
            $groupB = self::displayGroup($b);
            if ($groupA !== $groupB) {
                return $groupA <=> $groupB;
            }
            if ($groupA === 0 || $groupA === 1) {
                $cmp = ((int) ($b['boxOffice'] ?? 0)) <=> ((int) ($a['boxOffice'] ?? 0));
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return self::filmReleaseKey($a) <=> self::filmReleaseKey($b);
        });

        return array_values($films);
    }

    /**
     * 0 = 興収、1 = 配給収入のみ、2 = 不明、3 = 公開予定。
     *
     * @param  array<string, mixed>  $film
     */
    public static function displayGroup(array $film): int
    {
        if (self::filmIsUnreleased($film)) {
            return 3;
        }
        $boxOffice = $film['boxOffice'] ?? null;
        $hasFigure = is_numeric($boxOffice) && (int) $boxOffice > 0;
        if (! $hasFigure) {
            return 2;
        }
        if (($film['metric'] ?? '') === JapanBoxOfficeAmount::METRIC_DISTRIBUTOR_RENTALS) {
            return 1;
        }

        return 0;
    }

    /**
     * 公開日がビルド時点より後なら未公開。公開日がなく公開年だけ未来の場合も含む。
     *
     * @param  array<string, mixed>  $film
     */
    /**
     * 興収または配給収入の金額があり、未公開でも不明でもない作品だけをシリーズに出す。
     *
     * @param  array<string, mixed>  $film
     */
    public static function filmHasDisplayableAmount(array $film): bool
    {
        if (self::filmIsUnreleased($film)) {
            return false;
        }
        $boxOffice = is_numeric($film['boxOffice'] ?? null) ? (int) $film['boxOffice'] : 0;

        // 小さすぎる値で金額を外した作品は、「不明」の行として出す
        return $boxOffice > 0 || ! empty($film['amountWithheld']);
    }

    public static function filmIsUnreleased(array $film, ?\DateTimeInterface $now = null): bool
    {
        if (array_key_exists('unreleased', $film) && is_bool($film['unreleased'])) {
            return $film['unreleased'];
        }

        $now = $now ?? now('Asia/Tokyo');
        $today = $now->format('Y-m-d');
        $date = $film['releaseDate'] ?? null;
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
            return substr($date, 0, 10) > $today;
        }
        $year = $film['releaseYear'] ?? null;
        if (is_numeric($year) && (int) $year > (int) $now->format('Y')) {
            return true;
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $films
     * @return list<array<string, mixed>>
     */
    public static function sortFilmsByRelease(array $films): array
    {
        usort($films, function (array $a, array $b): int {
            $cmp = self::filmReleaseKey($a) <=> self::filmReleaseKey($b);
            if ($cmp !== 0) {
                return $cmp;
            }

            return ((int) ($b['boxOffice'] ?? 0)) <=> ((int) ($a['boxOffice'] ?? 0));
        });

        return array_values($films);
    }

    /**
     * @param  array<string, mixed>  $film
     */
    public static function filmReleaseKey(array $film): string
    {
        $date = $film['releaseDate'] ?? null;
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
            return substr($date, 0, 10);
        }
        $year = $film['releaseYear'] ?? null;
        if (is_numeric($year) && (int) $year > 0) {
            return sprintf('%04d-12-31', (int) $year);
        }

        return '9999-12-31';
    }

    public static function extraJapanId(string $title, mixed $year): string
    {
        return 'jp-series-'.substr(hash('sha256', mb_strtolower(trim($title)).'|'.($year ?? '')), 0, 12);
    }

    /**
     * Wikipediaのシリーズ合計から、金額が1本だけ欠けているときの残りを埋める。
     * インサイド・ヘッド（2015）のように、歴代表に無い日本興収を総額との差で復元する。
     *
     * @param  list<array<string, mixed>>  $films
     * @return list<array<string, mixed>>
     */
    public static function allocateReportedRemainder(array $films, ?int $reportedTotalYen): array
    {
        if ($reportedTotalYen === null || $reportedTotalYen <= 0) {
            return $films;
        }

        $unknownIndexes = [];
        $knownSum = 0;
        foreach ($films as $index => $film) {
            if (! empty($film['unreleased'])) {
                continue;
            }
            if (($film['metric'] ?? '') === JapanBoxOfficeAmount::METRIC_DISTRIBUTOR_RENTALS) {
                continue;
            }
            if (empty($film['boxOffice'])) {
                $unknownIndexes[] = $index;

                continue;
            }
            $knownSum += (int) $film['boxOffice'];
        }

        if (count($unknownIndexes) !== 1 || $knownSum <= 0) {
            return $films;
        }

        $remainder = $reportedTotalYen - $knownSum;
        if ($remainder < 100_000_000 || $remainder >= $reportedTotalYen) {
            return $films;
        }

        $index = $unknownIndexes[0];
        $films[$index]['boxOffice'] = $remainder;
        $films[$index]['revenue'] = Insights::formatAmount($remainder, true);
        $films[$index]['metric'] = JapanBoxOfficeAmount::METRIC_BOX_OFFICE;
        $films[$index]['unclear'] = false;

        return $films;
    }

    /**
     * @param  array<string, mixed>  $catalog
     * @param  list<array<string, mixed>>  $rankingMovies
     * @return list<array{series: string, title: string, seriesYen: int, rankingYen: int}>
     */
    public static function rankingAmountMismatches(array $catalog, array $rankingMovies): array
    {
        $mismatches = [];
        foreach ($catalog['series'] ?? [] as $series) {
            if (! is_array($series)) {
                continue;
            }
            foreach ($series['films'] ?? [] as $film) {
                if (! is_array($film) || empty($film['boxOffice'])) {
                    continue;
                }
                $matched = SeriesFilmMatcher::match($film, $rankingMovies);
                if ($matched === null || ! is_numeric($matched['boxOffice'] ?? null) || (int) $matched['boxOffice'] <= 0) {
                    continue;
                }
                $seriesYen = (int) $film['boxOffice'];
                $rankingYen = (int) $matched['boxOffice'];
                if (abs($seriesYen - $rankingYen) > 50_000_000) {
                    $mismatches[] = [
                        'series' => (string) ($series['name'] ?? ''),
                        'title' => (string) ($film['title'] ?? ''),
                        'seriesYen' => $seriesYen,
                        'rankingYen' => $rankingYen,
                    ];
                }
            }
        }

        return $mismatches;
    }

    public static function isIndexable(int $filmCount, int $knownCount, mixed $total): bool
    {
        if ($filmCount < 2) {
            return false;
        }

        return $knownCount > 0 || (is_numeric($total) && (int) $total > 0);
    }

    /**
     * @param  array<string, mixed>  $series
     */
    public static function hasListedFilms(array $series): bool
    {
        if ((int) ($series['filmCount'] ?? 0) > 0) {
            return true;
        }

        $films = $series['films'] ?? [];

        return is_array($films) && $films !== [];
    }

    /**
     * @param  array<string, mixed>  $series
     */
    public static function excludedUnknownNote(array $series): ?string
    {
        $count = (int) ($series['excludedUnknownCount'] ?? 0);
        if ($count <= 0) {
            return null;
        }
        $total = $series['totalYen'] ?? $series['totalUsd'] ?? null;
        if (! is_numeric($total) || (int) $total <= 0) {
            return null;
        }

        return '不明'.$count.'作を除く';
    }

    /**
     * 金額を外した作品（amountWithheld）に、検索に出すシリーズページに載っているかの印を付ける。
     *
     * @param  list<array<string, mixed>>  $movies
     * @param  array{series: list<array<string, mixed>>}  $catalog
     * @return list<array<string, mixed>>
     */
    public static function markWithheldFilmsInIndexableSeries(array $movies, array $catalog): array
    {
        $listed = [];
        foreach ($catalog['series'] as $series) {
            if (empty($series['indexable'])) {
                continue;
            }
            foreach ($series['films'] ?? [] as $film) {
                if (! empty($film['amountWithheld']) && isset($film['id'])) {
                    $listed[(string) $film['id']] = true;
                }
            }
        }
        foreach ($movies as $index => $movie) {
            if (! empty($movie['amountWithheld'])) {
                $movies[$index]['inIndexableSeries'] = isset($listed[(string) ($movie['id'] ?? '')]);
            }
        }

        return $movies;
    }

    /**
     * @param  array<string, mixed>  $movie
     */
    public static function movieIsIndexable(array $movie): bool
    {
        // シリーズ表だけにある日本の圏外作品は、金額がシリーズページにも載っている。
        // 検索エンジンの巡回を主要なページに回すため、ページは残して検索対象から外す。
        if (str_starts_with((string) ($movie['id'] ?? ''), 'jp-series-') && empty($movie['inRanking'])) {
            return false;
        }
        if (array_key_exists('indexable', $movie)) {
            return (bool) $movie['indexable'];
        }
        // TMDB の小さすぎる値で金額を外した作品は、検索に出すシリーズページに載っていれば
        // 作品情報・シリーズ・関連作品がそろうので検索に残す（markWithheldFilmsInIndexableSeries で印を付ける）。
        // 元から 0 や仮の値の圏外作品（amountWithheld なし）は、下の決まりのまま外す。
        if (! empty($movie['amountWithheld']) && ! empty($movie['inIndexableSeries'])) {
            return true;
        }
        if (! empty($movie['inRanking']) && is_numeric($movie['rank'] ?? null) && (int) $movie['rank'] > 0) {
            return true;
        }

        $isExtra = array_key_exists('inRanking', $movie) && empty($movie['inRanking']);
        if (! $isExtra) {
            return true;
        }

        $boxOffice = (int) ($movie['boxOffice'] ?? 0);

        return $boxOffice > 0 && $boxOffice !== 1_000_000_000;
    }
}
