#!/bin/sh
# Calight – Release-Build, Stufe B (OMV): Image aus einem exportierten Build-Kontext bauen, ohne Git.
#
#   sh <Kontext>/deploy/build-image.sh [Kontext]     → calight:<Version> aus RELEASE (z. B. calight:1.0.0-rc.1)
#   sh deploy/build-image.sh --dev <Arbeitskopie>    → calight:dev aus der Entwicklungs-Arbeitskopie
#
# Release: prüft SHA256SUMS, übernimmt Version und Commit aus RELEASE (APP_VERSION, OCI-Labels) und bricht ab,
# wenn calight:<Version> bereits existiert – vorhandene Release-Images werden nie überschrieben.
# Kein Bezug aus Docker Hub für Calight-Images; Basisimages werden nur geladen, wenn sie lokal fehlen.
set -eu

# OMV hat bewusst kein Git: Version und Commit stammen aus RELEASE bzw. „working-tree“; buildx soll keine
# Git-Informationen suchen (sonst Warnung „git was not found“).
export BUILDX_GIT_INFO=0

# Exakter Abgleich des Build-Kontexts mit SHA256SUMS (im aktuellen Verzeichnis):
# - nur reguläre Dateien und Verzeichnisse; symbolische Links, Geräte, FIFOs usw. führen zum Abbruch;
# - SHA256SUMS hat ausschließlich Zeilen „<64 Hex>  <relativer Pfad>“ ohne absolute Pfade, „..“-Bestandteile,
#   Doppeleinträge oder Eintrag für sich selbst;
# - die Menge der Dateien im Kontext (außer ./SHA256SUMS) ist zeilengenau gleich der Menge in SHA256SUMS –
#   keine Teilzeichenkettenvergleiche; eine weitere SHA256SUMS in einem Unterverzeichnis ist eine Zusatzdatei;
# - danach Prüfsummen aller Dateien.
verify_context() {
    tmp=$(mktemp -d)
    trap 'rm -rf "$tmp"' EXIT INT TERM
    odd=$(find . ! -type f ! -type d -print | head -n 5)
    [ -z "$odd" ] || { echo "Abbruch: symbolische Links oder Sonderdateien im Build-Kontext: $odd" >&2; exit 1; }
    if find . -name '*
*' -print | grep -q .; then
        echo "Abbruch: Dateinamen mit Zeilenumbruch im Build-Kontext." >&2; exit 1
    fi
    if grep -Evq '^[0-9a-f]{64}  [^/].*$' SHA256SUMS; then
        echo "Abbruch: SHA256SUMS enthält ungültige Zeilen." >&2; exit 1
    fi
    sed 's/^[0-9a-f]\{64\}  //' SHA256SUMS > "$tmp/listed"
    if grep -Eq '(^|/)\.\.?(/|$)|^SHA256SUMS$' "$tmp/listed"; then
        echo "Abbruch: SHA256SUMS enthält unzulässige Pfade." >&2; exit 1
    fi
    LC_ALL=C sort "$tmp/listed" > "$tmp/listed.sorted"
    if [ -n "$(LC_ALL=C uniq -d "$tmp/listed.sorted")" ]; then
        echo "Abbruch: SHA256SUMS enthält doppelte Einträge." >&2; exit 1
    fi
    find . -type f ! -path ./SHA256SUMS -print | sed 's#^\./##' | LC_ALL=C sort > "$tmp/present"
    extra=$(LC_ALL=C comm -13 "$tmp/listed.sorted" "$tmp/present")
    missing=$(LC_ALL=C comm -23 "$tmp/listed.sorted" "$tmp/present")
    [ -z "$extra" ] || { echo "Abbruch: Dateien ohne Prüfsumme im Build-Kontext: $extra" >&2; exit 1; }
    [ -z "$missing" ] || { echo "Abbruch: Dateien aus SHA256SUMS fehlen: $missing" >&2; exit 1; }
    sha256sum --quiet --strict -c SHA256SUMS || { echo "Abbruch: Build-Kontext verändert (SHA256SUMS)." >&2; exit 1; }
    rm -rf "$tmp"
    trap - EXIT INT TERM
}

if [ "${1:-}" = "--dev" ]; then
    CONTEXT=${2:?Aufruf: sh deploy/build-image.sh --dev <Arbeitskopie>}
    [ -f "$CONTEXT/Dockerfile" ] || { echo "Abbruch: $CONTEXT/Dockerfile fehlt." >&2; exit 1; }
    docker build \
        --build-arg APP_VERSION=dev \
        --build-arg APP_REVISION=working-tree \
        --build-arg "APP_CREATED=$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
        -t calight:dev "$CONTEXT"
    echo "Gebaut: calight:dev aus $CONTEXT"
    exit 0
fi

CONTEXT=${1:-$(cd "$(dirname "$0")/.." && pwd)}
cd "$CONTEXT"
[ -f RELEASE ] && [ -f SHA256SUMS ] || { echo "Abbruch: $CONTEXT ist kein exportierter Build-Kontext (RELEASE/SHA256SUMS fehlen)." >&2; exit 1; }
verify_context
[ "${CALIGHT_VERIFY_ONLY:-0}" = 1 ] && { echo "Build-Kontext geprüft."; exit 0; }

VERSION=$(sed -n 's/^VERSION=//p' RELEASE)
COMMIT=$(sed -n 's/^COMMIT=//p' RELEASE)
CREATED=$(sed -n 's/^CREATED=//p' RELEASE)
case "$VERSION" in
    ''|dev|latest) echo "Abbruch: unzulässige Version '$VERSION' in RELEASE." >&2; exit 1 ;;
esac
if docker image inspect "calight:$VERSION" >/dev/null 2>&1; then
    echo "Abbruch: Image calight:$VERSION existiert bereits; Release-Images werden nicht überschrieben." >&2
    exit 1
fi

docker build \
    --build-arg "APP_VERSION=$VERSION" \
    --build-arg "APP_REVISION=$COMMIT" \
    --build-arg "APP_CREATED=$CREATED" \
    -t "calight:$VERSION" .
echo "Gebaut: calight:$VERSION ($COMMIT)"
echo "Prüfen: docker image inspect calight:$VERSION --format '{{json .Config.Labels}}'"
