#!/usr/bin/env bash
# Claude が作業を終える前に、app などを変えていればテストを流す（.claude/settings.json の Stop hook）。
# 失敗したら 2 で終わり、出力を Claude に返して直させる。直しても通らないときは、2回目で止めて利用者に返す。
set -uo pipefail
input="$(cat)"
cd "${CLAUDE_PROJECT_DIR:-$(dirname "$0")/../..}" || exit 0
# 途中で同じリポジトリの worktree に移ったセッションでは、移った先を確かめる
cwd="$(printf '%s' "$input" | php -r 'echo json_decode(stream_get_contents(STDIN), true)["cwd"] ?? "";' 2>/dev/null)"
common() { git -C "$1" rev-parse --path-format=absolute --git-common-dir 2>/dev/null; }
if [ -n "$cwd" ] && [ "$(common "$cwd")" = "$(common .)" ]; then cd "$(git -C "$cwd" rev-parse --show-toplevel)" || exit 0; fi
paths=(app bootstrap config data/brands data/forecasts data/series database public resources routes tests composer.json composer.lock phpunit.xml)
base="$(git merge-base HEAD origin/features/movie_master 2>/dev/null)" || exit 0
state="$(
  git diff "$base" -- "${paths[@]}"
  git ls-files --others --exclude-standard -- "${paths[@]}" | while IFS= read -r f; do echo "$f"; cat "$f"; done
)"
[ -n "$state" ] || exit 0

# 同じ内容で一度通っていれば流さない
stamp="$(git rev-parse --absolute-git-dir)/stop-check-passed"
key="$(printf '%s %s' "$base" "$state" | git hash-object --stdin)"
[ "$(cat "$stamp" 2>/dev/null)" = "$key" ] && exit 0

if ! bash scripts/composer-sync.sh >&2; then
  echo 'テストを流せません（composer install が失敗）。' >&2
  exit 1
fi

out="$(mktemp -d)"
trap 'rm -rf "$out"' EXIT
fail=0
php vendor/bin/phpunit --no-progress --colors=never >"$out/phpunit" 2>&1 || {
  fail=1
  echo 'テスト（php vendor/bin/phpunit）が失敗:' >&2
  grep -vE '^(#[0-9]+ |/.*/vendor/)' "$out/phpunit" | tail -80 >&2
}
while IFS= read -r f; do
  [ -f "$f" ] || continue
  node --check "$f" 2>"$out/js" || { fail=1; echo "JS の構文エラー: $f" >&2; head -20 "$out/js" >&2; }
done < <({ git diff --name-only "$base" -- 'resources/js/*.js'; git ls-files --others --exclude-standard -- 'resources/js/*.js'; })

if [ "$fail" = 0 ]; then echo "$key" >"$stamp"; exit 0; fi
if printf '%s' "$input" | grep -qE '"stop_hook_active": *true'; then
  echo '直しても通らなかったので、ここで止めます。' >&2
  exit 1
fi
exit 2
