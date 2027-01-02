<?php

namespace App\Console\Commands;

use App\Mail\BoxOfficeFetchError;
use App\Models\JapaneseMovie;
use App\Services\BoxOffice\HistoryRecorder;
use App\Services\BoxOffice\MovieIdentity;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use App\Console\Traits\SavesMovieImages;

class FetchJapaneseBoxOffice extends Command
{
    use SavesMovieImages;

    private HistoryRecorder $history;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'movies:fetch-japanese-boxoffice';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch Japanese box office data from Wikipedia';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        try {
            // 非推奨警告を抑制
            error_reporting(E_ALL & ~E_DEPRECATED);
            
            // ログ出力を最小限に
            DB::connection()->disableQueryLog();
            Log::withoutContext();
            
            $this->info('Wikipediaからデータ取得を開始...');
            $this->history = HistoryRecorder::fromConfig();
            
            // 既存のAI分析データを事前に退避（DB接続タイムアウト回避のため早期に取得）
            $existingAnalyses = JapaneseMovie::whereNotNull('ai_analysis')
                ->pluck('ai_analysis', 'title')
                ->toArray();
            $this->info(sprintf('既存のAI分析データを%d件保持しています', count($existingAnalyses)));

            $response = Http::wikimedia()->get('https://ja.wikipedia.org/w/api.php', [
                'action' => 'parse',
                'page' => '日本歴代興行成績上位の映画一覧',
                'prop' => 'wikitext',
                'format' => 'json',
                'redirects' => 'true'
            ]);
            // Wikimediaのレートリミット配慮
            usleep(500000); // 0.5秒待機

            if ($response->successful()) {
                $this->info('Wikipediaからのレスポンス取得成功');
                
                // デバッグ: Wikiテキストの内容を確認
                $wikitext = $response->json()['parse']['wikitext']['*'] ?? '';
                $this->info('取得したWikiテキストの一部:');
                $this->info(substr($wikitext, 0, 500) . '...');
                
                // テーブル抽出のデバッグ
                if (preg_match('/==\s*総合ランキング\s*==.*?{\|.*?wikitable.*?\|\}/s', $wikitext, $match)) {
                    $this->info('テーブル抽出結果:');
                    $this->info(substr($match[0], 0, 500) . '...');
                } else {
                    $this->info('（簡易チェック）テーブルが見つかりませんでしたが、詳細解析を続行します');
                }
                
                $moviesData = $this->parseWikipediaResponse($response->json());
                
                if (!empty($moviesData)) {
                    $this->info(sprintf('解析された映画データ: %d件', count($moviesData)));
                    
                    // データのサンプルを表示
                    $this->info('最初の3件のデータ:');
                    foreach (array_slice($moviesData, 0, 3) as $movie) {
                        $this->info(sprintf(
                            '順位: %d, タイトル: %s, 興行収入: %.1f億円',
                            $movie['rank'],
                            $movie['title'],
                            $movie['box_office'] / 100000000
                        ));
                        // 退避したAI分析データを適用
                        if (isset($existingAnalyses[$movie['title']])) {
                            $movie['ai_analysis'] = $existingAnalyses[$movie['title']];
                        }
                    }
                    // すべてのデータにAI分析を再適用
                    foreach ($moviesData as &$m) {
                        if (isset($existingAnalyses[$m['title']])) {
                            $m['ai_analysis'] = $existingAnalyses[$m['title']];
                        }
                    }
                    unset($m);

                    if (count($moviesData) < HistoryRecorder::MINIMUM_MOVIES) {
                        $this->error(sprintf(
                            '取得件数が%d件で下限%d件を下回ったため、履歴もデータベースも更新しません',
                            count($moviesData),
                            HistoryRecorder::MINIMUM_MOVIES
                        ));
                        return self::FAILURE;
                    }

                    foreach ($this->history->recordSnapshot('japan', $moviesData, now('Asia/Tokyo')) as $warning) {
                        $this->warn($warning);
                    }

                    // 既存のトランザクションがあれば終了
                    try {
                        if (DB::transactionLevel() > 0) {
                            DB::rollBack();
                            $this->info('既存のトランザクションをロールバックしました');
                        }
                    } catch (\Exception $e) {
                         // 無視
                    }
                    
                    try {
                        // 長時間の処理後に再接続を試みる
                        try {
                            DB::reconnect();
                            $this->info('データベース接続をリフレッシュしました');
                        } catch (\Exception $e) {
                            $this->warn('データベース再接続に失敗しましたが、続行します: ' . $e->getMessage());
                        }

                        // 既存のデータを一旦全て削除
                        JapaneseMovie::query()->delete();
                        $this->info('既存のデータを削除しました');
                        
                        DB::beginTransaction();
                        $this->info('トランザクションを開始しました');
                        
                        // チャンクに分割してバルクインサート
                        foreach (array_chunk($moviesData, 50) as $chunkIndex => $chunk) {
                            JapaneseMovie::insert($chunk);
                            $this->info(sprintf('チャンク %d/%d を挿入しました', $chunkIndex + 1, count(array_chunk($moviesData, 50))));
                        }
                        
                        DB::commit();
                        $this->info('トランザクションをコミットしました');
                        $this->info(sprintf('データベースに%d件の映画データを保存しました', count($moviesData)));
                    } catch (\Exception $e) {
                        $this->error('データベース処理中にエラーが発生しました: ' . $e->getMessage());
                        Log::error('Japanese movie database operation error:', [
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString()
                        ]);
                        
                        if (DB::transactionLevel() > 0) {
                            DB::rollBack();
                            $this->info('トランザクションをロールバックしました');
                        }
                        throw $e;
                    }
                } else {
                    $this->error('映画データの解析に失敗しました');
                }
            } else {
                $this->error('Wikipediaからのデータ取得に失敗しました');
                $this->info('レスポンス: ' . $response->body());
            }
        } catch (\Exception $e) {
            $this->error('エラー発生: ' . $e->getMessage());
            $this->error('スタックトレース: ' . $e->getTraceAsString());

            // エラーメール送信（一時停止中）
            // try {
            //     Mail::to(config('app.contact_email'))->send(new BoxOfficeFetchError($e, '日本歴代興行成績'));
            //     $this->info('エラー通知メールを送信しました');
            // } catch (\Exception $mailException) {
            //     $this->error('エラー通知メールの送信に失敗しました: ' . $mailException->getMessage());
            // }
            
            // 最終的なトランザクションのクリーンアップ
            try {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                    $this->info('最終的なトランザクションをロールバックしました');
                }
            } catch (\Exception $cleanupError) {
                $this->error('トランザクションクリーンアップ中にエラー: ' . $cleanupError->getMessage());
            }
        }
    }

    private function parseWikipediaResponse($response)
    {
        try {
            $pageContent = $response['parse']['wikitext']['*'] ?? '';
            if (empty($pageContent)) {
                $this->error('ページコンテンツが空です');
                return [];
            }
    
            $this->info('Wikiテキストの解析を開始...');
            
            $movies = [];
            $seenKeys = [];
            $currentRank = null;
            $rankBoxOfficeMap = []; // 順位ごとの興行収入を保存

            // 総合ランキングのテーブルを抽出（1-100位と101位以降の両方を取得）
            $tableContent = $this->extractRankingTables($pageContent);
            if ($tableContent !== null) {
                $this->info('総合ランキングのテーブルを検出しました');
                
                // 最初にテーブル全体から順位と興行収入のマッピングを作成
                $this->createRankBoxOfficeMapping($tableContent, $rankBoxOfficeMap);
                $this->info('順位と興行収入のマッピングを作成しました');
                
                // 行に分割
                $rows = explode("\n|-", $tableContent);
                $rowspanRank = 0;
                
                foreach ($rows as $rowIndex => $row) {
                    // テーブルの開始・終了記号をスキップ
                    if (strpos($row, '{|') !== false || strpos($row, '|}') !== false) {
                        continue;
                    }


                    // 各行のデータを抽出
                    $lines = explode("\n", $row);
                    
                    // 映画データの初期化
                    $title = '';
                    $productionCountry = '日本';  // デフォルト値
                    $distributor = '';
                    $releaseYear = null;
                    
                    // 背景色の検出（公開中の映画判定）
                    // 例: style="background:#ccffcc" や style="background-color:#90ee90" など
                    $isActive = false;
                    if (preg_match('/(?:style="[^"]*background(?:-color)?:\s*#([0-9a-fA-F]{3,6})|bgcolor=["\']?#(?:[0-9a-fA-F]{3,6}))/', $row, $bgMatches)) {
                        // 緑系の背景色かどうかを簡易チェック（今のところ背景色があればActiveとする）
                        $isActive = true;
                        $this->info("Active movie detected (Background Color): Row $rowIndex");
                    }
                    if (strpos($row, 'background:#ccffcc') !== false || strpos($row, 'background:#90ee90') !== false || strpos($row, 'background:#dfd') !== false) {
                         $isActive = true;
                    }
                    
                    // rowspanの処理
                    if ($rowspanRank > 0) {
                        // 前の行の順位を継続使用
                        $rowspanRank--;
                    } else {
                        // 順位を抽出
                        foreach ($lines as $line) {
                            $line = trim($line);
                            // rowspan付きの順位を検出
                            if (preg_match('/^! rowspan="(\d+)" \|(\d+)$/', $line, $matches)) {
                                $rowspanRank = (int)$matches[1] - 1; // 現在の行を含むため-1
                                $currentRank = (int)$matches[2];
                                break;
                            } 
                            // 通常の順位を検出
                            elseif (preg_match('/^!(\d+)$/', $line, $matches)) {
                                $currentRank = (int)$matches[1];
                                break;
                            }
                        }
                    }
                    
                    // タイトルと他の情報を抽出
                    $titleFound = false;
                    $distributorFound = false;
                    $countryFound = false;
                    $isAnime = false;
                    
                    foreach ($lines as $lineIndex => $line) {
                        $line = trim($line);
                        
                        // タイトルを抽出（最初のカラム）
                        if (!$titleFound && $lineIndex > 0 && preg_match('/^\|(.+)$/', $line, $matches)) {
                            $titleText = $matches[1];
                            // HTMLタグを除去
                            $titleText = preg_replace('/<br\s*\/?>/i', ' ', $titleText);
                            
                            // Wikiリンク形式のタイトルを抽出
                            if (preg_match('/\[\[([^|\]]+)(?:\|([^\]]+))?\]\]/', $titleText, $titleMatches)) {
                                $title = isset($titleMatches[2]) ? $titleMatches[2] : $titleMatches[1];
                            } else {
                                $title = trim($titleText);
                            }
                            $titleFound = true;
                            continue;
                        }
                        
                        // 製作国を抽出（3列目）。後ろの注釈の「日本映画製作者連盟…」で上書きしないよう、国名で始まる最初のセルだけを読む。
                        // 読めない国は既定値の「日本」のままになり、/japan/hoga/ に洋画が混ざるので、洋画の製作国はなるべく並べておく。
                        if (!$countryFound && preg_match('/^\|(?:[^|\[\]{}]*\|)?\s*(日本|アメリカ|イギリス|フランス|韓国|中国|香港|台湾|インド|タイ|ドイツ|西ドイツ|イタリア|スペイン|ロシア|ソビエト連邦|ソ連|カナダ|メキシコ|ブラジル|オーストラリア|ニュージーランド|アイルランド|ベルギー|オランダ|デンマーク|スウェーデン|ノルウェー|スイス|オーストリア|チェコ|ポーランド|南アフリカ)/u', $line, $countryMatch)) {
                            $productionCountry = $countryMatch[1];
                            $countryFound = true;
                            continue;
                        }

                        // 実写・アニメの別を抽出（4列目）
                        if (preg_match('/^\|(?:[^|\[\]{}]*\|)?\s*(実写|アニメ)\s*$/u', $line, $kindMatch)) {
                            $isAnime = $kindMatch[1] === 'アニメ';
                            continue;
                        }
                        
                        // 配給会社を抽出（5列目）
                        if (!$distributorFound && preg_match('/\|(.+)$/', $line, $matches) && 
                            (strpos($line, '東宝') !== false || 
                             strpos($line, 'ディズニー') !== false || 
                             strpos($line, 'ワーナー') !== false ||
                             strpos($line, 'FOX') !== false ||
                             strpos($line, 'UIP') !== false ||
                             strpos($line, 'CIC') !== false ||
                             strpos($line, '東映') !== false ||
                             strpos($line, '松竹') !== false ||
                             strpos($line, 'ヘラルド') !== false)) {
                            
                            $distText = $matches[1];
                            // Wikiリンク形式の配給会社を抽出
                            if (preg_match('/\[\[([^|\]]+)(?:\|([^\]]+))?\]\]/', $distText, $distMatches)) {
                                $distributor = isset($distMatches[2]) ? $distMatches[2] : $distMatches[1];
                            } else {
                                $distributor = trim($distText);
                            }
                            $distributorFound = true;
                            continue;
                        }
                        
                        // 公開年を抽出（6列目）
                        if (preg_match('/\|\s*(?:style="text-align:center"\s*\|\s*)?(\d{4})(?:\s*年)?(?:\s*\||$)/', $line, $yearMatch)) {
                            $releaseYear = $yearMatch[1] . '-01-01';
                            continue;
                        }
                        // [[1992年の映画|1992]] のようにリンクになっている公開年
                        if (preg_match('/^\|(?:[^|\[\]{}]*\|)?\s*\[\[(?:[^|\[\]]*\|)?(\d{4})年?\]\]\s*$/u', $line, $yearMatch)) {
                            $releaseYear = $yearMatch[1] . '-01-01';
                            continue;
                        }
                    }
                    
                    // 200位までに制限（安全弁）
                    if ($currentRank > 200) break;
                    
                    // 順位に対応する興行収入を取得
                    $boxOffice = $rankBoxOfficeMap[$currentRank] ?? 0;
                    
                    // 映画データの追加
                    if ($currentRank !== null && !empty($title) && $boxOffice > 0) {
                        // Wikidataから追加情報を取得（QID解決→詳細取得）
                        $wikidataGenres = [];
                        // 予算はTMDBのみ使用
                        $wikidataBudgetYen = 0;
                        $wikidataReleaseDate = $releaseYear;
                        $tmdbGenres = [];

                        // パフォーマンス最適化のため、Wikidata呼び出しはスキップ
                        // 公開年はWikipediaテーブルから抽出した値を正規化して使用
                        $wikidataGenres = [];
                        $wikidataReleaseDate = $this->sanitizeReleaseDate($releaseYear, $releaseYear);

                        // TMDBからジャンルと制作費をまとめて取得（APIリクエスト削減）
                        $tmdbDetails = $this->fetchTMDBDetails($title, $wikidataReleaseDate);
                        $releasePrecision = $tmdbDetails['release_date_precision'] ?? 'year';
                        if (!empty($tmdbDetails['release_date']) && $releasePrecision === 'day') {
                            $wikidataReleaseDate = $this->sanitizeReleaseDate($tmdbDetails['release_date'], $wikidataReleaseDate);
                        }

                        $tmdbGenres = $tmdbDetails['genres'];
                        $tmdbBudgetYen = $tmdbDetails['budget'];

                        if (!empty($tmdbGenres)) {
                            $this->info(sprintf('TMDBジャンル使用: %s => [%s]', $title, implode(', ', $tmdbGenres)));
                        } elseif (!empty($wikidataGenres)) {
                            $this->info('TMDBジャンル未取得のためWikidataジャンルを使用');
                        }

                        $budgetToSave = $tmdbBudgetYen > 0 ? $tmdbBudgetYen : 0; // TMDBのみ、なければ0
                        if ($tmdbBudgetYen > 0) {
                            $this->info(sprintf('TMDB制作費使用: %s => %.1f億円', $title, $tmdbBudgetYen / 100000000));
                        } else {
                            $this->info('TMDB制作費未取得のため、制作費は未設定（0）');
                        }

                        $genresToSave = !empty($tmdbGenres) ? $tmdbGenres : $wikidataGenres;
                        // TMDBのジャンルが取れなくても、表の「アニメ」で絞り込みに出るようにする
                        if ($isAnime && !in_array('アニメーション', $genresToSave, true)) {
                            array_unshift($genresToSave, 'アニメーション');
                        }
                        
                        $year = $wikidataReleaseDate ? (int) substr($wikidataReleaseDate, 0, 4) : null;
                        $resolved = $this->history->resolve([
                            'region' => 'japan',
                            'title' => $title,
                            'tmdbId' => $tmdbDetails['tmdb_id'] ?? null,
                            'releaseYear' => $year,
                            'releaseDate' => $wikidataReleaseDate,
                            'releaseDatePrecision' => $releasePrecision,
                            'legacyIds' => [
                                MovieIdentity::japanLegacyId(
                                    (int) $currentRank,
                                    $title,
                                    $distributor,
                                    $releaseYear ?? ''
                                ),
                            ],
                            'now' => now('Asia/Tokyo')->toIso8601String(),
                        ]);

                        if (isset($seenKeys[$resolved['key']])) {
                            $this->warn(sprintf(
                                '安定キーが重複したためスキップ: %s（%s / 順位%d）',
                                $resolved['key'],
                                $title,
                                $currentRank
                            ));
                            continue;
                        }
                        $seenKeys[$resolved['key']] = true;

                        $localPosterPath = null;
                        if (!empty($tmdbDetails['poster_path'])) {
                             $localPosterPath = $this->downloadAndSaveImage($tmdbDetails['poster_path'], $resolved['key']);
                             if ($localPosterPath) {
                                 $this->info("ポスター画像を保存しました: {$localPosterPath}");
                             }
                        }

                        $movieData = [
                            'movie_id' => $resolved['key'],
                            'tmdb_id' => $tmdbDetails['tmdb_id'] ?? null,
                            'title' => $title,
                            'original_title' => $tmdbDetails['original_title'] ?? null,
                            'poster_path' => $localPosterPath,
                            'box_office' => $boxOffice,
                            'rank' => $currentRank,
                            'production_country' => $productionCountry,
                            'distributor' => $distributor,
                            'release_date' => $wikidataReleaseDate,
                            'release_date_precision' => $releasePrecision,
                            'last_updated' => now(),
                            'genres' => json_encode($genresToSave),
                            'budget' => $budgetToSave,
                            'is_active' => $isActive,
                            'ai_analysis' => $existingAnalyses[$title] ?? null
                        ];

                        $movies[] = $movieData;
                        
                        $this->info(sprintf(
                            'データ抽出: 順位=%d, タイトル=%s, 興行収入=%.1f億円, 製作国=%s, 配給=%s, 公開年=%s',
                            $currentRank,
                            $title,
                            $boxOffice / 100000000,
                            $productionCountry,
                            $distributor,
                            $releaseYear ?? '-'
                        ));

                        // 200件に達したら打ち切り（別表の混入防止）
                        if (count($movies) >= 200) break;
                    }
                }
            } else {
                $this->error('総合ランキングのテーブルが見つかりませんでした');
            }
    
            $this->info(sprintf('合計 %d 件の映画データを解析しました', count($movies)));
            return $movies;
    
        } catch (\Exception $e) {
            $this->error('データ解析中にエラーが発生しました: ' . $e->getMessage());
            return [];
        }
    }
    
    // 順位と興行収入のマッピングを作成するヘルパーメソッド
    private function createRankBoxOfficeMapping($tableContent, &$rankBoxOfficeMap)
    {
        // 行に分割
        $rows = explode("\n|-", $tableContent);
        $currentRank = null;
        $rowspanRank = 0;
        
        foreach ($rows as $row) {
            // テーブルの開始・終了記号をスキップ
            if (strpos($row, '{|') !== false || strpos($row, '|}') !== false) {
                continue;
            }
            
            // ダブルパイプ || を改行+パイプ \n| に置換して、1行1セルの形式に正規化
            $row = str_replace('||', "\n|", $row);
            $lines = explode("\n", $row);
            
            // rowspanの処理
            if ($rowspanRank > 0) {
                $rowspanRank--;
            } else {
                // 順位を抽出
                foreach ($lines as $line) {
                    $line = trim($line);
                    // rowspan付きの順位を検出
                    if (preg_match('/^! rowspan="(\d+)" \|(\d+)$/', $line, $matches)) {
                        $rowspanRank = (int)$matches[1] - 1; // 現在の行を含むため-1
                        $currentRank = (int)$matches[2];
                        break;
                    } 
                    // 通常の順位を検出
                    elseif (preg_match('/^!(\d+)$/', $line, $matches)) {
                        $currentRank = (int)$matches[1];
                        break;
                    }
                }
            }
            
            // 興行収入を抽出（既に順位が設定されている場合のみ処理）
            if ($currentRank !== null && !isset($rankBoxOfficeMap[$currentRank])) {
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($currentRank == 108) {
                        $this->info("Rank 108 Line: " . $line);
                    }
                    // 興行収入を検出 - 通常の形式とrowspan付きの両方に対応（スペースや参照[1]などを許容）
                    // 行末の $ を削除し、数字の後の任意の文字列を許容
                    if (preg_match('/^\|\s*(?:rowspan="\d+"\s*\|\s*)?(\d+(?:\.\d+)?)/', $line, $matches) && 
                        count($matches) > 1 && is_numeric($matches[1])) {
                        $boxOffice = (float)$matches[1] * 100000000; // 億円を円に変換
                        $rankBoxOfficeMap[$currentRank] = $boxOffice;
                        $this->info(sprintf('順位 %d の興行収入を設定: %.1f億円', $currentRank, $boxOffice / 100000000));
                        break;
                    }
                }
            }
        }
        
        // デバッグ: 全ての順位と興行収入のマッピングを表示
        $this->info('順位と興行収入のマッピング:');
        foreach ($rankBoxOfficeMap as $rank => $boxOffice) {
            if ($rank != 15 && $rank != 99) continue; // Debug: Only process target ranks
            $this->info(sprintf('順位 %d: %.1f億円', $rank, $boxOffice / 100000000));
        }
    }

    /**
     * 総合ランキングの見出しにだけ一致する正規表現。
     *
     * 「総合ランキング」単独と、「総合ランキング（第1位 - 第100位）」
     * 「総合ランキング（第101位 - 第250位）」のように順位の範囲が付くものに一致する。
     * 範囲の末尾の数字（第200位→第250位→第300位など）は決め打ちしない。
     * 区切り記号（- ‐ – — － 〜 ～ ~）、全角・半角の括弧、空白の揺れも許す。
     * 「邦画ランキング」「洋画ランキング」など他の見出しには一致しない。
     */
    private const OVERALL_RANKING_HEADING_PATTERN =
        '/^={2,6}[ \t　]*総合ランキング[ \t　]*'
        .'(?:[（(][ \t　]*第?[ \t　]*\d+[ \t　]*位?[ \t　]*[-‐‑–—―－~〜～][ \t　]*第?[ \t　]*\d+[ \t　]*位?[ \t　]*[）)])?'
        .'[ \t　]*={2,6}[ \t　]*$/mu';

    /**
     * 総合ランキングのテーブル（1-100位、101位以降）を抽出して連結する
     */
    private function extractRankingTables(string $pageContent): ?string
    {
        $tables = [];
        $seenTableStarts = [];

        if (!preg_match_all(self::OVERALL_RANKING_HEADING_PATTERN, $pageContent, $headingMatches, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        // 見出しが出てくる順（1-100位 → 101位以降）に処理する
        foreach ($headingMatches[0] as [$headingText, $headingPos]) {
            $headingEnd = $headingPos + strlen($headingText);

            // 見出し以降で最初のwikitable開始を探す
            $tableStart = strpos($pageContent, '{|', $headingEnd);

            // 見出しから離れすぎている場合は誤検知の可能性があるのでスキップ
            if ($tableStart === false || ($tableStart - $headingPos) > 5000) {
                continue;
            }

            // 表より前に次の見出しがある場合、この見出しの直下に表は無い
            // （例:「===総合ランキング===」の直下に「====総合ランキング（第1位 - 第100位）====」が続く場合）
            if (preg_match('/^={2,6}[^=\n].*$/mu', $pageContent, $nextHeading, PREG_OFFSET_CAPTURE, $headingEnd)
                && $nextHeading[0][1] < $tableStart) {
                continue;
            }

            // 同じ表を二重に取り込まない
            if (isset($seenTableStarts[$tableStart])) {
                continue;
            }

            // 対応する終了マーカー "|}" を見つける
            // ネストされたテーブルがある場合は考慮が必要だが、ランキング表は通常フラット
            $tableEnd = strpos($pageContent, '|}', $tableStart);
            if ($tableEnd === false) {
                continue;
            }

            // wikitableクラスを持つか確認
            $tableStr = substr($pageContent, $tableStart, $tableEnd - $tableStart + 2);
            if (stripos($tableStr, 'wikitable') !== false) {
                $seenTableStarts[$tableStart] = true;
                $tables[] = $tableStr;
                $this->info("テーブルを抽出しました: " . trim($headingText));
            }
        }

        if (empty($tables)) {
            return null;
        }

        // 複数のテーブルを改行で連結して返す
        return implode("\n\n", $tables);
    }

    private function createMovieId($rank, $title, $distributor = '', $releaseYear = '')
    {
        // 数字を3桁のゼロ埋めに
        $rankPart = sprintf('%03d', $rank);
        
        // タイトル、配給会社、公開年を組み合わせて一意のハッシュを生成
        $uniqueString = $title . '|' . $distributor . '|' . $releaseYear;
        $titleHash = substr(md5($uniqueString), 0, 8);
        
        return "jp_{$rankPart}_{$titleHash}";
    }

    // MediaWiki: Wikipediaのページタイトルから Wikidata QID を取得
    private function getWikidataIdFromWikipediaTitle(string $title): ?string
    {
        try {
            $res = Http::wikimedia()->get('https://ja.wikipedia.org/w/api.php', [
                'action' => 'query',
                'prop' => 'pageprops',
                'ppprop' => 'wikibase_item',
                'titles' => $title,
                'format' => 'json'
            ]);
            usleep(300000);
            if (!$res->successful()) return null;
            $pages = data_get($res->json(), 'query.pages', []);
            foreach ($pages as $page) {
                $qid = data_get($page, 'pageprops.wikibase_item');
                if (!empty($qid)) return $qid;
            }
        } catch (\Exception $e) {
            $this->warn("Wikidata QID取得に失敗: {$title} - " . $e->getMessage());
        }
        return null;
    }

    // Wikidata: QIDから作品詳細（ジャンル日本語・予算USD・公開日）を取得
    private function fetchWikidataMovieDetailsByQid(string $qid): ?array
    {
        try {
            $res = Http::wikimedia()->get('https://www.wikidata.org/w/api.php', [
                'action' => 'wbgetentities',
                'ids' => $qid,
                'props' => 'claims|labels',
                'languages' => 'ja',
                'format' => 'json'
            ]);
            usleep(300000);
            if (!$res->successful()) return null;

            $entity = data_get($res->json(), "entities.$qid");
            if (!$entity) return null;

            $claims = data_get($entity, 'claims', []);
            $budgetUsd = null;
            $releaseDate = null;
            $genreQids = [];

            // 予算 P2130（通貨はUSD想定。他通貨は未変換）
            foreach ((array) data_get($claims, 'P2130', []) as $claim) {
                $amount = data_get($claim, 'mainsnak.datavalue.value.amount');
                if ($amount !== null) {
                    $budgetUsd = (float) $amount;
                    break;
                }
            }

            // 公開日 P577
            foreach ((array) data_get($claims, 'P577', []) as $claim) {
                $time = data_get($claim, 'mainsnak.datavalue.value.time');
                if ($time) {
                    $releaseDate = substr($time, 1, 10); // +YYYY-MM-DD → YYYY-MM-DD（0埋めは後で正規化）
                    break;
                }
            }

            // ジャンル P136
            foreach ((array) data_get($claims, 'P136', []) as $claim) {
                $gid = data_get($claim, 'mainsnak.datavalue.value.id');
                if ($gid) $genreQids[] = $gid;
            }

            $genresJa = $this->resolveWikidataLabels($genreQids, 'ja');

            return [
                'genres' => $genresJa,
                'budget' => $budgetUsd,
                'release_date' => $releaseDate,
            ];
        } catch (\Exception $e) {
            $this->warn("Wikidata詳細取得に失敗: {$qid} - " . $e->getMessage());
            return null;
        }
    }

    // Wikidata: QID配列を日本語ラベルに解決
    private function resolveWikidataLabels(array $qids, string $lang = 'ja'): array
    {
        $qids = array_values(array_unique(array_filter($qids)));
        if (empty($qids)) return [];

        try {
            $res = Http::wikimedia()->get('https://www.wikidata.org/w/api.php', [
                'action' => 'wbgetentities',
                'ids' => implode('|', $qids),
                'props' => 'labels',
                'languages' => $lang,
                'format' => 'json'
            ]);
            usleep(300000);
            if (!$res->successful()) return [];

            $entities = data_get($res->json(), 'entities', []);
            $labels = [];
            foreach ($qids as $qid) {
                $label = data_get($entities, "$qid.labels.$lang.value");
                if ($label) $labels[] = $label;
            }
            return $labels;
        } catch (\Exception $e) {
            $this->warn('Wikidataラベル解決に失敗: ' . $e->getMessage());
            return [];
        }
    }

    // 不正な日付（YYYY-00-00 / YYYY-MM-00 など）をMySQLで扱える形に正規化
    private function sanitizeReleaseDate(?string $date, ?string $fallbackYearDate = null): ?string
    {
        if (empty($date)) {
            return $fallbackYearDate;
        }

        // 期待形式: YYYY-MM-DD
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            // 不明形式はフォールバック
            return $fallbackYearDate;
        }

        $y = (int) $m[1];
        $mo = (int) $m[2];
        $d = (int) $m[3];

        if ($mo <= 0 || $mo > 12) {
            $mo = 1;
        }
        if ($d <= 0 || $d > 31) {
            $d = 1;
        }

        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    // TMDBから作品詳細（ジャンル、制作費）を一括取得
    private function fetchTMDBDetails(string $title, ?string $releaseDate = null): array
    {
        $defaultResult = [
            'genres' => [],
            'budget' => 0,
            'original_title' => null,
            'tmdb_id' => null,
            'poster_path' => null,
            'release_date' => null,
            'release_date_precision' => 'year',
        ];
        $apiKey = config('services.tmdb.api_key');
        if (empty($apiKey)) {
            return $defaultResult;
        }

        try {
            $wikiYear = $releaseDate ? substr($releaseDate, 0, 4) : null;
            if (!$wikiYear) {
                $this->warn('TMDB詳細取得スキップ: 公開年不明のため年一致を満たせません');
                return $defaultResult;
            }

            // 1. 検索
            $searchResponse = Http::get('https://api.themoviedb.org/3/search/movie', [
                'api_key' => $apiKey,
                'query' => $title,
                'language' => 'ja-JP',
                // 'region' => 'JP', // Wikipediaの年は本国公開年のことが多いため、地域指定を外す
                'year' => $wikiYear,
            ]);
            // レートリミット考慮 (以前より緩和しても良いが安全策)
            usleep(100000);

            if (!$searchResponse->successful() || empty($searchResponse->json()['results'])) {
                return $defaultResult;
            }

            $results = $searchResponse->json()['results'];
            $bestMatch = null;
            $highestSimilarity = -1.0;
            $normalizedQuery = $this->normalizeTitle($title);

            foreach ($results as $result) {
                $candidateTitle = $result['title'] ?? '';
                if ($title === 'アバター' || $title === 'ズートピア') {
                    $this->info("Checking candidate: " . $candidateTitle . " (" . ($result['release_date'] ?? 'No Date') . ")");
                }

                if ($candidateTitle === '') continue;
                $candidateYear = isset($result['release_date']) && $result['release_date']
                    ? substr($result['release_date'], 0, 4)
                    : null;

                // 年一致 (±1年を許容)
                if (abs((int)$candidateYear - (int)$wikiYear) > 1) {
                    if ($title === 'アバター' || $title === 'ズートピア') {
                        $this->info("Year mismatch: Wiki=$wikiYear vs TMDB=$candidateYear");
                    }
                    continue;
                }

                $similarity = $this->calculateSimilarity($normalizedQuery, $this->normalizeTitle($candidateTitle));
                if ($title === 'アバター' || $title === 'ズートピア') {
                     $this->info("Similarity: $similarity");
                }

                if ($similarity < 0.6) {
                    continue;
                }

                if ($similarity > $highestSimilarity) {
                    $highestSimilarity = $similarity;
                    $bestMatch = $result;
                }
            }

                if (!$bestMatch) {
                    return $defaultResult;
                }

            
            // 2. 詳細取得
            $detailsResponse = Http::get("https://api.themoviedb.org/3/movie/{$bestMatch['id']}", [
                'api_key' => $apiKey,
                'language' => 'ja-JP',
                'append_to_response' => 'release_dates',
            ]);
            usleep(100000);

            if (!$detailsResponse->successful()) return $defaultResult;
            $details = $detailsResponse->json();
            
            // ジャンル抽出
            $genres = [];
            if (!empty($details['genres'])) {
                $genres = collect($details['genres'])->pluck('name')->filter()->values()->all();
            }

            // 予算抽出と円換算
            $budgetYen = 0;
            $budgetUsd = (int) ($details['budget'] ?? 0);
            if ($budgetUsd > 0) {
                $budgetYen = (int) round($budgetUsd * (float) config('box_office.usd_jpy', 150));
            }

            $japanReleaseDate = $this->extractJapanTheatricalDate($details);
            $tmdbReleaseDate = $this->sanitizeReleaseDate($details['release_date'] ?? null);
            $releaseDate = $japanReleaseDate ?: $tmdbReleaseDate;
            $releasePrecision = $releaseDate && ! str_ends_with($releaseDate, '-01-01') ? 'day' : 'year';
            if ($japanReleaseDate) {
                $releasePrecision = 'day';
            }

            return [
                'genres' => $genres,
                'budget' => $budgetYen,
                'original_title' => $details['original_title'] ?? null,
                'tmdb_id' => $details['id'],
                'poster_path' => $details['poster_path'],
                'release_date' => $releaseDate,
                'release_date_precision' => $releasePrecision,
            ];

        } catch (\Exception $e) {
            $this->warn('TMDB詳細取得に失敗: ' . $e->getMessage());
            return $defaultResult;
        }
    }

    private function extractJapanTheatricalDate(array $details): ?string
    {
        $results = $details['release_dates']['results'] ?? [];
        $fallback = null;

        foreach ($results as $country) {
            if (($country['iso_3166_1'] ?? '') !== 'JP') {
                continue;
            }
            foreach ($country['release_dates'] ?? [] as $release) {
                $date = isset($release['release_date']) ? substr((string) $release['release_date'], 0, 10) : null;
                if (! $date) {
                    continue;
                }
                if ((int) ($release['type'] ?? 0) === 3) {
                    return $this->sanitizeReleaseDate($date);
                }
                $fallback ??= $date;
            }
        }

        return $this->sanitizeReleaseDate($fallback);
    }

    private function createMovieData($movie, $tmdbDetails, $now)
    {
        $rank = $movie['rank'];
        $boxOffice = (int)($movie['box_office'] * 100000000);
        $movieId = 'jp_' . sprintf('%03d', $rank) . '_' . substr(md5($movie['title']), 0, 8);

        $data = [
            'movie_id' => $movieId,
            'title' => $movie['title'],
            'box_office' => $boxOffice,
            'region' => 'japan',
            'data_source' => 'Wikipedia',
            'data_source_url' => 'https://ja.wikipedia.org/wiki/日本歴代興行成績上位の映画一覧',
            'last_updated' => $now,
            'genres' => json_encode($tmdbDetails['genres']),
            'budget' => $tmdbDetails['budget'],
            'release_date' => $movie['release_date'] 
                ? Carbon::createFromFormat('Y', $movie['release_date'])->startOfYear()
                : $now
        ];

        if ($tmdbDetails) {
            // TMDBからの詳細情報がある場合は上書き
            // genres は配列のまま保存（json_encodeは不要）
            $data['genres'] = $tmdbDetails['genres'];  // 変更点：json_encodeを削除
            $data['budget'] = $tmdbDetails['budget'];
            $data['release_date'] = $tmdbDetails['release_date'] ?? $data['release_date']; 
            
            // 新規追加フィールド
            $data['tmdb_id'] = $tmdbDetails['tmdb_id'] ?? null;
            $data['poster_path'] = $tmdbDetails['poster_path'] ?? null;
            
            // デバッグ情報
            $this->info("\nTMDBデータの統合結果:");
            $this->info("タイトル: " . $data['title']);
            $this->info("ジャンル（生データ）: " . var_export($data['genres'], true));
        }

        return $data;
    }

    private function normalizeTitle($title)
    {
        // タイトルの正規化処理
        $title = mb_strtolower($title); // 小文字化
        $title = $this->convertFullWidthToHalfWidth($title); // 全角→半角変換
        
        // 記号の統一や削除
        $title = str_replace(['：', '：', '：'], ':', $title); // 各種コロンを半角に統一
        $title = str_replace(['＆', '＆'], '&', $title); // アンパサンドを半角に統一
        
        // 空白文字の正規化
        $title = preg_replace('/\s+/', ' ', $title);
        $title = trim($title);
        
        return $title;
    }

    private function convertFullWidthToHalfWidth($str) 
    {
        return mb_convert_kana($str, 'as'); // 全角英数字→半角英数字
    }

    private function calculateSimilarity($str1, $str2) 
    {
        $len1 = mb_strlen($str1);
        $len2 = mb_strlen($str2);
        
        if ($len1 === 0) return $len2 === 0 ? 1.0 : 0.0;
        if ($len2 === 0) return 0.0;

        // $distance = levenshtein($str1, $str2);
        // $maxLength = max($len1, $len2);
        // return 1 - ($distance / $maxLength);
        
        similar_text($str1, $str2, $percent);
        return $percent / 100;
    }
}
