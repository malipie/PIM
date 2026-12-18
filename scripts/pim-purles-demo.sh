#!/usr/bin/env bash
# Run only against the existing dedicated Compose instance. See docs/demos/purles-operator.md.
set -euo pipefail

repo_dir=$(cd "$(dirname "$0")/.." && pwd)
tenant_code=${1:?Usage: pim-purles-demo.sh TENANT STAGE PACKAGE_DIR [--dry-run]}
stage=${2:?Missing stage}
package_dir=${3:?Missing package directory}
shift 3

case "$tenant_code" in
    purles|purles-demo) ;;
    *) printf '%s\n' 'Refusing a non-Purlés tenant.' >&2; exit 2 ;;
esac
case "$stage" in
    accounts|model|pilot|restore-pilot-trace|load|verify) ;;
    *) printf '%s\n' 'Unknown import stage.' >&2; exit 2 ;;
esac

compose_path=${PIM_PURLES_COMPOSE_PATH:-$repo_dir/docker/compose.purles-demo.yml}
code_dir=${PIM_PURLES_CODE_DIR:-$repo_dir/apps/api/src/DataFixtures/Demo}
secret_env=${PIM_PURLES_SEARCH_ENV:?Set PIM_PURLES_SEARCH_ENV to the instance-specific search env file}
package_dir=$(cd "$package_dir" && pwd)
code_dir=$(cd "$code_dir" && pwd)

if [[ "$stage" != accounts ]]; then
    # Keep account secrets and all other host stdin out of the loader.
    exec </dev/null
fi

exec docker compose --project-directory "$repo_dir" \
    --env-file "$repo_dir/.env.tenant.$tenant_code" --env-file "$secret_env" \
    --project-name "pim-$tenant_code" \
    -f "$repo_dir/docker-compose.tenant.yml" -f "$compose_path" \
    run --rm --no-deps -T --entrypoint /bin/sh \
    --volume "$code_dir:/purles-code:ro" --volume "$package_dir:/purles-package:ro" \
    api -eu -c '
        stage=$1
        tenant_code=$2
        shift 2
        if [ "$stage" = accounts ] && [ "${1:-}" != --dry-run ]; then
            IFS= read -r PIM_PURLES_OPERATOR_PASSWORD
            IFS= read -r PIM_PURLES_DEMO_PASSWORD
            export PIM_PURLES_OPERATOR_PASSWORD PIM_PURLES_DEMO_PASSWORD
        fi
        cp /purles-code/Purles*.php /app/src/DataFixtures/Demo/
        # The production Composer classmap is authoritative. Register only
        # these per-run fixture classes without rebuilding the image.
        cat > /tmp/pim-purles-autoload.php <<\PHP
<?php
spl_autoload_register(static function (string $class): void {
    $prefix = "App\\DataFixtures\\Demo\\Purles";
    if (str_starts_with($class, $prefix)) {
        $path = "/app/src/DataFixtures/Demo/Purles".substr($class, strlen($prefix)).".php";
        if (is_file($path)) {
            require $path;
        }
    }
});
PHP
        export APP_CACHE_DIR=/tmp/pim-purles-cli
        exec php -d auto_prepend_file=/tmp/pim-purles-autoload.php bin/console --no-interaction --no-ansi pim:demo:purles "$stage" --tenant="$tenant_code" --input=/purles-package "$@"
    ' purles "$stage" "$tenant_code" "$@"
