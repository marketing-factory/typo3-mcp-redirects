#!/usr/bin/env bash

#
# Extension test runner based on docker, using the same "typo3/core-testing-*"
# images the TYPO3 core CI runs on. Adapted from typo3-dark-site's runner.
#
# Unit and functional tests run through Build/test.sh (a scratch TYPO3 install, because this
# package has no TYPO3 of its own and supports 13 and 14); the code quality suites run in the repository.
#

trap 'echo "runTests.sh SIGINT signal emitted"; exit 2' SIGINT

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PHP_VERSION="8.2"
TYPO3_VERSION="14"
TEST_SUITE="unit"
XDEBUG_MODE="off"

# Image tags per TYPO3 core's Build/Scripts/runTests.sh; images live on ghcr.io and are tagged by build number.
getPhpImageVersion() {
    case ${1} in
        8.2 | 8.3 | 8.4 | 8.5) echo -n "1.8" ;;
    esac
}

loadHelp() {
    read -r -d '' HELP <<EOF_HELP
mcp_redirects extension test runner, container based (docker).

Usage: $0 [options] [-- tool options]

Options:
    -s <...>
        Test suite to run
            - unit (default): unit tests, in a scratch TYPO3 install (Build/test.sh)
            - functional: functional tests on SQLite, in a scratch TYPO3 install
            - cgl: coding guidelines with php-cs-fixer (TYPO3 coding standards)
            - rector: Rector (TYPO3 and PHP upgrade/quality rules)
            - phpstan: static analysis (phpstan.neon)
            - lintPhp: PHP syntax lint (php -l)
            - composerInstall: "composer install"
            - composerInstallMax: "composer update", highest dependencies
            - composerInstallMin: "composer update --prefer-lowest"
            - clean: remove caches and test artifacts

    -p <8.2|8.3|8.4|8.5>
        PHP minor version to use (default: 8.2, the package minimum)

    -t <13|14>
        Only with -s unit and -s functional: TYPO3 major version (default: 14)

    -l
        Only with -s unit and -s functional: lowest dependencies

    -x
        Send xdebug information to a local IDE listening on port 9003

    -n
        Only with -s cgl and -s rector
        Dry-run: report violations without fixing them

    -h
        Show this help

Both unit and functional run the whole test script (unit, then functional); there is no per-suite split
in Build/test.sh, so -s unit and -s functional are the same run. Use -s test as the clearer name.

Examples:
    ./Build/Scripts/runTests.sh -s test -t 13 -l
    ./Build/Scripts/runTests.sh -s cgl -n
    ./Build/Scripts/runTests.sh -s rector -n
    ./Build/Scripts/runTests.sh -s phpstan
EOF_HELP
    echo "${HELP}"
}

DRY_RUN=0
LOWEST=""
while getopts "s:p:t:lxnh" OPT; do
    case ${OPT} in
        s) TEST_SUITE="${OPTARG}" ;;
        p) PHP_VERSION="${OPTARG}" ;;
        t) TYPO3_VERSION="${OPTARG}" ;;
        l) LOWEST="lowest" ;;
        x) XDEBUG_MODE="debug" ;;
        n) DRY_RUN=1 ;;
        h) loadHelp; exit 0 ;;
        *) loadHelp; exit 1 ;;
    esac
done
shift $((OPTIND - 1))
if [ "${1:-}" = "--" ]; then shift; fi

CGL_DRY_RUN=()
RECTOR_DRY_RUN=()
if [ "${DRY_RUN}" -eq 1 ]; then
    CGL_DRY_RUN=(--dry-run --diff)
    RECTOR_DRY_RUN=(--dry-run)
fi

if ! [[ ${PHP_VERSION} =~ ^8\.[2-5]$ ]]; then
    echo "Invalid option -p ${PHP_VERSION}" >&2
    exit 1
fi
if ! [[ ${TYPO3_VERSION} =~ ^1[34]$ ]]; then
    echo "Invalid option -t ${TYPO3_VERSION}" >&2
    exit 1
fi

if ! command -v docker >/dev/null 2>&1; then
    echo "This script relies on docker. Please install docker." >&2
    exit 1
fi

IMAGE_PHP="ghcr.io/typo3/core-testing-php$(echo "${PHP_VERSION}" | tr -d '.'):$(getPhpImageVersion "${PHP_VERSION}")"
CONTAINER_COMMON_PARAMS=(
    --rm
    -u "$(id -u):$(id -g)"
    -v "${ROOT_DIR}:/app"
    -w /app
    -e "TYPO3_CONTEXT=Testing"
    -e "XDEBUG_MODE=${XDEBUG_MODE}"
    -e "XDEBUG_CONFIG=client_host=host.docker.internal"
    -e "COMPOSER_HOME=/tmp/composer"
    -e "HOME=/tmp"
    --add-host "host.docker.internal:host-gateway"
)

SUITE_EXIT_CODE=0

case ${TEST_SUITE} in
    unit | functional | test)
        docker run "${CONTAINER_COMMON_PARAMS[@]}" "${IMAGE_PHP}" \
            Build/test.sh "${TYPO3_VERSION}" ${LOWEST} "$@"
        SUITE_EXIT_CODE=$?
        ;;
    cgl)
        docker run "${CONTAINER_COMMON_PARAMS[@]}" "${IMAGE_PHP}" \
            php vendor/bin/php-cs-fixer fix "${CGL_DRY_RUN[@]}" "$@"
        SUITE_EXIT_CODE=$?
        ;;
    rector)
        docker run "${CONTAINER_COMMON_PARAMS[@]}" "${IMAGE_PHP}" \
            php vendor/bin/rector process "${RECTOR_DRY_RUN[@]}" "$@"
        SUITE_EXIT_CODE=$?
        ;;
    phpstan)
        docker run "${CONTAINER_COMMON_PARAMS[@]}" "${IMAGE_PHP}" \
            php vendor/bin/phpstan analyse --memory-limit=1G "$@"
        SUITE_EXIT_CODE=$?
        ;;
    composerInstall)
        docker run "${CONTAINER_COMMON_PARAMS[@]}" "${IMAGE_PHP}" \
            composer install --no-progress "$@"
        SUITE_EXIT_CODE=$?
        ;;
    composerInstallMax)
        docker run "${CONTAINER_COMMON_PARAMS[@]}" "${IMAGE_PHP}" \
            composer update --no-progress "$@"
        SUITE_EXIT_CODE=$?
        ;;
    composerInstallMin)
        docker run "${CONTAINER_COMMON_PARAMS[@]}" "${IMAGE_PHP}" \
            composer update --no-progress --prefer-lowest "$@"
        SUITE_EXIT_CODE=$?
        ;;
    lintPhp)
        COMMAND="find Classes/ Configuration/ Tests/ Build/ -name '*.php' -print0 | xargs -0 -n1 -P \$(nproc 2>/dev/null || echo 4) php -dxdebug.mode=off -l >/dev/null"
        docker run "${CONTAINER_COMMON_PARAMS[@]}" "${IMAGE_PHP}" /bin/sh -c "${COMMAND}"
        SUITE_EXIT_CODE=$?
        ;;
    clean)
        echo -n "Clean test artifacts ... "
        rm -rf "${ROOT_DIR:?}/.phpunit.cache" "${ROOT_DIR:?}/.php-cs-fixer.cache" "${ROOT_DIR:?}/.rector.cache" "${ROOT_DIR:?}/var"
        echo "done"
        ;;
    *)
        echo "Invalid option -s ${TEST_SUITE}" >&2
        loadHelp
        exit 1
        ;;
esac

exit ${SUITE_EXIT_CODE}
