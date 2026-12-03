#!/usr/bin/env bash
# Runs the unit and functional tests against a chosen TYPO3 version, in a scratch install outside the repository.
#
#   Build/test.sh 13            # TYPO3 13.4, newest dependencies
#   Build/test.sh 14 lowest     # TYPO3 14.3, lowest dependencies
#
# Environment: DB=sqlite (default) or mysql (typo3Database* variables as in the TYPO3 testing framework),
# COMPOSER_FLAGS for extra composer options (e.g. --ignore-platform-req=ext-*), KEEP=1 to keep the scratch install.
set -euo pipefail

version="${1:?usage: Build/test.sh <13|14> [lowest]}"
strategy="${2:-highest}"
package="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
scratch="$(mktemp -d "${TMPDIR:-/tmp}/mcp-redirects-t3v${version}-XXXXXX")"
[ -n "${KEEP:-}" ] || trap 'rm -rf "$scratch"' EXIT

case "$version" in
  13) constraint='^13.4' ;;
  14) constraint='^14.3' ;;
  *) echo "TYPO3 version must be 13 or 14" >&2; exit 1 ;;
esac

cd "$scratch"
cat > composer.json <<JSON
{
  "name": "scratch/mcp-redirects-test",
  "repositories": [{"type": "path", "url": "$package", "options": {"symlink": true}}],
  "require": {
    "mfd/typo3-mcp-redirects": "@dev",
    "typo3/cms-core": "$constraint",
    "typo3/cms-backend": "$constraint",
    "typo3/cms-extbase": "$constraint",
    "typo3/cms-fluid": "$constraint",
    "typo3/cms-frontend": "$constraint",
    "typo3/cms-install": "$constraint",
    "typo3/cms-redirects": "$constraint",
    "typo3/cms-workspaces": "$constraint"
  },
  "require-dev": {
    "typo3/testing-framework": "^9.7"
  },
  "config": {
    "allow-plugins": {"typo3/cms-composer-installers": true, "typo3/class-alias-loader": true},
    "sort-packages": true
  },
  "minimum-stability": "dev",
  "prefer-stable": true
}
JSON

if [ "$strategy" = "lowest" ]; then
  composer update --no-interaction --no-progress ${COMPOSER_FLAGS:-} --prefer-lowest --prefer-stable
else
  composer update --no-interaction --no-progress ${COMPOSER_FLAGS:-}
fi

for suite in Unit Functional; do
  bootstrap="vendor/typo3/testing-framework/Resources/Core/Build/${suite}TestsBootstrap.php"
  cat > "$suite.xml" <<XML
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         bootstrap="$bootstrap"
         cacheDirectory=".phpunit.cache"
         colors="true"
         failOnRisky="true"
         failOnWarning="true">
    <testsuites>
        <testsuite name="$suite">
            <directory>$package/Tests/$suite</directory>
        </testsuite>
    </testsuites>
</phpunit>
XML
done

php -d memory_limit=1G vendor/bin/phpunit -c Unit.xml

export TYPO3_PATH_ROOT="$scratch/public" TYPO3_PATH_APP="$scratch"
if [ "${DB:-sqlite}" = "sqlite" ]; then
  export typo3DatabaseDriver=pdo_sqlite
fi
php -d memory_limit=1G vendor/bin/phpunit -c Functional.xml
