#!/bin/sh
# Qualitätsprüfung der PHP-Anwendung im Container auf OMV (kein Git, keine JavaScript-Werkzeuge nötig).
# Aufruf:  docker exec -u www-data -w /var/www/app <container> sh bin/check.sh
# Prüft PHP-Erweiterungen, PHP-Syntax (einschließlich bin/console), composer.json und führt alle PHP-Tests aus.
# Arbeitet ausschließlich mit temporären Testdatenbanken; laufende Daten werden nicht gelesen oder verändert.
set -u
cd "$(dirname "$0")/.."
failed=0
step() { printf '\n== %s\n' "$1"; }

step "PHP $(php -r 'echo PHP_VERSION;') und Erweiterungen"
for extension in pdo_sqlite sqlite3 mbstring iconv gd sodium; do
    if php -r "exit(extension_loaded('$extension') ? 0 : 1);"; then echo "OK   $extension"; else echo "FEHLT $extension"; failed=1; fi
done
php -r 'echo "SQLite ", (new PDO("sqlite::memory:"))->query("select sqlite_version()")->fetchColumn(), PHP_EOL;'

step "PHP-Syntax"
errors=$(find . -path ./vendor -prune -o -name '*.php' -print | sort | while read -r file; do php -l "$file" >/dev/null 2>&1 || echo "$file"; done)
php -l bin/console >/dev/null 2>&1 || errors="$errors bin/console"
if [ -n "$errors" ]; then echo "Syntaxfehler: $errors"; failed=1; else echo "OK"; fi

step "Composer"
if command -v composer >/dev/null 2>&1; then
    COMPOSER_HOME=/tmp/calight-composer composer validate --strict --no-interaction --no-check-publish || failed=1
else
    echo "composer nicht vorhanden – übersprungen"
fi

step "PHP-Tests"
php tests/run.php || failed=1

if [ "$failed" -ne 0 ]; then
    printf '\nPrüfung mit Fehlern beendet.\n' >&2
    exit 1
fi
printf '\nPrüfung ohne Befund.\n'
