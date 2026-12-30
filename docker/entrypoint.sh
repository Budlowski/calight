#!/bin/sh
# Calight – Containerstart (docs/production.md).
#
# 1. Pflicht-Bind-Mounts prüfen: Fehlt ein Mount (falscher Hostpfad, nicht eingehängtes Laufwerk), startet
#    der Container NICHT, statt still mit einer leeren Installation im Containerdateisystem zu laufen.
#    CALIGHT_REQUIRED_MOUNTS: durch Leerzeichen getrennte Containerpfade (in der Compose-Datei gesetzt).
# 2. Sitzungsverzeichnis im Datenvolume anlegen (www-data, 0700).
# 3. Apache starten. Die Datenbank wird hier nie angelegt oder migriert: Eine leere Installation zeigt die
#    Wartungsseite, bis „php bin/console migrate“ bewusst ausgeführt wurde.
set -eu

for path in ${CALIGHT_REQUIRED_MOUNTS:-}; do
    if ! mountpoint -q "$path"; then
        echo "calight: Pflicht-Mount fehlt: $path – Hostpfad in .env/Compose prüfen. Start abgebrochen." >&2
        exit 64
    fi
done

for path in ${CALIGHT_REQUIRED_FILES:-}; do
    if [ ! -r "$path" ]; then
        echo "calight: Pflichtdatei fehlt oder ist nicht lesbar: $path. Start abgebrochen." >&2
        exit 65
    fi
done

if [ ! -d /var/www/data/sessions ]; then
    mkdir -p /var/www/data/sessions
fi
chown www-data:www-data /var/www/data/sessions
chmod 0700 /var/www/data/sessions

if [ "$#" -eq 0 ]; then
    set -- apache2-foreground
fi
exec docker-php-entrypoint "$@"
