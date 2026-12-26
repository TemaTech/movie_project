#!/usr/bin/env bash
# 公開サイト（静的サイト）を MySQL も Docker も使わずに手元で書き出し、内部リンク切れがあれば失敗で終わる。
#   bash scripts/preview-site.sh            書き出すだけ（30秒ほど。データは前に取ったものを使う）
#   bash scripts/preview-site.sh --fetch    ランキングを取り直す（7分ほど。ランキングの取得を変えたとき・データが古いとき）
#   bash scripts/preview-site.sh --refresh  作品の詳細・シリーズの控えも捨てて全部取り直す（20分ほど。その取得や整形を変えたとき）
# このパソコンで初めて流すときも20分ほどかかるので、バックグラウンドで流す。
# 見るとき: php -S 127.0.0.1:8123 -t dist
# データベース・履歴・記録は storage/app/preview/（Git 管理外）に置き、data/history と .env は変えない。
set -euo pipefail
cd "$(dirname "$0")/.."
mode="${1:-}"
case "$mode" in ''|--fetch|--refresh) ;; *) sed -n '2,8p' "$0" >&2; exit 2 ;; esac
main="$(cd "$(git rev-parse --git-common-dir)/.." && pwd)"
work="$PWD/storage/app/preview"
shared="$main/storage/app/preview"
caches=(public/posters static-details tmdb-series)
mkdir -p "$work"

# TMDb のキーは環境変数、無ければ元のフォルダの .env から読む（値は表示しない）
if [ -z "${TMDB_API_KEY:-}" ] && [ -f "$main/.env" ]; then
  TMDB_API_KEY="$(sed -n 's/^TMDB_API_KEY=//p' "$main/.env" | tail -1 | tr -d "\"'\r")"
fi
[ -n "${TMDB_API_KEY:-}" ] || { echo 'TMDB_API_KEY がありません（環境変数か、元のフォルダの .env）' >&2; exit 1; }
export TMDB_API_KEY
# モデルは接続名 mysql を固定で使うので、接続名はそのままで中身だけ SQLite に向ける
use_db() { export DB_CONNECTION=mysql DB_URL="sqlite:///$1/db.sqlite" DB_DATABASE="$1/db.sqlite" BOX_OFFICE_HISTORY_PATH="$1/history"; }
use_db "$work"
# 設定のキャッシュがあると上の値が無視されて本物の MySQL につながるので、無いパスを指して使わせない
export APP_CONFIG_CACHE="$work/no-config-cache.php"
export APP_ENV=local APP_DEBUG=true APP_URL=https://mubiran.com APP_TIMEZONE=Asia/Tokyo CACHE_STORE=array LOG_CHANNEL=single
export APP_KEY="base64:$(head -c 32 /dev/zero | base64)"

bash scripts/composer-sync.sh
npm run build >"$work/build.log" 2>&1 || {
  # node_modules が別の OS 用（Docker で入れたものなど）だと rollup が見つからずに落ちる
  npm ci --no-audit --no-fund >"$work/build.log" 2>&1 && npm run build >>"$work/build.log" 2>&1 || { tail -30 "$work/build.log" >&2; exit 1; }
}

# 元のフォルダにある控え（ポスター・作品の詳細・データベース）を worktree どうしで使い回す
copy() { cp -Rc "$1" "$2" 2>/dev/null || cp -R "$1" "$2"; } # mac では複製しても容量を使わない
if [ "$mode" = --refresh ]; then
  rm -rf storage/app/static-details storage/app/tmdb-series
elif [ "$main" != "$PWD" ]; then
  for d in "${caches[@]}"; do
    if [ -d "$main/storage/app/$d" ] && [ ! -d "storage/app/$d" ]; then copy "$main/storage/app/$d" "storage/app/$d"; fi
  done
  if [ -z "$mode" ] && [ ! -s "$work/db.sqlite" ] && [ -s "$shared/db.sqlite" ]; then
    rm -rf "$work/history"
    copy "$shared/history" "$work/history" && copy "$shared/db.sqlite" "$work/db.sqlite"
  fi
fi

fetched=
if [ -n "$mode" ] || [ ! -s "$work/db.sqlite" ]; then
  # 別のフォルダで最後まで取れてから入れ替える（途中で止まっても、前のデータを壊さず、欠けたデータも残さない）
  new="$work/new"
  rm -rf "$new"
  mkdir -p "$new/history"
  git fetch -q --no-tags origin box-office-history
  git archive FETCH_HEAD data/history | tar -x -C "$new/history" --strip-components=2
  touch "$new/db.sqlite"
  use_db "$new"
  php artisan migrate --force --quiet
  for region in japanese global; do
    php artisan "movies:fetch-$region-boxoffice" >"$work/fetch-$region.log" 2>&1 || { tail -20 "$work/fetch-$region.log" >&2; exit 1; }
    # 取得のコマンドは、取得元のエラーでも成功で終わることがあるので、件数でも確かめる
    count="$(php -r 'echo (new PDO("sqlite:".$argv[1]))->query("select count(*) from ".$argv[2])->fetchColumn();' "$new/db.sqlite" "${region}_movies")"
    [ "$count" -gt 0 ] || { echo "${region}_movies が0件です" >&2; tail -20 "$work/fetch-$region.log" >&2; exit 1; }
  done
  use_db "$work"
  rm -rf "$work/history"
  mv "$new/history" "$work/history"
  mv -f "$new/db.sqlite" "$work/db.sqlite"
  fetched=1
fi

php artisan migrate --force --quiet
php artisan site:export-static --skip-news 2>&1 | tee "$work/export.log" | tail -5

# 控えを元のフォルダに戻すのは、取得や整形のコードが既定のブランチと同じときだけ（作りかけのコードの結果を、ほかの worktree に広げない）
base="$(git merge-base HEAD origin/features/movie_master)"
if [ "$main" != "$PWD" ] && git diff --quiet "$base" -- app config database && [ -z "$(git ls-files --others --exclude-standard -- app config database)" ]; then
  for d in "${caches[@]}"; do
    if [ -d "storage/app/$d" ]; then mkdir -p "$main/storage/app/$d"; cp -Rn "storage/app/$d/." "$main/storage/app/$d/" || true; fi
  done
  if [ -n "$fetched" ]; then
    mkdir -p "$shared"
    rm -rf "$shared/history.new"
    copy "$work/history" "$shared/history.new" && copy "$work/db.sqlite" "$shared/db.sqlite.new"
    rm -rf "$shared/history"
    mv "$shared/history.new" "$shared/history"
    mv -f "$shared/db.sqlite.new" "$shared/db.sqlite"
  fi
fi

php artisan site:check-internal-links --output=dist --strict
echo "書き出し先: dist/（データの日時: $(date -r "$work/db.sqlite" '+%Y-%m-%d %H:%M')）"
