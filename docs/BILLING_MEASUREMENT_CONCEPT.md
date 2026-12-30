# Phase 5.5 – Abrechnung nach Aufmaß und kaufmännische Behandlung von Mengenabweichungen

Stand: 21.12.2026 · Status: **freigegeben** (Entscheidungen D1–D18 vom 21.12.2026, Abschnitt 0). Umgesetzt ist Teilphase 5.5.1 (Abschnitt 17).

Dieses Dokument ergänzt [`BILLING_CONCEPT.md`](BILLING_CONCEPT.md) und setzt dessen Abschnitte 8.5, 8.6, 22.5, 22.6 und 23.4 um.

Kennzeichnung im Text:
- **[Bestand]** ist geprüfter Code bzw. geprüfte Migration.
- **[Abweichung]** ändert eine bisher dokumentierte Festlegung; die Begründung steht jeweils dabei.
- **[Dn]** verweist auf die verbindliche Entscheidung in Abschnitt 0.

---

## 0. Verbindliche Entscheidungen (21.12.2026)

| Nr. | Entscheidung |
|---|---|
| D1 | Kombiniertes Zuordnungsmodell: Vertragsposition und Preisgrundlage bestimmen die Kapazität. Die Herkunft aus den einzelnen Aufmaßbeiträgen wird zusätzlich nachvollziehbar gespeichert. |
| D2 | Jede Mehrmengenentscheidung gilt nur für die entschiedene Menge. Später neu ausgeführte Mehrmengen brauchen eine neue Entscheidung (Regeln 4.2). |
| D3 | „Ungeklärt“ (noch keine Entscheidung) und „In Klärung“ (bewusst zurückgestellt) werden unterschieden. Die rechnerische Wirkung ist gleich, die Bedeutung für den Anwender nicht. |
| D4 | Die Prognose enthält nur anerkannte Mehrmengen. Ungeklärte Mehrmengen, Mehrmengen in Klärung und vorgesehene Nachtragsüberträge erscheinen separat als „möglicher zusätzlicher Auftragswert“. |
| D5 | „Mit Mindermenge abgeschlossen“ und „Rest entfällt“ sind fachlich verschiedene Entscheidungen. Hinzu kommen „Position entfällt vollständig“ (nur ohne Ausführung) und „In Klärung“. |
| D6 | „Nach Vertrag abrechnen“ gibt es nur für Positionen ohne Aufmaß. Die tatsächlich erbrachte Menge wird ausdrücklich bestätigt; Teilmengen sind möglich. Ein späteres erstes Aufmaß berücksichtigt bereits nach Vertrag abgerechnete Mengen (4.7). |
| D7 | Alternativpositionen brauchen eine einmalige ausdrückliche Bestätigung der Beauftragung. |
| D8 | Maßgeblich für den Stichtag ist das Aufmaßdatum. Der Leistungszeitraum bleibt davon unabhängig. |
| D9 | Die Betragsausbuchung steht unter „Weitere Aktionen“; mengenbezogene Entscheidungen haben Vorrang. |
| D10 | **Kumulative Rundung** je Vertragsposition und Preisgrundlage sowie je Quelle für Nachlass und Aufschlag. Erforderliche Rundungsausgleiche werden ausgewiesen. Abweichungen zur Buchhaltung werden über die Differenzarten aus 5.3.1 behandelt (4.6). **[Abweichung von der früheren Empfehlung]** |
| D11 | Bei extern erstellten kumulierten Rechnungen werden kumulierter Leistungsstand, berücksichtigte frühere Rechnungen und aktueller Rechnungsbetrag strukturiert gespeichert. Nur der aktuelle Betrag wirkt als Erlös (4.8). |
| D12 | Nachträgliche Zuordnung über eine Schwestertabelle (`billing_position_allocations`). |
| D13 | **Entschieden in 5.5.5 (25.5):** Es bleibt bei den fünf Kacheln des Reiters „Abrechnung“ (Aus Aufmaßen · Aus Rapporten · Vorbereitet · Abgerechnet · Jetzt abrechenbar). Keine sechste Kachel; Auftragswert, Leistungsfortschritt, Restwert und Prognose mit Herleitung stehen in den Berechnungsdetails. Die ursprünglich geplante Sechserzeile entfällt. |
| D14 | Differenzen bei nachträglichen Zuordnungen werden über die Differenzarten aus 5.3.1 eingeordnet. Es gibt keine automatische Deutung als Nachlass. |
| D15 | Vor der Vorbereitung einer weiteren Abrechnung werden betroffene Rechnungen ohne vollständige Zuordnung mit ihren Beträgen, möglichen Überschneidungen und einer direkten Zuordnungsmöglichkeit gezeigt. Ungeklärte Überschneidungen brauchen eine Bestätigung mit Eintrag im Verlauf; eine eindeutig festgestellte Doppelabrechnung wird gesperrt (8.6). |
| D16 | Mehrmengen über Nachtrag werden ausdrücklich auf eine Nachtragsposition übertragen, mit nachvollziehbarer Verknüpfung (4.4). |
| D17 | Ein abweichender Einheitspreis für Mehrmengen ist auch ohne Nachtrag zulässig, mit Pflichtbegründung und optionaler Referenz auf die Vereinbarung. Vertragspreis und Kalkulation bleiben unverändert. |
| D18 | Reihenfolge: 5.5.1 Mengenmodell und Mengenentscheidungen · 5.5.2 Abrechnung aus Aufmaßen (Teilmengen, kumulierte Abrechnung, Reservierungen, gemischte Quellen) · 5.5.3 Korrekturaufmaße und Positionsfreigaben · 5.5.4 Nachträgliche Leistungszuordnung · 5.5.5 Abrechnungsstand, Kennzahlen, Handlungsbedarf · 5.5.6 Durchgängige Integrationstests und Praxisabnahme. Schutzmechanismen kommen mit der jeweils betroffenen Funktion: 5.5.2 darf keine ungeschützten Abrechnungen ermöglichen, auch nicht vor 5.5.3. |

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
   - Entschieden (D9): Ab 5.5 bucht man positionsbezogen aus. Der reine Betrag bleibt für Bestandsfälle und Regie lesbar und nutzbar, wird in der Oberfläche aber nachrangig angeboten. **[D9]**
3. **Die Aufmaß-Nettosumme ist kein Abrechnungsbetrag.** `measurements.net_total` rundet den anteiligen Nachlass je Aufmaß (Risiko 16.4). Die Abrechnung verwendet daher **nie** `net_total`, sondern ausschließlich Mengen × EP und die kumulative Nachlassregel (Abschnitt 4.6).
4. **E3 „Erbracht = Maximum aus aufgemessener und vereinbarter Menge“** (8.5) widerspricht den Mindermengenentscheidungen. Liegt ein Aufmaß von 20 m vor, wären nach dieser Regel trotzdem 80 m „erbracht“.
   - Entschieden (D6): „Nach Vertrag abrechnen“ ist eine ausdrückliche Mengenerklärung **nur für Positionen ohne jedes Aufmaß** (typisch Pauschalen). Sobald ein Aufmaß existiert, gilt das Aufmaß. **[Abweichung von 8.5, D6]**
5. **22.5 sieht „Nachtrag erforderlich“ als Endzustand vor.** Damit ist offen, wie die bereits aufgemessene Menge in den Nachtrag gelangt, ohne erneut aufgemessen zu werden.
   - Entschieden (D16): eine ausdrückliche **Übertragung** der Mehrmenge auf eine Nachtragsposition (Abschnitt 4.4). **[Präzisierung]**
6. **22.6 Nr. 3 („`billing_allocations` mit eigener Positionsreferenz“) ist so nicht umsetzbar.** Die Rapportspalten sind `NOT NULL` und an etwa zehn Trigger gebunden; ein Neuaufbau der Tabelle wäre riskanter als eine Schwestertabelle. **[Abweichung, D12]**
7. **Die Prognose zählt heute jede Mehrmenge mit.** Das ist bei ungeklärten oder nicht berechneten Mehrmengen falsch.
   - Entschieden (D4): Die Prognose zählt nur anerkannte Mehrmengen. Ungeklärte Mehrmengen erscheinen getrennt als „möglich“. **[Abweichung von 22.2, D4]**
8. **Es gibt zwei Wege zu „ausgeführt, nicht berechnet“.** Gemeint sind die Mehrmengenentscheidung „nicht berechnen“ und die Ausbuchung.
   - Umgesetzt (5.5.1): Es gibt nur einen Speicherort. Die Entscheidung „nicht berechnen“ erzeugt atomar eine positionsbezogene Ausbuchung, und die Kennzahl „nicht berechnet“ stammt nur aus `write_off`-Zeilen. So entsteht keine doppelte Wahrheit.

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

**Zuordnungsmodell (Anforderung 7, entschieden D1):**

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
| I2 | Jede ausgeführte Mehreinheit gehört zu höchstens einer Entscheidung. Die Summe aller wirksamen Mehrmengenentscheidungen übersteigt nie die tatsächlich vorhandene Mehrmenge. | Dienst beim Entscheiden (unter `BEGIN IMMEDIATE`); Kürzungsregel 4.2 bei sinkender Mehrmenge |
| I3 | R + B + N ≤ Kapazität je Topf, wenn der Verbrauch **erhöht** wird (Vorbereiten, Nacherfassen mit Positionen, Zuordnen, Ausbuchen, Wiederbelasten) | Dienst unter `BEGIN IMMEDIATE` plus Trigger (Muster 0069/0071), ab 5.5.2 |
| I4 | Sinkt die Kapazität nachträglich (Korrekturaufmaß, geänderte Entscheidung), wird nichts automatisch geändert. Die Differenz erscheint als **Überabrechnung** bzw. als Konflikt. | Berechnung plus Handlungsbedarf |
| I5 | Σ Aufmaßanteile einer Zeile = Zeilenmenge; Σ Anteile je Aufmaßbeitrag ≤ Nettomenge des Beitrags | Dienst plus Trigger (5.5.2) |
| I6 | Erlös entsteht nur aus Belegen (σ-Regel). Entscheidungen, Zuordnungen und Anteile erzeugen nie Erlös. | [Bestand] `BillingCalculator` |
| I7 | Historische Belege, Aufmaße und Entscheidungen sind unveränderlich. Änderungen sind neue Ereignisse (Ablösung, Korrektur, Freigabe). | Trigger (`order_quantity_decisions` ab 0073) |
| I8 | Eine Mehrmengenentscheidung gilt nur für ihre Menge. Neu ausgeführte Mehrmengen sind wieder ungeklärt (4.2). | Ereignisfolge je Position |
| I9 | Eine Freigabe macht höchstens so viel verfügbar, wie die Kapazität hergibt. Entfallene oder herauskorrigierte Mengen werden durch eine Rechnungskorrektur nie verfügbar. | Folgt aus „verfügbar = Kapazität − …“ |
| I10 | Monetäre Abschläge verbrauchen keine Mengen. | [Bestand] `progress_amount` |
| I11 | Je Position und Preisgrundlage gilt: Σ wirksame Zeilenbeträge = rund(Σ wirksame Menge × Preis). Dasselbe gilt je Quelle für den Nachlass bzw. Aufschlag (4.6). | Betragsermittlung gegen die Summe der bereits wirksamen Beträge (ab 5.5.2) |
| I12 | Keine negative Restmenge und keine doppelte Zählung: Entfallene Mengen werden höchstens bis „vereinbart − ausgeführt“ wirksam, Überträge zählen genau einmal (Ursprung oder Nachtrag). | Berechnung (Deckelung) plus Bestätigung beim Aufmaßabschluss (4.5) |

### 4.2 Mehrmengen über die Zeit: neue Leistung, Korrektur und Gegenkorrektur

Grundlage ist die **Ereignisfolge je Position**: abgeschlossene Aufmaße in Abschlussreihenfolge und Entscheidungen in Anlagereihenfolge, bei gleichem Zeitpunkt das Aufmaß zuerst. Daraus folgen drei Regeln:

| Ereignis | Erkennung | Wirkung auf Entscheidungen |
|---|---|---|
| **Neue Leistung** | positive Menge in einem regulären Aufmaß | Keine. Eine dadurch entstehende zusätzliche Mehrmenge ist **ungeklärt**, auch wenn früher eine Anerkennung gekürzt wurde. |
| **Korrektur** | negative Menge (in einem Korrekturaufmaß) | Sinkt die Mehrmenge unter die Summe der wirksamen Entscheidungen, wird die Differenz **gekürzt** und die Kürzung mit dem auslösenden Aufmaß gespeichert (berechnet, nicht als Datensatz). |
| **Ausdrückliche Gegenkorrektur** | positive Menge in einem **Korrekturaufmaß** | Hebt zuvor gekürzte Mengen wieder auf, jüngste Kürzung zuerst, höchstens bis zur ursprünglichen Entscheidungsmenge und zur vorhandenen Mehrmenge. Ein darüber hinausgehender Rest ist ungeklärt. |

**Welche Entscheidung zuerst gekürzt wird:**
1. zuerst Mengen „In Klärung“ (keine kaufmännische Wirkung);
2. danach die übrigen Entscheidungen in umgekehrter Anlagereihenfolge, die jüngste zuerst.

Begründung: Ältere Entscheidungen sind meist schon mit dem Kunden abgestimmt und eher abgerechnet; eine Kürzung trifft so zuerst die zuletzt getroffene Festlegung. Eine Kürzung von „Nicht berechnen“ (Ausbuchung) oder eines wirksamen Nachtragsübertrags ist ein **Konflikt** und erscheint im Handlungsbedarf. Die Belege bleiben unverändert (I4).

**Beispiel 3.1** (300 m vereinbart):
1. 350 m aufgemessen, 50 m anerkannt.
2. Korrektur −20 m: wirksam anerkannt 30 m (Kürzung 20 m).
3. Später +20 m in einem regulären Aufmaß: Mehrmenge 50 m, anerkannt 30 m, **ungeklärt 20 m**.

Wären die +20 m eine Gegenkorrektur (Korrekturaufmaß), wären wieder 50 m anerkannt.

### 4.3 Kennzahlen auf Auftragsebene (neu bzw. geändert)

| Kennzahl | Formel | Phase |
|---|---|---|
| Ursprünglicher Auftragswert / Nachträge / Aktueller Auftragswert | unverändert [Bestand] | – |
| Aufgemessen | unverändert, physische Ausführung zu Vertragspreisen [Bestand] | – |
| Entfallene Leistungen | Σ wirksam entfallene Mengen × EP, anteiliger Nachlass der Quelle | 5.5.1 |
| **Bereinigter Auftragswert** | aktueller Auftragswert − entfallene Leistungen (Anzeigewert; der Vertrag bleibt unverändert) | 5.5.1 |
| Anerkannte Mehrmengen | Σ zum Vertrags-EP (mit anteiligem Nachlass) + Σ zu abweichendem EP (ohne Nachlass) | 5.5.1 |
| Möglicher zusätzlicher Auftragswert | ungeklärt + in Klärung + vorgesehene, noch nicht wirksame Nachtragsüberträge, je zum Vertrags-EP | 5.5.1 |
| Nicht berechnete Mehrmengen | Σ Entscheidungen „nicht berechnen“ (Wert der Ausbuchung) | 5.5.1 |
| **Prognostizierter Auftragswert** **[Abweichung von 22.2]** | bereinigter Auftragswert + anerkannte Mehrmengen + ausgeführte Bedarfspositionen + ausgeführte, als beauftragt bestätigte Alternativpositionen | 5.5.1 |
| Leistungsfortschritt | unverändert (innerhalb / Vertragswert); zusätzlich „bereinigt“ = innerhalb / bereinigter Auftragswert | 5.5.1 |
| **Jetzt abrechenbar** | Σ verfügbar × Preis über alle Töpfe (+ verfügbare Rapportleistungen, getrennt ausgewiesen) | 5.5.2/5.5.5 |

**Restwerte (3.4/3.5) – zwei Ebenen, ohne Doppelzählung:**

| Größe | Formel | Praxis M (Abschlag 2.000 €) |
|---|---|---:|
| Noch auszuführender Vertragsumfang | bereinigter Auftragswert − innerhalb ausgeführt | 454,20 |
| Ausgeführt, noch nicht mengenbezogen abgerechnet | Σ (Kapazität Vertragstopf − verbraucht) × EP | 4.481,88 |
| Noch nicht verrechnete Abschläge | wirksame Abschläge − verrechnet [Bestand] | 2.000,00 |
| Nach Abschlagsverrechnung aktuell abrechenbar | max(ausgeführt, nicht abgerechnet − offene Abschläge, 0) + Abschlagsüberhang getrennt [Bestand 8.4a] | 2.481,88 |
| **Restlicher Vertragsumfang (Leistung)** | bereinigter Auftragswert − Vertragswert der abgerechneten und ausgebuchten **Vertragsmengen** − nicht zugeordnete Rechnungsbeträge (Rückfall) | 4.936,08 |
| **Verbleibender finanzieller Vertragswert** | (bereinigter Auftragswert + abgerechnete anerkannte Mehrmengen) − Erlös − Nachlässe − Betragsausbuchungen | 2.936,08 |

Regeln gegen Doppelzählung (3.5):
- Sind Positionen zugeordnet, ist ihr Vertragswert verbraucht. Ein Nachlass auf diese Rechnung mindert **nur** den finanziellen Wert, nie zusätzlich den Leistungsrest.
  - Beispiel: Vertrag 2.000 €, Leistungen von 1.000 € zugeordnet, Rechnung 900 €, Nachlass 100 €. Restlicher Vertragsumfang = 2.000 − 1.000 = **1.000 €**; finanziell 2.000 − 900 − 100 = **1.000 €**.
- Angebotsnachlässe stecken bereits im Auftragswert; Positionswerte enthalten den anteiligen Nachlass der Quelle (I11) und werden nicht erneut abgezogen.
- Korrekturbelege wirken nur über ihren Erlös. Freigaben geben den Vertragswert der freigegebenen Menge zurück. Ersatzrechnungen übernehmen den Verbrauch (5.3.1), es entsteht keine zweite Belastung.
- Mengenbezogene Ausbuchungen verbrauchen Vertragswert, aber keinen Erlös. Ausbuchungen von Mehrmengen mindern den Vertragsrest nicht (umgesetzt in 5.5.1, `billing_lines.quantity_decision_id`).
- Eine bewusst offene Teilabrechnungsdifferenz (5.3.1 „Teilabrechnung“) bleibt finanziell offen.
- **Keine Begrenzung auf 0 €, die Fehler verdeckt:** Ein negativer Wert erscheint als „über Vertrag berechnet“ bzw. „Überabrechnung“ mit Betrag und Handlungsbedarf, nie als 0 € ohne Hinweis.

Die bestehende erlösbasierte Formel (24.3) bleibt bis 5.5.5 unverändert in Gebrauch. Nur Ausbuchungen von Mehrmengen sind ab 5.5.1 ausgenommen.

### 4.4 Mehrmenge über Nachtrag (D16)

**Prüfung Vorbelegung:** `OrderService::createChangeOrder` legt über `OfferService::createChangeOrder` einen leeren Nachtragsentwurf an. Eine vorbelegte Position müsste ein vollständiges, validiertes Angebotsdokument mit Kalkulationsdaten erzeugen. Das gehört in die Angebotsdatenhaltung und würde deren Regeln berühren.
- Entscheidung für 5.5.1: **manuelle Nachtragserstellung** über den bestehenden Weg („Nachtrag anlegen“, Titel vorbelegt) mit anschließender **Verknüpfung**.
- Der Angebotseditor bleibt unverändert.

Zustände eines Übertrags (abgeleitet, nicht gespeichert):

| Zustand | Bedingung | Wirkung |
|---|---|---|
| Übertrag vorgesehen | Entscheidung „über Nachtrag“ ohne Verknüpfung | nicht abrechenbar, nicht ungeklärt, „möglich“ in der Prognose |
| Nachtrag im Entwurf / abgegeben | verknüpft mit einem Nachtrag, der noch nicht angenommen ist | wie oben |
| Nachtrag angenommen, Position fehlt | Nachtrag angenommen, Zielposition noch nicht verknüpft | wie oben, Handlungsbedarf „Position verknüpfen“ |
| **Übertrag wirksam** | verknüpft mit einer Position eines angenommenen Nachtrags | Menge zählt als ausgeführte Menge der Nachtragsposition, nicht mehr als Mehrmenge der Ursprungsposition |
| Nachtrag abgelehnt | verknüpfter Nachtrag abgelehnt | Übertrag unwirksam; die Menge ist wieder **ungeklärt**, Handlungsbedarf „neu entscheiden“ |
| Übertrag aufgehoben | Ablösung durch „Aufheben“ oder eine andere Entscheidung | Menge frei für neue Entscheidung |

Regeln:
- **Teilübertrag** ist möglich, weil die Entscheidung mengenbezogen ist.
- Der **abweichende Preis** der Nachtragsposition gilt für die übertragene Menge. Aufgemessen bleibt physisch bewertet, das heißt zum Nachtrags-EP, soweit übertragen.
- **Keine Neuerfassung:** Die Nachtragsposition gilt in Höhe des wirksamen Übertrags als ausgeführt. Restmengen im Aufmaß berücksichtigen das; die physische Ausführung bleibt im ursprünglichen Aufmaß nachvollziehbar (Positionsdetails zeigen „davon x übertragen auf …“).
- **Keine Doppelzählung:**
  - Auftragswert enthält den Nachtrag einmal.
  - Ursprungsposition: Mehrmenge − Übertrag.
  - Nachtragsposition: eigene Aufmaße + Übertrag.
  - Prognose: der Nachtrag über den Auftragswert, nicht zusätzlich als Mehrmenge.
- **Korrekturaufmaß nach Übertrag:** Kürzungsregel 4.2. Eine Kürzung eines wirksamen Übertrags ist ein Konflikt (Handlungsbedarf), sie ändert den Nachtrag nicht.

### 4.5 Mindermenge, Entfall und Wiederaufnahme (D5)

Entscheidungen je Position:
- *Noch auszuführen*: Standard ohne Eintrag; ausdrücklich gewählt hebt er eine frühere Entscheidung auf.
- *Mit Mindermenge abgeschlossen*
- *Rest entfällt*
- *Position entfällt vollständig*: nur bei A = 0.
- *In Klärung*

Die Menge ist ein Snapshot von V − A zum Entscheidungszeitpunkt.

Wirkung:
- *mit Mindermenge abgeschlossen* und *entfällt* senken den offenen Rest und den **bereinigten** Auftragswert. Der Vertrag bleibt unverändert.
- *In Klärung* hat keine rechnerische Wirkung, erscheint aber getrennt.
- Laufende Ausführung erzeugt keine Warnung. Erst bei operativ abgeschlossenem Auftrag erscheint der Hinweis „Restleistungen ohne Entscheidung“.

**Wiederaufnahme (3.2):** Ein Aufmaß, das eine entfallene Position bzw. einen entfallenen Rest wieder ausführt, wird beim Abschluss angehalten mit dem Hinweis „Position x war als entfallen entschieden“. Nach ausdrücklicher Bestätigung legt der Abschluss in derselben Transaktion eine **neue Entscheidung** an:
- Sie löst die alte ab und behält dieselbe Art, mit der neuen Restmenge max(V − A, 0).
- Ist kein Rest mehr vorhanden, gilt „noch auszuführen“.
- Begründung: „Wiederaufnahme bestätigt mit Aufmaß …“, mit Bezug auf das Aufmaß.

Beispiel: 80 m vereinbart, 20 m ausgeführt, 60 m entfallen; später +30 m → nach Bestätigung entfallen 30 m, offen 0 m, ausgeführt 50 m. Historische Entscheidungen bleiben erhalten. Rechnerisch wird ohnehin auf max(V − A, 0) gedeckelt, sodass keine negativen Reste entstehen (I12).

### 4.6 Rundung (D10)

- **Kumulativ je Position und Preisgrundlage:** Betrag einer neuen Verbrauchszeile = rund(Σ wirksame Menge nachher × Preis) − Σ bereits wirksame Zeilenbeträge dieses Topfs.
  - Beispiel: 0,50 m × 3,29 € = **1,65 €**; weitere 0,50 m = rund(1,00 × 3,29) − 1,65 = **1,64 €** (Rundungsausgleich −0,01 €, ausgewiesen). Gesamt 3,29 €.
- Weil gegen die **Summe der wirksamen Beträge** (nicht gegen rund(bisher × Preis)) gerechnet wird, gleichen sich verworfene Vorbereitungen, Stornos, Korrekturen mit Freigabe und jede Abrechnungsreihenfolge selbst aus.
  - Eine verworfene Reservierung ist nicht mehr wirksam.
  - Eine Freigabe erhält den Betrag Σ wirksam vorher − rund(Menge nachher × Preis).
  - Eine Ersatzrechnung übernimmt die Beträge.
- **Nachlass/Aufschlag je Quelle** ebenso: Anteil dieser Abrechnung = rund(Faktor × Σ wirksame Normalpositionswerte der Quelle nachher) − Σ bereits wirksame Nachlasszeilen der Quelle.
- Ausgleich sichtbar: Weicht ein Zeilenbetrag von Menge × EP ab, zeigt die Zeile „inkl. Rundungsausgleich ±0,01 €“.
- Abweichungen der externen Buchhaltung: Differenzarten aus 5.3.1 (Rundungsdifferenz bis 0,05 €).
- Dezimalarithmetik: `BigDecimal`, HalfUp, keine Fließkommazahlen.

### 4.7 Bedarfs-, Alternativ- und Pauschalpositionen; nach Vertrag (D6, D7)

- **Bedarf:** abrechenbar nach Aufmaß zum EP, ohne Mehrmengenentscheidung, ohne Nachlass.
- **Alternative:** abrechenbar und prognosewirksam erst nach der einmaligen Bestätigung „Beauftragung bestätigt“ (Entscheidung `alternative/commissioned`, 5.5.1).
- **Pauschale / nach Vertrag:** nur für Positionen ohne Aufmaß. Die erbrachte Menge (auch Teilmenge) wird ausdrücklich bestätigt; die Bestätigung ist die Abrechnungszeile mit `pricing_basis = contract` (5.5.2).
  - **Späteres erstes Aufmaß:** Ausgeführt ist dann das Aufmaß. Bereits nach Vertrag verbrauchte Mengen bleiben Verbrauch.
  - Beispiel: 100 m nach Vertrag abgerechnet, später 110 m aufgemessen → 100 m abgerechnet, verfügbar 0, **10 m Mehrmenge ungeklärt**.
  - Umgekehrt: 100 m nach Vertrag abgerechnet, später 90 m aufgemessen → Kapazität 90, verbraucht 100 → **Überabrechnung 10 m** (Handlungsbedarf, Korrektur mit Freigabe nach 5.5.3).
  - Ab dem ersten Aufmaß ist „nach Vertrag“ für die Position nicht mehr wählbar.
- **Negative Positionen:** mit Vorzeichen; eine Abrechnung darf in Summe nicht negativ werden.

### 4.8 Abschlags-, Teil-, kumulierte und Schlussrechnung (D11)

| Art | Verbraucht Mengen | Bemerkung |
|---|---|---|
| Abschlag (`progress`) | nein | Betrag; Verrechnung erst durch `progress_deduction` [Bestand] |
| Teilrechnung (`partial`/`invoice`) | ja, Zuwachs | Standard in 5.5.2 |
| Kumulierte Rechnung | ja, **nur Zuwachs** | Darstellung „Gesamtstand − bisher berechnet“ |
| Schlussrechnung (`final`) | ja, Rest | Umgesetzt in Phase 5.6 (`BILLING_CONCEPT.md` Abschnitt 30): Vorschlag aller verfügbaren Aufmaßbeiträge und Rapportleistungen, ohne „Nach Vertrag“; Abschlagsverrechnung |

**Extern kumulierte Rechnung:** Neue Felder an `billings` (5.5.2):
- `cumulative_net_total`: ausgewiesener Gesamtleistungsstand;
- `cumulative_previous_net_total`: berücksichtigte frühere Rechnungsbeträge.

`external_net_total` bleibt der **aktuelle Rechnungsbetrag** und wirkt allein als Erlös. Prüfregel: Gesamtstand − frühere = aktueller Betrag; eine Abweichung wird über die Differenzarten eingeordnet. Die Zuordnung übernimmt nur noch nicht verbrauchte Mengen („Gesamtstand übernehmen“ = Gesamtstand − bereits verbraucht).

## 5. Datenmodell (eine additive Migration je Teilphase)

### 5.1 Neue Tabelle `order_quantity_decisions` (5.5.1, Migration `0073`)

| Spalte | Inhalt |
|---|---|
| `id`, `order_id` | |
| `target_source_type`, `target_source_id`, `target_node_id` | Positionsschlüssel |
| `position_number`, `short_text`, `unit`, `contract_unit_price` | Snapshot zur Nachvollziehbarkeit im Verlauf |
| `kind` | `overrun` · `shortfall` · `alternative` |
| `decision` | overrun: `contract_price` · `deviating_price` · `addendum` · `not_charged` · `pending` · `withdrawn`; shortfall: `execute` · `reduced_complete` · `omitted` · `position_omitted` · `pending`; alternative: `commissioned` · `withdrawn` |
| `quantity` | Pflicht > 0 außer bei `withdrawn`, `execute`, `commissioned` |
| `unit_price` | nur und Pflicht bei `deviating_price` (≥ 0) |
| `change_order_id` | bei `addendum`: verknüpfter Nachtrag (Wurzel der Revisionskette) |
| `addendum_id`, `addendum_node_id` | bei `addendum`: Zielposition im angenommenen Nachtrag (`order_addenda`) |
| `write_off_billing_id` | bei `not_charged`: die in derselben Transaktion gebuchte Ausbuchung (Pflicht) |
| `measurement_id` | Anlass, z. B. Wiederaufnahme beim Aufmaßabschluss |
| `agreement_reference` | optional: Vereinbarung mit dem Kunden |
| `reason` | Pflicht außer bei `contract_price`, `execute`, `commissioned` |
| `supersedes_id` | abgelöste Entscheidung (UNIQUE: genau eine Nachfolgerin) |
| `user_id`, `created_at` | |

- Trigger: kein `UPDATE`; kein `DELETE` außer bei der Systembereinigung.
- `INSERT` ist gesperrt bei kaufmännisch abgeschlossenem Auftrag (`calight_order_billing_closed`).
- Eine Ablösung muss dieselbe Position und Art betreffen und darf noch nicht abgelöst sein (`calight_quantity_decision_invalid`).
- „Aktiv“ heißt: nicht abgelöst.
- **`billing_lines.quantity_decision_id`** (nullable) kennzeichnet bereits in 5.5.1 Ausbuchungszeilen einer Mehrmenge. In 5.5.2 belastet eine Abrechnungszeile damit den Topf dieser Entscheidung.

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

- Kennzahlen für Angebotsaufträge: fünf Kacheln im Reiter „Abrechnung“, weitere Werte in den Berechnungsdetails (D13, entschieden in 5.5.5, siehe 25.5).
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

### 8.6 Rechnungen ohne vollständige Leistungszuordnung (D15)

Vor dem Vorbereiten einer weiteren Abrechnung mit Positionen zeigt der Dialog:
- jede betroffene Rechnung mit Nummer, Datum und noch nicht zugeordnetem Betrag;
- mögliche Überschneidungen: Positionen, deren verfügbare Menge im Wert des nicht zugeordneten Betrags liegt;
- die Aktion „Jetzt zuordnen“ (5.5.4; bis dahin der Hinweis auf die Rapportzuordnung bzw. die Rechnung).

| Lage | Verhalten |
|---|---|
| nur ungeklärte Überschneidung | Vorbereiten nach Bestätigung; Eintrag im Abrechnungsverlauf mit den betroffenen Rechnungen |
| eindeutig festgestellte Doppelabrechnung (Zuordnung belegt dieselbe Menge, Kapazität überschritten) | **gesperrt** (I3) |

## 9. Abschlussregeln und weitere Grenzen

### 9.1 Operativer und kaufmännischer Abschluss (3.3)

| Situation | Operativer Abschluss | Kaufmännischer Abschluss | ab |
|---|---|---|---|
| Vorbereitete Abrechnung (Reservierung) | Hinweis | **gesperrt** [Bestand E6] | Bestand |
| Tatsächliche Überabrechnung | Hinweis | **gesperrt**, bis fachlich bereinigt | 5.5.3 |
| Ungeklärte Mehrmengen und Mehrmengen in Klärung | Hinweis | **gesperrt**: ausdrückliche Mengenentscheidung erforderlich | 5.5.1 |
| Vorgesehener oder unwirksamer Nachtragsübertrag | Hinweis | **gesperrt**: Übertrag wirksam machen oder neu entscheiden | 5.5.1 |
| Konflikt aus Aufmaßkorrektur (gekürzte Ausbuchung oder Übertrag) | Hinweis | **gesperrt**, bis die Entscheidung angepasst ist | 5.5.1 |
| Abrechnungsentwurf | – | **gesperrt**: fertigstellen oder löschen (geändert in 5.5.5, vorher bestätigbar) | 5.5.5 |
| Abrechenbare, nicht abgerechnete Aufmaß- und Rapportleistungen | – | **gesperrt**: abrechnen oder „Nicht berechnen“ (geändert in 5.5.5); bei deaktiviertem Modul Hinweis | 5.5.5 |
| Offene Restleistungen ohne Mindermengenentscheidung | Bestätigung („noch auszuführen“) | Bestätigung + Begründung | 5.5.5 |
| Rechnung mit offener Leistungszuordnung | – | **gesperrt**: zuordnen oder „Zuordnung vollständig“ bestätigen (geändert in 5.5.5); „keine Zuordnung erforderlich“ ist erledigt | 5.5.5 |
| Nicht eingeordnete Rechnungsdifferenz | – | **gesperrt**: einordnen | 5.5.5 |
| Fehlendes Rechnungs-PDF | – | Hinweis | 5.5.5 |
| Abschläge ohne Schlussrechnung | – | Hinweis | 5.5.5 |
| Nicht berechnete / entfallene Leistungen, akzeptierte Abweichungen, entschiedene Mengen | – | erledigt, keine Meldung | 5.5.5 |

Eine allgemeine Bestätigung lässt ungeklärte Mengen oder Überabrechnungen nie verschwinden. Sie sind keine „offenen Vorgänge“, die man bestätigen kann, sondern Sperren mit Lösungsweg (Direktlink ins Leistungsverzeichnis). Es gibt keinen automatischen Statuswechsel; operativer und kaufmännischer Abschluss bleiben getrennt.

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
  - Folge: Im Praxisfall sinkt „jetzt abrechenbar“ auf 4.481,88 €, bis entschieden wird. Die Prognose zeigt 4.936,08 € + „möglich 467,26 €“ (D4).
- Bestehende Rechnungen ohne Positionszuordnung bleiben unverändert (8.6).
- Bestehende Ausbuchungen „Betrag gegen den Vertrag“ wirken weiter wie bisher (Restwert).
- Archivierte Aufmaß- und Belegdokumente bleiben unverändert. `OrderProgress` behält alle bisherigen Felder.
- Migrationen sind nur additiv: zwei neue Tabellen, eine Schwestertabelle, nullable Spalten und Trigger. Daten werden nicht umgeschrieben.

---

## 12. Praxisfall AU202612001 (korrigiert am 21.12.2026)

Tatsächliche Mengen. Die frühere Annahme, beide Mehrmengen stammten aus AM2, war falsch.

| Pos. | V | AM1 | AM2 | A | EP | innerhalb | Mehr | offen |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| 1.01 | 1 | 1 | 0 | 1 | 375,00 | 375,00 | – | – |
| 1.02 | 100 | 50 | 50 | 100 | 9,65 | 965,00 | – | – |
| 1.03 Unterputzdosen | 54 | 30 | 42 | 72 | 16,82 | 908,28 | 18 Stk = 302,76 (aus AM2) | – |
| 1.04 Schutzrohr | 80 | 20 | 0 | 20 | 5,93 | 118,60 | – | 60 m = 355,80 |
| 2.01 NYM-J 3×1,5 | 300 | 350 | 0 | 350 | 3,29 | 987,00 | 50 m = 164,50 (aus AM1) | – |
| 2.02 | 60 | 0 | 60 | 60 | 3,88 | 232,80 | – | – |
| 2.03 | 140 | 0 | 140 | 140 | 3,88 | 543,20 | – | – |
| 2.04 NYM-J 5×2,5 | 20 | 0 | 0 | 0 | 4,92 | – | – | 20 m = 98,40 |
| 2.05 | 1 | 1 | 0 | 1 | 352,00 | 352,00 | – | – |
| **Summe** | | | | | | **4.481,88** | **467,26** | **454,20** |

| Aufmaß | Gesamt | innerhalb | Mehrmenge |
|---|---:|---:|---:|
| AM202612001 | 2.984,20 | 2.819,70 | 2.01: 50 m = 164,50 |
| AM202612002 | 1.964,94 | 1.662,18 | 1.03: 18 Stk = 302,76 |
| kumuliert | 4.949,14 | 4.481,88 | 467,26 |

- Vertragswert 4.936,08 €; Fortschritt 4.481,88 / 4.936,08 = 90,80 %.
- Kein Angebotsnachlass, daher keine Rundungsabweichung.
- **Herkunft der Mehrmenge:** Sie entsteht in dem Beitrag, der die vereinbarte Menge überschreitet. Bei 1.03 liefert AM2 zuerst 24 Stk innerhalb und dann 18 Stk Mehrmenge.
- Damit trägt **jedes Aufmaß seine eigene Mehrmenge**, und sein Abrechnungsstand zeigt sie (6.2).

| Szenario | Anerkannt | Ungeklärt / möglich | Bereinigter Auftragswert | Prognose | Jetzt abrechenbar² |
|---|---:|---:|---:|---:|---:|
| **A** beide ungeklärt | 0,00 | 467,26 | 4.936,08 | 4.936,08 + möglich 467,26 | 4.481,88 |
| **B** beide zum Vertragspreis | 467,26 | 0,00 | 4.936,08 | 5.403,34 | 4.949,14 |
| **C** nur 1.03 anerkannt | 302,76 | 164,50 | 4.936,08 | 5.238,84 + möglich 164,50 | 4.784,64 |
| **D** 1.03 Vertragspreis, 2.01 zu 3,00 €/m | 452,76 | 0,00 | 4.936,08 | 5.388,84 | 4.934,64 |
| **E** 1.03 über angenommenen Nachtrag N1 (18 Stk à 16,82) | 0,00 (Übertrag) | 164,50 | 5.238,84¹ | 5.238,84 + möglich 164,50 | 4.784,64 |
| **F** Rest wird ausgeführt (+60 m 1.04, +20 m 2.04), mit B | 467,26 | 0,00 | 4.936,08 | 5.403,34 | 5.403,34; Fortschritt 100 % |
| **G** Rest entfällt (1.04: 60 m, 2.04: 20 m), mit B | 467,26 | 0,00 | **4.481,88** | **4.949,14** | 4.949,14; bereinigter Fortschritt 100 %, Vertrag 4.936,08 unverändert |

¹ Aktueller Auftragswert mit N1. Innerhalb des erweiterten Vertrags 4.784,64 €, Fortschritt 4.784,64 / 5.238,84 = **91,33 %**. 1.03 ohne Mehrmenge; N1 ausgeführt 18 Stk durch Übertrag, physisch weiterhin in AM2. Aufgemessen bleibt 4.949,14 €.
² Ab 5.5.2.

**H – erst AM1, dann AM2:**

| Schritt | A (ungeklärt) | B (anerkannt) |
|---|---|---|
| Abrechnung aus AM1 | 2.819,70 € (2.01: 300 m); AM1 „teilweise abgerechnet · Mehrmenge ungeklärt“ | 2.984,20 €; AM1 „abgerechnet“ |
| Abrechnung aus AM2 | 1.662,18 € (1.03: 24 Stk); AM2 „teilweise abgerechnet · Mehrmenge ungeklärt“ | 1.964,94 €; AM2 „abgerechnet“ |
| Summe | 4.481,88 € | 4.949,14 € |

**I – beide gemeinsam:** 4.481,88 € (A) bzw. 4.949,14 € (B), centgleich mit H.

**J – Teilmengen (B):**
- 2.01: 200 m = 658,00 € (Vertragstopf), danach 100 m = 329,00 € und die anerkannte Mehrmenge 50 m = 164,50 €.
- 1.02: 30 m aus AM1 = 289,50 €, danach 70 m = 675,50 €. Summe 965,00 € = Gesamtabrechnung (I11).

**K – Verwerfen:** Die Reservierung wird frei, die Nummer bleibt [Bestand]. Ein später vorbereiteter Teil berechnet seinen Betrag gegen die dann wirksamen Beträge (4.6).

**L – Korrekturaufmaß −10 m auf 2.01 nach Abrechnung von 350 m (B):**
- A = 340, Mehrmenge 40. Die Anerkennung über 50 wird nach 4.2 auf 40 gekürzt.
- Abgerechnet sind 350, also **Überabrechnung 10 m = 32,90 €**.
- Lösung: Korrektur mit Freigabe 10 m (5.5.3). Danach Erlös 4.916,24 €, Prognose 5.370,44 €.
- Werden später +10 m **neu** ausgeführt, sind sie ungeklärt; als **Gegenkorrektur** gilt wieder die Anerkennung über 50.

**M – Abschlag 2.000 €:**
- ausgeführt, nicht mengenbezogen abgerechnet: 4.481,88 €;
- nach Abschlagsverrechnung abrechenbar: 2.481,88 €;
- verbleibender finanzieller Vertragswert: 2.936,08 €;
- verbrauchte Mengen: 0.

**N – Storno und Ersatz:** Die Rechnung aus AM1 (2.984,20 €) wird storniert und ersetzt. Zeilen und Anteile gehen atomar über; AM1 bleibt „abgerechnet“, der Erlös bleibt unverändert.

**O – Externe Rechnung 4.900,00 € nachträglich zuordnen:**
- Im Fall A sind 4.481,88 € zuordenbar → „teilweise zugeordnet, 418,12 € offen“.
- Nach B werden die Mehrmengen zugeordnet; zugeordnet sind dann 4.949,14 €. Die Differenz von 49,14 € wird nach D14 eingeordnet, nie automatisch als Nachlass.
- Der Erlös bleibt 4.900,00 €.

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

## 15. Implementierungsphasen (verbindlich, D18)

| Phase | Inhalt | Migration |
|---|---|---|
| **5.5.1** Mengenmodell und Mengenentscheidungen | `order_quantity_decisions`, `Domain\Order\QuantityLedger`, Erweiterung `OrderProgress`, Entscheidungsdialoge im LV, Sammelanerkennung, Nachtragsübertrag mit Verknüpfung, „nicht berechnen“ über die bestehende Ausbuchung, Wiederaufnahme beim Aufmaßabschluss, Prognose und bereinigter Auftragswert, Handlungsbedarf, Abschlusssperre für ungeklärte Mengen | 0073 |
| **5.5.2** Abrechnung aus Aufmaßen | Positionszeilen, Töpfe, Anteile, Dialog „Leistungen abrechnen“, Reservierung und Trigger, kumulative Rundung, nach Vertrag, gemischte Quellen, kumulierte Rechnungen (D11), Prüfung D15; **mit vollständigem Doppelabrechnungsschutz** einschließlich der Überabrechnungsanzeige nach Korrekturaufmaßen (auch vor 5.5.3) | ja |
| **5.5.3** Korrekturaufmaße und Positionsfreigaben | Abschlussprüfung gegen Verbrauch, Positionsfreigaben, Storno/Ersatz mit Anteilen, Abschlusssperre bei Überabrechnung | ja |
| **5.5.4** Nachträgliche Leistungszuordnung | `billing_position_allocations`, Dialog, Differenzen (D14) | ja |
| **5.5.5** Auftragsabschluss, Handlungsbedarf | Abschlussprüfung 9.1/25, D13 entschieden, „Nicht berechnen“ für Aufmaßleistungen | ja (0077) |
| **5.5.6** Integrationstests und Praxisabnahme | Szenarien A–O, durchgängige Abläufe (25.8) | – |

## 16. Entscheidungsstand

Alle Entscheidungen D1–D18 sind getroffen (Abschnitt 0). Neue offene Punkte werden hier gesammelt.

## 17. Umsetzung Phase 5.5.1

Stand: umgesetzt, PHP-Tests stehen auf OMV aus. Umfang: Mengenmodell und kaufmännische Mengenentscheidungen. Noch keine Abrechnung aus Aufmaßen (5.5.2), kein „Jetzt abrechenbar“.

### 17.1 Datenmodell (Migration 0073)

- `order_quantity_decisions` (Schwestertabelle, D12): Entscheidungen werden nur hinzugefügt. Jede Zeile gehört zu genau einer Position (`target_source_type/id/node_id`), einer Art (`overrun`, `shortfall`, `alternative`) und einer Menge (D2).
- Eine Änderung ist eine neue Entscheidung mit `supersedes_id`; jede Entscheidung hat höchstens eine Nachfolgerin (UNIQUE).
- `after_measurement_id` ordnet die Entscheidung hinter das zuletzt abgeschlossene Aufmaß ein. `basis_quantity` hält die damals ausgeführte Menge fest.
- Für Überträge in Nachträge: `change_order_id` (Nachtragsangebot) sowie `addendum_id` und `addendum_node_id` (Position im angenommenen Nachtrag).
- `write_off_billing_id` verweist auf die Ausbuchung bei „Nicht berechnen“. `measurement_id` wird bei Wiederaufnahmen gesetzt.
- Trigger: keine Änderung und kein Löschen (außer bei der Systembereinigung). Kein Anlegen bei kaufmännisch abgeschlossenen Aufträgen. Bezugsprüfungen für Vorgänger, Aufmaß, Nachtrag, Nachtragsstand und Ausbuchung.
- CHECKs: erlaubte Entscheidungen je Art; Menge gesetzt genau dann, wenn die Entscheidung eine Menge hat; Einheitspreis nur bei „anderer Preis“; Begründungspflicht außer bei Vertragspreis, „Noch auszuführen“ und Beauftragung.
- `billing_lines.quantity_decision_id`: kennzeichnet Belegzeilen zu einer Mengenentscheidung, ohne Fremdschlüssel.
- Bestehende Daten werden nicht verändert. Technisch bestätigte Mehrmengen (`overrun_confirmed`) gelten weiterhin als ungeklärt.

### 17.2 Berechnung

- `QuantityLedger` ist eine reine Berechnung ohne Speicherung. Es spielt je Position die abgeschlossenen Aufmaße (in Abschlussreihenfolge) und die Entscheidungen als Ereignisfolge ab und wendet dabei folgende Regeln an:
  - Kürzung bei sinkender Mehrmenge: „In Klärung“ zuerst, dann die jüngste Entscheidung.
  - Eine Gegenkorrektur (positive Menge in einem Korrekturaufmaß) stellt Kürzungen wieder her, jüngste zuerst.
  - Neue Leistung aus regulären Aufmaßen ist ungeklärt.
  - Wirksame Überträge (verknüpfte Position eines angenommenen Nachtrags) verschieben die Menge zur Nachtragsposition.
  - Entfall wirkt höchstens bis zum offenen Rest.
  - Konflikte: Kürzung einer Ausbuchung, Kürzung eines Übertrags, abgelehnter Nachtrag, Wiederaufnahme.
- `OrderProgress::calculate(..., $ledger)` (kaufmännische Sicht) liefert:
  - Mehrmengen: anerkannt (Vertrags-EP mit anteiligem Nachlass, abweichender EP ohne), ungeklärt, in Klärung, Übertrag ausstehend, nicht berechnet;
  - Auftragswert: entfallen, bereinigter Auftragswert, bereinigter Fortschritt;
  - Prognose = bereinigter Auftragswert + anerkannte Mehrmengen + ausgeführte Bedarfspositionen + bestätigte Alternativen (D4, D7);
  - „Möglich“ = ungeklärt + in Klärung + Übertrag ausstehend;
  - Kennzeichen und Zähler je Position.
- Ohne Ledger (Monteure, Aufmaß-PDFs, Aufmaßdetail) bleibt die bisherige technische Sicht unverändert, einschließlich der technischen Prognose.
- Stichtag und „bis Aufmaß“ berücksichtigen nur Entscheidungen, die hinter einem enthaltenen Aufmaß eingeordnet sind.

### 17.3 Dienste und Schnittstellen

- `QuantityDecisionService` mit den Routen unter `/api/billings/order/{id}` (Rechte wie Abrechnungen: `billing.read` bzw. `billing.write` jeweils mit `commercial.read`; Schreiben nur bei aktivem Modul):
  - `GET …/quantities`: Mengenstand je Position, Prüfwert, Nachträge, Nachtragspositionen;
  - `POST …/quantity-decisions`: eine Entscheidung, mit `dryRun` als Probelauf mit Vorher/Nachher;
  - `POST …/quantity-decisions/recognize`: Sammelanerkennung zum Vertragspreis.
- Prüfungen: Menge höchstens gleich der ungeklärten Menge (beim Ändern zuzüglich der bisherigen Menge); höchstens drei Nachkommastellen.
- Veraltete Dialoge werden über den Prüfwert je Position erkannt (409). Bereits abgelöste Entscheidungen werden abgewiesen (409).
- „Nicht berechnen“ bucht über `BillingService::writeOffOverrun` eine Ausbuchung mit Positionszeile (Wirkung „nicht berechnet“, `quantity_decision_id`) in derselben Transaktion.
  - Ändern ist nur über „Ausbuchung aufheben“ möglich. Das Aufheben legt automatisch „Entscheidung aufgehoben“ an; die Menge ist danach wieder ungeklärt.
  - Nicht berechnete Mehrmengen mindern den verbleibenden Vertragswert nicht (`overrunWaivedNetTotal`).
- Übertrag in einen Nachtrag: Statusfolge „vorgesehen“ → Entwurf/abgegeben → „angenommen – Position verknüpfen“ → „wirksam“, im Ablehnungsfall Konflikt mit neuer Entscheidung.
  - Ein neuer Nachtrag wird über die bestehende Nachtragsanlage als leerer Entwurf angelegt und im Angebotseditor bearbeitet.
  - Keine Vorbelegung, der Angebotseditor bleibt unverändert (D16).
- Wiederaufnahme (4.5): `MeasurementService::complete` meldet `resumptions` und verlangt `confirmResumption` (nur mit `billing.write`). Danach entsteht eine neue Entscheidung mit dem verbleibenden Entfall bzw. „Noch auszuführen“.
- Kaufmännischer Abschluss (9.1): gesperrt bei ungeklärter Mehrmenge, Mehrmenge in Klärung, offenem Übertrag, Mindermenge in Klärung und Mengenkonflikten. Diese Sperre ist nicht bestätigbar.

### 17.4 Oberfläche

- Leistungsverzeichnis:
  - kompakte Chips in der Spalte „Mehrmenge“;
  - in der Detailzeile die Entscheidungen (mit „Ändern“), Aktionen, Konflikte und der Verlauf (Art, Entscheidung, Menge, EP alt/neu, damals ausgeführte Menge, Nachtrag, Ausbuchung, Benutzer, Zeit, Begründung, Vereinbarung);
  - Filtergruppe „Mengenentscheidungen“;
  - Sammelaktion „Ausgewählte Mehrmengen anerkennen …“ mit Übersicht.
- Dialoge (`order-quantities.js`) mit vorbelegter ungeklärter Menge, Teilmengen, Live-Betrag und Vorher/Nachher aus dem Probelauf.
- Übersicht:
  - Kennzahl „Prognose“ mit anerkannten Mehrmengen, Entfall und „möglich“;
  - Handlungsbedarf für ungeklärte Mehrmengen, Mengen in Klärung, Konflikte, ausstehende Überträge und Alternativen ohne Beauftragung;
  - Analysebereich mit anerkannten, möglichen, nicht berechneten und entfallenen Werten sowie dem bereinigten Auftragswert.
- Aufmaß: Bestätigungsdialog für die Wiederaufnahme.

### 17.5 Abweichungen und offene Punkte

- D13: „Jetzt abrechenbar“ erscheint erst mit 5.5.2. Bis dahin gibt es fünf Kennzahlen.
- D16: Die Vorbelegung einer Nachtragsposition ist nicht umgesetzt; manuelle Anlage und Verknüpfung genügen (siehe 17.3).
- Bestandsaufträge mit technisch bestätigten Mehrmengen sind bis zur Entscheidung „ungeklärt“. Der kaufmännische Abschluss solcher offenen Aufträge ist dadurch gesperrt, bis entschieden wurde; die Sammelanerkennung hilft dabei.
- Der verbleibende Vertragswert der Abrechnung wird wie bisher nicht negativ dargestellt. Die zweistufigen Restwerte aus 4.3 folgen mit 5.5.2.

## 18. Umsetzung Phase 5.5.2

### 18.1 Zuordnungsmodell

- **Preisgrundlage (Topf):** je Position ein Vertragstopf (`<key>#contract`) und je abweichender Preisentscheidung ein eigener Topf (`<key>#d:<Entscheidung>`). Zum Vertragspreis anerkannte Mehrmengen gehören zum Vertragstopf (gleicher Preis, gemeinsame Rundung nach D10). Überträge zählen auf den Vertragstopf der Nachtragsposition.
- **Kapazität:** Normalposition mit Aufmaß = innerhalb des Vertrags + zum Vertragspreis anerkannte Mehrmenge; ohne Aufmaß = vereinbarte Menge („nach Vertrag“, nur mit Bestätigung); Bedarfs- und beauftragte Alternativpositionen = aufgemessene Menge; abweichender Preis = Entscheidungsmenge.
- **Segmente:** Aufmaßbeiträge werden in der festen Abschlussreihenfolge (`measurements.completion_sequence`) zugeordnet: zuerst „innerhalb“, danach anerkannt zum Vertragspreis, abweichende Preise, Überträge, nicht berechnet, Übertrag offen, in Klärung, Rest ungeklärt. Nur Segmente mit Topf sind abrechenbar.
- **Verbrauch:** vorbereitete Positionszeilen reservieren, erfasste rechnen ab, „nicht berechnet“ verzichtet; Freigaben aus Korrekturen erhöhen die Verfügbarkeit wieder. Entwürfe reservieren nichts.
- **Anteile:** `billing_measurement_shares` verankert jede Positionszeile auf (Ursprungsaufmaß, Position). Korrekturaufmaße werden beim Ursprung abgerechnet.
- **Rundung (D10):** Betrag je Zeile = round((bisher + neu) × Preis) − bisheriger Betrag desselben Topfs; Nachlass je Quelle kumulativ als systemverwaltete Zeile `amount_correction` mit Bezug auf die Quelle.

### 18.2 Datenbankschutz (Migration 0074)

`completion_sequence` (Backfill in alter Reihenfolge, unveränderlich), `billing_lines.pricing_basis`, `billing_releases.quantity_decision_id`, `billings.cumulative_net_total`/`cumulative_previous_net_total` (D11, noch ohne Oberfläche), Tabelle `billing_measurement_shares` mit Triggern: gültige Anteile, keine Änderung, Löschen nur im Entwurf bzw. per Kaskade, Kapazitätsprüfung beim Wechsel Entwurf → vorbereitet/erfasst (`calight_position_overbilled`, HTTP 409). Alle Trigger respektieren `system_purge_guard`; die Tabelle ist im Bereich „Abrechnungen“ des SystemPurgePlanners registriert.

### 18.3 Oberfläche

- Dialog „Leistungen abrechnen“ (`order-services.js`): Umfang alle / bestimmte Aufmaße / bis Aufmaß / bis Stichtag / nach Vertrag, Ansichten Aufmaße und Leistungsverzeichnis mit gemeinsamer Auswahl, exakte Live-Summe, Ziel „Neuer Entwurf“ oder bestehender Entwurf. Ein Entwurf entsteht erst beim Bestätigen.
- Einstiege: Kennzahl „Jetzt abrechenbar“ und Handlungsbedarf, Aufmaßbereich (gesamt und je Aufmaß), Leistungsverzeichnis (Werkzeugleiste und Position), Aufmaßseite (kompakter Abrechnungsstand + „Abrechnung vorbereiten“), globale Aufmaßliste (Spalte „Abrechnungsstand“ mit „Abrechnen“), Abrechnungseditor („Aufmaßleistungen übernehmen“).
- Editor: Positionszeilen mit Herkunft (Titel, Quelle, Preisgrundlage, Aufmaße), Einheit und Preis geschützt, Menge und Text änderbar (Umverteilung der Anteile: kürzen von neu nach alt, erweitern von alt nach neu); Nachlasszeilen automatisch; Konflikte mit „Auf verfügbare Mengen kürzen“. Leistungszeitraum nur aus tatsächlichen Leistungszeiträumen, sonst Hinweis.
- Altrechnungen ohne Leistungszuordnung (D15) erzeugen beim Auswählen und Vorbereiten eine Warnung.

### 18.4 Bewusste Abweichungen und offene Punkte

- Filter nach Abrechnungsstand in der globalen Aufmaßliste und die Auftragsauswahl im globalen Abrechnungsbereich sind noch nicht umgesetzt; die Spalte und die Direktaktion sind vorhanden.
- Kumulative Fremdrechnungen (D11): Spalten angelegt, Erfassung und Anzeige folgen mit 5.5.3.
- Positionsfreigaben über Korrekturen (Spalte `quantity_decision_id`) und `billing_position_allocations` folgen mit 5.5.3 bzw. 5.5.4.
- Die Kapazitätsprüfung in der Datenbank berücksichtigt Korrekturen erster Ebene; tiefere Ketten prüft der Service.

## 19. Umsetzung Phase 5.5.2.1

### 19.1 D6 – „Nach Vertrag“
- Nach Vertrag ist eine Position nur abrechenbar, solange sie keinen abgeschlossenen Aufmaßbeitrag mit einer Menge ungleich null hat. Leere Aufmaßzeilen (Menge 0) zählen nicht als aufgemessen.
- Die Vertragskapazität ist `max(vereinbarte Menge − ausgelassene Menge, 0)`; ausgelassene Mengen sind nie nach Vertrag abrechenbar.
- Sind alle Vertragspositionen aufgemessen, zeigt die Auswahl: „Alle Vertragspositionen wurden bereits aufgemessen. Die Abrechnung erfolgt über die vorhandenen Aufmaße.“
- Nach Vertrag verlangt eine ausdrückliche Bestätigung (`confirmContract`), legt kein Aufmaß an und kann die verfügbare Menge nicht überschreiten. Der Server prüft jede Übernahme erneut.
- Wird eine nach Vertrag berechnete Position später aufgemessen, werden die verbrauchten Mengen ohne Aufmaßanteil (`unsharedRoom`) den ältesten Segmenten der Preisgrundlage zugerechnet. Dadurch wird nichts doppelt abgerechnet.

### 19.2 Vertragsmenge und anerkannte Mehrmenge (13.1)
- Innerhalb einer Vertragspreisgrundlage wird immer zuerst die Vertragsmenge und erst danach die anerkannte Mehrmenge verbraucht.
- Jedes Segment führt dazu `withinQuantity`. Die Auswahl zeigt `withinAvailable`; die Zusammenfassung trennt Vertragsleistungen und anerkannte Mehrmengen.
- Abweichende Preise (eigene Entscheidungen) bleiben eigene Preisgrundlagen.

### 19.3 Eindeutigkeit der Anteile (13.2)
- Ein Anteil ist durch (Abrechnungszeile, Segment) eindeutig.
- Ein Segment gehört zu genau einem Ursprungsaufmaß, einer Position und einer Preisgrundlage.
- Dieselbe Preisgrundlage aus verschiedenen Aufmaßen ergibt eine Zeile mit mehreren Anteilen. Verschiedene Preisgrundlagen ergeben immer eigene Zeilen.
- Ein Entwurf kann ein Segment nicht zweimal übernehmen; `draftUsage` rechnet vorhandene Anteile an.
- Parallele Entwürfe sind erlaubt, reservieren aber nichts. Beim Vorbereiten schützt der Kapazitätstrigger (409).

### 19.4 Korrekturketten, Rundung, Restwert (13.3–13.5)
- **Korrekturketten:** Korrekturen werden stets beim Ursprung (`COALESCE(correction_of_id, id)`) abgerechnet. Der Kapazitätstrigger prüft die erste Korrekturstufe; tiefere Ketten sichert die Serverprüfung bei jeder Übernahme und beim Vorbereiten. Ob Ketten tiefer als eine Stufe im Datenbestand vorkommen und der Trigger dafür erweitert werden muss, ist noch nicht durch einen Test abgesichert (offen, siehe 19.9).
- **Rundung:** Es gilt weiter D10, kumulativ je Preisgrundlage, zum Beispiel 2 × 0,50 m × 3,29 € = 1,65 € + 1,64 € = 3,29 €. Verworfene Reservierungen geben Menge und Betrag gemeinsam frei.
- **Restwert:** Der restliche Vertragswert wird für die Anzeige bei null begrenzt. Überabrechnungen und ungeklärte Beträge erscheinen trotzdem gesondert unter „Offene Punkte“.

### 19.5 Leistungsauswahl
- Für Angebots-, Regie- und Mischaufträge gibt es denselben Dialog (`order-services.js`) mit Aufmaßansicht, LV-Ansicht und Rapportansicht.
- Die Auswahl bleibt beim Ansichtswechsel und bei Filtern erhalten.
- Bestehende Entwürfe werden mit Art, Zeitpunkt, Bearbeiter, Anzahl, Betrag und Leistungsanteilen erkannt. Der Dialog bietet „Entwurf öffnen“, „In diesen Entwurf übernehmen“ oder einen neuen Entwurf an.
- Belegart-Vorschlag: Ein vollständiger Auftrag ohne frühere Rechnungen wird als Rechnung vorgeschlagen, Teilmengen oder ein einzelnes Aufmaß als Teilrechnung. Ein bestehender Entwurf behält seine Art. Eine Schlussrechnung wird nie automatisch vorgeschlagen.
- Globaler Einstieg: `GET /api/billings/orders?q=` liefert offene Aufträge (Nummer, Bezeichnung, Objekt, Kunde).

### 19.6 Aufmaßliste
- Der Filter `billing=available|not_billed|partial|prepared|billed|clarification` wird serverseitig vor der Seitenbildung angewendet, sodass Anzahl und Seiten stimmen.
- Der Abrechnungsstand wird je Auftrag einmal je Anfrage berechnet und für die Zeilenanzeige wiederverwendet.

### 19.7 Kumulierte Fremdrechnungen (D11)
- Bei „Kumulierte Rechnung“ werden der Gesamtleistungsstand und die bereits berücksichtigten Rechnungen erfasst. Die Differenz muss exakt dem Nettobetrag entsprechen.
- Als Umsatz zählt nur der Nettobetrag. Der Betrag wird in Erfassung, Detail, Verlauf und Berichtigung angezeigt.
- Die Felder `cumulative_*` stammen aus Migration `0074`; es gibt keine neue Migration.

### 19.8 Leistungsnachweise
- Die Abrechnung zeigt je Aufmaß Nummer, Bezeichnung, Datum, Leistungszeitraum, Positionsanzahl und den dieser Abrechnung zugeordneten Betrag.
- Ist das Aufmaß größer als dieser Betrag, erscheint der Hinweis „Teil von …“.
- Links: Aufmaßnachweis-PDF und bewertetes Aufmaß.
- Ein abrechnungsbezogenes Nachweis-PDF ist für Phase 5.7 vorgemerkt.

### 19.9 Offen aus dem 5.5.2.1-Auftrag
- Mitarbeiterzuordnung als Dialog (2.3).
- Kundenauswahl-Aktionen inline (2.4).
- Vereinheitlichte Abschnittsköpfe und doppelte Trennlinien (2.1/2.2).
- Rapportauswertung als Tabelle mit Leseansicht (10).
- Handlungsbedarf „Abrechnungsentwurf fertigstellen“ (14.2).
- Sammelhinweis zum fehlenden Leistungszeitraum (14.4).
- Ungespeicherte-Änderungen-Warnung über den Editor hinaus (14.6).
- Test und gegebenenfalls Triggererweiterung für tiefe Korrekturketten (13.3).
- Visuelle Prüfung aller Masken.

## 20. Umsetzung Phase 5.5.2.2

### 20.1 Mengenfehler „Faktor 1000“
- **Ursache:** Die frühere Leistungsauswahl (`order-services.js`) las Mengen aus der API (kanonisch mit drei Nachkommastellen, z. B. `"1.000"` = 1) mit einem Parser für deutsche Eingaben. Ein Punkt mit genau drei folgenden Ziffern galt dort als Tausendertrennzeichen, also wurde aus `"1.000"` die Zahl 1000 und aus `"7.500"` die Zahl 7500. Betroffen waren nur die Anzeige, Live-Summen und die vorbelegten Mengen im Browser.
- **Gespeicherte Daten:** Der Server nimmt Mengen nur kanonisch an (`^\d{1,12}(\.\d{1,3})?$`) und prüft jede Übernahme gegen die verfügbare Menge (`take()`, Kapazitätstrigger). Überhöhte Mengen wurden abgewiesen und nicht gespeichert. Gespeicherte Daten sind nach Code-Lage nicht betroffen. Für eine eigene Kontrolle siehe 20.6.
- **Behebung:** `services-model.js` trennt strikt zwei Formate. `apiUnits()` liest nur das API-Format (Punkt als Dezimaltrennzeichen, Abweisung bei unzulässigen Stellen). `inputUnits()` liest nur deutsche Benutzereingaben (Komma als Dezimaltrennzeichen, Punkt als Tausendertrennzeichen nur in gültiger Gruppierung). Intern wird in Tausendsteln gerechnet (BigInt). Es gibt keine Division als Ausweg.
- **Tests:** `tests/js/services-model.test.js` prüft 0; 0,001; 0,125; 0,5; 1; 1,5; 7,5; 16; 20; 72; 100; 350 und „1.000“ als Eingabe 1000, jeweils im API- und Eingabeformat, sowie Übernahme, Live-Summen, Payload und erneutes Laden. `MeasurementBillingTest::testQuantityApiFormatIsNeverThousandsSeparated` deckt die Serverseite ab.

### 20.2 Ablauf und Reiter „Abrechnung“
- **Ablauf:** Auftrag öffnen, abrechenbare Aufmaße und Rapporte sehen, auswählen, Entwurf anlegen und danach prüfen bzw. vorbereiten. Es gibt keine Zwischendialoge und keine Bestätigung; nach dem Anlegen öffnet sich direkt der Editor.
- **Reihenfolge im Reiter:**
  1. Kennzahlen: Aus Aufmaßen, Aus Rapporten, Vorbereitet, Abgerechnet, Jetzt abrechenbar.
  2. „Berechnungsdetails“, aufklappbar: Vertragswert, Prognose und Restwert getrennt von abrechenbaren Beträgen.
  3. „Abrechenbare Leistungen“.
  4. „Abrechnungen und Rechnungen“ mit „Bestehende Rechnung erfassen“ und „Weitere Aktionen“: Freie Abrechnung, Abschlagsabrechnung, Nach Vertrag, Rapportleistungen zuordnen, Nicht berechnen.
  5. „Rechnungsempfänger“.
- **Gleiche Werte überall:** „Jetzt abrechenbar“ ist überall Aufmaße plus Rapporte: in der Auftragsübersicht (Kennzahl und Handlungsbedarf), im Reiter, in der Auswahl und im Editor.

### 20.3 Gemeinsame Auswahl „Abrechenbare Leistungen“
- Es gibt eine Komponente (`CalightServices.mount`) für den Reiter (eingebettet) und den Dialog (Aufmaß, Rapport, Entwurf; Größe `fit`).
- Die Tabelle hat aufklappbare Gruppen „Aufmaße“ und „Rapporte“ mit dreistufigen Kontrollkästchen. Je Nachweis lassen sich die Positionen mit Teilmengen aufklappen. Im Reiter ist nichts vorausgewählt.
- „Weitere Optionen“ bietet LV-Ansicht, „Bis einschließlich Aufmaß“ und „Bis Stichtag“. „Nach Vertrag“ steht separat (D6 unverändert).
- **Fußzeile:** Belegart, Zielentwurf, Anzahl der Aufmaße, Rapporte und Abrechnungspositionen, Gesamt netto, „Entwurf anlegen“ bzw. „In Entwurf übernehmen“.
- **Bestehende Entwürfe:** Überschneidungen werden erkannt; je Nachweis erscheint der Link „In Entwurf enthalten“. Ein Zielentwurf schließt bereits enthaltene Anteile aus, sodass nichts doppelt übernommen wird. Parallele Entwürfe bleiben erlaubt; beim Vorbereiten greift weiter der Konflikt (409).
- **Server:** `POST /api/billings/from-selection` übernimmt Aufmaßanteile (`items`) und Rapportleistungen (`reportIds`, optional `reportItems` mit Teilmengen im API-Format) in einer Transaktion. Rapport-Teilmengen werden gegen die verfügbare Menge geprüft; Positionen ohne Einzelpreis können nur vollständig übernommen werden.
- **Leistungszeitraum:** Kommen die Leistungen aus mehreren Nachweisen, wird der Zeitraum zusammengefasst und einmal genannt (14.4).

### 20.4 Editor und weitere Masken
- Der Editor hat eine einzige Schaltfläche „Leistungen übernehmen“. Der Kopf ist zweizeilig: Belegart und Bezeichnung; darunter Zeitraum, Empfänger mit „+“-Menü und Anschrift.
- Kundenaktionen (anlegen, vorhandenen Kontakt zuordnen) stehen systemweit als „+“-Menü neben dem Auswahlfeld (`partner-picker.js`). Die Funktionen sind unverändert.
- **Ungespeicherte Änderungen:** Interne Links fragen „Speichern und weiter“, „Verwerfen“ oder „Abbrechen“. Schließen und Neuladen deckt `beforeunload` ab.
- **Rapport:** Die Leistungsbewertung ist eine kompakte Tabelle mit Art, Bezeichnung, Menge, Einheit, EP, Abrechnungsart, abrechenbarer Menge, Gesamt netto und Aktionen. Nach dem Abschluss ist sie eine Leseansicht mit denselben Spalten. „Abrechnen“ öffnet die gemeinsame Auswahl mit vorausgewähltem Rapport.
- **Mitarbeiterzuordnung:** Aufbau wie bei Ansprechpartnern: „Zugeordnete Mitarbeiter (n)“, „Zuordnen“, Dialog mit Suche nach Name oder Personalnummer und Mehrfachauswahl. Bereits Zugeordnete werden nicht angeboten.

### 20.5 Gestaltung
- **Doppelte Trennlinien:** Die Ursache war die Unterkante des Bereichskopfs zusammen mit der Oberkante der folgenden Liste. Behoben ist das zentral in `app.css`; zugeklappte Bereiche haben keine Unterkante.
- **Bereichsköpfe:** Links stehen Symbol, Titel, Anzahl und Hinweis, rechts Aktionen. Klicks in den Aktionsbereich eines aufklappbaren Kopfes klappen ihn nicht um (zentral in `calight.js`).

### 20.6 Optionale Datenprüfung (nur lesend)
Diese Abfrage listet Abrechnungszeilen, deren Menge nicht der Summe ihrer Aufmaßanteile entspricht. Zeilen nach Vertrag haben keine Aufmaßanteile und erscheinen nicht. Erwartet ist ein leeres Ergebnis; es wird nichts korrigiert.
```sql
SELECT l.billing_id, l.id, l.quantity, SUM(s.quantity) AS shares
FROM billing_lines l JOIN billing_measurement_shares s ON s.billing_line_id = l.id
GROUP BY l.id HAVING ABS(CAST(l.quantity AS REAL) - SUM(CAST(s.quantity AS REAL))) > 0.0005;
```

### 20.7 Offen
- Test für tiefe Korrekturketten (13.3, Korrektur einer Korrektur über mehrere Stufen) ist weiterhin offen.
- Die visuelle Prüfung erfolgte mit den echten Komponenten und Testdaten in einer lokalen Prüfumgebung, nicht in der laufenden Installation.

## 21. Umsetzung Phase 5.5.2.3

### 21.1 Fehlende Aufmaßnachweise in gemischten Entwürfen
- **Ursache:** `fromWorkReports` hat beim Ergänzen eines bestehenden Entwurfs alle Zeilen per `replaceLines` neu geschrieben. Das `DELETE` auf `billing_lines` löscht per `ON DELETE CASCADE` die `billing_measurement_shares` der vorhandenen Aufmaßzeilen. Die Zeilen und Beträge blieben sichtbar, aber:
  - der Leistungsnachweis des Aufmaßes fehlte;
  - beim Vorbereiten wären die Aufmaßmengen nicht reserviert worden.
- **Betroffen:** `POST /api/billings/from-selection` mit Aufmaßen und Rapporten (Phase 5.5.2.2) sowie das Ergänzen von Rapporten in einen Entwurf mit Aufmaßzeilen.
- **Behebung:** Neue Rapportzeilen werden nur angefügt (`BillingRepository::appendLines`); vorhandene Zeilen und Anteile bleiben unberührt.
- **Schutz für bestehende Entwürfe:** Es gibt keine automatische Korrektur. Ein Entwurf mit Aufmaßzeilen ohne Anteile (`pricing_basis = 'measured'`) zeigt einen Konflikthinweis. Das Vorbereiten wird mit dem Grund und dem Ausweg abgewiesen: Position entfernen und über „Leistungen übernehmen“ neu übernehmen.
- **Nur lesende Prüfung:**
  ```sql
  SELECT b.id, b.status, b.title, l.id AS line_id, l.description
  FROM billing_lines l JOIN billings b ON b.id = l.billing_id
  WHERE l.pricing_basis = 'measured'
    AND NOT EXISTS (SELECT 1 FROM billing_measurement_shares s WHERE s.billing_line_id = l.id);
  ```

### 21.2 Auftragsprognose
**Änderung gegenüber 5.5.1:** Die Prognose schließt jetzt zusätzlich abrechenbare Rapportleistungen ein.

Prognostizierter Auftragswert = `forecastValue` (Vertragsgrundlage inkl. Nachträge, Bereinigung, anerkannte Mehrmengen und abweichende Preise, Regeln wie bisher) + `workReportBilling.totals.forecastAmount`.

Für `forecastAmount` gilt je Rapport:
- gültige Fassung: abrechenbarer Anteil, d. h. die Arten „Nach Aufwand“ und „Pauschal“ mit der abrechenbaren Menge;
- ersetzte Fassung: nur bereits Reserviertes oder Abgerechnetes;
- abzüglich Ausbuchungen;
- nicht berücksichtigt werden „Im Auftrag enthalten“, Gewährleistung, Kulanz, interne Leistungen und reine Leistungsnachweise.

Der Wert hängt nicht vom Abrechnungsfortschritt ab: Entwurf, Vorbereiten und Rechnungserfassung verändern ihn nicht.

Praxisfall: 4.936,08 + 467,26 + 350,00 = 5.753,34 €.

Verwendet wird die Prognose in der Auftragsübersicht (Kennzahl und Auswertung) und in den Berechnungsdetails des Abrechnungsreiters. Reine Regieaufträge behalten ihre eigene Darstellung.

### 21.3 Tiefe Korrekturketten (13.3)
- **Befund:** Eine Korrektur einer Korrektur speicherte bisher die direkte Vorgängerkorrektur als `correction_of_id`. Der Kapazitätstrigger aus `0074` und einige Abfragen rechnen nur Ursprung und direkte Korrekturen. Ab der zweiten Stufe war der Überabrechnungsschutz daher unvollständig.
- **Behebung ohne Migration:** Neue Korrekturen werden immer dem Ursprungsaufmaß zugeordnet (`MeasurementService::create`). Das entspricht der Regel „Abrechnung beim Ursprung“.
- **Bestehende tiefere Ketten:** Diese Abfrage findet sie (nur lesend). Erwartet ist ein leeres Ergebnis; bei Treffern wird nichts automatisch geändert.
  ```sql
  SELECT c.id, c.measurement_number FROM measurements c JOIN measurements p ON p.id = c.correction_of_id WHERE p.correction_of_id IS NOT NULL;
  ```
- **Test:** `MeasurementBillingTest::testDeepCorrectionChainBillsAtRoot`.

### 21.4 Darstellung
- Ein gemeinsamer Abrechnungsstand für Aufmaße und Rapporte (siehe `ui-guidelines.md`).
- „Auswahloptionen“ steht im Abschnittskopf; die Berechnungsdetails sind eine aufklappbare Fußzeile der Kennzahlenbox.
- Der Editor zeigt keine doppelten Angaben mehr:
  - keine Zeile „Entwurf ohne Nummer“;
  - die Belegart nur im Kopfeditor;
  - beim Auftrag nur die Nummer, wenn sein Titel in der Bezeichnung enthalten ist.
- Der Leistungszeitraum hat einen kompakten Sammelhinweis mit „Details“.
- Die Nummerierung läuft je Gruppe: LV-Nummer für Vertragspositionen, 1…n je Rapport und für weitere Positionen. Das ist reine Anzeige.
- Die Aufmaßliste im Auftrag nutzt ein festes Spaltenraster.

## 22. Umsetzung Phase 5.5.3 – Rechnungskorrekturen und Mengenfreigaben

### 22.1 Begriffe
- **Berichtigung** (`correctReference`): Ein Erfassungsfehler wird behoben, z. B. eine falsche Rechnungsnummer, ein falsches Datum oder ein falscher Betrag. Es entsteht kein Korrekturbeleg; vorher und nachher stehen im Verlauf. Mengen ändern sich nicht.
- **Rechnungskorrektur** (`kind = credit`): ein externer Korrekturbeleg über einen Teilbetrag, etwa Kulanz, Nachlass, Mängelabzug, Mengenfehler oder Teilstorno. Je Rechnung sind mehrere Korrekturen möglich, zusammen höchstens bis zum Restbetrag. Der Betrag und die Leistungsfreigabe sind getrennte Angaben.
- **Storno** (`kind = cancellation`): umfasst immer den gesamten noch wirksamen Restbetrag. Frühere Teilkorrekturen werden berücksichtigt. Die Originalrechnung bleibt unverändert erhalten. Standardmäßig werden alle noch gebundenen Leistungen freigegeben.

### 22.2 Leistungen erneut abrechnen?
Der Korrekturdialog fragt nach dem Betrag, wie es mit den Leistungen weitergeht:
- **„Nein, nur den Betrag korrigieren“:** Die Mengen bleiben gebunden; der Betrag wird ein endgültiger Nachlass.
- **„Bestimmte Leistungen freigeben“:** Je Rapportleistung bzw. je Vertragsposition (getrennt nach Preisgrundlage, also Vertrag oder Mengenentscheidung) wird eine Teilmenge gewählt.
- **„Alle zugeordneten Leistungen freigeben“:** Alle noch gebundenen Mengen werden frei.

Vor dem Speichern zeigt eine Vorschau (`dryRun`) Wirkung, Freigabewert, Prognose und eine eventuelle Wiederaufhebung des Abschlusses. Weicht der Freigabewert vom Korrekturbetrag ab, erscheint ein Hinweis, der bestätigt werden muss. Der Unterschied ist ein Nachlass bzw. eine wieder abrechenbare Mehrleistung.

### 22.3 Datenmodell (Migration 0075, additiv)
- `billing_releases` hat zusätzlich die Spalte `discount_amount` (Vorzeichen wie die Nachlasszeile). Positionsfreigaben (`target_kind = position`) speichern den Positionswert und den anteiligen Nachlass. Bei vollständiger Freigabe ist der Nachlass exakt der Restnachlass des Belegs. So rechnet eine erneute Abrechnung kumulativ korrekt weiter (D10).
- `billing_measurement_shares.release_id` ordnet die freigegebenen Mengen den Aufmaßanteilen zu. Freigegeben wird deterministisch vom jüngsten Aufmaß in der Abschlussreihenfolge (`completion_sequence DESC`) zum ältesten.
- Ein Rest ohne Aufmaßanteil ist nur für die Grundlage „Nach Vertrag“ zulässig. Sonst wird die Freigabe abgewiesen („Zuordnung nicht eindeutig“); Mengen werden nie erfunden.
- Trigger schützen die Grenzen: Eine Freigabe kann höchstens die abgerechnete Menge abzüglich früherer Freigaben umfassen, je Position und je Anteil. Eine erneute Belastung kann höchstens die freigegebene Menge umfassen und darf die Aufmaßkapazität nicht überschreiten. Verstöße werfen `calight_billing_overcorrected` bzw. `calight_position_overbilled`.
- Bestehende Belege, Freigaben, Aufmaße und Rapporte werden nicht verändert.

### 22.4 Abläufe
- **Storno mit Neuabrechnung:** Bei Rechnungen mit Aufmaßleistungen gibt es kein „Stornieren und ersetzen“, weil die Leistungen noch keiner nacherfassten Ersatzrechnung zugeordnet werden können (Phase 5.5.4). Stattdessen: Storno mit Freigabe, danach „Freigegebene Leistungen abrechnen“. Das ist ein Entwurf aus den freigegebenen Mengen; er wird nur auf ausdrücklichen Wunsch angelegt, auch über die Rückfrage direkt nach dem Speichern. Rapport-only-Rechnungen behalten „Stornieren und ersetzen“.
- **Korrektur einer Korrektur:** Eine Korrektur bzw. ein Storno kann vollständig storniert werden. Dabei werden die zuvor freigegebenen Mengen wieder gebunden. Das ist ausgeschlossen, wenn sie inzwischen erneut abgerechnet sind; dann gilt die Kapazitätsprüfung mit Fehlermeldung.
- **Aufmaße und Rapporte bleiben unverändert;** nur ihr Abrechnungsstand ändert sich.

### 22.5 Kennzahlen und Prognose
- **Prognose** = Leistungsprognose (Vertrag plus anerkannte Mehrmengen) + Rapportprognose − (endgültige Nachlässe + abgeschlossene Differenzen).
- Ein endgültiger Nachlass ist der Korrekturbetrag abzüglich der freigegebenen Leistungen. Eine Korrektur mit den Gründen Doppelte Berechnung, Falscher Empfänger oder Neuausstellung ist kein Nachlass, wenn sie Leistungen freigibt.
- Storno oder Freigabe ohne Mehrbetrag lassen die Prognose unverändert. Kulanz ohne Freigabe senkt sie. Beispiel Praxisfall: 5.753,34 € → 5.653,34 € bei 100 € Kulanz.
- Weicht der gebuchte externe Betrag vom vorbereiteten ab, bleiben die Mengen gebunden. Die Differenz ist am Beleg sichtbar (`difference_kind`) und geht als abgeschlossene Differenz in die Prognose ein; Kennzahlen rechnen mit dem Ist-Betrag.
- Ausbuchungen (Abrechnungsverzicht) mindern die Prognose bewusst nicht. Grenze: Sie bleiben im eigenen Kennzahlenbereich.

### 22.6 Weitere Regeln
- **Abgeschlossene Aufträge:**
  - Reine Betragskorrekturen sind ohne Wiedereröffnung möglich.
  - Eine Freigabe hebt den kaufmännischen Abschluss im selben Schritt auf. Das dürfen nur Administratoren; es wird im Abschlussverlauf protokolliert und vorher angekündigt.
  - Andere Rollen erhalten den Grund und den Ausweg „ohne Leistungsfreigabe erfassen“.
- **Kumulative Fremdrechnungen (D11):** Korrekturen beziehen sich auf den erfassten Teilbetrag. Die kumulativen Angaben bleiben unverändert.
- **Rechnungen ohne Zuordnung** (nacherfasst, Altbestand): Reine Betragskorrekturen und Stornos sind möglich. Es gibt nichts freizugeben.
- **Nebenläufigkeit:**
  - Transaktion mit `BEGIN IMMEDIATE` und `expectedRemaining` (409 bei veraltetem Stand).
  - Eindeutige externe Nummern.
  - Die Datenbank-Trigger begrenzen Freigaben und erneute Belastungen auch bei gleichzeitigen Zugriffen.
- **Rechte:** `billing.write` für Korrekturen; Monteure haben keinen Zugriff. Werte wie `forecast`, `releasedValue` und `discountAmount` sind vertraulich (`ConfidentialDataFilter`).

### 22.7 Grenzen und Voraussetzungen für 5.5.4
- Keine nachträgliche Zuordnung von Leistungen zu nacherfassten Rechnungen und kein Übergang von Aufmaßleistungen auf Ersatzrechnungen (5.5.4).
- Keine eigene Rechnungsstellung, kein DATEV und keine Schnittstellen.
- Voraussetzungen für 5.5.4, die jetzt erfüllt sind:
  - Positionsfreigaben mit Anteilen;
  - erneute Belastung mit Kapazitätsschutz;
  - Freigabewert getrennt vom Korrekturbetrag;
  - die Entwurfserstellung aus Freigaben als Baustein für eine spätere Übernahme in Ersatzrechnungen.

## 23. Umsetzung Phase 5.5.4 – Nachträgliche Leistungszuordnung und Konsolidierung

### 23.1 Nachträgliche Leistungszuordnung
- **Gegenstand:** Aufmaßleistungen, Vertragsleistungen ohne Aufmaß („nach Vertrag“), Rapportleistungen und gemischte Auswahlen. Sie werden einer **erfassten Rechnung mit Betrag ohne Leistungszuordnung** zugeordnet: nacherfasste Rechnungen, Altbestand, Ersatzrechnungen.
- **Ausgeschlossen sind:**
  - In Calight vorbereitete Rechnungen: Sie tragen ihre Leistungen selbst.
  - Abschläge: kumulative Logik nach D11, kein automatischer Verbrauch.
  - Korrekturen und stornierte Rechnungen.
- **Auswahl:** die gemeinsame Leistungsauswahl im Modus „Leistungen zuordnen“. Es gibt keine eigene Auswahllogik; der Server prüft alles erneut.
  - Ganze Nachweise, mehrere oder einzelne Positionen, Teilmengen.
  - Nur Leistungen desselben Auftrags.
  - Nur tatsächlich verfügbare Mengen (abgerechnet, reserviert und im Entwurf enthalten werden berücksichtigt).
- **Rechnungsbetrag und Belegdaten bleiben unverändert.** Es entsteht kein neuer Beleg.
- **Keine automatische Zuordnung** über passende Beträge oder ähnliche Bezeichnungen.

### 23.2 Datenmodell (Migration 0076, additiv)
- **`billing_position_allocations`:** eine Zeile je Aufmaßbeitrag (`measurement_id`) bzw. je Vertragsmenge (`pricing_basis = contract`).
  - Preisgrundlage (Vertragspreis oder Mengenentscheidung), Menge, Einzelpreis, Betrag.
  - Anteiliger Nachlass der Quelle (`discount_amount`, D10).
  - Begründung, Benutzer, Zeitpunkt.
- **Aufheben** ist eine Gegenbuchung (`direction = reverse`, `reverses_allocation_id` eindeutig, Begründung Pflicht). Zeilen werden nie geändert oder gelöscht; der Purge-Schutz gilt.
- **Rapportleistungen** nutzen weiter `billing_allocations` (Phase 5.4).
- **`billings.assignment_completed_at` / `assignment_completed_by_user_id`:** bewusster Abschluss der Zuordnung.
- **Trigger:**
  - Zulässige Zielrechnung.
  - Abgeschlossenes Aufmaß und gleicher Auftrag.
  - Kapazität je Aufmaßbeitrag und je Mengenentscheidung.
  - Keine Aufhebung an abgeschlossenen Aufträgen und keine Aufhebung freigegebener Mengen.
  - Die Trigger aus 0074/0075 (Positionskapazität, Freigabegrenzen, erneute Belastung) wurden mit denselben Namen und Fehlercodes neu angelegt und zählen Zuordnungen mit.
- **Keine parallele Logik:** Zuordnungen fließen in `PositionBillingRepository::lines()/shares()` als gebuchter Verbrauch bzw. als Freigabe ein. Dadurch sehen Verfügbarkeit, Reservierungen, Korrekturen, Freigaben, Storno, „Freigegebene Leistungen abrechnen“ und Berichtigungen die zugeordneten Mengen ohne Sonderfälle.

### 23.3 Offene und vollständige Zuordnung
- **Status:**
  - „Ohne Leistungszuordnung“
  - „Teilweise zugeordnet“
  - „Vollständig zugeordnet“ bzw. „Vollständig zugeordnet · Abweichung“
  - „Keine Leistungszuordnung erforderlich“: Abschluss ohne zugeordnete Leistung.
- **Betragsgleichheit allein entscheidet nicht.**
  - Eine Zuordnung unter dem Rechnungsbetrag bleibt „teilweise“, bis „Leistungszuordnung vollständig“ bestätigt wird.
  - Übersteigt die zugeordnete Leistung den Rechnungsbetrag, gilt die Abweichung erst nach Einordnung als endgültig.
- **Einordnung** wie Rechnungsdifferenzen (D14): Rundung, Preisnachlass, Kulanz, Rest offen, Sonstiges mit Begründung.
- **Bestätigter Mehrbetrag** (Rechnung > Leistung) gilt als zusätzlicher Erlös (`additionalRevenueNetTotal`).
- **„Zuordnung wieder öffnen“** hebt die Bestätigung und die Einordnung auf.
- **Verlauf:** Beides steht im Verlauf (`reference_corrected`, Schlüssel „Leistungszuordnung“).
- **Beispiel:** Rechnung 2.300,00 €, zugeordnet AM2 1.964,94 € + Rapport 350,00 € = 2.314,94 €, als Preisnachlass bestätigt −14,94 €.
  - Prognose 5.753,34 € → 5.738,40 €.
  - Noch abrechenbar 3.438,40 €.
  - Ohne Bestätigung bleibt die Prognose bei 5.753,34 €.

### 23.4 Konsolidierung
- **13.1 Konflikte im Entwurf:** gruppiert nach Art, mit aufklappbaren Einzelheiten und passender Aktion.
  - Mengenüberschreitung: „Auf verfügbare Mengen kürzen“.
  - Fehlende oder anderweitig gebundene Aufmaßzuordnung: „Neu übernehmen“ (entfernen, speichern, Auswahl öffnen).
  - Nicht mehr verfügbar: „Betroffene Positionen entfernen“.
  - Sonstiges: „Details prüfen“.
  - Der Server liefert dazu `type`.
- **13.2 Stornieren und Ersetzen:** gilt jetzt auch für Aufmaßleistungen. Die Freigaben des Stornos werden im selben Schritt als Positionszuordnungen der Ersatzrechnung gebucht; Rapportzuordnungen wie bisher. Zu keinem Zeitpunkt sind Leistungen doppelt gebunden oder zwischenzeitlich frei.
- **13.3 Gezielte Aufmaßfreigabe:** Freigabeeinträge können optional `measurementId` angeben (z. B. 20 m aus AM1). Standard bleibt „jüngstes Aufmaß zuerst“.
- **13.4 Ausbuchungen** mindern die Prognose ohne Doppelabzug.
  - Ausgebuchte Rapportleistungen sind in der Rapportprognose bereits abgezogen.
  - Nicht berechnete Mehrmengen waren nie Teil der Leistungsprognose.
  - Aufgehobene Ausbuchungen zählen nicht.
  - Vorübergehende Sperren (zurückgestellt, ungeklärt) mindern nichts.
- **13.5 Erhöhende Korrekturen:** Eine Nachberechnung wird als eigene Rechnung (Nachtrag bzw. zusätzliche Rechnung) erfasst und bei Bedarf mit Leistungen belegt. Eine „Korrektur nach oben“ am Ursprungsbeleg gibt es nicht.

### 23.5 Oberfläche
- **Leistungsauswahl als große Dialogvariante** (`size: "select"`): höchstens 1360 px bzw. 95 vw × 90 vh, Höhe nach Inhalt.
  - Nur die Tabelle scrollt; Kopf und Tabellenkopf stehen fest.
  - Suche links; „Vollständig abgerechnete anzeigen“ und „Auswahloptionen“ rechts.
  - Keine Auslassungspunkte.
  - Abschluss mit Anzahl, Beträgen und Schaltflächen.
  - Beim Ergänzen eines Entwurfs: „Bisheriger Entwurf / Ausgewählt / Neuer Gesamtbetrag“.
  - Bei der Zuordnung: Rechnung netto, bereits zugeordnet, ausgewählt, danach offen bzw. Abweichung.
  - Hinweise mit Bestätigung erscheinen im Abschluss; der zweite Klick bestätigt.
- **„Im Entwurf enthalten“** kennzeichnet den Inhalt des geöffneten Entwurfs, getrennt von reserviert und abgerechnet. Angeboten wird nur die Restmenge. Entwurfsinhalt zählt nicht als „vollständig abgerechnet“.
- **Leistungsnachweise** einer Abrechnung kompakt:
  - je Nachweis eine Zeile mit Nummer, Zeitraum, Positionsanzahl, Betrag, Art (regulär / nachträglich / gemischt) und PDF;
  - Positionen aufklappbar; Aufheben je Zeile;
  - Aktionen „Leistungen zuordnen“ / „Weitere Leistungen zuordnen“, „Leistungszuordnung vollständig“ und „Zuordnung wieder öffnen“ im Abschnittskopf.
- **Korrekturdialog:** Vorgänge in einer Zeile, Erläuterung nur zum gewählten; optionale Aufmaßwahl je Freigabe.
- **„Rechnung erfassen“:** Nummer und Bezeichnung über die volle Breite, darunter Betrag und Zeitraum.
- **Kopf erfasster Abrechnungen:** der vorbereitete Betrag steht beim Rechnungsbetrag.
- **Einheitliche Dateiauswahl** (`ui.js`): „[Datei auswählen] Keine Datei ausgewählt“ bzw. „[Datei ändern] name.pdf [Entfernen]“.
  - Systemweit für sichtbare Dateifelder.
  - Als Schaltfläche gestaltete Uploads, ausgeblendete Felder und der Angebotsbereich bleiben unverändert.

### 23.6 Doppelte Titel im Abrechnungseditor (Abschnitt 22 der Phasenbeschreibung)
- **Ursache:** Der Editor gruppierte Positionszeilen in gespeicherter Reihenfolge. Später ergänzte Leistungen wurden angehängt und öffneten ihren Titel ein zweites Mal.
- **Kein Datenverlust:** Gleiche Positionen mit gleicher Preisgrundlage führt der Server bereits zusammen (`take()` je Preisgrundlage), Aufmaßanteile bleiben erhalten.
- **Behebung:** `origin.lvOrder` (Reihenfolge im Leistungsverzeichnis, je Auftragsgrundlage). Der Editor sortiert stabil danach, sodass jeder Titel je Grundlage genau einmal erscheint. Beim nächsten Speichern folgt die Zeilenreihenfolge dem Leistungsverzeichnis.
- **Grenzen:** Bestehende doppelte Zeilen derselben Preisgrundlage (Altbestand vor 5.5.2.2) werden nicht automatisch zusammengeführt, damit keine Aufmaßanteile verloren gehen.

## 24. Abschluss Phase 5.5.4 – Restkorrekturen und Roadmap-Abgleich

### 24.1 Verfügbarkeit im bestehenden Entwurf
- „Leistungen übernehmen“ im Editor zeigt je Nachweis, Gruppe und Teilzeile die Spalten Gesamt netto, Abgerechnet, Reserviert, **Im Entwurf** und **Noch verfügbar** (= verfügbar − im aktuellen Entwurf).
- Vollständig enthaltene Nachweise sind standardmäßig ausgeblendet („Bereits enthaltene anzeigen (n)“), teilweise enthaltene bleiben sichtbar und sind gekennzeichnet. Ein vollständig enthaltener Nachweis zeigt statt des Abrechnungsstands nur „Im Entwurf“ (kein doppelter Status).
- Die globale Verfügbarkeit bleibt unverändert: Entwürfe reservieren nichts; andere Entwürfe sehen dieselben Mengen weiterhin als verfügbar.

### 24.2 Herleitung der Erlösprognose
- Die Berechnungsdetails zeigen unter „Herleitung der Erlösprognose“ nur von null verschiedene Bestandteile: ursprünglicher Vertragswert, angenommene Nachträge, entfallene Leistungen, anerkannte Mehrmengen, abweichende Preise, weitere ausgeführte Leistungen, Rapportleistungen, Nachlässe/Kulanz, endgültige Rechnungsdifferenzen, Ausbuchungen und zusätzlicher Erlös; Summe = `forecast.total`.
- Grundlage ist ausschließlich `BillingService::forecast` (keine zweite Berechnung); die Bestandteile sind disjunkt (Abzug = Nachlass + erledigte Differenz + Ausbuchung). Keine zusätzlichen Kennzahlkacheln.

### 24.3 Tests
- `BillingAllocationTest`: zwei Aufträge desselben Kunden (keine auftragsübergreifende Zuordnung, Dienst und Datenbank), tiefe Korrekturkette mit Zuordnung beim Ursprung, Teilfreigabe und Neuabrechnung nach Zuordnung, vollständig/teilweise im Entwurf enthaltene Nachweise, direkte Triggerprüfungen (erlaubt/verboten), Aufheben bei abhängiger Korrektur.
- Migration 0076 mit vollständig konsistenten Bestandsdaten (Benutzer, Kontakt, Kunde, Auftrag, Rapport, erfasste Rechnung mit Rapportzuordnung) bei aktiven Fremdschlüsseln: `integrity_check` ok, `foreign_key_check` leer.

### 24.4 Widersprüche zur Dokumentation
- D13 war als „umgesetzt mit 5.5.5“ beschrieben, 5.5.5 ist jedoch nicht umgesetzt (korrigiert).
- Die Abschlussregeln „ab 5.5.5“ in 9.1 sind im Code nicht enthalten: `OrderWorkRules::closureItems` prüft nur operative Vorgänge und Abrechnungsentwürfe.

## 25. Umsetzung Phase 5.5.5 und 5.5.6 – Auftragsabschluss und Qualitätssicherung

### 25.1 Aufgabenteilung mit der Buchhaltungssoftware (Lexware Office)
- **Calight:** Kalkulation, Angebote, Aufträge, Leistungserfassung (Aufmaße, Rapporte), Abrechnungsvorbereitung, Leistungszuordnung, Rechnungsanlagen (ab 5.7), Nachkalkulation.
- **Lexware Office (oder andere Software):** Rechnungsnummern, Rechnungen, Umsatzsteuer, E-Rechnung, Versand, Zahlungen, Buchhaltung, Mahnwesen.
- Standardablauf:
  1. Leistungen erfassen.
  2. „Leistungen abrechnen“ (Entwurf).
  3. Vorbereiten (reserviert).
  4. Rechnung in Lexware schreiben; die ABR-Nummer dient als gemeinsame Referenz.
  5. Rechnungsnummer, Datum und Nettobetrag in Calight erfassen (PDF optional).
  6. Korrekturen und Gutschriften ebenso.
  7. Kaufmännischer Abschluss in Calight.
- Im Standardablauf erzeugt Calight keine eigenen Rechnungen und bindet keine Lexware-API an (spätere optionale Schnittstelle: Roadmap 9.1). Eine optionale, standardmäßig deaktivierte einfache Rechnungserstellung ist für 5.7.3 vorgesehen (26.3).

### 25.2 Abschlussprüfung (`OrderClosureCheck`)
Eine Stelle für den operativen Abschluss, den kaufmännischen Abschluss, den Abschlussdialog und den Handlungsbedarf (`GET /api/orders/{id}/closure-check`). Es gibt drei Stufen:

- **Noch zu erledigen (Sperren, nicht bestätigbar):**
  - vorbereitete Abrechnungen und Abrechnungsentwürfe;
  - Mengen ohne Entscheidung;
  - ungeprüfter Übernahmestand;
  - Überabrechnung;
  - noch abrechenbare Aufmaß- und Rapportleistungen (nur bei aktivem Abrechnungsmodul);
  - Rechnungen mit offener Leistungszuordnung;
  - nicht eingeordnete Rechnungsdifferenzen.
- **Offene Vorgänge (Bestätigung + Begründung):** operative Vorgänge (Rapporte, Tagesberichte, Aufmaßentwürfe, Material, Bestellungen) sowie Restmengen ohne Mindermengenentscheidung.
- **Hinweise:** fehlendes Rechnungs-PDF, noch nicht verrechnete Abschläge und bei deaktiviertem Modul noch abrechenbare Leistungen.

Erledigt und nicht mehr gemeldet werden: „keine Leistungszuordnung erforderlich“, akzeptierte Abweichungen, entschiedene Mengen und nicht berechnete Leistungen.

Der operative Abschluss kennt nur bestätigbare Vorgänge; kaufmännisch Offenes verhindert ihn nie. Es gibt keine pauschale Umgehung.

### 25.3 Verzicht auf Leistungen („Nicht berechnen“)
- Leistungen, die bewusst nicht berechnet werden, werden ausgebucht; eine 0-€-Rechnung entfällt.
- Der Dialog ist die vorhandene Leistungsauswahl im Modus „Nicht berechnen“ mit Pflichtbegründung und optionalem Zusatzbetrag (`POST /api/billings/write-off` mit `positions`, `reportIds`, `reportItems`).
- Gemessene Vertragspositionen werden als Verbrauch „verzichtet“ gebunden: Sie sind danach nicht mehr verfügbar, der Verzicht mindert die Prognose.
- Anerkannte Mehrmengen bleiben bei der Mengenentscheidung „Nicht berechnen“.
- Das Aufheben gibt die Mengen wieder frei. Die Datenbankgrenze dafür liefert Migration 0077, eine additive Neuerstellung des Triggers aus 0076.
- Abrechnungsstand (seit 25.10): Nicht berechnete Mengen sind ein eigener Verbrauch („nicht berechnet“), getrennt von „abgerechnet“; sie sind erledigt, aber kein Umsatz.

### 25.4 Abschlussdialog, Handlungsbedarf, Wiedereröffnung
- **Abschlussdialog:** Ist nichts offen, genügt eine kurze Bestätigung. Sonst zeigt er eine gruppierte Liste („Noch zu erledigen“, „Offene Vorgänge“, „Hinweise“) mit Direktlinks und ohne technische Codes. Bei Sperren bietet der Dialog nur „Schließen“ an.
- **Handlungsbedarf:** übernimmt dieselbe Prüfung:
  - „Leistungszuordnung abschließen“;
  - „Rechnungsdifferenz einordnen“;
  - „Restleistungen klären“;
  - „Kaufmännischen Abschluss prüfen“, nur wenn nichts mehr sperrt.

  Erledigtes verschwindet; bei einem abgeschlossenen Auftrag bleibt die Liste leer.
- **Wiedereröffnung (geprüft, unverändert):**
  - Der operative Abschluss bleibt bestehen.
  - Reine Betragskorrekturen öffnen nicht wieder.
  - Mengenfreigaben an abgeschlossenen Aufträgen sind nur Administratoren erlaubt und heben den kaufmännischen Abschluss mit Verlauf auf.
  - Die manuelle Wiedereröffnung ist Administratoren vorbehalten und verlangt eine Begründung (in 5.5.5 zunächst falsch als `billing.close` dokumentiert).

### 25.5 D13
Die fünf Kacheln bleiben, eine sechste Kachel gibt es nicht. Die Berechnungsdetails enthalten bereits Auftragswert, Leistungsfortschritt, Restwert und Herleitung der Prognose (24.2); es fehlt keine Information.

### 25.6 Geänderte Entscheidungen
- Abrechnungsentwürfe, noch abrechenbare Leistungen und offene Leistungszuordnungen sind jetzt Sperren statt bestätigbarer Vorgänge (9.1). Der Grund: Ein abgeschlossener Auftrag soll keine offenen Abrechnungsreste mehr enthalten; der Ausweg ist jeweils eine vorhandene Funktion.
- `BillingTest` erwartet entsprechend, dass der Entwurf vor dem Abschluss gelöscht wird.

### 25.7 Performance
- Die Abfragen der globalen Listen bleiben unverändert.
- Der Abrechnungsstand-Filter der Aufmaßliste berechnet den Stand einmal je Auftrag mit abgeschlossenen Aufmaßen. Der Aufwand ist linear in der Zahl der Aufträge, nicht in der Zahl der Aufmaße.
- Die Abschlussprüfung läuft nur auf der Auftragsseite (ein Auftrag).
- Es gibt keine Caches. Eine Messung mit Produktivumfang steht auf OMV aus.

### 25.8 Tests
- `BillingClosureTest` deckt ab:
  - Praxisfall durchgängig: 5.753,34 € in zwei Abrechnungen (mit Rapport) und beide Abschlüsse; Kulanz 100 € danach → 5.653,34 € ohne Wiedereröffnung und ohne Freigabe;
  - Differenz −14,94 € → 5.738,40 €, Abschluss möglich;
  - externe Rechnung ohne, mit teilweiser und mit vollständiger Zuordnung, „keine Zuordnung erforderlich“;
  - Mengensperren;
  - „Nicht berechnen“ mit Aufheben;
  - deaktiviertes Modul und Monteur.
- Die Szenarien A–O sind in `BillingPositionCorrectionTest`, `BillingAllocationTest` und `MeasurementBillingTest` abgedeckt.

### 25.9 Entscheidung für Phase 5.7: Rechnungsanlage als PDF
- **Inhalt:**
  - festes Layout wie das Angebots-PDF;
  - ABR-Referenz sowie Kunden- und Auftragsdaten;
  - Leistungszeitraum und -ort;
  - vollständige Titel- und Positionsstruktur mit Mengen, Einheiten und Preisen;
  - Zuschläge, Nachlässe und Nettosummen;
  - Liste der Nachweise; Aufmaße und Rapporte optional als Anlage;
  - kopierbarer Rechnungstext und eine sinnvolle Zusammenfassung.
- **Archivierung:** archivierte Dokumente bleiben unverändert.
- **Ausgeschlossen:** eigene Rechnungsnummer, Umsatzsteuer, Zahlungsaufforderung, eigene E-Rechnung, Lexware-Anbindung.
- Präzisiert und erweitert durch Abschnitt 26 (5.7.1–5.7.4); die optionale Rechnungserstellung (26.3) ist eine eigene, abschaltbare Funktion und ändert die Leistungsaufstellung nicht.

### 25.10 Nacharbeit: Abrechnungsstand nicht berechneter Leistungen
Bisher zählte der Abrechnungsstand je Aufmaß nicht berechnete Mengen als „Abgerechnet“. Jetzt gilt:

- **Ermittlung:** `PositionBillingState` führt je Aufmaßbeitrag neben „reserviert“ und „abgerechnet“ den Verbrauch „nicht berechnet“. Er wirkt auf die Verfügbarkeit wie ein Verbrauch, zählt aber nicht als abgerechnet.
- **Status:** `BillingStage` (PHP) und `CalightServicesModel.billingStage` (JS) erhalten den Wert „nicht berechnet“. Für die globale Liste und ihren Filter liefert `PositionBillingService::measurementStates` dieselben Zustände.

| Lage | Status |
|---|---|
| nichts verbraucht | Abrechenbar bzw. Nicht abgerechnet (Liste) |
| teilweise abgerechnet, Rest offen | Teilweise abgerechnet |
| teilweise nicht berechnet, Rest offen oder vorbereitet | Abrechenbar bzw. Vorbereitet (Detail nennt „nicht berechnet …“) |
| vollständig abgerechnet | Abgerechnet |
| vollständig nicht berechnet | **Nicht berechnet** |
| vollständig erledigt aus Abrechnung und Verzicht | **Erledigt** |

- **Details:** Die Aufschlüsselung (abgerechnet · nicht berechnet · vorbereitet · verfügbar) steht im Tooltip.
- **Filter:** Der Filter „Erledigt“ der Aufmaßliste umfasst Abgerechnet, Nicht berechnet und Erledigt.
- **Aufheben:** Eine aufgehobene Ausbuchung gibt die Mengen wieder frei, der Status kehrt zurück.
- **Prognose und Umsatz:** unverändert, sie rechnen weiter auf der Ebene der Preisgrundlagen. Nicht berechnete Mengen bleiben als eigener Wert (`waivedValue`) für die Nachkalkulation erhalten.

### 25.11 Nacharbeit: Abschlussregeln geprüft
Das Ergebnis der Prüfung:

- **Ungeklärte Mengen und Restmengen sind getrennt:**
  - Ungeklärte Mengen (Mehrmengen ohne Entscheidung, Klärung, Übertrag offen, Konflikte) verlangen eine Entscheidung und sperren nur den kaufmännischen Abschluss.
  - Restmengen ohne Mindermengenentscheidung sind „noch auszuführen“ und nur zu bestätigen (operativ ohne, kaufmännisch mit Begründung).
- **Lösungswege:** Jede Sperre führt per Direktlink zur Lösung (Leistungsverzeichnis mit Filter oder Reiter „Abrechnung“).
- **Keine unnötigen Sperren:** Fehlendes PDF, Abschläge sowie entschiedene und nicht berechnete Leistungen sperren nicht.
- **Dialog:** Bei Sperren zeigt der Abschlussdialog keine Aufforderung zur Begründung mehr.
- Die fünf Kennzahlen bleiben, es gibt keinen Assistenten.

### 25.12 Nacharbeit: Tests, Migration, Performance
- **Tests:**
  - `PositionBillingStateTest` (Unit): Tabellenfälle für Verfügbarkeit je Verbrauchsart (Entwurf, vorbereitet, abgerechnet, nicht berechnet, gemischt, aufgehoben, nach Vertrag ohne Anteil), ungeklärte Mehrmenge, kumulativen Nachlass ohne nicht berechnete Mengen und Statusbezeichnungen.
  - `BillingClosureTest`: Status „Nicht berechnet“ und „Erledigt“, Aufheben, Umsatz nur aus Abgerechnetem, abgeschlossener und wieder geöffneter Auftrag (Wiedereröffnen nur Administratoren, operativer Abschluss bleibt), deaktiviertes Modul und Rollen.
- **Abdeckung A–O und 10.5:**
  - Bereits vorhanden sind konkurrierende Entwürfe und Reservierungen (`MeasurementBillingTest`, `BillingAllocationTest`: „Im Entwurf“, Konflikte, veraltete Stände), Bestandsdaten vor 0074–0076 (`FoundationTest`, Migrationsprüfungen 23/24) und Monteursicht (`BillingPositionCorrectionTest` M–O).
  - Es wurde nichts doppelt angelegt.
- **Migration 0077:** auf einer isolierten Datenbank geprüft. Konsistente Bestandsdaten (Benutzer, Kontakt, Kunde, Auftrag, abgeschlossenes Aufmaß, gebuchte Rechnung mit Aufmaßanteil, Ausbuchung einer Positionsmenge) wurden bis 0076 aufgebaut. Ergebnis:
  - vor 0077 wird die Freigabe der Ausbuchung abgewiesen, danach erlaubt;
  - Überfreigaben werden weiter abgewiesen;
  - `integrity_check` ist ok, `foreign_key_check` leer, der Bestand unverändert.
- **Performance:**
  - Die globale Aufmaßliste berechnet den Abrechnungsstand einmal je Auftrag der angezeigten Seite. Der Filter berechnet ihn einmal je Angebotsauftrag mit abgeschlossenen Aufmaßen, also linear in der Zahl der Aufträge.
  - Die Auftragsseite berechnet die Abrechnungsübersicht und die Abschlussprüfung getrennt (doppelte Berechnung je Seitenaufruf, ein Auftrag).
  - Optimiert wurde nichts, da lokal keine Messung möglich ist.
  - Schreibgeschützte Messung auf OMV: `php bin/billing-performance-check.php` (öffnet die Datenbank mit OPEN_READONLY; gibt Datenumfang, Laufzeit und ab PHP 8.5 die Zahl der SQL-Anweisungen je Auftrag aus).

## 26. Entscheidungen für Phase 5.7 (5.7.1–5.7.5 umgesetzt; Stand und Abnahme siehe Abschnitte 28 und 29)

### 26.1 (5.7.1) Gemeinsame PDF-Seitenvorlagen
**Umgesetzt.** Technik, Geometrie, geprüfte Normangaben und Archivregeln: [`pdf-templates.md`](pdf-templates.md).
Abweichung: Stundennachweis und Bestellung haben eigene Standards (Kompakt bzw. Klassisch). Auftragsbestätigung, Rechnung und Leistungsaufstellung sind vorgemerkt.

Zwei Vorlagen mit gemeinsamen Gestaltungsgrundlagen:

- **Klassisch:**
  - bisheriges Brieflayout, geeignet für Fensterbriefumschläge;
  - die Empfängerposition bleibt erhalten.
- **Kompakt:**
  - platzsparender Kopf mit kleinerem Logo;
  - Empfänger und Dokumentangaben nebeneinander;
  - Inhalte beginnen deutlich früher; für digitalen Versand und Anlagen.

Standardvorlage je Dokumentart unter Einstellungen:

| Klassisch | Kompakt |
|---|---|
| Angebot, Auftragsbestätigung, Nachtrag, Rechnung | Aufmaß, Gesamtaufmaß, Rapport, Tagesbericht, Leistungsaufstellung |

- **Export:** Ein normaler Klick auf „PDF“ verwendet die Standardvorlage. Das Überschreiben beim Export ist optional; es gibt keinen Pflichtdialog und keinen Vorlageneditor.
- **Systemweite Typografie:**
  - mehr Abstand über Abschnittsüberschriften und einheitliche Abstände;
  - Überschriften bleiben mit dem folgenden Inhalt zusammen;
  - Tabellenköpfe wiederholen sich bei Seitenumbrüchen;
  - kompakte Folgeseiten und bessere Flächennutzung;
  - kein doppelter Firmenname bei vorhandenem Logo.

### 26.2 (5.7.2) Leistungsaufstellung und Rechnungsanlage
Der Standardablauf bleibt die externe Rechnung (z. B. Lexware Office: Rechnung, Nummer, Umsatzsteuer, E-Rechnung, Versand, Buchhaltung). Calight erzeugt dazu eine Leistungsaufstellung als Anlage:

- verfügbar ab dem Status „Vorbereitet“ und eindeutig über die ABR-Nummer referenziert;
- vollständig, gegliedert nach Leistungsgrundlagen und Titeln;
- mit Mengen, Einheiten, Einzel- und Gesamtpreisen, Nachlässen und Nettosummen;
- mit Bezug zu Auftrag und Leistungszeitraum;
- ergänzende Leistungsnachweise optional;
- mit einem kopierbaren Vorschlag für die Leistungsbeschreibung der externen Rechnung;
- mit nachvollziehbarer Archivierung.

Sämtliche Einzelpositionen müssen in Lexware nicht doppelt erfasst werden. Die Inhalte aus 25.9 gelten weiter.

#### 26.2.1 Umsetzung (Phase 5.7.2)
**Arbeitsablauf:** Abrechnung zusammenstellen → vorbereiten → Leistungsaufstellung herunterladen → Rechnungstext kopieren → Rechnung im Rechnungsprogramm erstellen und die PDF als Anlage beifügen → Rechnungsnummer, Datum und Betrag wie bisher mit „Rechnung erfassen“ in Calight eintragen. Keine Lexware-API, keine eigene Rechnung, keine Umsatzsteuer- oder Zahlungsangaben in der Anlage.

**Architektur (vorbereitet für 5.7.3):**

| Baustein | Aufgabe |
|---|---|
| `BillingService::statementSource` | Datengrundlage: gespeicherte Abrechnungszeilen mit Herkunft (`PositionBillingService::origin`: Nummer, Kurz-/Langtext, Titelpfad, LV-Reihenfolge, Preisgrundlage, Aufmaße), Rapporte, Empfänger-Snapshot, Auftrag/Objekt/Ausführungsort, bei Schlussrechnungen `finalView` und die Zeilen der früheren wirksamen Rechnungen. Rechteprüfung wie `detail` (`billing.read` + `commercial.read`). |
| `Domain\Billing\ServiceStatement` | Reines Dokumentmodell ohne Datenbank: Gliederung, Zusammenfassung, Nachweise, Rechnungstext. Addiert nur gespeicherte Zeilenbeträge bzw. übernimmt die Werte aus `finalView`; keine eigene Abrechnungslogik. |
| `ServiceStatementPdfService` | Ausgabe mit `LetterheadPdf` (Dokumentart `service_statement`, Standard „Kompakt“), Archivierung über `DocumentArchive`, Dateiname nach der Dateinamenvorlage, Rechnungstext. |

Eine spätere eigene Rechnung (5.7.3) kann dasselbe Modell verwenden und um Rechnungsnummer, Steuer und Zahlungsangaben ergänzen.

**Verfügbarkeit:** für in Calight vorbereitete Rechnung, Teilrechnung, Abschlags- und Schlussrechnung eines Auftrags (`BillingService::statementBlocker`). Nacherfasste Belege haben keine Einzelpositionen und erhalten keine Leistungsaufstellung; Korrekturen, Storni und Ausbuchungen sind keine Rechnungsanlagen.

**Darstellung:**
- Kopf: Empfänger (Snapshot beim Vorbereiten), Abrechnungsnummer (ABR), Datum (Vorbereitung), Abrechnungsart, Auftrag, Kundennummer, Leistungszeitraum, Objekt, Ausführungsort; die externe Rechnungsnummer nur, wenn sie bei der Ausgabe bereits erfasst ist. Leere Angaben entfallen.
- Je Leistungsgrundlage (Auftragsgrundlage, je Nachtrag) ein Abschnitt in LV-Reihenfolge mit Titeln, ursprünglichen Positionsnummern und Titelsummen; Kurztext fett, Langtext zurückhaltend darunter (5.7.1.2).
- Gleiche Position mit gleicher Preisgrundlage, gleichem Einzelpreis und gleicher Mengenentscheidung wird über mehrere Aufmaße zusammengefasst; anerkannte Mehrmengen (eigene Preisgrundlage) und abweichende Preise bleiben eigene Zeilen. Seit 5.7.2.1 stehen sie als Folgezeile direkt unter der Position, ohne Nummer, Kurz- und Langtext zu wiederholen („Anerkannte Mehrmenge“, ggf. „… zu abweichendem Einheitspreis“, „Abrechnung nach Vertragsmenge“); allein stehende Mehrmengen tragen den Hinweis unter dem Langtext.
- Die Aufmaßnummern stehen einmal je Abschnitt („Aufmaße … vom …“, chronologisch) und im kompakten Nachweisverzeichnis (je eine Zeile für Aufmaße, Rapporte und berücksichtigte Rechnungen), nicht in jeder Zeile. Abschnittssummen heißen kurz „Summe Auftragsgrundlage“ bzw. „Summe Nachtrag …“.
- Rapporte: je Rapport ein Abschnitt mit Nummer, Leistungsdatum bzw. -zeitraum und Beschreibung. Freie Positionen und Pauschalen: „Weitere Leistungen“.
- Nachlässe je Grundlage (`amount_correction`) stehen in der Zusammenfassung. Nicht berechnete Mengen (Verzicht) erscheinen nicht.
- Keine internen Werte: nur Verkaufspreise aus den Abrechnungszeilen; keine Kosten, Deckungsbeiträge, Bemerkungen, Prognosen oder Statusangaben.

**Abrechnungsarten:**
- *Rechnung, Teilrechnung:* genau die Zeilen dieser Abrechnung; Summe der Leistungen netto.
- *Abschlagsrechnung:* der erfasste Abschlag als eine Zeile mit Auftragsbezug; keine Prozente, Mengen oder Leistungsstände.
- *Schlussrechnung:* zwei Varianten, Standard **Gesamtleistungsaufstellung** (prüfbare Schlussrechnung im Sinne der Praxis: Gesamtleistung mit Abzug des bereits Abgerechneten). Die **Restleistungsaufstellung** ist im Menü der PDF-Schaltfläche erreichbar.

| Gesamtleistungsaufstellung | Restleistungsaufstellung |
|---|---|
| Leistungen aller früheren wirksamen (nicht stornierten) Rechnungen und dieser Rechnung, zusammengeführt im LV | nur die Leistungen dieser Rechnung, mit Hinweis auf den früher abgerechneten Betrag |
| Gesamtleistung netto → jede frühere Rechnung einzeln („Teilrechnung RE-… vom …“, wirksamer Betrag) → Verbleibende Leistung netto → jeder Abschlag einzeln („Abschlag RE-… vom …“; ab zwei Abschlägen mit Zwischensumme) → Verbleibender Rechnungsbetrag | Leistungen dieser Rechnung → verrechnete Abschläge → Verbleibender Rechnungsbetrag |

- Die Werte stammen aus `finalView` (bereits abgerechnet = `billedPerformanceNetTotal`, also mit wirksamen Korrekturen; Abschläge aus den Verrechnungszeilen, je Abschlag genau einmal).
- Wirksamer Betrag je früherer Rechnung (5.7.2.1) wie im `BillingCalculator`: eigene Leistungszeilen + nachträgliche Zuordnungen − Leistungsfreigaben durch gebuchte Korrekturen. Freigaben werden als Gegenzeilen derselben Position bzw. desselben Rapports abgezogen; vollständig freigegebene Zeilen entfallen. Eine freigegebene und mit der Schlussrechnung erneut abgerechnete Menge erscheint dadurch genau einmal.
- Nachträglich eindeutig zugeordnete Positionen (`billing_position_allocations`, ohne aufgehobene) erscheinen als Einzelpositionen der jeweiligen früheren Rechnung, mit anteiligem Nachlass.
- Was sich nicht einzeln aufführen lässt (zugeordnete Rapportleistungen, nicht eindeutig zuordenbare Freigaben), steht vor der Gesamtleistung als „Leistungen früherer Rechnungen ohne Einzelaufstellung“ bzw. „Korrekturen früherer Rechnungen“; damit gilt immer: Abschnitte + Nachlässe + diese Zeile = Gesamtleistung, Gesamtleistung − frühere Rechnungen = verbleibende Leistung = Leistungen dieser Rechnung. Gesamt- und Restleistungsaufstellung enden mit demselben Rechnungsbetrag.
- Nicht ausgeführte LV-Positionen erscheinen nie: Grundlage sind ausschließlich abgerechnete Zeilen, nicht das LV.
- Nullzeilen entfallen (z. B. „Verbleibende Leistung“ ohne frühere Rechnung, frühere Rechnungen mit wirksamem Betrag 0,00 €); der verbleibende Rechnungsbetrag erscheint immer, auch mit 0,00 €. Belegnummern, Datumsangaben und Beträge werden nie gekürzt; lange Beschriftungen brechen um.

**Status und Archiv:**
- Entwurf: Vorschau mit Wasserzeichen „ENTWURF“, nie archiviert; bei ungeklärten Aufmaßzuordnungen mit Hinweis, dass die Vorschau keine vollständige Aufstellung ist (Vorbereiten bleibt gesperrt).
- **Festschreibung beim Vorbereiten (5.7.2.1):** Die Datengrundlage (`statementSource`) wird in derselben Transaktion als `billings.statement_snapshot` gespeichert (Migration 0081, additiv; einmalig setzbar, Trigger `billings_statement_snapshot_once`). Auftragstitel, Objekt, Ausführungsort, frühere Rechnungen und Schlussrechnungswerte gelten damit vom Vorbereiten, auch wenn die PDF erst später abgerufen wird; aktuell gelesen werden nur Status, Storno und die erfassten Rechnungsangaben. Vor 5.7.2.1 vorbereitete Abrechnungen ohne Snapshot: weiter wie bisher (Ermittlung beim ersten Abruf); vorhandene Archivdateien bleiben unverändert und werden weiter gefunden (Prüfwert unverändert).
- Vorbereitet bzw. Rechnung erfasst: Beim ersten Abruf wird die Standardausgabe erzeugt und in `generated_documents` archiviert (`document_type = 'billing'`, Migration 0080). Prüfwert: Abrechnung, ABR-Nummer, Vorbereitungszeitpunkt, Variante – ohne Vorlage und Status. Spätere Änderungen an Stammdaten, Preisen, Texten, Logo, Vorlagen, Auftrag oder späteren Leistungen ändern das Original nicht; Erfassen der Rechnung erzeugt keine neue Datei. Gesamt- und Restleistungsaufstellung sind je ein Original.
- Zusätzliche, nicht archivierte Ausgaben: einmalige Vorlage („Klassisch“/„Kompakt“) und „Mit Rechnungsnummer“ (nach dem Erfassen; mit Hinweis auf eine Abweichung des erfassten Betrags).
- Verworfen bzw. storniert: Das archivierte Original bleibt abrufbar; ohne Original nur eine als „VERWORFEN“ bzw. „STORNIERT“ gekennzeichnete, nicht archivierte Ausgabe.
- **Abweichender Rechnungsbetrag:** Die Anlage bleibt beim vorbereiteten Betrag. Die Abweichung wird wie bisher beim Erfassen eingeordnet (Differenzlogik, `difference_kind`) und erscheint in der Abrechnung sowie in der Ausgabe „Mit Rechnungsnummer“.

**Rechnungstext:** Schaltfläche „Rechnungstext“ ab „Vorbereitet“ (nicht bei stornierten Rechnungen). Der Dialog schlägt Bezeichnung (Titel der Abrechnung), Beschreibung und Nettobetrag vor – je Abrechnungsart formuliert, aus den vorhandenen Daten (Auftrag, Objekt, Hauptgliederung, Nachträge, Rapportnummern, Leistungszeitraum, früher Abgerechnetes, verrechnete Abschläge, ABR-Anlage). Bezeichnung und Beschreibung sind vor dem Kopieren änderbar (nicht gespeichert, keine neuen Felder); der berechnete Nettobetrag ist schreibgeschützt (5.7.2.1). Alle Felder sind einzeln kopierbar; der Betrag ohne Währungszeichen und Tausendertrennzeichen („3334,20“). Ein Hinweis stellt klar, dass eine zusammengefasste Rechnungsposition eine Arbeitshilfe ist.

**Bedienung:** In der Abrechnungsansicht neben „Rechnung erfassen“: geteilte PDF-Schaltfläche „Leistungsaufstellung“ (im Entwurf „(Vorschau)“) mit Menü für Restleistung, „Mit Rechnungsnummer“ und einmalige Vorlage; dazu „Rechnungstext“. Kein neuer Menüpunkt. Aufmaß- und Rapport-PDFs bleiben unter „Leistungsnachweise“ erreichbar.

**Bewusst nicht umgesetzt:**
- Gemeinsamer Download der Nachweise (ZIP oder zusammengeführtes PDF): `SimplePdf` kann keine PDFs zusammenführen; ein ZIP bräuchte `ZipArchive` im Image und eine eigene Archivierungsfrage. Die Leistungsaufstellung enthält stattdessen ein Nachweisverzeichnis; die Einzel-PDFs bleiben je Nachweis abrufbar [E17].
- Nachträglich zugeordnete Rapportleistungen früherer, nacherfasster Rechnungen erscheinen nur als Betrag („ohne Einzelaufstellung“); nachträglich zugeordnete Positionen seit 5.7.2.1 positionsgenau.
- Gutschriften ohne Leistungsfreigabe (reine Preisnachlässe) mindern den Erlös, nicht die abgerechnete Leistung; sie erscheinen in der Gesamtleistungsaufstellung nicht (unveränderte Abrechnungslogik).

#### 26.2.2 Feinschliff (Phase 5.7.2.1)
- **Seitenumbruch (gemeinsame Layout-Engine `LetterheadPdf`):** Ursache der halb leeren ersten Seite war das Zusammenhalten ganzer Blöcke bis 45 % einer Seite, unabhängig vom freien Platz (`tableKeep` für die ganze Auftragsgrundlage, Titelgruppen in `table`). Jetzt wird ein Block nur dann geschlossen auf die Folgeseite verschoben, wenn dabei höchstens 30 % der Seite frei blieben; sonst beginnt er auf der aktuellen Seite, die Überschrift bleibt mit Tabellenkopf, führenden Titeln und erster Position zusammen, ein Titel nie ohne die folgende Zeile. Kurze Titelgruppen, Summenblock mit letzter Zeile und Titelsummen bleiben wie in 5.7.1 zusammen. Gilt für alle Dokumente mit `LetterheadPdf`-Tabellen (Aufmaße, Leistungsaufstellung); der Angebotsrenderer hat eine eigene Umbruchlogik und ist unverändert.
- **Keine gekürzten Angaben:** Summenblock-Beschriftungen nutzen die Breite bis zum Betrag und brechen um (statt Kürzung); einzeilige Tabellenspalten (Nummer, Menge, Einheit, Preise) werden bei Bedarf zulasten der Textspalte verbreitert (mindestens 20 % Satzbreite bleiben für den Text; seit 5.7.4, vorher 30 %).
- Kompakt: 2 mm mehr Abstand zwischen Informationsblock und Projektüberschrift.
- Einleitungen kürzer („Anlage zur Schlussrechnung: alle erbrachten Leistungen; bereits Abgerechnetes und Abschläge werden abgezogen. Alle Beträge netto.“).
- Musterdaten (`PdfSampleDocument`) als stimmiger Ablauf: Teilrechnung RE-2026-0398 (Aufmaß AM202612001), Abschlag RE-2026-0412, Schlussrechnung mit Aufmaß AM202612002 und Rapport; jede Menge genau einmal.

### 26.3 (5.7.3) Optionale einfache Rechnungserstellung
- **Aktivierung:** für Anwender ohne externe Rechnungssoftware; über die Einstellungen, standardmäßig deaktiviert.
- **Grundlage:** dieselbe Dokumentgrundlage wie die Leistungsaufstellung; Nummernkreisverwaltung und Abrechnungslogik werden wiederverwendet.
- **Bei der späteren Konzeption zu klären:** Rechnungsnummer, Rechnungsdatum, steuerliche Angaben, Zahlungsbedingungen, Pflichtangaben, unveränderliche Ablage und Korrekturen.
- **Ausgeschlossen in dieser Phase:** E-Rechnung, ZUGFeRD, XRechnung (später möglich), Buchhaltung, Zahlungsverwaltung, Bankanbindung, Mahnwesen und steuerliche Auswertungen.
- **Umsetzung:** siehe Abschnitt 27.

### 26.4 (5.7.4) Bestehende PDF-Dokumente
- Die bestehenden PDF-Dokumente werden auf die gemeinsame Gestaltung überführt (umgesetzt, Abschnitt 28).
- Gesamtaufmaß und abrechnungsbezogene Leistungsnachweise werden überarbeitet (Vormerkungen aus 5.3.1 und 5.5.2.1).
- Archivierte Dokumente bleiben unverändert. Ein vor 5.7.4 archiviertes Original zeigt daher weiterhin den früheren Aufbau (z. B. einen Kompakt-Rapport ohne rechtsbündigen Informationsblock); das ist beabsichtigt.

## 27. Umsetzung Phase 5.7.3 – Optionale eigene Rechnungserstellung

Calight bleibt standardmäßig die Vorbereitung für externe Rechnungen. Optional erstellt Calight zu einer vorbereiteten Abrechnung eine vollständige Rechnung als PDF. Die Umsetzung erhebt keinen Anspruch auf Rechtskonformität; Rechnungsform, Steuerbehandlung und Pflichtangaben verantwortet der Anwender. Grundlage der Pflichtangaben sind § 14 Abs. 4 und 5 UStG, § 14a Abs. 5 UStG, § 33 und § 34a UStDV (Stand der amtlichen Fassung auf gesetze-im-internet.de, ohne Datumsangabe abgerufen am 27.12.2026).

### 27.1 Grundentscheidungen
- **Modul `invoicing`** („Eigene Rechnungen erstellen“, Einstellungen → Module): standardmäßig aus, setzt `billing` voraus (Aktivieren ohne Abrechnung wird abgewiesen; wird `billing` deaktiviert, gilt `invoicing` als inaktiv). Ausgeschaltet ist die Oberfläche unverändert; erstellte Rechnungen bleiben abrufbar, Korrekturen und Stornos bleiben möglich; das Umschalten ändert keine Daten. Bei aktivem Modul zeigt die Modulseite den E-Rechnungs-Hinweis.
- **Keine zweite Abrechnungslogik:** Eine eigene Rechnung ist die vorbereitete Abrechnung, gebucht über `BillingService::book()` – `external_number` = eigene Rechnungsnummer, `external_issuer` leer (eigener Betrieb), `external_system` „Calight“, `external_net_total` = vorbereiteter Betrag, `external_gross_total` = Zahlbetrag brutto. Kennzahlen, Ketten, Doppelschutz, Leistungsverbrauch und kaufmännischer Abschluss bleiben unverändert.
- **Festschreibung:** Tabelle `billing_invoices` (Migration `0082`) je Abrechnung höchstens einmal mit Nummer, Datum, Steuerbehandlung, Satz, Netto/Steuer/Brutto, allen für das Original maßgeblichen Angaben (`data_json` mit SHA-256) und Verweis auf das archivierte PDF (`generated_documents`, Typ `billing`, Ordner `invoices`). Trigger: unveränderlich, nicht löschbar (außer Datenbereinigung), nur zu gebuchten Abrechnungen mit derselben Nummer, und die `external_*`-Felder einer eigenen Rechnung sind gesperrt.
- **Verlauf:** Die Verlaufseinträge sind die vorhandenen Ereignisse „gebucht“ bzw. „erfasst“ der Buchung und Korrektur (die Ereignisliste von `billing_events` ist per CHECK fest; ein Tabellenumbau wäre nicht abwärtskompatibel). Die Kennzeichnung „In Calight erstellt“ ergibt sich aus `billing_invoices`.

### 27.2 Ablauf
- Bei einer vorbereiteten Abrechnung (Rechnung, Teilrechnung, Abschlagsrechnung, Schlussrechnung; Herkunft „vorbereitet“) stehen in der Aktionsleiste „Rechnung erstellen“ und „Externe Rechnung erfassen“; Leistungsaufstellung und Rechnungstext bleiben.
- Dialog: Empfänger und Anschrift aus dem Snapshot der Vorbereitung (nur lesend; anderer Empfänger = verwerfen und neu vorbereiten), Rechnungsdatum (heute; nicht in der Zukunft, nicht vor dem Vorbereiten), voraussichtliche Nummer, Leistungsdatum bzw. -zeitraum (Pflicht), Bezeichnung, Art des Empfängers (Unternehmer/Privatperson – Pflicht, keine automatische Einordnung), Steuerbehandlung und Satz, Zahlungsziel; eingeklappt: USt-IdNr. des Empfängers, Einleitung, Zahlungsbedingungen, Hinweise, Schlusstext, PDF-Vorlage. Vorbelegung aus „Rechnungsbedingungen“.
- **Vorschau:** PDF mit Wasserzeichen „ENTWURF“ und Nummer „Entwurf“; keine Nummer, keine Buchung, keine Ablage.
- **Verbindliche Erstellung** (`InvoiceService::issue`, nach Bestätigung): eine Transaktion (`BEGIN IMMEDIATE`) mit Nummernvergabe, Pflichtprüfung, PDF-Erzeugung, Ablage, Buchung und Festschreibung. Fehler (auch beim Schreiben der Datei) rollen alles zurück; die abgelegte Datei wird entfernt; keine Nummer wird verbraucht. Doppelklick, parallele Fenster und Wiederholungen liefern die bereits erstellte Rechnung (Prüfung unter der Schreibsperre, zusätzlich eindeutiger Schlüssel je Abrechnung).
- Pflichtangaben des Ausstellers: Firmenname, Straße, PLZ, Ort und Steuernummer oder USt-IdNr.; fehlen sie, wird mit Verweis auf die Einstellungen abgewiesen.

### 27.3 Nummern
- Neue Nummernkreise `invoice` (Präfix RE, `{K}{JJJJ}{MM}{NR}`, z. B. RE202612001) und `invoice_correction` (RK); getrennt von `billing` (ABR). Vergabe ausschließlich bei der verbindlichen Erstellung, keine Wiederverwendung, keine nachträgliche Änderung. Unter Einstellungen → Nummernkreise nur bei aktivem Modul sichtbar.
- Kollisionen: Bereits erfasste externe Rechnungsnummern (`billings.external_number`) werden bei der Vergabe übersprungen. Ähnelt die nächste Nummer einer erfassten (ohne Trennzeichen gleich), wird die Erstellung mit Empfehlung eines eigenen Präfixes abgewiesen. Empfehlung bei parallelem Einsatz einer externen Rechnungssoftware: getrennte Präfixe bzw. Zählerbereiche.

### 27.4 Steuer
- `standard`: Umsatzsteuer je Betrag = Netto × Satz, kaufmännisch auf Cent gerundet. Satz > 0 Pflicht.
- `reverse_charge`: kein Steuerausweis, Hinweis „Steuerschuldnerschaft des Leistungsempfängers“ (§ 14a Abs. 5 UStG); nur mit Empfänger „Unternehmer“.
- `small_business`: kein Steuerausweis, Hinweis auf § 19 UStG.
- Beide sind eigene Behandlungen, kein Satz von 0 % (Datenbank-CHECK: Steuer nur bei `standard`).
- Privatperson als Empfänger: Hinweis auf die Aufbewahrungspflicht (§ 14 Abs. 4 Satz 1 Nr. 9, § 14b Abs. 1 Satz 5 UStG).
- Calight ordnet Kunden oder Leistungen steuerlich nicht automatisch ein.

### 27.5 Belegarten, Schlussrechnung und Abschläge
- Rechnung, Teilrechnung (abgeschlossene, abgrenzbare Leistungen aus der vorbereiteten Abrechnung), Abschlagsrechnung (nur manueller Betrag, wie bisher), Schlussrechnung (Gesamtleistungsaufstellung).
- **Schlussrechnung:** Rechnungsabschluss mit Gesamtleistung (Netto, Steuer, Brutto), jeder früheren Rechnung und jedem verrechneten Abschlag einzeln mit Nummer und Datum (negativ) und dem Zahlbetrag. Steuer: Steuer der Gesamtleistung minus Steuer jedes abgezogenen Betrags; dadurch ergeben Gesamtleistung − Abzüge exakt den Zahlbetrag, ohne doppelte Anrechnung von Netto- oder Steuerbeträgen (Praxisbeispiel: 5.753,34 / 1.093,13 / 6.846,47 − 2.500,00 / 475,00 / 2.975,00 = 3.253,34 / 618,13 / 3.871,47).
- **Vereinnahmte Abschläge:** Je verrechnetem Abschlag wird der Zahlungseingang bestätigt (vollständig, teilweise mit Betrag, nicht). Abgezogen wird ausschließlich der in der Abrechnung vorbereitete Betrag. Weicht der eingegangene Bruttobetrag davon ab oder ist der Abschlag nicht bezahlt, wird mit Begründung und Ausweg (Abrechnung verwerfen, Verrechnung im Entwurf anpassen, erneut vorbereiten) abgewiesen. Die Bestätigung wird festgeschrieben.
- **Unklare Steuer früherer Belege sperrt:** Eigene Belege müssen dieselbe Steuerbehandlung und denselben Satz haben; extern erfasste Belege brauchen einen Bruttobetrag, der Netto + Steuer zum gewählten Satz entspricht. Sonst Abweisung mit Ausweg („Referenzdaten berichtigen“ bzw. Schlussrechnung extern erstellen). Abweichende Steuersätze in einer Schlussrechnung werden nicht unterstützt.
- Schlussrechnung über 0,00 € ist möglich (vollständig durch Abschläge gedeckt; Hinweis „kein Betrag mehr zu zahlen“).

### 27.6 Korrekturen und Stornos eigener Rechnungen
- Nur über „Rechnungskorrektur“ an der eigenen Rechnung (`InvoiceService::correct` → `BillingService::correct` mit `ownIssue`): eigener Beleg mit Nummer aus `invoice_correction`, heutigem Datum, Bezug auf das Original, eigenem archiviertem PDF, Steuerbehandlung und Satz aus dem Original. Bezeichnung „Rechnungskorrektur“ bzw. „Stornorechnung“, nie „Gutschrift“ (§ 14 Abs. 4 Satz 1 Nr. 10 UStG reserviert den Begriff für das Gutschriftsverfahren).
- Steuer: Teilkorrektur Netto × Satz; vollständiges Storno eines unveränderten Belegs übernimmt dessen Steuer exakt. Leistungsfreigaben wie in Phase 5.5.3.
- „Stornieren und Ersatzrechnung erfassen“ ist für eigene Rechnungen gesperrt: stornieren (mit Freigabe der Leistungen), neu abrechnen, neue Rechnung erstellen. So werden auch Empfänger- oder Zeitraumfehler berichtigt.
- „Referenzdaten berichtigen“ und das Ersetzen des Rechnungs-PDF sind für eigene Rechnungen gesperrt (Dienst und Trigger). Umgekehrt ist der eigene Korrekturbeleg für extern erfasste Rechnungen nicht verfügbar.
- Korrekturen bleiben bei deaktiviertem Modul möglich (Recht `billing.write`, aktives Abrechnungsmodul).

### 27.7 PDF, Einstellungen, Archiv, Rechte
- `InvoicePdf` auf `LetterheadPdf` (Klassisch/Kompakt, Logo, voller Fuß mit Steuernummer, USt-IdNr. und Bank); Kopf und Fuß werden für Rechnungen unabhängig von den allgemeinen Ausblendoptionen gezeigt. Leistungsteil über `ServiceStatementPdfService::renderSections` (LV-Struktur, Mehrmengen, Rapporte, Nachträge). Zahlbetrag hervorgehoben, Zahlungsziel mit Fälligkeitsdatum und Bankverbindung, Verwendungszweck = Rechnungsnummer.
- Ausstellerangaben werden mit der Rechnung festgeschrieben; spätere Änderungen von Firmendaten, Texten, Logo oder Vorlagen verändern das archivierte Original nicht. Der Abruf liefert immer das Original (Prüfsumme wird kontrolliert).
- Einstellungen: Dokumentarten „Rechnung“ und „Rechnungskorrektur“ (Standard Klassisch) mit Mustervorschau; Bereich „Rechnungsbedingungen“ (Einleitung, Schluss, Zahlungsziel 0–365 Tage, Zahlungsbedingungen, Hinweise; in `document_settings`, keine Migration). Beides nur bei aktivem Modul sichtbar.
- Rechte: Erstellen `billing.write` + `commercial.read` und aktives Modul; Abruf `billing.read` + `commercial.read`. Monteure haben keinen Zugriff. Datenbereinigung: `billing_invoices` gehört zum Bereich „Abrechnungen“, Nummernvergaben `invoice`/`invoice_correction` ebenfalls.

### 27.8 Nicht unterstützt
E-Rechnung (XRechnung, ZUGFeRD, XML), Buchhaltung, Kontierung, Zahlungsverwaltung, offene Posten, Mahnwesen, Bankanbindung, automatischer Versand, Lexware-Schnittstelle, auftragsübergreifende Sammelrechnungen, abweichende Steuersätze innerhalb einer Rechnung, Kleinbetragsrechnungen nach § 33 UStDV als eigene Form, innergemeinschaftliche Lieferungen und sonstige Leistungen ins Ausland, Gutschriftsverfahren, Fremdwährungen, Skontoberechnung (nur als Text), Rechnungen ohne vorbereitete Abrechnung, Anzahlungsrechnungen mit Steuer auf nicht vereinnahmte Beträge, Teilzahlungs- und Ratenpläne.

### 27.9 Feinschliff Phase 5.7.3.1
- **Dialog „Rechnung erstellen“:** breiter Dialog (bis 1040 px), Bezeichnung über die volle Breite, Gruppen „Rechnung“ (Empfänger kompakt, Rechnungsdatum, Zahlungsziel), „Leistung“ (Beginn/Ende bzw. „Einzelner Leistungstag“; gleiche Daten gelten als ein Tag) und „Steuer“. Die Rechnungsnummer erscheint nur als dezente Vorschau. „Weitere Angaben“ nutzt zwei Spalten (Einleitung/Schlusstext, Zahlungsbedingungen/Hinweise, PDF-Vorlage, Langtexte). E-Rechnungshinweis einzeilig. Aktionsleiste dauerhaft sichtbar: links „PDF-Vorschau“, rechts „Abbrechen“ und „Rechnung erstellen“ (weiterhin mit Bestätigung).
- **Validierung:** Fehler stehen am Feld und verschwinden, sobald die Eingabe gültig ist. § 13b ist bei „Privatperson“ nicht wählbar, die USt-IdNr. des Empfängers nur bei Unternehmern sichtbar, der Steuersatz nur bei regulärer Besteuerung. Die serverseitige Prüfung bleibt vollständig; eingeordnet wird nichts automatisch.
- **Summenübersicht:** `POST /api/billings/{id}/invoice-totals` liefert Netto, Steuer und Brutto (bei Verrechnung je Zeile) über dieselbe Berechnung wie die Erstellung (`finalEntries` + `InvoiceDocument::closing`), ohne Nummer und ohne Speichern. Probleme bei Zahlungseingängen bzw. Steuerangaben früherer Belege kommen als Hinweis je Abschlag mit Lösungsweg; die Erstellung lehnt sie unverändert ab.
- **Festgeschriebene Steuer früherer Belege:** In der Schlussrechnung wird je früherem Beleg die festgeschriebene Umsatzsteuer abgesetzt, wenn sie eindeutig ist: eigene Rechnung samt eigener Korrekturbelege (Summe der festgeschriebenen Netto- und Steuerbeträge muss dem verrechneten Netto entsprechen) bzw. erfasste Rechnung ohne Korrektur mit Bruttobetrag. Sonst Netto × Satz. Damit entfällt der in 5.7.3 genannte mögliche Centunterschied bei korrigierten Belegen.
- **PDF:** Ohne frühere Rechnungen und Abschläge nur ein kompakter, rechtsbündiger Block „Summe netto / Umsatzsteuer / Gesamtbetrag brutto“; die Verrechnungstabelle („Verrechnung“) nur, wenn tatsächlich verrechnet wird, darunter der Zahlbetrag. Keine Überschrift „Rechnungsabschluss“ bzw. „Rechnungsbetrag“ mehr, keine eigene Überschrift „Zahlung“; Bankverbindung in einer Zeile, IBAN in Vierergruppen (auch im Fuß), Verwendungszweck = Rechnungsnummer. Aufbewahrungshinweis kleiner und gedämpft, Nachweise als einzeilige Fußnote. Briefgeometrie unverändert. Bereits archivierte Originale bleiben unverändert (sie werden nie neu erzeugt).
- **Positionslangtexte:** Einstellung „Positionslangtexte auf Rechnungen anzeigen“ unter Rechnungsbedingungen (Standard an), beim Erstellen einmalig änderbar und festgeschrieben (`showLongTexts`). Ohne Langtexte bleiben Nummer, Kurztext, Menge, Einheit, Preise und Ergänzungen wie „Anerkannte Mehrmenge“; fehlt der Kurztext, bleibt der Langtext als Beschreibung. Gilt nur für eigene Rechnungen.
- **Leistungszeitraum:** Vorschlag aus den Quellen der Abrechnung: erfasste Leistungszeiträume der enthaltenen Aufmaße und Leistungstage der Rapporte, ergänzt um den Zeitraum der Abrechnung; Schlussrechnung: Zeitraum des Gesamtauftrags. Das Aufmaßdatum ist kein Leistungsdatum: Fehlt der Leistungszeitraum eines Aufmaßes, nennt der Dialog das Aufmaß mit Aufmaßdatum als Hinweis, ein Datum wird nicht abgeleitet. (Praxisfall ABR202612004: Liegt für AM202612001 kein Leistungszeitraum vor, bleibt der 22.12.2026 aus dem Rapport, mit Hinweis auf AM202612001.)
- **Datenbereinigung:** Sind in Calight ausgestellte Rechnungen betroffen, sperrt die Vorschau, bis „Ausgestellte Testrechnungen einschließen“ gewählt ist.
- **Migration 0082:** Nummernkreise mit `INSERT OR IGNORE`; vorhandene Kreise `invoice`/`invoice_correction` bleiben unverändert und werden verwendet. Die Datei wurde vor Auslieferung angepasst (noch nicht veröffentlicht); bereits ausgeführt ändert sie nichts.
- **Fehler beim Erstellen:** Nummer, Buchung, Festschreibung und Ablage laufen in einer Transaktion; schlägt die PDF-Erzeugung fehl, wird nichts gespeichert. Nach dem Ablegen auftretende Fehler entfernen die bereits geschriebene Datei wieder. Ein Abbruch des PHP-Prozesses genau zwischen Dateiablage und Commit kann eine nicht verknüpfte Datei hinterlassen (keine Rechnung, keine Nummer).

## 28. Abschluss Phase 5.7.4 – PDF-Layoutkorrekturen

Keine Neugestaltung; Korrekturen in der gemeinsamen Layout-Engine (`LetterheadPdf`), die für alle Dokumentarten gelten. Archivierte Originale bleiben unverändert (sie werden nie neu erzeugt).

- **Angabenblöcke (`facts`)**: Beschriftungsspalte = längste vorhandene Beschriftung des Blocks plus kleine Sicherheitsreserve (2 pt), danach 4 mm Abstand (zusammen rund 4,7 mm); Werte linksbündig untereinander. Kurze Beschriftungen werden nie umbrochen (früherer Fehler „Auftra|g“); nur Beschriftungen über 40 % des Satzspiegels brechen um. Optional (`skipRepeated`) entfallen Werte, die die Projektüberschrift bereits enthält (Leistungsaufstellung, Rechnung, Aufmaß); Auftragsnummer und Belegbezug bleiben.
- **Leistungsaufstellung**: Summenzeile bleibt; geringerer Abstand zwischen Summenzeile und „Nachweise“.
- **Tabellen**: Spaltenköpfe höchstens zweizeilig mit Wortumbruch, nie abgeschnitten; Spaltenbreite berücksichtigt das längste Wort des Kopfes. Titel- und Titelsummenzeilen überspannen leere Folgespalten.
- **Bewertetes Aufmaß**: einheitliche Spalten „Einh.“, „Dieses Aufmaß“ (fett), „EP netto“, „Betrag netto“. Bei genau einer Abrechnungsgrundlage ohne Anpassung entfällt die Überschrift „Summen“; die Nettosumme steht als Summenzeile direkt unter der Tabelle. Mehrere Grundlagen behalten die ausführliche Übersicht.
- **Aufmaßnachweis und bewertetes Aufmaß**: Menge dieses Aufmaßes fett, kürzere Erläuterungen, gleiche Beschriftungen; Mengenlogik unverändert.
- **Rapport**: Informationsblock nur mit Auftragsnummer (kein doppeltes „Nr. RP…“); der vollständige Auftragstitel steht als Projektüberschrift unter der Dokumentart; Objekt, Einsatzort und Ansprechpartner im kompakten Angabenblock.
- **Bestätigungsblock**: Unterschrift, Name, Zeitpunkt, Art der Bestätigung und Prüfsumme bilden einen Block, der nur gemeinsam umbricht (nie eine Seite nur mit der Prüfsumme). Die Prüfsumme steht vollständig, dezent (6,5 pt, gedämpft) und ohne Auslassungszeichen, mit kontrolliertem Umbruch und der Aussage, worauf sie sich bezieht: „Prüfsumme der eingereichten Nachweisdaten zu Rapport … (SHA-256)“.
- Regressionstests: `PdfLayoutTest` (Beschriftungen, Spaltenköpfe, überspannende Zeilen, Bestätigungsblock), `DocumentOutputTest` (Rapportkopf).

## 29. Phase 5.7.5 – Dokumentintegrität und Archivprüfung

### 29.1 Grundsatz
Schlanke Integritätskontrolle: Für jedes dauerhaft archivierte verbindliche Original ist bei der Archivierung eine SHA-256-Prüfsumme über die **vollständigen Dateibytes** gespeichert. Jeder Abruf vergleicht die Datei mit dieser Referenz. Das ist **keine** elektronische Signatur, kein Zeitstempel und kein Manipulationsschutz gegenüber Personen mit Zugriff auf Server und Datenbank; es weist unbeabsichtigte oder nachträgliche Veränderungen der Datei nach. Aussagen zur GoBD-Konformität werden daraus nicht abgeleitet. Keine externen Dienste, Zertifikate oder Blockchain.

Keine eigene Archivinfrastruktur: Die Prüfung nutzt die vorhandenen Ablagen und ihre bereits vorhandenen Prüfsummenspalten (Bestandsaufnahme: alle Archivquellen hatten bereits eine SHA-256 der Dateibytes; neue Spalten waren nicht nötig).

### 29.2 Dokumentarten

| Dokumentart | Festschreibung | Archivierung (Ablage) | Prüfsumme | Grundlage | Sichtbare Prüfsumme im PDF | Erneuter Download | Abweichende Vorlage | Rechte |
|---|---|---|---|---|---|---|---|---|
| Angebot, Nachtrag | Abgabe | bei Abgabe (`offers.submitted_pdf_*`) | SHA-256 | PDF-Bytes | nein | Original, geprüft | keine Vorlagenwahl | `offers.read` |
| Bewertetes Aufmaß | Abschluss | beim ersten Abruf (`generated_documents`) | SHA-256 | PDF-Bytes | nein | Original, geprüft | nicht archivierte Kopie mit Namenszusatz | `measurements.read` + `commercial.read` |
| Aufmaßnachweis (ohne Preise) | Abschluss | beim ersten Abruf (`generated_documents`) | SHA-256 | PDF-Bytes | nein | Original, geprüft | nicht archivierte Kopie | `measurements.read` (auch Monteure) |
| Gesamtaufmaß | – (laufender Stand) | nicht archiviert | – | – | nein | jeweils neu erzeugt | frei | wie Aufmaß |
| Rapport | Einreichung (Datensnapshot) | PDF beim ersten Abruf je Stand (`generated_documents`) | SHA-256 der Datei **und** Nachweisprüfsumme `submitted_sha256` | Datei: PDF-Bytes; Nachweis: eingereichte Daten (`WorkReportService::proofHash`) | ja: Nachweisprüfsumme im Bestätigungsblock | Original, geprüft | nicht archivierte Kopie | `workreports.read` (Monteure: eigene bzw. sichtbare Aufträge) |
| Rapport-Bestätigungsnachweis (Unterschrift, Rücklauf) | Bestätigung | bei Bestätigung (`work_reports.confirmation_evidence_*`) | SHA-256 | Datei-Bytes | – | Original, geprüft | – | `workreports.read` |
| Tagesbericht | Freigabe (Revisionen) | bei Freigabe (`daily_report_statements`) | SHA-256 | PDF-Bytes | nein | Original, geprüft | keine Vorlagenwahl | `reports.read` |
| Stundennachweis | Freigabe (Revisionen) | bei Freigabe (`time_statements`) | SHA-256 | PDF-Bytes | nein | Original, geprüft | – | eigene: `timesheet.own`; alle: `timesheet.manage` |
| Bestellung | Auslösen (Fassungen) | bei Auslösung (`purchase_order_documents`, `own_order`) | SHA-256 | PDF-Bytes | nein | Original, geprüft | keine Vorlagenwahl | `purchases.read` + `costs.read` |
| Lieferantenbeleg (Upload) | Hochladen | `purchase_order_documents` | SHA-256 | Datei-Bytes | – | Original, geprüft | – | `purchases.read` (Rechnungen zusätzlich `costs.read`) |
| Leistungsaufstellung | Vorbereiten (`statement_snapshot`) | beim ersten Abruf je Variante (`generated_documents`) | SHA-256 | PDF-Bytes | nein | Original, geprüft | nicht archivierte Kopie | `billing.read` + `commercial.read` |
| Eigene Rechnung, Korrektur, Storno | Erstellung | bei Erstellung in derselben Transaktion (`generated_documents` + `billing_invoices`) | SHA-256 | PDF-Bytes | nein | Original, geprüft | Wahl nur bei Erstellung | `billing.read` + `commercial.read` |
| Rechnungs-PDF (Upload, extern) | Hochladen | `billing_files` | SHA-256 | Datei-Bytes | – | Original, geprüft | – | `billing.read` + `commercial.read` |
| Entwürfe, Vorschauen, Muster | – | nie archiviert | – | – | – | jeweils neu erzeugt | frei | wie Dokumentart |

Fotos und allgemeine Anhänge sind keine verbindlichen Originale und gehören nicht zur Archivprüfung.

**Eingereichter Nachweis und bestätigtes Dokument (Rapport):** Die im PDF sichtbare Prüfsumme bezieht sich auf die eingereichten **Nachweisdaten** (Datensnapshot bei der Einreichung), nicht auf die PDF-Datei; deshalb ist sie auch nach Gestaltungsänderungen gültig und erscheint bei jeder Darstellung gleich. Die Integrität der PDF-Datei selbst prüft der Abruf über die Datei-Prüfsumme im Archiv. Die Bestätigung (Unterschrift bzw. Rücklauf) übernimmt die Nachweisprüfsumme als `confirmation_sha256`. Sichtbare Prüfsummen gibt es nur bei Bestätigungen.

### 29.3 Prüfung beim Abruf
- Zentral in `Domain\Document\DocumentIntegrity` und `AttachmentStore::readVerified`; genutzt von allen Abrufwegen archivierter Originale (Angebot, Aufmaß, Rapport samt Nachweis, Tagesbericht, Stundennachweis, Bestellung und Belege, Leistungsaufstellung, Rechnungen).
- Zustände: **bestätigt**, **ohne Referenzprüfsumme**, **Datei nicht gefunden**, **abweichende Prüfsumme**, **technischer Prüffehler**.
- Eine abweichende, fehlende oder unlesbare Datei wird **nie** ausgeliefert (HTTP 409/404/500, im Browser eine kurze Fehlerseite, bei JSON-Anfragen `error`/`integrity`). Meldung bei Abweichung: „Dokumentintegrität verletzt. Die archivierte Datei stimmt nicht mit der ursprünglich gespeicherten Prüfsumme überein.“
- Jeder Vorfall wird im Server-Log protokolliert (Art und Archivbezug wie `generated_documents:<id>`, ohne Inhalte, Pfade oder Prüfsummen).
- Keine automatische Neuberechnung, Neuerzeugung oder Ersetzung. Wiederherstellung: Datei aus der Sicherung an denselben Speicherort zurückspielen (`docs/storage.md`), danach `php bin/console documents:verify` ausführen.

### 29.4 Schutz der Referenzen (Migration 0083)
Nur Trigger, keine Daten- oder Strukturänderung. Ausnahme ist ausschließlich die administrative Systembereinigung (`system_purge_guard`).
- `generated_documents`: weder ändern noch löschen.
- `purchase_order_documents`: Datei, Prüfsumme, Art, Fassung und Zuordnung unveränderlich; ausgelöste Bestell-PDFs nicht löschbar (hochgeladene, ungenutzte Belege weiterhin entfernbar).
- `offers`: Pfad und Prüfsumme des abgegebenen PDFs nach dem Setzen unveränderlich; abgegebene Angebote nicht löschbar.
- `work_reports`: Nachweisprüfsumme sowie Pfad und Prüfsumme des Bestätigungsnachweises einmalig setzbar; eingereichte Rapporte nicht löschbar.
- `measurements`: abgeschlossene Aufmaße nicht löschbar.
- Bereits zuvor geschützt: `billing_files`, `billing_invoices`, `time_statements`, `daily_report_statements`.
- Fremdschlüsselkaskaden erreichen Archivzeilen nicht ohne diese Trigger (z. B. Löschen einer Bestellung mit Bestell-PDF wird abgelehnt). Es gibt keine automatische Löschung nach Aufbewahrungsfristen.

### 29.5 Oberfläche und Rechte
- Dokumentenübersicht: Schaltfläche „Integrität prüfen“ je archiviertem Original (kein neuer Menüpunkt). Ergebnis direkt unter dem Dokument: „✓ Dokumentintegrität bestätigt“ nur nach einem tatsächlichen Vergleich, mit Archivierungszeitpunkt, erstellender Person, gekürzter Prüfsumme (Kopieren übernimmt den vollständigen Wert) und Prüfzeitpunkt. Noch nicht archivierte Dokumente (Archivierung beim ersten Abruf) werden als solche genannt.
- `GET /api/documents/integrity?id=<Übersichts-ID>`: nur für Dokumente, die der Benutzer in der Übersicht sehen darf (gleiche Rechteprüfung, ohne `commercial.read` nur der Aufmaßnachweis); keine Speicherpfade in der Antwort. Keine öffentlichen Seiten.
- Gesamtprüfung nur per Konsole (Serverzugang): `php bin/console documents:verify [--type=<Art>]`, rein lesend, Eintrag für Eintrag (blockweises Hashing), Ausgabe der Anzahlen je Zustand und der Auffälligkeiten (Art, Nummer, Archiv-ID, Zustand), keine Inhalte und keine Mitarbeiternamen. Exit-Code 0 = in Ordnung, 1 = fehlende oder abweichende Dateien, 2 = technische Prüffehler. Arten: `offer`, `change_order`, `measurement`, `work_report`, `work_report_evidence`, `daily_report`, `time_statement`, `purchase_order`, `purchase_document`, `service_statement`, `invoice`, `external_invoice`.
- Keine Prüfung in Listen oder auf der Übersichtsseite; geprüft wird nur das abgerufene Dokument.

### 29.6 Altbestand
Alle Archivquellen speichern ihre Prüfsumme seit ihrer Einführung zwingend (Spalten `NOT NULL` bzw. bei der Abgabe gemeinsam mit dem Pfad gesetzt). Altbestand ohne Referenz ist daher praktisch nicht zu erwarten; `documents:verify` weist ihn als „Ohne Referenzprüfsumme“ aus, der Abruf liefert solche Dateien ohne Bestätigung. Ein Befehl zum nachträglichen Erfassen von Prüfsummen wurde deshalb bewusst nicht gebaut: Eine nachträglich berechnete Prüfsumme belegt nur den heutigen Dateistand und dürfte nicht als ursprüngliche Referenz gelten. Sollte die Prüfung auf OMV Altbestand zeigen, wird ein solcher Befehl (zuerst nur lesend, mit Herkunftsvermerk, ohne Überschreiben) in 5.9 nachgeholt.

### 29.7 Bekannte Grenze
Leistungsaufstellung, Rapport und Aufmaß werden beim **ersten Abruf** archiviert, nicht beim Festschreiben. Ändern sich Firmendaten, Logo oder Standardvorlage zwischen Festschreibung und erstem Abruf, zeigt das Original bereits den neuen Stand (die fachlichen Daten sind festgeschrieben). Die Umstellung auf Archivierung beim Festschreiben wird in 5.9 bewertet.

### 29.8 Zukünftig (nicht umgesetzt)
QR-Code mit Prüfsumme auf Dokumenten, Prüfung durch Kunden über ein Kundenportal, qualifizierte Zeitstempel bzw. Signaturen, regelmäßige automatische Archivprüfung mit Benachrichtigung.

### 29.9 Soll-Ist Phase 5.7

| Teil | Umgesetzt | Automatisiert getestet | Visuell geprüft | Auf OMV zu prüfen | Zurückgestellt / offen |
|---|---|---|---|---|---|
| 5.7.1 Vorlagen „Klassisch“/„Kompakt“, Typografie, Umbruch | ja | ja (`PdfLayoutTest`, `PdfTemplateTest`) | Muster lokal geprüft | Testlauf, Muster 0x–4x | – |
| 5.7.2 Leistungsaufstellung | ja | ja (`ServiceStatementTest`, `ServiceStatementModelTest`) | Muster 25–29 | Testlauf, Praxisabnahme | – |
| 5.7.3/5.7.3.1 Eigene Rechnungen | ja | ja (`InvoiceTest`, `InvoiceDocumentTest`) | Muster 50–56 | Testlauf, Praxisabnahme | E-Rechnung (27.8) |
| 5.7.4 Kopfbereich und Layoutkorrekturen | ja | ja (`PdfLayoutTest`, `DocumentOutputTest`) | nein (nur Textprüfung der PDFs) | Testlauf, Sichtprüfung aller Muster | – |
| 5.7.5 Dokumentintegrität | ja | ja (`DocumentIntegrityTest`, `documents.test.js`) | Oberfläche nicht im Browser geprüft | Migration 0083, Testlauf, `documents:verify` auf dem Bestand | Nacherfassung für Altbestand (29.6), Archivierung beim Festschreiben (29.7) |

## 30. Phase 5.8.1 – Globale Abrechnungsübersicht

### 30.1 Bestandsaufnahme vor der Umsetzung

- „Abrechnungen“ (`/billings`) war eine reine Belegliste (`BillingService::page`) ohne Summen und ohne Zeitraum.
- Die kaufmännischen Kennzahlen je Auftrag entstanden ausschließlich im Reiter „Abrechnung“ (`orderOverview`, `positionSelection`) und in der Abschlussprüfung (`closureFacts`, `OrderClosureCheck::commercial`) – mit doppelter Berechnung in `orderOverview` und `closureFacts`.
- Eigene Rechnungen (5.7.3) galten in Liste und Abschlussprüfung als „ohne PDF“, obwohl ihr archiviertes Original vorliegt (korrigiert, siehe 30.6).

### 30.2 Aufbau

- Hauptmenü unverändert „Abrechnungen“; zwei Reiter mit eigener Adresse: **Auftragsübersicht** `/billings` (Standard) und **Belege** `/billings/documents`. Bestehende Links auf `/billings/{id}` bleiben gültig.
- Suche, Filter, Sortierung und Seite stehen in der Adresse und je Reiter im Sitzungsspeicher; der Reiterwechsel und die Rückkehr aus einem Vorgang stellen den letzten Stand wieder her. Spätere Phasen öffnen die Übersicht mit vorbelegten Filtern (z. B. `/billings?state=billable`, `/billings/documents?order=…&period=month`).
- Auftragsübersicht: eine Zeile je Auftrag – Nummer (mit operativem Status und Kennzeichen „Abgeschlossen“ für den kaufmännischen Abschluss), Bezeichnung und Kunde/Objekt gestapelt, Prognose, Abgerechnet, Vorbereitet, Jetzt abrechenbar, Handlungsbedarf, Aktion „Abrechnung“ (Reiter im Auftrag). Eine ausklappbare Detailzeile lädt die Herleitung erst beim Öffnen (`GET /api/billings/overview/{orderId}`). Keine Bearbeitung in der Übersicht.
- Kennzahlenleiste (`billing-kpis.js`, wiederverwendbar für 5.8.2) über die gesamte gefilterte Menge, nicht nur die Seite. „Vorbereitet“ und „Jetzt abrechenbar“ sind zugleich Direktfilter.

### 30.3 Kennzahlen (Definitionen)

Alle Beträge netto. Jede Zeile entspricht exakt dem Reiter „Abrechnung“ des Auftrags: `BillingService::orderFigures()` nutzt dieselbe Berechnungsgrundlage (`figureBase`) wie `orderOverview()` und `closureFacts()` – eine Berechnung je Auftrag, keine zweite Logik.

| Begriff | Definition |
|---|---|
| Vertragswert | Ursprünglicher Auftragswert plus angenommene Nachträge (`currentContractNetTotal`) |
| Erlösprognose | Leistungsprognose aus Vertrag und Mengen (anerkannte Mehrmengen, abzüglich Entfall) plus abrechenbare Rapportleistungen, abzüglich endgültiger Nachlässe, eingeordneter Differenzen und Verzichte, plus zusätzlicher Erlös (22.5, 13.4). Ohne Leistungsprognose (Regieauftrag) „–“, nie 0. Stornos und Freigaben ändern sie nicht |
| Ausgeführt | Aufgemessene bzw. bewertete Leistung (Aufmaße, Rapporte); Grundlage von „Jetzt abrechenbar“ |
| Abgerechnet | Summe der wirksamen Beträge erfasster Rechnungen einschließlich Korrekturen und Stornos (`invoicedNetTotal`); Abschläge zählen nur einmal (Gesamtschlussrechnung ohne verrechnete Abschläge). „Bekannte Teilsumme“, wenn ein Beleg ohne Betrag erfasst ist |
| Wirksamer Rechnungsbetrag | Erlöswirkung eines gebuchten Belegs (`BillingCalculator::effect`): Grundarten positiv, Korrektur/Storno negativ, Storno eines Stornos wieder positiv, Ausbuchung 0 |
| Vorbereitet | Vorbereitete Abrechnungen ohne erfasste Rechnung (`preparedNetTotal`). Reserviert Leistungen und zählt nie zugleich als abrechenbar. Entwürfe reservieren nichts; verworfene Abrechnungen wirken nicht |
| Noch abrechenbar (bis 1.0.0-rc.1 „Jetzt abrechenbar“) | Verfügbare Aufmaßleistung (`PositionBillingState::totals()['availableValue']`, nur Angebotsaufträge) plus verfügbare Rapportleistung (`availableAmount`). Ausgeführt, freigegeben, weder abgerechnet noch vorbereitet. Ungeklärte Mengen, „Nach Vertrag“-Mengen ohne Bestätigung und nicht berechnete Leistungen zählen nicht. **Nie** Prognose − Abgerechnet − Vorbereitet |
| Offene Abschläge | Abschlagsrechnungen, die noch nicht mit einer Schlussrechnung verrechnet sind (`openProgressNetTotal`); nur Hinweis |
| Restwert | Vertragswert − abgerechnete Leistung (`remainingContractNetTotal`, Reiter „Abrechnung“); nicht Teil der Übersicht, weil er keine abrechenbare Leistung bedeutet |
| Periodenbewegung | Belegliste: Erlöswirkung der Belege mit Belegdatum im Zeitraum (30.5) – unabhängig vom aktuellen Abrechnungsstand eines Auftrags |

Kein Kennwert heißt Zahlung, Zahlungseingang oder offener Zahlbetrag.

Kennzahlenleiste: Erlösprognose summiert nur Aufträge mit Prognose und nennt die Anzahl ohne Prognose; Abgerechnet, Vorbereitet und Jetzt abrechenbar summieren alle Treffer und nennen die Anzahl betroffener Aufträge.

### 30.4 Status, Handlungsbedarf, Filter und Sortierung

- Operativer Auftragsstatus (Offen, In Bearbeitung, Abgeschlossen) und kaufmännischer Stand (offen, abgeschlossen mit Abschlussart; wiedereröffnet = offen) werden getrennt angezeigt.
- Handlungsbedarf aus `OrderClosureCheck::commercial` mit den vorberechneten Abrechnungsdaten (kein zweites Regelwerk). Gewichtung: *zu klären* (Abrechnungsstand prüfen, Überabrechnung, ungeklärte Mengen, offene Leistungszuordnung, uneingeordnete Differenz) vor *zu erledigen* (Rechnung erfassen, abrechnen) vor *Hinweis* (Entwurf, fehlendes PDF, offene Abschläge; Abrechenbares bei deaktiviertem Modul). In der Zeile steht nur der wichtigste Punkt mit „+n“; die Detailzeile zeigt alle. Ein Entwurf ist kein Fehler. Kaufmännisch abgeschlossene Aufträge haben keinen Handlungsbedarf.
- Ansichten (Filter „state“): kaufmännisch offen (Standard), jetzt abrechenbar, vorbereitet, Handlungsbedarf (*zu klären*), mit Entwürfen, operativ abgeschlossen aber kaufmännisch offen, offene Leistungszuordnung, ungeklärte Mengen, nicht verrechnete Abschläge, kaufmännisch abgeschlossen, alle. Weitere Filter: Kunde, Auftragsart, Auftragsstatus. Suche: Auftragsnummer, Bezeichnung, Kunde (Name, Nummer), Objekt (Name, Nummer), Angebotsnummer. Kein Datumsfilter (ein Auftrag hat kein eindeutiges Abrechnungsdatum).
- Sortierung: Handlungsbedarf (Standard: zu klären, dann zu erledigen, dann nach abrechenbarem Betrag), Nummer, Kunde, Bezeichnung, Prognose, Abgerechnet, Vorbereitet, Jetzt abrechenbar, letzte Änderung (Auftrag oder Beleg). Aufträge ohne Prognose stehen bei Sortierung nach Prognose am Ende.

### 30.5 Belege: Datumslogik und Summen

- Belegdatum (`BillingRepository::DOCUMENT_DATE`): erfasste Rechnungen und Korrekturen → Rechnungsdatum; Ausbuchungen → Buchungstag; vorbereitete Abrechnungen → Tag der Vorbereitung; verworfene → Tag des Verwerfens; Entwürfe → Anlagetag.
- Zeitraum: von/bis oder Vorgabe (aktueller Monat, letzter Monat, aktuelles Quartal, aktuelles Jahr, Vorjahr; bezogen auf heute, serverseitig). Eine Dezember-Korrektur einer November-Rechnung zählt im Dezember und mindert den November nicht rückwirkend.
- Summen über alle Treffer: Anzahl, Rechnungen netto (Grundarten), Korrekturen/Stornos netto (negativ), Ergebnis netto, Vorbereitet getrennt (noch kein Erlös). Entwürfe, verworfene Abrechnungen und Ausbuchungen bewegen keinen Erlös und werden nur gezählt.
- Weitere Filter: Herkunft (eigene Rechnungen aus Calight / extern erstellte), Kunde, Auftrag, Belegart, Status, Hinweise (u. a. offene Zuordnung, ohne PDF), Korrekturstand. Korrekturen und Stornos zeigen ihren Ursprungsbeleg („zu …“) und einen negativen Betrag; Originale bleiben in der Historie.
- Abgrenzung: Die Auftragsübersicht zeigt den **aktuellen Stand** je Auftrag, die Belegliste **Bewegungen im Zeitraum**.

### 30.6 Rechte, Modul, Technik und Laufzeit

- Lesen nur mit `billing.read` und `commercial.read` (AuthorizationPolicy für `/billings*`, zusätzlich im Dienst); Monteure erhalten weder Seite noch API. Auftragssichtbarkeit (`OrderVisibility`) gilt auch hier. Deaktiviertes Abrechnungsmodul: Werte bleiben lesbar, Hinweis auf der Seite, Abrechenbares nur als Hinweis; eigene Rechnungserstellung bleibt optional.
- Neue Bausteine: `BillingService::orderFigures`/`figureBase`/`factsFrom` (zentrale Berechnung, von `orderOverview` und `closureFacts` mitgenutzt), `OrderClosureCheck::commercial(…, $facts)`, `BillingOverviewService`, `Paginator::all`, `BillingRepository::totalsBasis`/`chainRows`, `BillingService::periodRange`/`documentTotals`. Eigene Rechnungen gelten nicht mehr als „ohne PDF“ (Liste, Filter, Abschlusshinweis). Keine Migration, keine Aggregationstabelle, kein Cache.
- Ablauf der Übersicht: SQL wählt die Kandidaten (Sichtbarkeit, Suche, Kunde, Art, Status, kaufmännisch offen/abgeschlossen), danach eine Berechnung je Kandidat, kennzahlbezogene Filter, globale Sortierung, Summen, zuletzt die Seite. Nur lesend, keine Archivprüfung. Die Berechnung je Auftrag folgt dem Vorbild der globalen Aufmaßliste; Laufzeit mit `php bin/billing-performance-check.php` (Betriebsdaten, schreibgeschützt) und `--synthetic` (eigene Testdatenbank mit 50/200/1000 Aufträgen). Eine Vorberechnung wird erst eingeführt, wenn die Messung sie erfordert (vorgemerkt für 5.9).
- Tests: `BillingOverviewTest` (Szenarien A–F des Praxisfalls im Vergleich zum Reiter, Entwurf/Verwerfen, Filter, Suche, Sortierung, Summen über Seiten, Rechte, deaktiviertes Modul, Zeiträume über Monats- und Jahresgrenzen, Korrektur in späterem Zeitraum).

### 30.7 Phase 5.8.1.1 – Feinschliff

- **Praxisfall:** AM1 2.984,20 + AM2 1.964,94 + AM3 454,20 + Rapport 350,00 = 5.753,34 €; Teilrechnung AM2 + AM3 = 2.419,14 €, Rest AM1 + Rapport = 3.334,20 €. Der Test in 5.8.1 hatte AM1 als Teilrechnung gebucht (Testfehler, nicht nur Berichtsformulierung) und ist korrigiert; die Aufmaßwerte werden nun ausdrücklich geprüft.
- **Regression behoben:** Das Listenfeld `ownInvoice` (5.8.1) überdeckte im Belegdetail das gleichnamige Objekt der eigenen Rechnung (PDF, Steuerangaben). Das Listenfeld heißt jetzt `isOwnInvoice`.
- **Vorläufige Erlösprognose bei Regieaufträgen:** Regieaufträge haben keinen Vertragswert. Ihre Prognose entsteht zentral in `BillingService::figureBase` mit derselben Formel wie bei Angebotsaufträgen (22.5), Leistungsanteil = erfasste Rechnungsbeträge ohne Rapportzuordnung (bekannter Erlös außerhalb der Rapporte), dazu die Rapportprognose (abrechenbar bewertete Leistung, unabhängig von Entwurf, Vorbereitung und Rechnung), abzüglich Nachlässen, eingeordneter Differenzen und Ausbuchungen, zuzüglich zusätzlichen Erlöses. Abschläge erhöhen sie nie; eine nachträgliche Zuordnung verschiebt Beträge nur von „ohne Zuordnung“ in die Rapportleistung (keine Doppelzählung). Ohne bewertete Rapporte und ohne solche Beträge bleibt sie „–“. Keine Hochrechnung künftiger Leistungen. Kennzeichen `forecast.basis = reports`; Übersicht („vorläufig“ mit Tooltip), Reiter „Abrechnung“ (Berechnungsdetails) und später Dashboard/Nachkalkulation nutzen denselben Wert.
- **Auftragsübersicht:** Reihenfolge der Kennzahlen wie im Reiter (Prognose · Vorbereitet · Abgerechnet · Jetzt abrechenbar). Handlungsbedarf kompakt („Mengen klären“, „Rechnung erfassen“, „Entwurf“ …) mit „+n“-Badge, dessen Tooltip die weiteren Punkte nennt. Detailansicht: Vertragswert (inkl. Nachträge), Restwert, nicht verrechnete Abschläge, Aufteilung nach Aufmaß/Rapport nur bei zwei Quellen, vollständiger Handlungsbedarf, „Zur Abrechnung“, „Belege des Auftrags“. Karten nutzen dieselbe Detailansicht und Datenquelle.
- **Belege:** Status „Ohne verworfene“ / „Alle Belege“; verworfene Belege gedämpft und durchgestrichen, aber lesbar; Karten wiederholen die Auftragsbezeichnung nicht, wenn sie der Belegbezeichnung entspricht; Kennzahl „Rechnungssumme netto“ (nach Korrekturen und Stornos).
- **Abfragen:** Auftragsstände der Kandidaten werden gebündelt geladen (`BillingRepository::orderStates`, eine Abfrage statt einer je Auftrag). `bin/billing-performance-check.php` zählt SQL-Anweisungen jetzt auch unter PHP 8.4. Die übrigen Abfragen je Auftrag (Aufmaß- und Rapportstand, Mengenprüfung) bleiben bis zur Bewertung der OMV-Messung mit `--synthetic`; kein Cache, keine Aggregationstabelle.

### 30.8 Phase 5.8.1.2 – Abschluss der Abrechnungsübersicht

- **Reiter:** `.tab-button` gilt auch für Link-Reiter (`<a>`, z. B. Abrechnungen, Beschaffung) ohne Unterstreichung; `aria-current="page"` wird wie `.active` dargestellt. Gleiche Abstände, Schrift, Hover- und Fokuszustände wie im Auftrag.
- **Detailzeile:** drei Bereiche nebeneinander, durch feine Linien getrennt (keine verschachtelten Karten): *Auftragswerte* (Vertragswert, davon Nachträge, Restvertragswert, nicht verrechnete Abschläge, Beträge ohne Leistungszuordnung), *Abrechenbare Leistungen* (Anzahl und Betrag der Aufmaße und Rapporte mit abrechenbarer Leistung, „Jetzt abrechenbar“ hervorgehoben) und *Handlungsbedarf* (kurze Sätze ohne wiederholte Beträge, z. B. „3 Aufmaße und 1 Rapport stehen zur Abrechnung bereit.“, mit direkter Aktion). Ein einzelner Punkt ohne Aufzählungszeichen. „Zur Abrechnung“ und „Belege“ nebeneinander rechtsbündig, auf schmalen Bildschirmen umbrechend. Zähler `counts.measurements`/`counts.reports` stammen aus den Abschlussfakten (`BillingService::orderFigures`), keine neue Berechnung.
- **Restvertragswert:** Bezeichnung für Vertragswert abzüglich abgerechneter Vertragsleistung (`remainingContractNetTotal`), gleich in Übersicht und Reiter „Abrechnung“; Formel und Hinweis (zusätzliche Rapporte und anerkannte Mehrmengen können den abrechenbaren Betrag erhöhen) im Tooltip.
- **Vorläufig/Teilsumme:** Info-Symbol mit Tooltip vor dem Betrag statt Zusatzzeile; alle Beträge einer Zeile auf gleicher Höhe. Kennzahl Erlösprognose: „n Aufträge · davon m vorläufig · k ohne Prognose“ (`totals.counts.provisional`).
- **Handlungsbedarf als Statusbadge** in den vorhandenen Statusfarben: Abrechenbar, Rechnung erfassen, Mengen klären, Zuordnung offen, Entwurf vorhanden, Abgeschlossen u. a. Direkte Aktionen tragen ein Pfeilsymbol, reine Statusangaben nicht. „+n“ ist eine Schaltfläche (Tastatur) und öffnet die Details.
- **Belegkarten:** Kopf mit Nummer und Art (Entwürfe ohne Nummer nur mit Art), Status, Bezeichnung, Kunde und Auftrag, Rechnungsnummer und -datum, Nettobetrag hervorgehoben, Kennzeichen (z. B. „Ohne PDF“). Kein doppelter Status, kein „Rechnung · Rechnung“. In der Tabelle zeigen Entwürfe die Art statt „Entwurf“ als Nummer.
- **Regressionstests:** Praxisfall (AM2+AM3 2.419,14 €, AM1+Rapport 3.334,20 €), Regieprognose über Entwurf, Vorbereitung und Rechnung, eigene Rechnung: Listenkennzeichen `isOwnInvoice` neben unverändertem Detailobjekt `ownInvoice` (PDF, Steuer).
- **Laufzeit (OMV, synthetisch):** 50 / 200 / 1000 Aufträge ≈ 0,18 / 0,71 / 3,6 s je Ansicht, linear ≈ 3,5 ms je Auftrag; Belegsummen 2–10 ms. Für den Praxisbestand unkritisch; Optimierung (gemeinsame Abfragen, Wiederverwendung von Aufmaßstand und Mengenprüfung in der Abschlussprüfung) vor dem Dashboard bzw. in 5.9 bewerten. Kein Cache.

## 31. Phase 5.8.2 – Abrechnung im Dashboard

- **Quelle:** `DashboardService` erhält die kaufmännischen Werte ausschließlich aus `BillingOverviewService::dashboard()` (gleiche Zeilen `row()`, Ansichten `matches()` und Summen `totals()` wie `/billings`) und offene Belege aus `BillingService::page()` (wie `/billings/documents`). Keine eigene Berechnung. Sichtbar nur mit aktivem Modul „Abrechnung“, `billing.read` und `commercial.read`; Monteure sehen nichts davon, auch nicht im HTML. Ohne Modul bleibt die bisherige Kennzahl „Abrechnung offen“ aus den Auftragssummen.
- **Kennzahlen** (je ein Link auf die Ansicht mit identischer Trefferzahl): „Abrechnung offen“ = operativ abgeschlossen, kaufmännisch offen (`state=completed_open`, Hinweis „davon n abschließbar“), „Jetzt abrechenbar“ netto mit Anzahl Aufträge (`state=billable`), „Vorbereitet“ netto mit Anzahl Abrechnungen (`state=prepared`). Angebote, laufende Aufträge und Bestellungen bleiben; bis sechs Kennzahlen (3 × 2 bis 1500 px, 2 Spalten mobil).
- **Handlungsbedarf** (je Art eine Gruppe; ein Vorgang verlinkt direkt, mehrere auf die gefilterte Ansicht): Mengen klären (`undecided`), Abrechnungsstand klären (Differenz, Überabrechnung, ungeprüfter Altbestand; `attention`), Leistungszuordnung offen (`unassigned`), vorbereitete Abrechnungen (Belege, Rechnung erfassen), abrechenbare Leistungen, Abrechnungsentwürfe (Hinweis; reservieren nichts), kaufmännisch abschließbare Aufträge (neue Ansicht `state=closable`: operativ abgeschlossen, keine Sperre der Abschlussprüfung) und nicht verrechnete Abschläge nur bei operativ abgeschlossenen Aufträgen (`state=open_progress&status=completed`). Rapporte „warten auf Bearbeitung“ bleiben der bestehende Hinweis (keine Doppelung). Beträge erscheinen je Gruppe nur einmal.
- **Offene Vorgänge:** Reiter „Abrechnungen“ mit Entwürfen und vorbereiteten Abrechnungen (verworfene nie). **Zuletzt geändert:** Abrechnungen und Rechnungen. **Schnellaktion** „Abrechnen“ mit `billing.write`, wenn Abrechenbares vorliegt.
- **Neue Installation:** ohne Angebote, Aufträge und Objekte keine Kennzahlenleiste, sondern ein Einstieg mit den ersten Schritten; keine Beispieldaten.
- **Laufzeit:** (1) SQL-Vorauswahl für kennzahlbezogene Ansichten und das Dashboard: nur Aufträge mit nicht verworfener Abrechnung, abgeschlossenem Aufmaß, eingereichtem/bewertetem Rapport oder ausstehender Altbestandsprüfung (Dashboard zusätzlich operativ abgeschlossene). Ohne diese Daten sind Abrechenbares, Vorbereitetes, Entwürfe, Klärungen und Abschläge zwingend 0/leer (Abrechenbares setzt abgeschlossene Aufmaße oder Rapporte voraus, „nach Vertrag“ zählt nie als abrechenbar) – Treffer identisch. Kaufmännisch abgeschlossene Aufträge werden nie berechnet. (2) Die Mengenprüfung der Abschlussprüfung nutzt den in `PositionBillingService::summary()` bereits berechneten kaufmännischen Mengenstand (`OrderClosureCheck::quantityFlags`, Fakt `quantities`) statt `quantityState()` ein zweites Mal je Auftrag aufzurufen. Der Aufwand wächst damit mit der Zahl kaufmännisch offener Aufträge mit Abrechnungsdaten, nicht mit dem Gesamtbestand. Kein Cache, keine Aggregationstabelle; Messung über `bin/billing-performance-check.php` (Zeile „Dashboard“) und `--synthetic`.
