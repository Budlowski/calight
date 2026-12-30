#!/bin/sh
# Calight – Release-Build, Stufe A (Manjaro): Build-Kontext aus einem exakten Git-Stand exportieren.
#
#   sh deploy/export-release.sh <Tag|Commit> [Zielbasis]
#
#   Tag v1.0.0-rc.1 → Version 1.0.0-rc.1 · Tag v1.0.0 → 1.0.0 · Commit → git-<Kurz-SHA> (nur Proben)
#   Zielbasis: Standard /mnt/omv/DOCKER_DATA/calight-build (SMB = <DOCKER>/APPDATA/calight-build auf OMV)
#
# Exportiert per „git archive“ ausschließlich versionierte Dateien des genannten Stands, die für das Image
# nötig sind (Dockerfile, .dockerignore, docker/, app/ ohne Tests, deploy/build-image.sh). Laufzeitdaten,
# Sicherungen, Schlüssel und lokale Änderungen sind nie enthalten; die Arbeitskopie wird nicht verändert
# (kein checkout, kein Tag). Ergebnis: <Zielbasis>/<Version>/ mit RELEASE (Version, Commit, Zeitpunkt)
# und SHA256SUMS. Ein vorhandener Zielordner wird nie überschrieben.
set -eu

REF=${1:?Aufruf: sh deploy/export-release.sh <Tag|Commit> [Zielbasis]}
BASE=${2:-/mnt/omv/DOCKER_DATA/calight-build}
cd "$(dirname "$0")/.."

COMMIT=$(git rev-parse --verify --quiet "$REF^{commit}") || { echo "Abbruch: $REF ist kein Tag oder Commit." >&2; exit 1; }
if git show-ref --verify --quiet "refs/tags/$REF"; then
    case "$REF" in
        v[0-9]*) VERSION=${REF#v}
            # Nur stabile Versionen (1.0.0) und Release Candidates (1.0.0-rc.1), wie AppVersion sie unterscheidet.
            printf '%s' "$VERSION" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+(-rc\.[0-9]+)?$' \
                || { echo "Abbruch: Tag $REF ist keine Version der Form v1.0.0 oder v1.0.0-rc.1." >&2; exit 1; } ;;
        *) echo "Abbruch: Release-Tags heißen v<Version>, z. B. v1.0.0 oder v1.0.0-rc.1." >&2; exit 1 ;;
    esac
else
    VERSION="git-$(git rev-parse --short=12 "$COMMIT")"
fi
if ! printf '%s' "$VERSION" | grep -Eq '^[0-9A-Za-z][0-9A-Za-z._-]{0,127}$' || [ "$VERSION" = latest ] || [ "$VERSION" = dev ]; then
    echo "Abbruch: '$VERSION' ist kein zulässiger Image-Tag." >&2
    exit 1
fi

# Release-Tags brauchen einen Abschnitt im CHANGELOG des exportierten Stands (Versionsnummer nur im Tag gepflegt).
case "$VERSION" in
    git-*) ;;
    *)
        if ! git show "$COMMIT:CHANGELOG.md" 2>/dev/null | grep -Fq "## [$VERSION]"; then
            echo "Abbruch: CHANGELOG.md im Stand $REF enthält keinen Abschnitt „## [$VERSION]“." >&2
            exit 1
        fi
        ;;
esac

TARGET="$BASE/$VERSION"
if [ -e "$TARGET" ]; then
    echo "Abbruch: $TARGET existiert bereits; Exporte werden nicht überschrieben." >&2
    exit 1
fi
mkdir -p "$BASE"
WORK="$BASE/.export-$VERSION-$$"
trap 'rm -rf "$WORK"' EXIT INT TERM
mkdir "$WORK"

git archive --format=tar "$COMMIT" -- Dockerfile .dockerignore docker app deploy/build-image.sh ':(exclude)app/tests' \
    | tar -x -C "$WORK"
ODD=$(find "$WORK" ! -type f ! -type d -print | head -n 5)
[ -z "$ODD" ] || { echo "Abbruch: symbolische Links oder Sonderdateien im Export: $ODD" >&2; exit 1; }

CREATED=$(git show -s --format=%cI "$COMMIT")
case "$VERSION" in
    git-*) CHANNEL=build ;;
    *-rc.*) CHANNEL=release-candidate ;;
    *) CHANNEL=stable ;;
esac
printf 'VERSION=%s\nCHANNEL=%s\nCOMMIT=%s\nCREATED=%s\nREF=%s\n' "$VERSION" "$CHANNEL" "$COMMIT" "$CREATED" "$REF" > "$WORK/RELEASE"
(cd "$WORK" && find . -type f ! -path ./SHA256SUMS | LC_ALL=C sort | sed 's#^\./##' | while IFS= read -r file; do sha256sum "$file"; done > SHA256SUMS)

mv "$WORK" "$TARGET"
trap - EXIT INT TERM
echo "Exportiert: $VERSION ($COMMIT) → $TARGET"
echo "Auf OMV:    sh <DOCKER>/APPDATA/calight-build/$VERSION/deploy/build-image.sh"
