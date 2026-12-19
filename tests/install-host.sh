#!/bin/sh
set -eu

package_dir=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
host_dir=$(mktemp -d)
trap 'rm -rf -- "$host_dir"' EXIT
cd "$host_dir"
php -r '
$manifest = json_decode(file_get_contents($argv[1]."/composer.json"), true, flags: JSON_THROW_ON_ERROR);
echo json_encode([
    "name" => "example/foundation-api-host",
    "repositories" => [
        ["type" => "path", "url" => $argv[1], "options" => ["versions" => ["vnrlabs/platform-foundation" => "1.x-dev"]]],
        ["type" => "path", "url" => dirname($argv[1])."/platform-contracts", "options" => ["versions" => ["vnrlabs/platform-contracts" => "1.x-dev"]]],
    ],
    "require" => ["laravel/framework" => "^13.0", "vnrlabs/platform-foundation" => "^1.0@dev", "vnrlabs/platform-contracts" => "^1.0@dev"],
    "require-dev" => $manifest["require-dev"],
], JSON_THROW_ON_ERROR);
' "$package_dir" > composer.json

mkdir -p bootstrap/cache config
if [ "${FOUNDATION_RUNTIME_ONLY:-0}" = 1 ]; then
    composer install --no-dev --no-interaction --no-progress
    php -r '
    require "vendor/autoload.php";
    $app = Illuminate\Foundation\Application::configure(getcwd())->create();
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (Composer\InstalledVersions::isInstalled("open-telemetry/sdk")
        || ! $app->getProvider(VnrLabs\Beehive\PlatformFoundation\FoundationServiceProvider::class)) {
        throw new RuntimeException("Expected Foundation to boot without the telemetry SDK.");
    }
    echo "Foundation boots without the telemetry SDK.", PHP_EOL;
    '
    exit 0
fi
composer install --no-interaction --no-progress
vendor/bin/phpunit --fail-on-risky --bootstrap vendor/autoload.php "$package_dir/tests"
