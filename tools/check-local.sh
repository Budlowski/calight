#!/bin/sh
# Lokale Qualitätsprüfung auf dem Entwicklungsrechner (Git, Quellcode und JavaScript-Werkzeuge; kein Docker, kein PHP).
# Aufruf im Projektordner:  sh tools/check-local.sh
# Die PHP-Prüfungen (Syntax, Tests, Erweiterungen, Composer) laufen auf OMV im Container: app/bin/check.sh
# (siehe docs/quality.md). Benötigt: git, bun. Ändert keine Dateien.
set -eu
cd "$(dirname "$0")/.."
failed=0
step() { printf '\n== %s\n' "$1"; }
fail() { printf 'FEHLER: %s\n' "$1" >&2; failed=1; }

command -v git >/dev/null 2>&1 || { echo "git fehlt." >&2; exit 2; }
command -v bun >/dev/null 2>&1 || { echo "bun fehlt (JavaScript-Syntax und -Tests)." >&2; exit 2; }

step "Leerzeichenfehler (git diff --check: Arbeitsbaum und Index gegenüber HEAD, gesamter Stand)"
git diff --check HEAD || fail "Leerzeichenfehler in geänderten Dateien"
git diff --check "$(git hash-object -t tree /dev/null)" HEAD || fail "Leerzeichenfehler im eingecheckten Stand"

step "JavaScript-Syntax (app/public/assets)"
for file in app/public/assets/*.js; do
    bun build --no-bundle "$file" >/dev/null 2>&1 || { bun build --no-bundle "$file" >/dev/null; fail "Syntax: $file"; }
done

step "JavaScript-Tests (app/tests/js)"
for test in app/tests/js/*.test.js; do
    if bun "$test" >/dev/null 2>&1; then
        echo "OK   $test"
    else
        echo "FAIL $test"; bun "$test" || true; failed=1
    fi
done

step "Shell-Skripte"
for script in tools/*.sh deploy/*.sh docker/*.sh app/bin/*.sh; do
    [ -f "$script" ] || continue
    sh -n "$script" || fail "Syntax: $script"
done
sh tools/test-build-image.sh >/dev/null || fail "Kontextprüfung deploy/build-image.sh (sh tools/test-build-image.sh)"

step "JSON (composer.json, composer.lock)"
for json in app/composer.json app/composer.lock; do
    bun -e "JSON.parse(require('fs').readFileSync(process.argv[1], 'utf8'))" "$json" || fail "JSON: $json"
done

if [ "$failed" -ne 0 ]; then
    printf '\nLokale Prüfung mit Fehlern beendet.\n' >&2
    exit 1
fi
printf '\nLokale Prüfung ohne Befund. PHP-Prüfung auf OMV: app/bin/check.sh (docs/quality.md).\n'
