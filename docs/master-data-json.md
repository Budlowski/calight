# Stammdaten als JSON austauschen

Calight exportiert und importiert Stammdaten immer vollständig je Bereich:

- Artikelstamm (`cost-items`)
- Positionsstamm (`services`)
- Kategorien einschließlich Hierarchie (`categories`)
- Lieferanten (`suppliers`) – seit Phase 3.4.1.1 mit optionalen Feldern `street`, `houseNumber`, `postalCode`, `city`, `country` und `customerNumber` (eigene Kundennummer beim Lieferanten). Fehlen diese Felder in einer älteren Datei, bleiben vorhandene Werte beim Import erhalten.
- Schlepptexte (`trailing-texts`)

Jede Datei enthält `format`, `schemaVersion`, `scope`, `exportedAt` und die vollständige Liste `items`. Archivierte Datensätze sind enthalten. Kategorien werden als verschachtelter Baum über `children` ausgegeben. Berechnete Anzeigewerte werden nicht exportiert; sie werden nach dem Import erneut aus den Kosten- und Zuschlagswerten berechnet.

Beim Import werden Datensätze anhand ihrer internen ID zusammengeführt. Vorhandene Datensätze werden aktualisiert, neue Datensätze angelegt. Nicht in der Datei enthaltene Datensätze werden nicht gelöscht. Der Import eines Bereichs läuft in einer SQLite-Transaktion vollständig oder gar nicht.

Für eine Übertragung auf eine andere Calight-Installation gilt diese Reihenfolge:

1. Kategorien
2. Lieferanten
3. Artikelstamm
4. Schlepptexte
5. Positionsstamm

Damit sind alle Referenzen verfügbar, bevor abhängige Artikel und Stammpositionen importiert werden.

## Lieferanten seit Phase 4.1

**Seit Phase 4.5:** Der Bereich `suppliers` ist nur noch exportierbar. Ein Lieferantenimport wird mit HTTP 422 und einem Hinweis auf die Kontaktverwaltung abgelehnt; Lieferanten werden ausschließlich als Rolle eines Kontakts gepflegt. Artikel (`cost-items`) referenzieren Lieferanten weiterhin über `supplierId`; die Lieferanten müssen im Zielsystem bereits mit derselben ID existieren. Der folgende Absatz beschreibt das Importverhalten von 4.1 bis 4.4.

Format und Schlüssel bleiben unverändert. Beim Import wird je Lieferant der Organisationskontakt (Name, Anschrift in der vCard) und die Lieferantenrolle (Nummer, eigene Kundennummer, `contact` als Bestell-Empfängerzusatz `order_recipient`, Aktivstatus) angelegt bzw. über die stabile Lieferanten-ID aktualisiert; unbekannte vCard-Eigenschaften eines vorhandenen Kontakts bleiben erhalten.
