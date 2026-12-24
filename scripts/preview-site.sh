#!/usr/bin/env bash
# 公開サイト（静的サイト）を MySQL も Docker も使わずに手元で書き出す。
#   bash scripts/preview-site.sh           書き出して内部リンクを確かめる（数秒。データは前に取ったものを使う）
#   bash scripts/preview-site.sh --fetch   ランキングも取り直す（取得の処理を変えたとき・データが古いとき。5分ほど）
# このパソコンで初めて流すときだけ、作品の詳細も全部取るので20分ほどかかる（バックグラウンドで流す）。
# 見るとき: php -S 127.0.0.1:8123 -t dist
# データベース・履歴・記録は storage/app/preview/（Git 管理外）に置き、data/history と .env は変えない。
set -euo pipefail
cd "$(dirname "$0")/.."
main="$(cd "$(git rev-parse --git-common-dir)/.." && pwd)"
work="$PWD/storage/app/preview"
shared="$main/storage/app/preview"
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

[ -d vendor ] || composer install --no-interaction --prefer-dist --no-progress --quiet
npm run build >"$work/build.log" 2>&1 || {
  # node_modules が別の OS 用（Docker で入れたものなど）だと rollup が見つからずに落ちる
  npm ci --no-audit --no-fund >"$work/build.log" 2>&1 && npm run build >>"$work/build.log" 2>&1 || { tail -30 "$work/build.log" >&2; exit 1; }
}

# 元のフォルダにあるポスター画像と TMDb の控えを使い回す（mac では複製しても容量を使わない）
copy() { cp -Rc "$1" "$2" 2>/dev/null || cp -R "$1" "$2"; }
if [ "$main" != "$PWD" ]; then
  for d in public/posters static-details tmdb-series; do
    [ -d "$main/storage/app/$d" ] && [ ! -d "storage/app/$d" ] && copy "$main/storage/app/$d" "storage/app/$d"
  done
fi

if [ "${1:-}" != --fetch ] && [ ! -s "$work/db.sqlite" ] && [ -s "$shared/db.sqlite" ]; then
  mkdir -p "$work/history"
  copy "$shared/history/." "$work/history/" && copy "$shared/db.sqlite" "$work/db.sqlite"
fi
if [ "${1:-}" = --fetch ] || [ ! -s "$work/db.sqlite" ]; then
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
  if [ ! -s "$shared/db.sqlite" ]; then
    mkdir -p "$shared/history"
    copy "$work/history/." "$shared/history/" && copy "$work/db.sqlite" "$shared/db.sqlite"
  fi
fi

php artisan migrate --force --quiet
php artisan site:export-static --skip-news 2>&1 | tee "$work/export.log" | tail -5
# 増えた控えを元のフォルダにも足す（上書きはしない）。次の worktree では取得を待たずに済む
if [ "$main" != "$PWD" ]; then
  for d in public/posters static-details tmdb-series; do
    [ -d "storage/app/$d" ] && mkdir -p "$main/storage/app/$d" && { cp -Rn "storage/app/$d/." "$main/storage/app/$d/" || true; }
  done
fi
php artisan site:check-internal-links --output=dist
echo "書き出し先: dist/（データの日時: $(date -r "$work/db.sqlite" '+%Y-%m-%d %H:%M')）"
