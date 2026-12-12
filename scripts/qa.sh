#!/bin/sh
# Qualitätsprüfungen für Tankradar: Syntax-Check, PHPUnit und PHP Mess Detector.
#
#   scripts/qa.sh            alles ausführen
#   scripts/qa.sh lint       nur php -l auf alle PHP-Dateien
#   scripts/qa.sh test       nur PHPUnit (weitere Argumente gehen an PHPUnit)
#   scripts/qa.sh phpmd      nur PHP Mess Detector (weitere Argumente gehen an PHPMD)
#
# Ist kein PHP installiert, läuft alles im Container php:8.5-cli. PHPUnit und PHPMD werden
# als PHAR nach .tools/ geladen; das Projekt selbst bleibt ohne Composer-Abhängigkeiten.
set -eu

PHP_IMAGE="${PHP_IMAGE:-php:8.5-cli}"
PHPUNIT_VERSION="${PHPUNIT_VERSION:-13}"
PHPMD_VERSION="${PHPMD_VERSION:-3.0.0}"

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
cd "$ROOT"

# Dateien und Verzeichnisse, die PHPMD prüft (Tests ausgenommen).
PHPMD_PATHS="api.php app.php index.php logout.php register.php reset.php telegram-login.php src bin"

download() {
    if [ ! -s "$1" ]; then
        mkdir -p .tools
        echo "Lade $2" >&2
        curl -fsSL --retry 3 -o "$1.tmp" "$2"
        mv "$1.tmp" "$1"
    fi
}

php_run() {
    if [ -z "${QA_USE_DOCKER:-}" ] && command -v php >/dev/null 2>&1; then
        php "$@"
    else
        docker run --rm -v "$ROOT":/app -w /app "$PHP_IMAGE" php "$@"
    fi
}

run_lint() {
    echo '== php -l'
    if [ -z "${QA_USE_DOCKER:-}" ] && command -v php >/dev/null 2>&1; then
        git ls-files -co --exclude-standard '*.php' | while read -r file; do php -l "$file" >/dev/null || exit 1; done
    else
        docker run --rm -v "$ROOT":/app -w /app "$PHP_IMAGE" sh -c \
            'find . -name "*.php" -not -path "./.tools/*" -not -path "./.git/*" -print0 | xargs -0 -n1 php -l >/dev/null'
    fi
    echo 'Keine Syntaxfehler.'
}

run_test() {
    echo '== PHPUnit'
    download .tools/phpunit.phar "https://phar.phpunit.de/phpunit-$PHPUNIT_VERSION.phar"
    php_run .tools/phpunit.phar "$@"
}

run_phpmd() {
    echo '== PHP Mess Detector'
    download .tools/phpmd.phar "https://github.com/phpmd/phpmd/releases/download/$PHPMD_VERSION/phpmd.phar"
    # shellcheck disable=SC2086
    php_run .tools/phpmd.phar analyze --no-progress --ruleset=phpmd.xml "$@" $PHPMD_PATHS
    echo 'Keine Funde.'
}

command="${1:-all}"
[ $# -gt 0 ] && shift

case "$command" in
    lint) run_lint ;;
    test) run_test "$@" ;;
    phpmd) run_phpmd "$@" ;;
    all) run_lint && run_test && run_phpmd ;;
    *) echo "Unbekannter Befehl: $command (lint, test, phpmd oder all)" >&2; exit 2 ;;
esac
