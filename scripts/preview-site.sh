#!/usr/bin/env bash
# 公開サイト（静的サイト）を MySQL も Docker も使わずに手元で書き出す。
#   bash scripts/preview-site.sh           書き出して内部リンクを確かめる（データは前に取ったものを使う）
#   bash scripts/preview-site.sh --fetch   ランキングも取り直す（取得の処理を変えたとき。4分ほど）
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
export DB_CONNECTION=mysql DB_URL="sqlite:///$work/db.sqlite"
export APP_ENV=local APP_DEBUG=true APP_URL=https://mubiran.com APP_TIMEZONE=Asia/Tokyo CACHE_STORE=array LOG_CHANNEL=single
export APP_KEY="base64:$(head -c 32 /dev/zero | base64)" BOX_OFFICE_HISTORY_PATH="$work/history"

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
  copy "$shared/." "$work/"
fi
if [ "${1:-}" = --fetch ] || [ ! -s "$work/db.sqlite" ]; then
  rm -rf "$work/db.sqlite" "$work/history"
  mkdir -p "$work/history"
  git fetch -q --no-tags origin box-office-history
  git archive FETCH_HEAD data/history | tar -x -C "$work/history" --strip-components=2
  touch "$work/db.sqlite"
  php artisan migrate --force --quiet
  php artisan movies:fetch-japanese-boxoffice >"$work/fetch-japan.log" 2>&1 || { tail -20 "$work/fetch-japan.log" >&2; rm -f "$work/db.sqlite"; exit 1; }
  php artisan movies:fetch-global-boxoffice >"$work/fetch-global.log" 2>&1 || { tail -20 "$work/fetch-global.log" >&2; rm -f "$work/db.sqlite"; exit 1; }
  if [ ! -s "$shared/db.sqlite" ]; then mkdir -p "$shared" && copy "$work/." "$shared/"; fi
fi

php artisan migrate --force --quiet
php artisan site:export-static --skip-news 2>&1 | tee "$work/export.log" | tail -5
php artisan site:check-internal-links --output=dist
echo "書き出し先: dist/（データの日時: $(date -r "$work/db.sqlite" '+%Y-%m-%d %H:%M')）"
