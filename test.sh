#!/usr/bin/env bash
# =============================================================
#  test.sh – alle automatisierten Tests
#
#    ./test.sh            PHP (Unit, Integration, API) + JavaScript
#    ./test.sh --unit     nur schnelle Tests ohne Datenbank (PHP-Unit + JavaScript)
#    ./test.sh --php      nur PHP
#    ./test.sh --js       nur JavaScript
#    ./test.sh -- --filter Export    weitere Argumente gehen an PHPUnit
#
#  Voraussetzungen: PHP 8.1+ mit mysqli/pdo_mysql/gd/zip/curl, MariaDB, composer install in backend/.
#  Die Tests bauen bei jedem Lauf die Datenbank „Stolpersteine_test“ neu auf (echte Daten bleiben unberührt).
#  Zugang anpassen: STST_TEST_DB_HOST / _PORT / _NAME / _USER / _PASS (siehe backend/tests/config.test.php).
# =============================================================
set -euo pipefail
cd "$(dirname "$0")"

php_an=true; js_an=true; nur_unit=false; extra=()
while [[ $# -gt 0 ]]; do
    case "$1" in
        --unit) nur_unit=true ;;
        --php)  js_an=false ;;
        --js)   php_an=false ;;
        --)     shift; extra=("$@"); break ;;
        *)      echo "Unbekannte Option: $1" >&2; exit 2 ;;
    esac
    shift
done

fehler=0

if $php_an; then
    echo "── PHP ──────────────────────────────────────────────"
    if [[ ! -x backend/vendor/bin/phpunit ]]; then
        echo "PHPUnit fehlt – bitte einmal: (cd backend && composer install)" >&2
        exit 1
    fi
    if $nur_unit; then
        (cd backend && STST_TEST_OHNE_DB=1 vendor/bin/phpunit --testsuite Unit "${extra[@]+"${extra[@]}"}") || fehler=1
    else
        (cd backend && vendor/bin/phpunit "${extra[@]+"${extra[@]}"}") || fehler=1
    fi
fi

if $js_an && [[ -f package.json ]]; then
    echo "── JavaScript ───────────────────────────────────────"
    if [[ ! -d node_modules ]]; then
        echo "node_modules fehlt – bitte einmal: npm ci" >&2
        exit 1
    fi
    npx vitest run || fehler=1
fi

if [[ $fehler -ne 0 ]]; then
    echo "✗ Tests fehlgeschlagen" >&2
    exit 1
fi
echo "✓ Alle Tests grün"
