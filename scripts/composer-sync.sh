#!/usr/bin/env bash
# vendor が無い・composer.lock と合っていないときだけ composer install を流す。
set -euo pipefail
cd "$(dirname "$0")/.."
want="$(git hash-object composer.lock)"
[ -f vendor/bin/phpunit ] && [ "$(cat vendor/.lock-hash 2>/dev/null)" = "$want" ] && exit 0
composer install --no-interaction --prefer-dist --no-progress --quiet
echo "$want" >vendor/.lock-hash
