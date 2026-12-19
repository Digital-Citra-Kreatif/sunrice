#!/usr/bin/env bash
# A throwaway application, isolated from the monorepo's Testbench installation.
set -euo pipefail

fixture="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$fixture/../.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' EXIT
unset COMPOSER DB_URL
export APP_ENV=testing APP_URL=http://localhost DB_CONNECTION=sqlite DB_DATABASE="$tmp/app/database/database.sqlite"
export CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array

composer create-project laravel/laravel "$tmp/app" '^13.0' --no-install --no-plugins --no-scripts --no-interaction
version="${1:?Pass the proposed framework version}"
shift
overrides=()
for candidate in "$@"; do
    path="${candidate%=*}"
    target="$(mktemp -d "$tmp/plugin.XXXXXX")"
    git -C "$path" archive HEAD | tar -x -C "$target"
    overrides+=("$target=${candidate##*=}")
done
php "$fixture/configure.php" "$tmp/app" "$version" "${overrides[@]}"
cd "$tmp/app"
cp .env.example .env
touch "$DB_DATABASE"
composer update --no-interaction --prefer-dist --no-scripts --no-plugins --no-progress
composer show 'sunrice/*'
php artisan key:generate
php artisan package:discover
php artisan sunrice:install --roles --no-user --no-interaction
php artisan migrate --force
php artisan sunrice:assets
php "$fixture/check.php" "$root"
