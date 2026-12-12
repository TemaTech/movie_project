# VIVANT の「興行収入の推移と最終の目安」グラフ（実験）

作品ページ `/movies/jp-tmdb-1653140/` の「最終興行収入の目安（試算）」欄（PR #32）の中に、
累計興行収入の推移グラフ（SVG）を出す。ビルド時にサーバー側で SVG を書き出し、JS や外部ライブラリは使わない。

- 計算と描画: `app/Services/BoxOffice/TrendForecastChart.php`
- 組み込み: `ExportStaticSite::attachTrendChart()`（予想欄の中、表の前に入れる）
- 材料: `data/forecasts/japan.json` の `forecasts[].trend`
- 表示期限: 予想欄と同じ `showUntil`（2027-03-31）。過ぎると予想欄ごと出なくなる。
- 材料が無い・壊れている: グラフだけ省き、警告をログに出して書き出しを続ける。予想欄・ランキングの順位と金額は変わらない。

## グラフの中身

| 要素 | 描き方 | 材料 |
| --- | --- | --- |
| 実績（公式発表） | 金色の点と実線 | `trend.actuals`（手で足す。出典 https 必須） |
| 自動で記録した値 | 水色の白抜きの点 | `data/history` に記録済みの Wikipedia 掲載値（下記） |
| 予想 | 最新の点から公開120日目の低め・中央・高めまで点線。低め〜高めを薄い帯 | `OpeningForecast` の結果（PR #32） |
| 途中の曲がり方 | 過去作の「累計 ÷ 最終」を日ごとに平均した形 | `trend.curve.films`（作品ごとの出典付き） |
| 日本歴代の順位の横線 | 灰色の横線と「◯位 作品名 金額」 | サイトの日本ランキング（この作品を除く現在の金額） |

途中の曲がり方: 各作品の節目を直線でつなぎ（最後の節目から最終までは、だんだん緩やかになる2次の曲線）、
平均し、日数に比例した幅で移動平均してならし、公開120日目が 1 になるよう割り戻す。
最新の点 (d0, A0) から最終の目安 F へは `A0 + (F − A0) × (g(d) − g(d0)) / (1 − g(d0))`。
使える作品が2本未満なら単純な曲線にして「途中の形はイメージ」と書く。
最新の累計がすでに目安を超えた想定は、その線を最新の累計で横ばいにして注記する。

## 実績の自動更新について調べた結果（2026年12月13日）

| データ元 | 結論 | 理由 |
| --- | --- | --- |
| Box Office Mojo | 使わない | robots.txt で一般のクローラーは `Disallow: /`。IMDb の利用条件で自動取得（スクレイピング）を禁止している。 |
| 映画.com（ランキング・ニュース） | 使わない | robots.txt では `/ranking/` は禁止されていないが、利用規約第13条で、事前の同意なしの複製を禁止している（Wikipedia への複製だけ例外）。 |
| 興行通信社（CINEMAランキング通信） | 使わない | robots.txt は無い（404）。利用規約で「非営利かつ個人的用途以外」の利用を禁止し、データベースの権利を主張している。週末ランキングは順位だけで累計額が無いことが多い。 |
| MOVIE WALKER PRESS | 使わない | 利用規約で掲載情報の利用を「私的な利用の範囲」に限っている。 |
| TMDB | 使わない | `revenue` は世界興収（米ドル）で利用者が編集する値。日本の累計や日付が無い。 |
| Wikipedia（日本歴代興行成績上位の映画一覧） | **使う（既存の仕組みをそのまま使う）** | CC BY-SA。このサイトはすでに MediaWiki API（`Http::wikimedia()`）で1日4回取得し、VIVANT の金額も `data/history`（`box-office-history` ブランチ）に記録している。編集者が報道の値を出典付きで反映する。ただし公式発表ではないので、公式の実績とは分けて描く。 |

### 作った仕組み（新しい取得処理は作っていない）

1. `movies:fetch-japanese-boxoffice` が Wikipedia の表を取得し、作品ごとの金額を `data/history/observations/japan/*.ndjson` に記録する（既存）。
2. `site:export-static` が `Insights` で作品ごとの推移（`pageHistory.sparkline`）を作る（既存）。
3. `TrendForecastChart::autoPoints()` がそこから VIVANT の値を拾い、次の値は捨てる（前の値のまま続ける）:
   - 最後の公式発表の日以前、または公式発表の累計以下（新しい情報が無い）
   - 前の値より減った
   - 前の値の3倍を超えて増えた
   - 公開前・横軸（120日）の外・日付や金額が読めない
4. 残った値を白抜きの点で描き、出典（Wikipedia のページ）と「記録した日に置いている（実際の集計日より後ろにずれることがある）」ことを書き添える。
5. 予想の点線は、公式・自動のうち新しいほうの点から伸ばす。手で更新しなくても、Wikipedia が更新されればグラフが追いつく。

取得した値・取得日時（`observedAt`）は `box-office-history` ブランチの ndjson にすでに残っている。
同じページを2回取りに行かないので、外部への負荷は増えない。

### ワークフローの変更

不要。`.github/workflows/publish-static-site.yml` は「Restore box office history → Fetch ranking data →
Persist box office history → Export static site」の順で動くので、書き出しの時点で最新の記録を読める。

## 手で更新するとき（公式発表が出たら）

`data/forecasts/japan.json` の VIVANT の `trend.actuals` の末尾に1行足すだけ。

```json
{
    "date": "2026-12-13",
    "amountYen": 10000000000,
    "label": "公開10日間 100億円突破",
    "announcedOn": "2026-12-14",
    "announcedBy": "東宝（興行通信社調べ）",
    "sources": [
        { "name": "映画『VIVANT』公式サイト NEWS（2026年12月14日）", "url": "https://vivant.toho-movie.jp/news.html" }
    ]
}
```

（上の値は書き方の例で、実際の発表ではない。）

- `date` は集計の最終日（「公開10日間」なら 12月13日）。公開日からの日数は自動で計算する。
- 日付は古い順、累計は前の行以上。守られていないとグラフは出ない（ビルドは続く）。
- 確かめ方: `php artisan test --filter=TrendForecastChartTest`（`test_repository_trend_config_is_valid` が実ファイルを検査する）。
- 予想の基準（`latest`、公開3日間）は変えない。最終の目安は PR #32 の計算のまま。

## ほかの自動化の案（今回は作っていない）

- 既存のニュース取得（`YahooBoxOfficeNews`、Newsボタン用）で VIVANT の見出しに「◯億円突破」が出たら、
  ビルドログに「公式発表が出たかもしれない」と出す。値は人が出典を確かめて足す。
- Claude Code の定期タスク（週1回など）で東宝の公式サイトとニュースを確かめ、`trend.actuals` に1行足す PR を
  下書きする。マージは人が行う（出典の確認を人に残す）。
