# Phase 5.5 – Abrechnung nach Aufmaß und kaufmännische Behandlung von Mengenabweichungen

Stand: 21.12.2026 · Status: **Konzept zur Abstimmung**. Es gibt noch keine Implementierung und keine Migration.

Dieses Dokument ergänzt [`BILLING_CONCEPT.md`](BILLING_CONCEPT.md) und setzt dessen Abschnitte 8.5, 8.6, 22.5, 22.6 und 23.4 um.

Kennzeichnung im Text:
- **[Bestand]** ist geprüfter Code bzw. geprüfte Migration.
- **[Vorschlag]** ist eine Empfehlung dieses Konzepts.
- **[Abweichung]** ändert eine bisher dokumentierte Festlegung; die Begründung steht jeweils dabei.
- **[Entscheidung Dn]** ist offen; die Liste steht in Abschnitt 16.

---

## 1. Bestandsanalyse

### 1.1 Was bereits vorhanden ist

| Bereich | Bestand | Nutzbar für 5.5 |
|---|---|---|
| Positionsschlüssel | `OrderBasisPositions` bildet `source_type:source_id:node_id` aus der Auftragsgrundlage und den angenommenen Nachträgen; Positionen ohne verbindlichen EP fehlen. | Einziger Schlüssel für Vertragspositionen. Aufmaß, Abrechnungszeile und Freigabe verwenden ihn bereits. |
| Aufmaße | `measurements` / `measurement_items` (0024): Zuwachsmodell, Snapshot von EP, vereinbarter Menge und Art; Korrekturaufmaße (`correction_of_id`) mit negativen Mengen, Gesamtmenge ≥ 0; `overrun_confirmed` je Zeile; Leistungszeitraum (0070). | Grundlage der ausgeführten Menge. Jede Aufmaßzeile ist ein eindeutig adressierbarer **Aufmaßbeitrag**. |
| Leistungsstand | `OrderProgress`: innerhalb = min(M, V), offen = max(V − M, 0), Mehrmenge = max(M − V, 0); Nachlass anteilig je Quelle; Prognose = Vertrag + Mehrmengen + Bedarf/Alternative. Nichts wird gespeichert. | Wird um kaufmännische Entscheidungen erweitert, nicht ersetzt. |
| Abrechnungszeilen | `billing_lines.line_kind = 'position'` mit `target_*` (0067) gibt es im Schema und im CHECK. **Kein Dienst erzeugt sie bisher.** | Wird direkt verwendet. |
| Freigaben | `billing_releases.target_kind = 'position'` (0071) gibt es im Schema; der Dienst lässt ihn noch nicht zu. | Wird direkt verwendet. |
| Nachträgliche Zuordnung | `billing_allocations` (0069), nur für Rapportpositionen: `work_report_id` und `work_report_billing_item_id` sind `NOT NULL`. | Nicht direkt verwendbar (siehe 5.3). |
| Verbrauchsmuster | `WorkReportBillingState`: verfügbar = abrechenbar − reserviert − abgerechnet (netto nach Freigaben) − ausgebucht; Trigger mit Toleranz 0,0005. | Vorlage für `PositionBillingState`. |
| Ketten und Summen | `BillingChain` (Korrekturketten), `BillingCalculator` (σ-Erlös, Nachlässe, Differenzarten, `assignment()`), Probelauf (`dryRun`), `BEGIN IMMEDIATE`, `expectedRemaining`. | Unverändert weiterverwenden. |
| Ausbuchung | `write_off` mit Rapportzeilen (`effect = not_charged`) und/oder einem reinen Betrag gegen den Vertrag; Aufhebung einmalig. | Wird auf Positionen erweitert. |
| Abschluss | Operativ (`completed`) und kaufmännisch (`billing_closed_*`, 0065) getrennt; Wiedereröffnung nur durch Admins; Sperren für Aufmaße und Nachträge bei abgeschlossener Abrechnung. | Die Regeln werden um neue Prüfpunkte ergänzt (Abschnitt 10). |
| Rechte | `billing.read/write/close`, `commercial.read`, `measurements.read/write/complete`, `orders.read/write`; Monteure ohne `commercial.read`. | Es ist kein neues Recht nötig (Abschnitt 10). |

### 1.2 Kritische Befunde im Bestand

1. **Der „restliche Auftragswert“ ist erlösbasiert.** Er wird berechnet als aktueller Auftragswert − Erlös − Nachlässe − Ausbuchungen (24.3).
   - Sobald Mehrmengen abgerechnet werden, wird er negativ bzw. falsch. Praxisfall: 4.936,08 − 4.949,14 = −13,06 €, obwohl 454,20 € Vertragsleistung noch offen sind.
   - Ab 5.5 muss er **positionsbasiert** sein (Abschnitt 4.3). Die Erlösformel bleibt nur als Rückfall für Beträge ohne Leistungszuordnung bestehen. **[Abweichung von 24.3]**
2. **Die Ausbuchung „Betrag gegen den Vertrag“ vermischt Sachverhalte.** Ein reiner Betrag kann heute „entfallen“, „ausgeführt, aber nicht berechnet“ oder „Nachlass“ bedeuten. Im Bestand sind diese Fälle nicht unterscheidbar.
   - Vorschlag: Ab 5.5 bucht man positionsbezogen aus. Der reine Betrag bleibt für Bestandsfälle und Regie lesbar und nutzbar, wird in der Oberfläche aber nachrangig angeboten. **[Entscheidung D9]**
3. **Die Aufmaß-Nettosumme ist kein Abrechnungsbetrag.** `measurements.net_total` rundet den anteiligen Nachlass je Aufmaß (Risiko 16.4). Die Abrechnung verwendet daher **nie** `net_total`, sondern ausschließlich Mengen × EP und die kumulative Nachlassregel (Abschnitt 4.6).
4. **E3 „Erbracht = Maximum aus aufgemessener und vereinbarter Menge“** (8.5) widerspricht den Mindermengenentscheidungen. Liegt ein Aufmaß von 20 m vor, wären nach dieser Regel trotzdem 80 m „erbracht“.
   - Vorschlag: „Nach Vertrag abrechnen“ ist eine ausdrückliche Mengenerklärung **nur für Positionen ohne jedes Aufmaß** (typisch Pauschalen). Sobald ein Aufmaß existiert, gilt das Aufmaß. **[Abweichung von 8.5, Entscheidung D6]**
5. **22.5 sieht „Nachtrag erforderlich“ als Endzustand vor.** Damit ist offen, wie die bereits aufgemessene Menge in den Nachtrag gelangt, ohne erneut aufgemessen zu werden.
   - Vorschlag: eine ausdrückliche **Übertragung** der Mehrmenge auf eine Nachtragsposition (Abschnitt 4.4). **[Präzisierung]**
6. **22.6 Nr. 3 („`billing_allocations` mit eigener Positionsreferenz“) ist so nicht umsetzbar.** Die Rapportspalten sind `NOT NULL` und an etwa zehn Trigger gebunden; ein Neuaufbau der Tabelle wäre riskanter als eine Schwestertabelle. **[Abweichung, Entscheidung D12]**
7. **Die Prognose zählt heute jede Mehrmenge mit.** Das ist bei ungeklärten oder nicht berechneten Mehrmengen falsch.
   - Vorschlag: Die Prognose zählt nur anerkannte Mehrmengen. Ungeklärte Mehrmengen erscheinen getrennt als „möglich“. **[Abweichung von 22.2, Entscheidung D4]**
8. **Es gibt zwei Wege zu „ausgeführt, nicht berechnet“.** Gemeint sind die Mehrmengenentscheidung „nicht berechnen“ und die Ausbuchung.
   - Vorschlag: Es gibt nur einen Speicherort. Die Entscheidung „nicht berechnen“ erzeugt atomar eine positionsbezogene Ausbuchung, und die Kennzahl „nicht berechnet“ stammt nur aus `write_off`-Zeilen. So entsteht keine doppelte Wahrheit.

### 1.3 Unnötige Komplexität, die vermieden werden sollte

- Es werden **keine Zustände** gespeichert, weder für Aufmaße noch für Positionen. Alles wird abgeleitet, wie in 22.2 und 23.4 festgelegt.
- Es gibt **keinen** eigenen Beleg „kumulierte Rechnung“. Kumuliert ist eine Darstellung; der Verbrauch ist immer der Zuwachs (Abschnitt 4.8).
- Es gibt keine eigene Tabelle „Positionsstand“ und keine Spiegelwerte am Auftrag.
- Unter den acht vorgeschlagenen Aufmaß-Abrechnungsständen sind nur drei echte Zustände; der Rest sind Hinweise (Abschnitt 6.2).

---

## 2. Empfohlenes fachliches Gesamtmodell

Je Vertragsposition gibt es drei Ebenen, die nie ineinander umgerechnet werden:

```text
Ebene 1 – Vertrag            vereinbarte Menge (Grundlage + angenommene Nachträge), unverändert
Ebene 2 – Ausführung         Aufmaßbeiträge (inkl. Korrekturen), unverändert historisch
Ebene 3 – Kaufmännisch       Entscheidungen (Mehr-/Mindermenge), Verbrauch (Reservierung,
                             Abrechnung, Zuordnung, Freigabe, Ausbuchung)
```

Die **Abrechnungskapazität** einer Position ergibt sich aus Ebene 1 und 2 und den Entscheidungen. Sie ist in **Töpfe** gegliedert. Jeder Topf hat eine Menge und einen Preis.

| Topf | Kapazität | Preis |
|---|---|---|
| **Vertrag** | min(ausgeführt, vereinbart) | Vertrags-EP |
| **Mehrmenge, anerkannt** (je Entscheidung) | Menge der Entscheidung, gedeckelt durch die tatsächliche Mehrmenge | Vertrags-EP oder abweichender EP |
| **Ohne Aufmaß nach Vertrag** (E3) | vereinbart − Verbrauch, nur ohne Aufmaß | Vertrags-EP |

Ungeklärte Mehrmengen, Mehrmengen „über Nachtrag“ und entfallene Mengen haben **keinen** abrechenbaren Topf auf der Ursprungsposition.

Der **Verbrauch** belastet immer genau einen Topf und, für die Nachvollziehbarkeit, einen oder mehrere **Aufmaßbeiträge**. Die verbindliche Prüfung erfolgt je Position und Topf; die Aufmaßbeiträge sind eine zweite, schwächere Prüfebene (Abschnitt 5.4).

**Empfehlung zum Zuordnungsmodell (Anforderung 7):**

| Modell | Vorteile | Nachteile |
|---|---|---|
| Nur Vertragsposition | einfach; die Freigabelogik aus 5.3 passt direkt | Fälle D und F sind nicht nachvollziehbar; kein Abrechnungsstand je Aufmaß; „welches Aufmaß steckt in Rechnung X?“ nicht beantwortbar |
| Nur Aufmaßzeile | genaue Herkunft | Kumulierte Abrechnung und „nach Vertrag“ passen nicht; Korrekturaufmaße zerreißen die Bindung; die Freigaben aus 5.3 müssten umgebaut werden |
| **Kombiniert (empfohlen)** | Kapazität und Freigaben bleiben positionsbezogen (5.3 unverändert); die Herkunft wird zusätzlich als Anteil je Aufmaßbeitrag gespeichert und automatisch vorbelegt | eine zusätzliche Tabelle (Anteile) |

Die Anteile werden vom Dienst automatisch vorbelegt:
- Wer „Aufmaß 2“ wählt, erhält Anteile aus Aufmaß 2.
- Wer „alle verfügbaren“ wählt, erhält die ältesten offenen Beiträge zuerst.

Der Anwender muss sich also nie um Anteile kümmern.

---

## 3. Mengen und Beträge je Vertragsposition

Abkürzungen: V = vereinbart, A = ausgeführt (aufgemessen), E = Entscheidung, R = reserviert, B = abgerechnet (netto nach Freigaben), N = nicht berechnet.

| Größe | Definition | Speicherung |
|---|---|---|
| Ursprünglich vereinbart | Menge in der Auftragsgrundlage | gespeichert (unveränderlicher Stand) [Bestand] |
| Durch Nachträge ergänzt | Positionen angenommener Nachträge sind **eigene Positionen** mit eigenem Schlüssel; es gibt keine Mengenaddition auf die Ursprungsposition | gespeichert [Bestand] |
| Tatsächlich aufgemessen A | Σ abgeschlossene Aufmaßzeilen einschließlich Korrekturen, ≥ 0 | berechnet aus `measurement_items` |
| Innerhalb des Vertrags | min(A, V) | berechnet |
| Mehrmenge M | max(A − V, 0) | berechnet |
| Noch auszuführen | max(V − A, 0) − entfallen | berechnet |
| Entfallen / mit Mindermenge abgeschlossen | Menge der aktiven Mindermengenentscheidung | **Entscheidung gespeichert**, Wirkung berechnet |
| Kaufmännisch anerkannt | innerhalb + Σ anerkannte Mehrmengen (je Entscheidung, gedeckelt durch M) | Entscheidung gespeichert, Wirkung berechnet |
| Noch ungeklärt | M − Σ entschiedene Mehrmengen (alle Arten) | berechnet |
| Übertragen auf Nachtrag | Menge der Entscheidung „über Nachtrag“ | Entscheidung gespeichert |
| Reserviert R | Σ Positionszeilen vorbereiteter Abrechnungen | berechnet aus `billing_lines` |
| Abgerechnet B | Σ Positionszeilen gebuchter Basisbelege + Σ wirksame Positionszuordnungen − Σ Freigaben + Σ Wiederbelastungen | berechnet |
| Freigegeben | Σ `billing_releases` (position) netto | berechnet |
| Nicht berechnet N | Σ `write_off`-Positionszeilen (`effect = not_charged`) ohne aufgehobene | berechnet |
| **Verfügbar** | je Topf: Kapazität − R − B − N | berechnet, **einzige** Grundlage für Auswahl und Prüfung |
| Überabrechnung | max(R + B + N − Kapazität, 0) je Topf | berechnet → Handlungsbedarf |

Grundsatz: **Gespeichert werden nur Ereignisse** (Aufmaßzeilen, Entscheidungen, Belegzeilen, Zuordnungen, Freigaben). **Jede Menge oder Kennzahl wird berechnet.**

---

## 4. Berechnungsregeln und verbindliche Invarianten

### 4.1 Invarianten

| Nr. | Invariante | Durchsetzung |
|---|---|---|
| I1 | A ≥ 0 je Position | [Bestand] `assertNotBelowZero` |
| I2 | Jede ausgeführte Einheit gehört zu höchstens einem Topf; eine Mehrmenge wird nie zugleich anerkannt, übertragen oder nicht berechnet. | Σ Mehrmengenentscheidungen ≤ M zum Entscheidungszeitpunkt (Dienst); die Deckelung erfolgt in der Berechnung, falls M später sinkt. |
| I3 | R + B + N ≤ Kapazität je Topf beim **Erhöhen** des Verbrauchs (Vorbereiten, Nacherfassen mit Positionen, Zuordnen, Ausbuchen, Wiederbelasten) | Dienst unter `BEGIN IMMEDIATE` plus Trigger (Muster 0069/0071) |
| I4 | Sinkt die Kapazität nachträglich (Korrekturaufmaß, geänderte Entscheidung), wird nichts automatisch geändert. Die Differenz erscheint als **Überabrechnung**. | Berechnung plus Handlungsbedarf |
| I5 | Σ Aufmaßanteile einer Zeile = Zeilenmenge; Σ Anteile je Aufmaßbeitrag ≤ Nettomenge des Beitrags (mit seinen Korrekturen) | Dienst plus Trigger |
| I6 | Erlös entsteht nur aus Belegen (σ-Regel). Entscheidungen, Zuordnungen und Anteile erzeugen nie Erlös. | [Bestand] `BillingCalculator` |
| I7 | Historische Belege, Aufmaße und Entscheidungen sind unveränderlich. Änderungen sind neue Ereignisse (Ablösung, Korrektur, Freigabe). | Trigger |
| I8 | Eine Mehrmengenentscheidung gilt nur für die Menge, die sie nennt; spätere Mehrmengen sind wieder ungeklärt. | Mengenbezug der Entscheidung |
| I9 | Eine Freigabe macht höchstens so viel verfügbar, wie die Kapazität hergibt. Entfallene oder herauskorrigierte Mengen werden durch eine Rechnungskorrektur nie verfügbar. | Folgt aus „verfügbar = Kapazität − …“ |
| I10 | Monetäre Abschläge verbrauchen keine Mengen. | [Bestand] `progress_amount` |

### 4.2 Reihenfolge innerhalb einer Position

- Verbrauch ohne ausdrückliche Topfwahl belastet zuerst den Topf **Vertrag**, dann die anerkannten Mehrmengen nach Entscheidungsdatum.
- Mehrmengen zum **abweichenden** Preis werden nie stillschweigend gefüllt. Sie erscheinen als eigene Auswahlzeile.

### 4.3 Kennzahlen auf Auftragsebene (neu bzw. geändert)

| Kennzahl | Formel |
|---|---|
| Ursprünglicher Auftragswert / Nachträge / Aktueller Auftragswert | unverändert [Bestand] |
| Entfallene Leistungen | Σ entfallene Mengen × EP (mit anteiligem Nachlass der Quelle) |
| **Bereinigter Auftragswert** | aktueller Auftragswert − entfallene Leistungen (Anzeigewert; der Vertrag selbst bleibt unverändert) |
| Aufgemessen | unverändert [Bestand] |
| Anerkannte Mehrmengen | Σ Töpfe „Mehrmenge, anerkannt“ zum jeweiligen Preis |
| Ungeklärte Mehrmengen | Σ ungeklärt × EP |
| **Jetzt abrechenbar** | Σ verfügbar × Preis über alle Töpfe (+ verfügbare Rapportleistungen, getrennt ausgewiesen) |
| Reserviert / Abgerechnet / Nachlässe / Ausbuchungen | wie bisher; abgerechnet zusätzlich aufgeteilt in „Vertrag“ und „Mehrmengen“ |
| **Restlicher Auftragswert** **[Abweichung von 24.3]** | bereinigter Auftragswert − Wert des abgerechneten und nicht berechneten Vertragstopfs − Nachlässe − nicht zugeordnete Rechnungsbeträge, mindestens 0. Der Wert ist nur „exakt“, wenn alle Rechnungen zugeordnet sind; sonst wird er als „bekannte Teilsumme“ gekennzeichnet (8.3). |
| **Prognostizierter Auftragswert** **[Abweichung von 22.2]** | bereinigter Auftragswert + anerkannte Mehrmengen + ausgeführte Bedarfs-/Alternativpositionen; dazu „zuzüglich möglicher ungeklärter Mehrmengen X €“ [D4] |
| Leistungsfortschritt | unverändert (innerhalb / Vertragswert), zusätzlich „bereinigt“ = innerhalb / bereinigter Auftragswert (22.5) |

### 4.4 Mehrmenge über Nachtrag

1. Die Entscheidung „über Nachtrag“ nennt eine Menge, zum Beispiel 18 Stk. Damit wird diese Menge auf der Ursprungsposition als „Übertrag ausstehend“ geführt; sie ist dort nicht abrechenbar und nicht mehr ungeklärt.
2. Aus dem Dialog heraus kann ein **Nachtragsentwurf mit vorbelegter Position** angelegt werden (Text, Einheit, Menge, Vorschlagspreis = EP). Der Angebotseditor wird nicht verändert; Calight übergibt nur Startdaten über den bestehenden Anlageweg.
   - Ob der bestehende Nachtragsweg eine Vorbelegung ohne Änderung des Editors zulässt, ist vor 5.5.1 zu prüfen. Alternative: Der Nachtrag wird manuell erstellt und die Position anschließend verknüpft.
3. Nach Annahme des Nachtrags verknüpft der Anwender die Entscheidung mit der Nachtragsposition (Schlüssel `addendum:…`). Ab dann gilt:
   - Die Nachtragsposition hat **ausgeführt = übertragene Menge + eigene Aufmaße**.
   - Die Ursprungsposition hat **Mehrmenge = A − V − übertragen**.
4. Die Restmengenübernahme im Aufmaß berücksichtigt den Übertrag. Die Nachtragsposition gilt also als ausgeführt, und eine doppelte Erfassung wird mit einem Hinweis verhindert.
5. Die Prognose zählt die Menge genau einmal, nämlich über den Nachtragswert.

### 4.5 Mindermenge und Entfall

- Mögliche Entscheidungen je Position: *noch auszuführen* (Standard, kein Eintrag nötig) · *mit Mindermenge abgeschlossen* · *Rest entfällt* · *in Klärung*.
- „Position entfällt vollständig“ ist „Rest entfällt“ bei A = 0 und braucht keine eigene Art. [D5]
- Wirkung von *mit Mindermenge abgeschlossen* und *Rest entfällt*:
  - Die betroffene Menge (V − A zum Entscheidungszeitpunkt) zählt nicht mehr als offen.
  - Sie senkt den **bereinigten**, nicht den ursprünglichen Auftragswert.
  - Die Position gilt beim Abschluss als erledigt.
- **Wiederaufnahme:** Eine neue Entscheidung „noch auszuführen“ löst die vorherige ab. Wird eine Position nach Entfall trotzdem aufgemessen, verlangt der Aufmaßabschluss eine Bestätigung („Position war als entfallen entschieden“). Die Entscheidung bleibt bestehen; in diesem Fall erscheint ein Handlungsbedarf.
- **Abgrenzung:**
  - *entfallen* = nicht ausgeführt;
  - *nicht berechnet* = ausgeführt, ohne Erlös (Ausbuchung);
  - *Nachlass* = ausgeführt und berechnet, Erlös gemindert (Korrektur oder Differenzart).

### 4.6 Rundung

- **Zeilenbetrag = Menge × EP, HalfUp auf Cent**, genau wie im Aufmaß und wie es jede Buchhaltungssoftware je Zeile rechnet.
- Bei EP mit zwei Nachkommastellen und Mengen mit höchstens zwei Nachkommastellen bleibt ein Restfehler möglich. Er entsteht, wenn Teilmengen Bruchteile von Cent erzeugen (Beispiel: 0,125 m × 3,29 €).
- Vorschlag: **Kumulative Zeilenrundung je Position und Topf.** Betrag dieser Zeile = rund(bisher + jetzt × EP) − rund(bisher × EP). Der angezeigte EP bleibt unverändert; ist der Betrag dadurch um 1 Cent vom Produkt verschieden, wird das ausgewiesen.
- Alternative: Zeilenrundung ohne Ausgleich; Centdifferenzen werden über die Differenzart „Rundungsdifferenz“ (≤ 0,05 €) erledigt. [D10]
- **Nachlass/Aufschlag der Quelle** wird kumulativ berechnet (8.5, bereits festgelegt): Nachlass dieser Abrechnung = anteiliger Nachlass auf (bisher + jetzt) abgerechnete Normalpositionen der Quelle − bisher gewährter Nachlass. Er erscheint als eigene Zeile je Quelle (`amount_correction` mit Bezug auf die Quelle, siehe 5.2).
- Die Summe aller Teilabrechnungen ist damit bei gleichem Umfang centgleich mit einer Gesamtabrechnung. Abweichungen zu `measurements.net_total` werden erklärt, nicht ausgeglichen (16.4).

### 4.7 Bedarfs-, Alternativ- und Pauschalpositionen

- **Bedarf:** abrechenbar nach Aufmaß zum EP, ohne Mehrmengenentscheidung, ohne Nachlass (wie im Angebot).
- **Alternative:** abrechenbar nur, wenn ausgeführt. Ob eine aufgemessene Alternative ohne Bestätigung abrechenbar ist, ist offen. [D7]
- **Pauschale (psch):** normale Menge; „nach Vertrag“ (E3) nur ohne Aufmaß.
- **Negative Positionen** (z. B. Gutschriftpositionen im Angebot): abrechenbar mit Vorzeichen; eine Abrechnung darf in Summe nicht negativ werden (Bestandsregel).

### 4.8 Abschlags-, Teil-, kumulierte und Schlussrechnung

| Art | Verbraucht Mengen | Bemerkung |
|---|---|---|
| Abschlag (`progress`) | nein | Betrag; wird erst durch `progress_deduction` verrechnet [Bestand] |
| Teilrechnung (`partial`/`invoice`) | ja, Zuwachs | Standard in 5.5 |
| Kumulierte Rechnung | ja, **nur Zuwachs** | Darstellung „Gesamtstand − bisher berechnet“; Verbrauch = Gesamtstand − bereits verbraucht |
| Schlussrechnung (`final`) | ja, Rest | **5.6**; das Datenmodell aus 5.5 reicht aus (Töpfe, Verbrauch, offene Abschläge) |

**Extern erstellte kumulierte Rechnung:**
- Erfasst wird der **tatsächlich geforderte** Betrag (Gesamtstand − frühere Rechnungen). Dieser bestimmt den Erlös.
- Zugeordnet werden nur Mengen, die noch nicht verbraucht sind. Im Zuordnungsdialog gibt es dafür die Schaltfläche „Gesamtstand übernehmen“: Sie schlägt Gesamtstand − bereits verbraucht vor.
- Optional kann der ausgewiesene Gesamtbetrag als Information gespeichert werden. [D11]
- Abziehen erfolgt nur dort; Calight bucht nie zweimal.

---

## 5. Datenmodell (eine additive Migration je Teilphase)

### 5.1 Neue Tabelle `order_quantity_decisions` (5.5.1)

| Spalte | Inhalt |
|---|---|
| `id`, `order_id` | |
| `target_source_type`, `target_source_id`, `target_node_id` | Positionsschlüssel |
| `kind` | `overrun` · `shortfall` |
| `decision` | overrun: `contract_price` · `deviating_price` · `addendum` · `not_charged` · `pending`; shortfall: `execute` · `reduced_complete` · `omitted` · `pending` |
| `quantity` | Pflicht und > 0 bei Mehrmenge; bei Mindermenge die betroffene Restmenge (Snapshot) |
| `unit_price` | nur bei `deviating_price` (Snapshot, ≥ 0) |
| `addendum_source_id`, `addendum_node_id` | bei `addendum` nach Verknüpfung (zunächst leer) |
| `write_off_billing_id` | bei `not_charged`: die atomar erzeugte Ausbuchung |
| `agreement_reference` | optional: Vereinbarung mit dem Kunden (Text, z. B. „Mail 12.12.“) |
| `reason` | Pflicht außer bei `contract_price` und `execute` |
| `supersedes_id` | abgelöste Entscheidung (UNIQUE) |
| `user_id`, `created_at` | |

- Die Tabelle ist nur erweiterbar. Trigger sperren `UPDATE` und `DELETE` (Ausnahme: `system_purge_guard`) und bei abgeschlossener Abrechnung auch `INSERT`.
- Eine Ablösung ist nur zulässig, soweit die abgelöste Menge noch nicht verbraucht ist (siehe 9.3).
- „Aktiv“ heißt: nicht abgelöst.

### 5.2 Erweiterung `billing_lines` (5.5.2)

- Neue Spalte `quantity_decision_id` (nullable): Bei gesetzter ID belastet die Zeile den Mehrmengentopf dieser Entscheidung, sonst den Topf „Vertrag“.
- Neue Spalte `pricing_basis` (nullable): `measured` · `contract` (E3 „ohne Aufmaß“).
- Für die Nachlasszeile je Quelle wird `amount_correction` mit `target_source_type` und `target_source_id` verwendet (Knoten leer). Ein CHECK prüft das; nötig ist dafür nur ein zusätzlicher Trigger, keine CHECK-Änderung.

### 5.3 Neue Tabelle `billing_position_allocations` (5.5.4) [D12]

Sie ist eine Schwestertabelle zu `billing_allocations`, mit Positionsschlüssel, `quantity_decision_id`, `direction` (`allocate` · `reverse`), Menge, EP, Betrag, Begründung, Benutzer und Zeitpunkt. Trigger und Sperre bei abgeschlossenem Auftrag gelten wie in 0069/0072.

Die Alternative wäre ein Neuaufbau von `billing_allocations` mit nullable Rapportspalten. Sie hätte ein höheres Risiko: Trigger von 0069, 0071 und 0072 sowie Bestandsdaten wären betroffen.

### 5.4 Neue Tabelle `billing_measurement_shares` (5.5.2)

| Spalte | Inhalt |
|---|---|
| `id` | |
| genau eines von `billing_line_id`, `position_allocation_id`, `release_id` | Verbrauch, Zuordnung oder Freigabe |
| `measurement_item_id` | Aufmaßbeitrag |
| `quantity` | > 0; das Vorzeichen ergibt sich aus der Art des Elternteils |

- Ein **Beitrag** ist eine Aufmaßzeile eines abgeschlossenen Aufmaßes. Korrekturaufmaße werden mit ihrem Ursprung (`correction_of_id`, rekursiv bis zur Wurzel) und gleichem Positionsschlüssel verrechnet. Die Nettomenge eines Beitrags ist die Ursprungsmenge zuzüglich aller Korrekturen.
- Aufmaßstände und Rechnungsherkunft werden ausschließlich hieraus abgeleitet.

### 5.5 Erweiterung `billing_releases`

Der Dienst lässt `target_kind = 'position'` zu. Zusätzlich wird die Spalte `quantity_decision_id` (nullable) aufgenommen, damit eine Freigabe denselben Topf trifft. Freigegebene Anteile werden in `billing_measurement_shares` mit `release_id` eingetragen; vorbelegt sind die jüngsten Anteile.

### 5.6 Keine Änderung

`measurements`, `measurement_items`, `orders` und `billings` bleiben unverändert. Es gibt keinen gespeicherten Status. Der Angebotseditor und die Angebotsdaten bleiben ebenfalls unverändert.

---

## 6. Wiederverwendung und Statusmodell

### 6.1 Klassen

| Klasse | Änderung |
|---|---|
| `OrderBasisPositions` | keine |
| `OrderProgress` | optionaler zweiter Eingang „Entscheidungen“; neue Felder je Position (anerkannt, ungeklärt, übertragen, entfallen) und Summen (bereinigt, Prognose). Die bisherigen Felder bleiben, damit Aufmaß-PDFs und Archive unverändert bleiben. |
| **neu** `Domain\Billing\PositionBillingState` | reine Berechnung: Töpfe, Verbrauch, verfügbar, Überabrechnung je Position und Aufmaßbeitrag; Gegenstück zu `WorkReportBillingState` |
| `BillingCalculator` | verwendet `PositionBillingState` für die neuen Kennzahlen (4.3); σ- und Kettenlogik unverändert |
| `BillingService` | Auswahl („Leistungen abrechnen“), Positionszeilen, Zuordnung, Freigabe für Positionen, Entscheidungen; Probelauf und Konfliktprüfung wie bisher |
| `MeasurementService` | Abschlussprüfung gegen Verbrauch (9.1); Abrechnungsstand je Aufmaß (nur mit `billing.read`) |
| `BillingRepository` | Verbrauchsabfragen je Position |

### 6.2 Abrechnungsstand je Aufmaß (abgeleitet, operativer Status unverändert)

Echte Zustände (je Aufmaß, über alle Beiträge):

| Zustand | Bedingung |
|---|---|
| Nicht abgerechnet | kein Anteil gebucht |
| Teilweise abgerechnet | gebucht > 0 und < abrechenbarer Nettomenge |
| Abgerechnet | alle abrechenbaren Mengen gebucht oder ausgebucht |

Hinweise (zusätzlich, mehrere möglich):
- „vorbereitet: X €“;
- „ungeklärte Mehrmenge“;
- „nicht berechnet: X €“;
- „Überabrechnung“;
- „übertragen auf Nachtrag“.

Ein Aufmaß, dessen Leistungen nur ausgebucht sind, steht auf „Abgerechnet“ mit dem Hinweis „nicht berechnet“. Ein Aufmaß, dessen Mengen nur ungeklärt sind, steht auf „Nicht abgerechnet“ mit dem Hinweis „Klärung erforderlich“. Ein Korrekturaufmaß hat keinen eigenen Stand; es erscheint beim Ursprung.

Die **Positionszustände** im Leistungsverzeichnis werden ebenso abgeleitet: Kennzeichen zum Ausführungsstand (bestehend) plus „abgerechnet“, „teilweise abgerechnet“, „verfügbar“, „Klärung“.

### 6.3 Übergänge (kurz)

```text
Entscheidung:  (keine) → aktiv → abgelöst (neue Entscheidung)    nur unverbrauchter Teil
Abrechnung:    Entwurf → vorbereitet (reserviert) → gebucht (belastet)
               Entwurf/vorbereitet → verworfen (gibt frei)       [Bestand]
Beleg gebucht: → Korrektur (Geld; Mengen nur bei ausdrücklicher Freigabe)
               → Storno (+ Ersatz: Zuordnungen und Anteile gehen über)
Ausbuchung:    gebucht → aufgehoben (einmalig, nur bei offener Abrechnung) [Bestand]
```

---

## 7. Benutzerabläufe und Oberfläche

### 7.1 Einstiegspunkte

Alle Einstiege führen in **einen** Dialog „Leistungen abrechnen“ mit vorbelegtem Umfang:

| Einstieg | Vorbelegung |
|---|---|
| Auftrag › Abrechnung | alle verfügbaren Leistungen |
| Auftrag › Leistungen (Leistungsverzeichnis) | markierte Positionen bzw. Titel |
| abgeschlossenes Aufmaß | dieses Aufmaß |
| Aufmaßübersicht (global) | dieses Aufmaß bzw. Mehrfachauswahl desselben Auftrags |
| Abrechnungen (global) | Auftrag wählen, dann alle verfügbaren |
| bestehender Entwurf | „Leistungen hinzufügen“ |

### 7.2 Dialog „Leistungen abrechnen“

1. **Umfang** (Segmente): Alle verfügbaren · Aufmaße wählen · Bis Aufmaß · Bis Stichtag.
   - Der Stichtag bezieht sich auf das Aufmaßdatum, wie beim Gesamtaufmaß. [D8]
   - Zusätzlich lassen sich Rapportleistungen einbeziehen (bestehende Auswahl aus 5.4, als zweiter Abschnitt).
2. **Tabelle** im Stil des Leistungsverzeichnisses: Titel einklappbar, Suche, Filter „nur verfügbar“.
   - Spalten: Pos. · Kurztext · Einheit · vereinbart · ausgeführt · abgerechnet · reserviert · **verfügbar** · **Auswahl** (Eingabe, vorbelegt mit verfügbar im gewählten Umfang) · EP · Netto.
   - Mehrmengen erscheinen als eingerückte Unterzeile je Topf (z. B. „+18 Stk Mehrmenge · zum Vertragspreis“).
   - Ungeklärte Mehrmengen erscheinen ausgegraut mit der Aktion „Entscheiden“. Die Entscheidung erfolgt im Dialog; danach wird die Tabelle neu geladen.
3. **Fußzeile, fixiert:** Summe Auswahl, anteiliger Nachlass je Quelle, Summe netto, Leistungszeitraum (aus den Aufmaßen, 22.6 Nr. 6).
4. **Aktionen:** „Entwurf anlegen“ bzw. „Zum Entwurf hinzufügen“. Es wird erst beim Bestätigen etwas angelegt, so entsteht kein leerer Entwurf. Der Entwurf öffnet sich im bestehenden Abrechnungseditor.

Bei großen Leistungsverzeichnissen sind Titel standardmäßig eingeklappt, sobald es mehr als 30 Positionen gibt. Der Titelkopf zeigt „verfügbar X €“ und hat ein Kontrollkästchen „ganzen Titel übernehmen“.

### 7.3 Abrechnungseditor: Bearbeitbarkeit übernommener Positionen

| Feld | Regel |
|---|---|
| Beschreibung | bearbeitbar; der Originaltext bleibt am Positionsschlüssel nachvollziehbar |
| Menge | bearbeitbar bis „verfügbar“ (beim Speichern geprüft, beim Vorbereiten verbindlich) |
| Einheit | nicht bearbeitbar |
| EP | nicht bearbeitbar; ein abweichender Preis entsteht nur über eine Mehrmengenentscheidung bzw. einen Nachtrag |
| Aufteilen | erlaubt (mehrere Zeilen mit gleichem Ziel) |
| Zusammenfassen | **nicht** als Datenoperation; eine gruppierte Darstellung je Titel folgt in 5.7 (PDF) |
| Freitext und manuelle Zeilen | wie bisher (`manual`, `flat`); als „ohne Leistungsbezug“ gekennzeichnet |

### 7.4 Mehrmengen- und Mindermengendialog (Leistungsverzeichnis, je Position)

Der Dialog zeigt V, A, die Mehrmenge, bisherige Entscheidungen mit Verbrauch und die ungeklärte Restmenge.

Eingaben:
- Menge (vorbelegt: ungeklärt; Teilmengen möglich);
- Entscheidung als Optionsliste;
- Preis (nur bei abweichendem Preis);
- Vereinbarung (optional);
- Begründung.

Die Vorschau zeigt die Wirkung auf „jetzt abrechenbar“ und die Prognose. Eine Sammelaktion „Alle ungeklärten Mehrmengen zum Vertragspreis anerkennen“ deckt den Standardfall mit einem Klick und einer gemeinsamen Begründung ab.

### 7.5 Auftrag

- Die Übersicht bleibt bei höchstens fünf Kennzahlen. Für Angebotsaufträge sind das: Auftragswert · Leistungsfortschritt · **Jetzt abrechenbar** · Bereits abgerechnet · Prognose.
  - „Aufgemessen“ wandert in den Bereich „Leistungsstand“. [D13]
- Handlungsbedarf, neu:
  - „X € ausgeführte Leistungen abrechenbar“ (führt in den Dialog);
  - „Mehrmengen ungeklärt (n Positionen)“;
  - „Überabrechnung nach Korrekturaufmaß“;
  - „Nachtrag für übertragene Mehrmenge fehlt“;
  - „Restleistungen ohne Entscheidung bei operativ abgeschlossenem Auftrag“.
- Leistungsverzeichnis (mit `billing.read`): Spalten „abgerechnet“ und „verfügbar“ sowie die Filter „abrechenbar“, „Klärung“ und „Überabrechnung“.
- Aufmaßlisten (global und im Auftrag) sowie die Aufmaßdetailseite: Abrechnungsstand plus Hinweise. Die Detailseite zeigt außerdem den Abschnitt „Abrechnungen“ (Beleg, Menge, Betrag, Status) mit Links.
- Abrechnungsdetail: Die Leistungsnachweise (5.3.1) werden um Aufmaßblöcke ergänzt. Jedes Aufmaß erscheint einmal, mit Positionen, Mengen und Anteilen.

---

## 8. Sonderfälle und Korrekturen

### 8.1 Korrekturaufmaß nach Abrechnung

Beim Abschluss des Korrekturaufmaßes berechnet der Dienst die Kapazität neu:
- **Reservierte** Mengen über der neuen Kapazität **blockieren** den Abschluss mit dem Hinweis „Vorbereitete Abrechnung ABR… zuerst verwerfen oder anpassen“.
- **Gebuchte** Mengen über der neuen Kapazität verlangen eine **Bestätigung** (8.5 [Bestand]).

Danach geschieht Folgendes:
- Es erscheint der Handlungsbedarf „Überabrechnung“.
- Die Aktion „Rechnungskorrektur“ ist vorbelegt: Mengenfehler, Teilfreigabe in Höhe der Überabrechnung, Betrag = Menge × EP.
- Calight korrigiert nichts automatisch.
- Wegen I9 kann die Freigabe keine nicht ausgeführte Menge verfügbar machen.

Eine spätere **positive Gegenkorrektur** erhöht die Kapazität wieder: Die Überabrechnung verschwindet, oder es entsteht neue Verfügbarkeit.

Bei **bereits entschiedenen Mehrmengen** sinkt die wirksame Entscheidungsmenge automatisch (Deckelung). Das wird im Positionsdialog sichtbar gemacht („entschieden 50, wirksam 40“).

### 8.2 Rechnungskorrektur und Mengenfreigabe

- Freigaben für Positionen funktionieren wie bei Rapporten. Sie treffen denselben Topf und dieselben Anteile; vorbelegt sind die jüngsten.
- Das Storno einer freigebenden Korrektur belastet erneut, nur bei freier Kapazität (25.4).
- „Stornieren und ersetzen“ überträgt Positionszeilen bzw. -zuordnungen **und** die Anteile atomar auf die Ersatzrechnung.

### 8.3 Konkurrenz und veraltete Vorschau

- Entwürfe reservieren nichts. Beim Öffnen und Speichern wird die aktuelle Verfügbarkeit gezeigt; Überschreitungen sind markiert.
- Beim Vorbereiten wird unter `BEGIN IMMEDIATE` geprüft, plus Trigger. Wer zu spät kommt, erhält je Position eine Meldung („verfügbar inzwischen 20 m statt 50 m“) und die Aktion „auf verfügbare Menge kürzen“.
- Vorschauen tragen einen Prüfwert (Verbrauchsstand) und werden bei Abweichung mit HTTP 409 abgewiesen, wie `expectedRemaining`.

### 8.4 Nachträgliche Zuordnung (5.5.4)

- Der Dialog „Leistungen zuordnen“ am erfassten Beleg enthält Rapportleistungen (Bestand) **und** Positionen bzw. Aufmaße. Die Auswahl erfolgt wie in 7.2.
- Die Zuordnung erzeugt keinen Erlös und ist auch bei kaufmännisch abgeschlossenem Auftrag zulässig (Bestand 5.4). Aufheben ist dann gesperrt (5.3.1).
- Ist der zugeordnete Wert höher als der Rechnungsbetrag, wird die Differenz über die bestehenden **Differenzarten** (25.3) eingeordnet: Nachlass, Teilabrechnung, Rundung usw. [D14]
- Ist er geringer, bleibt die Rechnung „teilweise zugeordnet“.

### 8.5 Gemeinsame Abrechnung verschiedener Quellen

Ein Beleg kann folgende Zeilen enthalten:
- Positionszeilen (Grundlage und Nachträge, gekennzeichnet);
- Mehrmengenzeilen;
- Rapportzeilen (5.4);
- manuelle Zeilen bzw. Pauschalen (z. B. Anfahrt).

Rapporte mit Einordnung „vertraglich enthalten“ (`billing_mode = included`) bleiben unsichtbar [Bestand]. Zusätzlich erscheint ein **Hinweis** bei Rapportleistungen in einem Angebotsauftrag mit `effort`, die zeitlich mit Aufmaßen derselben Position zusammenfallen. Eine automatische Erkennung von Doppelleistungen ist nicht verlässlich und wird nicht versucht.

### 8.6 Bestandsaufträge mit nicht zugeordneten Rechnungen

Hat ein Auftrag Rechnungsbeträge ohne Leistungszuordnung, sind die verfügbaren Positionsmengen womöglich zu hoch. Vorschlag: Der Dialog „Leistungen abrechnen“ zeigt dann einen deutlichen Hinweis mit der Aktion „Rechnungen zuordnen“, und das Vorbereiten verlangt eine Bestätigung. Das entspricht der bestehenden Sperre „Abrechnungsstand prüfen“ bei Rapporten. [D15]

---

## 9. Abschlussregeln und weitere Grenzen

### 9.1 Operativer und kaufmännischer Abschluss

| Situation | Operativer Abschluss | Kaufmännischer Abschluss |
|---|---|---|
| Vorbereitete Abrechnung (Reservierung) | Hinweis | **verhindert** [Bestand E6] |
| Abrechenbare, nicht abgerechnete Leistungen | – | Bestätigung + Begründung [Bestand E6] |
| Ungeklärte Mehrmengen | Hinweis | Bestätigung + Begründung |
| Übertragene Mehrmenge ohne angenommenen Nachtrag | Hinweis | Bestätigung + Begründung |
| Offene Restleistungen ohne Mindermengenentscheidung | Bestätigung („noch auszuführen: X“) | Bestätigung + Begründung |
| Überabrechnung | Hinweis | Bestätigung + Begründung |
| Nicht berechnete / entfallene Leistungen | – | Hinweis |
| Nicht zugeordnete Rechnungsbeträge | – | Hinweis |

Es gibt keinen automatischen Statuswechsel. Die Wiedereröffnung bleibt unverändert (Admin, Begründung).

### 9.2 Deaktiviertes Abrechnungsmodul

- Aufmaße funktionieren weiter. Mehrmengenentscheidungen sind kaufmännisch und daher **gesperrt** (lesbar).
- Der Abrechnungsstand je Aufmaß und die Abrechnungsspalten sind ausgeblendet.
- Bestehende Belege bleiben lesbar [Bestand].

### 9.3 Spätere Änderung einer Entscheidung

- Eine Ablösung ist zulässig für den Teil, der noch nicht reserviert, abgerechnet oder ausgebucht ist.
- Für abgerechnete Mehrmengen ist zuerst eine Rechnungskorrektur mit Freigabe nötig, für ausgebuchte das Aufheben der Ausbuchung.
- Der Dialog zeigt „davon bereits verbraucht X (nicht änderbar)“.

---

## 10. Berechtigungen

| Aktion | Recht | Monteur |
|---|---|---|
| Aufmaß erfassen und abschließen, Mehrmenge **ausführungsseitig** bestätigen | `measurements.write/complete` [Bestand] | ja (wie bisher) |
| Mehr- und Mindermengenentscheidung | `billing.write` | nein |
| Entscheidungen, Abrechnungsstand und Preise sehen | `billing.read` bzw. `commercial.read` | nein (Mengen ja, keine Werte, kein Abrechnungsstand) |
| Leistungen abrechnen, zuordnen, ausbuchen | `billing.write` [Bestand] | nein |
| Kaufmännischer Abschluss | `billing.close` [Bestand] | nein |

Ein neues Recht ist nicht nötig. Alle neuen Routen erhalten Einträge in `AuthorizationPolicy` (der Routentest erzwingt das). Antworten für Nutzer ohne `commercial.read` werden serverseitig gefiltert, nicht in der Oberfläche.

---

## 11. Auswirkungen auf Bestandsdaten

- Bestehende `overrun_confirmed`-Mehrmengen gelten **ungeklärt**. Es werden keine Entscheidungen automatisch angelegt.
  - Folge: Im Praxisfall sinkt „jetzt abrechenbar“ auf 4.481,88 €, bis entschieden wird. Die Prognose zeigt 4.936,08 € + „möglich 467,26 €“ (bei D4 = Empfehlung).
- Bestehende Rechnungen ohne Positionszuordnung bleiben unverändert (8.6).
- Bestehende Ausbuchungen „Betrag gegen den Vertrag“ wirken weiter wie bisher (Restwert).
- Archivierte Aufmaß- und Belegdokumente bleiben unverändert. `OrderProgress` behält alle bisherigen Felder.
- Migrationen sind nur additiv: zwei neue Tabellen, eine Schwestertabelle, nullable Spalten und Trigger. Daten werden nicht umgeschrieben.

---

## 12. Praxisfall AU202612001

Ausgangslage [Bestand, geprüft gegen die Zahlen aus 22/23]:

| Position | V | A | EP | innerhalb | Mehr | offen |
|---|---:|---:|---:|---:|---:|---:|
| 1.03 Unterputzdosen | 54 Stk | 72 Stk | 16,82 | 908,28 | 18 Stk = 302,76 | – |
| 2.01 NYM-J 3×1,5 | 300 m | 350 m | 3,29 | 987,00 | 50 m = 164,50 | – |
| 1.04 Schutzrohr | 80 m | 20 m | 5,93 | 118,60 | – | 60 m = 355,80 |
| 2.04 NYM-J 5×2,5 | V | V − 20 m | 4,92 | (V − 20) × 4,92 | – | 20 m = 98,40 |
| **Summe Auftrag** | | | | **4.481,88** | **467,26** | **454,20** |

- Vertragswert 4.936,08 € = 4.481,88 + 454,20.
- Aufgemessen 4.949,14 € = 4.481,88 + 467,26 = AM1 2.984,20 + AM2 1.964,94.
- Es gibt keinen Angebotsnachlass, daher keine Rundungsabweichung.
- Fortschritt: 4.481,88 / 4.936,08 = 90,80 %.

**Annahme**: Beide Mehrmengen entstehen erst mit AM2 (der kumulierte Stand in 23.4 weist 467,26 € erst bei AM2 aus). Daraus folgt:
- AM1 = 2.984,20 € vollständig innerhalb des Vertrags;
- AM2 = 1.497,68 € innerhalb + 467,26 € Mehrmenge.

Ist die Aufteilung in den echten Daten anders, ändern sich nur die Aufmaßstände in H, nicht die Summen.

| | Jetzt abrechenbar | Reserviert | Erlös | Restlicher Auftragswert¹ | Prognose | Hinweise |
|---|---:|---:|---:|---:|---:|---|
| **Start (Bestand nach Einführung)** | 4.481,88 | 0 | 0 | 4.936,08 | 4.936,08 + möglich 467,26 | 2 ungeklärte Mehrmengen |
| **A** beide ungeklärt, alles Mögliche abgerechnet | 4.481,88 → nach Rechnung 0 | 0 | 4.481,88 | 454,20 | 4.936,08 + möglich 467,26 | AM2 „teilweise abgerechnet · Klärung“ |
| **B** beide zum Vertragspreis | 4.949,14 | 0 | nach Abrechnung 4.949,14 | 454,20 | 5.403,34 | 467,26 € als anerkannte Mehrmenge ausgewiesen, keine Warnung „über Auftragswert“ |
| **C** nur 1.03 anerkannt | 4.784,64 | 0 | 4.784,64 | 454,20 | 5.238,84 + möglich 164,50 | 2.01: 50 m Klärung |
| **D** 2.01 zu 3,00 €/m (Bsp.), 1.03 Vertragspreis | 4.934,64 (= 4.481,88 + 302,76 + 150,00) | 0 | 4.934,64 | 454,20 | 5.388,84 | Topf 2.01 „50 m à 3,00 €“, Begründung Pflicht |
| **E** 1.03 über Nachtrag N1 (18 Stk à 16,82; angenommen) | wie C: 4.784,64, davon 302,76 auf N1 | 0 | 4.784,64 | 454,20 | 5.403,34² | Auftragswert 5.238,84; Fortschritt 4.784,64 / 5.238,84 = 91,33 %; 1.03 ohne Mehrmenge |
| **F** Rest wird ausgeführt (AM3: 60 m + 20 m) | +454,20 | 0 | +454,20 | 0 | unverändert | Fortschritt 100 % |
| **G** Rest entfällt (1.04 und 2.04 „Rest entfällt“) | unverändert | 0 | unverändert | 0 | 4.949,14 (mit B) | bereinigter Auftragswert 4.481,88; ursprünglicher 4.936,08 bleibt; bereinigter Fortschritt 100 %; Abschluss ohne Restbestätigung |

¹ Positionsbasiert nach 4.3. ² 5.238,84 Vertrag inkl. N1 + 164,50 (bei B für 2.01) = 5.403,34; ohne Entscheidung zu 2.01: 5.238,84 + möglich 164,50. Die Mehrmenge zählt nicht doppelt.

**H – erst AM1, dann AM2 (mit B):**

| Schritt | Abrechnung | Verbrauch | AM1 | AM2 |
|---|---|---|---|---|
| 1 | ABR-1 aus AM1 vorbereitet | R 2.984,20 | Nicht abgerechnet · vorbereitet 2.984,20 | Nicht abgerechnet |
| 2 | Rechnung RE-1 2.984,20 erfasst | B 2.984,20 | Abgerechnet | Nicht abgerechnet |
| 3 | ABR-2 aus AM2 → RE-2 1.964,94 | B 4.949,14 | Abgerechnet | Abgerechnet |

Mit A: RE-2 = 1.497,68 €; AM2 „Teilweise abgerechnet · ungeklärte Mehrmenge“.

**I – beide gemeinsam:** Eine Rechnung über 4.949,14 € (B) bzw. 4.481,88 € (A). Das ist centgleich mit H.

**J – Teilmengen:** Abgerechnet werden 2.01 mit 200 m = 658,00 € und 1.03 mit 30 Stk = 504,60 €. Danach gilt:
- verfügbar bei 2.01: 100 m Vertrag (329,00) + 50 m Mehrmenge (164,50, bei B);
- verfügbar bei 1.03: 24 Stk Vertrag (403,68) + 18 Stk (302,76).

Die Anteile sind automatisch die ältesten Beiträge. Ob AM1 dadurch „teilweise“ wird, hängt von der Lage der Mengen ab.

**K – Verwerfen:** ABR mit 4.949,14 € vorbereitet → verworfen. Die Reservierung ist 0, die Nummer bleibt [Bestand], und „jetzt abrechenbar“ ist wieder 4.949,14 €.

**L – Korrekturaufmaß −10 m auf 2.01 nach Abrechnung von 350 m (B):**
- A = 340, Mehrmenge = 40; die Entscheidung über 50 wirkt mit 40.
- Abgerechnet sind 350 → **Überabrechnung 10 m = 32,90 €**. Der Abschluss erfolgt mit Bestätigung.
- Korrektur: Gutschrift 32,90 €, Mengenfehler, Freigabe 10 m. Danach ist B = 340, verfügbar = 0, Erlös = 4.916,24 €, und die Prognose sinkt auf 5.370,44 €.
- Eine fälschliche Freigabe von 20 m ergäbe verfügbar = 340 − 330 = 10 m. Das ist korrekt, denn die 10 m sind tatsächlich ausgeführt und nicht mehr berechnet.

**M – Abschlag 2.000 € vorab:**
- Erlös 2.000; verbrauchte Mengen 0; jetzt abrechenbar (Mengen) 4.481,88 (A).
- Finanziell noch abrechenbar 2.481,88 (8.4a).
- Restlicher Auftragswert positionsbasiert 4.936,08, abzüglich offener Abschläge 2.000 = 2.936,08.
- Die Verrechnung erfolgt in Teil- oder Schlussrechnung per `progress_deduction` (Schlussrechnung 5.6).

**N – Storno und Ersatz:**
- RE-1 (2.984,20, AM1) wird mit falscher Anschrift storniert und durch RE-1E über 2.984,20 € ersetzt.
- Zeilen und Anteile gehen atomar über; AM1 bleibt „Abgerechnet“ ohne Zwischenstand.
- Der Erlös ist unverändert: 2.984,20 − 2.984,20 + 2.984,20.

**O – Externe Rechnung nachträglich zuordnen:**
- RE-X über 4.900,00 € wird ohne Positionen erfasst und ist damit „ohne Zuordnung“.
- Zuordnung AM1 + AM2 im Fall A: 4.481,88 → „teilweise zugeordnet, 418,12 offen“.
- Nach Entscheidung B werden die Mehrmengen zugeordnet. Zugeordnet sind dann 4.949,14 €, also 49,14 € **über** dem Rechnungsbetrag → Differenz einordnen (z. B. Nachlass) [D14].
- Der Erlös bleibt 4.900,00 €.

---

## 13. Teststrategie

- **Unit `PositionBillingStateTest`:**
  - Töpfe, Reihenfolge, Deckelung, Übertrag, Entfall, Überabrechnung, Rundung kumulativ vs. Zeile;
  - Praxisfall A–O als Tabellen-Testfälle mit exakten Beträgen.
- **Unit `OrderProgress`:** Die bisherigen Werte bleiben unverändert (Regression); neue Felder mit und ohne Entscheidungen.
- **Integration je Teilphase:**
  - 5.5.1: Entscheidungen, Ablösung, Sperren, Rechte, Modul aus, Atomarität bei „nicht berechnen“.
  - 5.5.2: Fälle A–G aus Anforderung 7 (nie doppelt), Konkurrenz zweier Vorbereitungen, veraltete Vorschau, Verwerfen, gemischte Quellen, „vertraglich enthaltene“ Rapporte unsichtbar, E3 ohne Aufmaß.
  - 5.5.3: Korrekturaufmaß blockiert bei Reservierung bzw. bestätigt bei Buchung, Freigabe auf Position, Storno der Freigabe, Ersatz mit Anteilen, I9.
  - 5.5.4: nachträgliche Zuordnung, Differenzarten, abgeschlossener Auftrag, Aufhebung gesperrt.
  - 5.5.5: Abrechnungsstand je Aufmaß, Kennzahlen, Abschlussprüfungen, Monteursicht ohne Werte.
- **Trigger-Tests** direkt per SQL, wie in 0069/0071: Überschreitung, Ablösung von Verbrauchtem, Anteile > Beitrag.
- **Migrations-Test** in der `FoundationTest`-Liste, dazu Bestandsdaten (Aufträge mit `overrun_confirmed`, unzugeordnete Rechnungen) ohne Änderung.
- **Vollständiger Regressionslauf** der bestehenden Abrechnungs-, Aufmaß- und Rapporttests auf OMV.

---

## 14. Risiken und Vereinfachungen

| Risiko | Gegenmaßnahme |
|---|---|
| Komplexität der Töpfe | Die Oberfläche zeigt Töpfe nur bei Mehrmengen; der Standardfall hat einen Topf. |
| Anteile je Aufmaß werden inkonsistent | Automatische Vorbelegung, Trigger (I5); Anteile sind nur Herkunft, nicht Kapazität. |
| Leistungsabfragen in Listen | wie bisher Unterabfragen; Messung in 5.5.5; keine Spiegelwerte (16.3) |
| Positionsbasierter Restwert weicht bei unzugeordneten Bestandsrechnungen ab | Kennzeichnung „bekannte Teilsumme“, Hinweis „Rechnungen zuordnen“ |
| Nachtragsübertrag erfordert Disziplin | Handlungsbedarf „Nachtrag fehlt“; die Verknüpfung ist einfach nachholbar |

Mögliche Vereinfachungen, falls gewünscht:
1. **Ohne Anteile je Aufmaß.** Dann gibt es keinen Abrechnungsstand je Aufmaß und keine Fälle D/F nach Aufmaß; das widerspricht Anforderung 8.
2. **Abweichender Preis nur über Nachtrag.** Dann entfällt ein Topftyp; Sonderpreise brauchen immer einen Nachtrag.
3. **Mindermenge nur „Rest entfällt“** ohne „mit Mindermenge abgeschlossen“ (siehe D5).

---

## 15. Implementierungsphasen (Empfehlung)

Die vorgeschlagene Reihenfolge wird leicht umgestellt. Gründe:
- Ohne Verbrauchsmodell lässt sich keine Entscheidung sinnvoll prüfen (9.3).
- „Teil- und kumulierte Abrechnung“ ist kein eigener Mechanismus, sondern ein Testfall des Verbrauchsmodells.
- Die „Kombination der Quellen“ bietet der Editor bereits.

| Phase | Inhalt | Migration | Prüfbar durch |
|---|---|---|---|
| **5.5.1** Mengenmodell und Entscheidungen | `order_quantity_decisions`, `PositionBillingState` (Kapazität ohne Verbrauch), `OrderProgress`-Erweiterung, Dialog im LV, Prognose, bereinigter Wert, Handlungsbedarf „ungeklärt“; „nicht berechnen“ als Positionsausbuchung | ja | Praxisfall A–G (Werte, noch ohne Rechnung) |
| **5.5.2** Abrechnung aus Aufmaßen | Positionszeilen, Töpfe, Anteile, Dialog „Leistungen abrechnen“ mit allen Einstiegen, Reservierung, Trigger, kumulativer Nachlass, Rundung, E3, gemischte Quellen | ja | Fälle A–G (Anf. 7), H–K |
| **5.5.3** Korrekturen | Korrekturaufmaß gegen Verbrauch, Positionsfreigaben, Storno/Ersatz mit Anteilen, Überabrechnung | ja (Spalte an `billing_releases`) | L, N |
| **5.5.4** Nachträgliche Zuordnung | `billing_position_allocations`, Zuordnungsdialog, Differenz bei Mehrzuordnung | ja | O |
| **5.5.5** Status und Auswertung | Abrechnungsstand je Aufmaß in allen Listen, Leistungsnachweise je Aufmaß, Kennzahlen, positionsbasierter Restwert, Abschlussprüfungen | nein | M, Abschlussmatrix 9.1 |

Danach folgt 5.6 (Schlussrechnung), das auf den Töpfen und den offenen Abschlägen aufsetzt.

---

## 16. Offene Entscheidungen

Die Liste D1–D18 wird mit dem Anwender abgestimmt; Die Entscheidungen werden nach der Abstimmung hier eingetragen.

| Nr. | Frage | Empfehlung |
|---|---|---|
| D1 | Zuordnungsmodell kombiniert (Position + Anteile je Aufmaß)? | ja |
| D2 | Mehrmengenentscheidung mengenbezogen; spätere Mehrmengen automatisch wieder ungeklärt? | ja |
| D3 | „In Klärung“ (bewusst zurückgestellt) und „keine Entscheidung“ getrennt anzeigen oder zusammenlegen? | getrennt anzeigen, gleiche Wirkung |
| D4 | Prognose nur mit anerkannten Mehrmengen, ungeklärte als „möglich“? | ja |
| D5 | „Mit Mindermenge abgeschlossen“ und „Rest entfällt“ als zwei Arten (gleiche Rechnung, andere Bedeutung)? | ja, zwei Arten |
| D6 | E3 „nach Vertrag“ nur für Positionen ohne Aufmaß (statt Maximum-Regel)? | ja |
| D7 | Alternativpositionen nach Aufmaß ohne weitere Bestätigung abrechenbar? | nein, einmalige Entscheidung „beauftragt“ |
| D8 | Stichtag = Aufmaßdatum (nicht Leistungszeitraum)? | ja |
| D9 | Reine Betragsausbuchung gegen den Vertrag künftig nur noch nachrangig („Weitere Aktionen“)? | ja |
| D10 | Rundung: kumulativ je Position oder einfache Zeilenrundung? | einfache Zeilenrundung (passt zur Buchhaltung), Nachlass kumulativ |
| D11 | Bei extern kumulierten Rechnungen den ausgewiesenen Gesamtbetrag zusätzlich speichern? | nein (nur Notiz) |
| D12 | Schwestertabelle statt Neuaufbau von `billing_allocations`? | Schwestertabelle |
| D13 | Kennzahl „Jetzt abrechenbar“ ersetzt „Aufgemessen“ in der Kopfzeile? | ja |
| D14 | Zugeordneter Wert über Rechnungsbetrag → Differenzarten aus 5.3.1 verwenden? | ja |
| D15 | Bei unzugeordneten Rechnungsbeträgen Positionsabrechnung nur mit Bestätigung? | ja (Bestätigung statt Sperre) |
| D16 | Mehrmenge „über Nachtrag“ als Übertrag mit späterer Verknüpfung der Nachtragsposition (4.4)? | ja |
| D17 | Abweichender Preis für Mehrmengen ohne Nachtrag zulässig (nur Begründung, optional Vereinbarung)? | ja |
| D18 | Reihenfolge 5.5.1–5.5.5 wie in Abschnitt 15? | ja |
