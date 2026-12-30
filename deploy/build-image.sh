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
sha256sum --quiet -c SHA256SUMS || { echo "Abbruch: Build-Kontext unvollständig oder verändert (SHA256SUMS)." >&2; exit 1; }
EXTRA=$(find . -type f ! -name SHA256SUMS | sed 's#^\./##' | LC_ALL=C sort | while IFS= read -r file; do grep -qF "  $file" SHA256SUMS || echo "$file"; done)
[ -z "$EXTRA" ] || { echo "Abbruch: Dateien ohne Prüfsumme im Build-Kontext: $EXTRA" >&2; exit 1; }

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
