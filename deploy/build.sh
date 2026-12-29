#!/bin/sh
# Baut das Calight-Image aus einem sauberen, getaggten Git-Stand (siehe docs/production.md).
# Aufruf im Projektordner:  deploy/build.sh            → calight:<Tag ohne v>, z. B. calight:1.0.0
set -eu
cd "$(dirname "$0")/.."
if [ -n "$(git status --porcelain)" ]; then
    echo "Abbruch: Arbeitsbaum nicht sauber (git status)." >&2
    exit 1
fi
TAG=$(git describe --tags --exact-match 2>/dev/null) || { echo "Abbruch: aktueller Stand trägt keinen Versions-Tag (z. B. v1.0.0)." >&2; exit 1; }
VERSION=${TAG#v}
if docker image inspect "calight:$VERSION" >/dev/null 2>&1; then
    echo "Abbruch: Image calight:$VERSION existiert bereits; veröffentlichte Versionen werden nicht überschrieben." >&2
    exit 1
fi
docker build --pull=false --build-arg "APP_VERSION=$VERSION" \
    --label "org.opencontainers.image.version=$VERSION" \
    --label "org.opencontainers.image.revision=$(git rev-parse HEAD)" \
    -t "calight:$VERSION" .
echo "Gebaut: calight:$VERSION ($(git rev-parse --short HEAD))"
