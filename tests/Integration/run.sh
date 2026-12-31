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
if [[ "${SUNRICE_UPGRADE_TEST:-0}" == 1 ]]; then
    # Boot a released stack first, with a real Composer lock and populated database.
    cp composer.json "$tmp/candidate.json"
    php -r '
        $c = json_decode(file_get_contents("composer.json"), true, flags: JSON_THROW_ON_ERROR);
        unset($c["repositories"]);
        foreach (["admin", "cms", "starter-kit"] as $package) {
            $c["require"]["sunrice/".$package] = "0.8.22";
        }
        $c["require"]["sunrice/commerce"] = "0.6.149";
        // Not dev-main as after the upgrade: that may need a newer Admin than this one.
        $c["require"]["sunrice/ai-assistant"] = "0.2.5";
        $c["require"]["sunrice/visual-editor"] = "0.1.1";
        file_put_contents("composer.json", json_encode($c, JSON_THROW_ON_ERROR));
    '
    composer update --no-interaction --prefer-dist --no-scripts --no-plugins --no-progress
    php artisan key:generate
    php artisan package:discover
    php artisan sunrice:install --roles --no-user --no-interaction
    php artisan migrate --force
    php artisan sunrice:assets
    php "$fixture/upgrade.php" seed
    mv "$tmp/candidate.json" composer.json
fi
composer update --no-interaction --prefer-dist --no-scripts --no-plugins --no-progress
composer show 'sunrice/*'
if [[ "${SUNRICE_UPGRADE_TEST:-0}" != 1 ]]; then
    php artisan key:generate
fi
php artisan package:discover
php artisan sunrice:install --roles --no-user --no-interaction
# The assistant doesn't add itself to the panel: its README has the app do it.
grep -q AiAssistantPlugin app/Providers/AdminPanelProvider.php ||
    sed -i 's/return \$panel/&->plugin(\\Sunrice\\AiAssistant\\AiAssistantPlugin::make())/' app/Providers/AdminPanelProvider.php
php artisan migrate --force
php artisan sunrice:assets
php "$fixture/check.php" "$root"
if [[ "${SUNRICE_UPGRADE_TEST:-0}" == 1 ]]; then
    php "$fixture/upgrade.php" verify
fi
