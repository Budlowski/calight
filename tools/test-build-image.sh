#!/bin/sh
# Regressionstest für die Kontextprüfung in deploy/build-image.sh (nur Prüfung, kein Docker-Aufruf).
# Arbeitet ausschließlich in einem temporären Verzeichnis. Aufruf: sh tools/test-build-image.sh
set -eu
SCRIPT=$(cd "$(dirname "$0")/.." && pwd)/deploy/build-image.sh
BASE=$(mktemp -d)
trap 'rm -rf "$BASE"' EXIT INT TERM
failures=0

fresh() {
    rm -rf "$BASE/ctx" && mkdir -p "$BASE/ctx/app/sub"
    printf 'VERSION=1.0.0-test\nCOMMIT=0\nCREATED=x\n' > "$BASE/ctx/RELEASE"
    echo php > "$BASE/ctx/app/example.php"
    echo x > "$BASE/ctx/app/sub/file.txt"
    (cd "$BASE/ctx" && find . -type f ! -path ./SHA256SUMS | sed 's#^\./##' | LC_ALL=C sort | while IFS= read -r f; do sha256sum "$f"; done > SHA256SUMS)
}
expect() { # expect <ok|fail> <Beschreibung>
    if CALIGHT_VERIFY_ONLY=1 sh "$SCRIPT" "$BASE/ctx" >/dev/null 2>&1; then result=ok; else result=fail; fi
    if [ "$result" = "$1" ]; then echo "OK   $2"; else echo "FAIL $2 (erwartet $1, erhalten $result)"; failures=$((failures + 1)); fi
}

fresh; expect ok "unveränderter Kontext"
fresh; echo y > "$BASE/ctx/app/example"; expect fail "Zusatzdatei app/example neben app/example.php"
fresh; echo y > "$BASE/ctx/app/sub/SHA256SUMS"; expect fail "zusätzliche SHA256SUMS im Unterverzeichnis"
fresh; ln -s example.php "$BASE/ctx/app/link.php"; expect fail "symbolischer Link auf Datei"
fresh; ln -s /etc "$BASE/ctx/app/etc"; expect fail "symbolischer Link auf Verzeichnis"
fresh; rm "$BASE/ctx/app/sub/file.txt"; expect fail "fehlende Datei"
fresh; echo z >> "$BASE/ctx/app/example.php"; expect fail "veränderte Datei"
fresh; tail -n 1 "$BASE/ctx/SHA256SUMS" >> "$BASE/ctx/SHA256SUMS"; expect fail "doppelter Eintrag"
fresh; echo "$(sha256sum "$BASE/ctx/RELEASE" | cut -c1-64)  ../RELEASE" >> "$BASE/ctx/SHA256SUMS"; expect fail "Pfad mit .."
fresh; echo "kaputt" >> "$BASE/ctx/SHA256SUMS"; expect fail "ungültige Zeile"
fresh; mkdir "$BASE/ctx/leer"; expect ok "leeres Verzeichnis ist zulässig"

if [ "$failures" -ne 0 ]; then echo "$failures Fehler"; exit 1; fi
echo "Kontextprüfung ohne Befund."
