// Phase 5.5.2.2: Mengeninterpretation, Auswahl und Summen der gemeinsamen Leistungsauswahl.
// Die Testdaten bilden die Antwort von GET /api/billings/order/{id}/services nach (kanonische Dezimaltexte
// mit drei bzw. vier Nachkommastellen, wie der Server sie liefert). Praxisfall AU202612001 plus Rapport.
import "../../public/assets/services-model.js";
import { practiceData } from "./fixtures/services-data.js";

const M = globalThis.CalightServicesModel;
let failures = 0;
const assert = (condition, message) => {
  if (!condition) {
    failures++;
    console.error(`FEHLER: ${message}`);
  }
};
const eq = (actual, expected, message) => assert(actual === expected, `${message}: erwartet ${String(expected)}, erhalten ${String(actual)}`);

// --- 1. Faktor-1.000-Fehler: API-Werte sind kanonisch, „1.000“ ist eins --------------------------------
eq(M.qty("1.000"), 1000n, "API „1.000“ = 1 (1000 Tausendstel)");
eq(M.qty("100.000"), 100000n, "API „100.000“ = 100");
eq(M.lineCents(M.qty("1.000"), "375.0000"), 37500n, "1 psch × 375,00 € = 375,00 € (Fehlerbild: 375.000,00 €)");
eq(M.lineCents(M.qty("100.000"), "9.6500"), 96500n, "100 m × 9,65 € = 965,00 € (Fehlerbild: 965.000,00 €)");

// --- 2. Mengen in API- und Eingabeform ----------------------------------------------------------------
const cases = [
  ["0.000", "0", 0n], ["0.001", "0,001", 1n], ["0.125", "0,125", 125n], ["0.500", "0,5", 500n], ["1.000", "1", 1000n],
  ["1.500", "1,5", 1500n], ["7.500", "7,5", 7500n], ["16.000", "16", 16000n], ["20.000", "20", 20000n], ["72.000", "72", 72000n],
  ["100.000", "100", 100000n], ["350.000", "350", 350000n], ["1000.000", "1.000", 1000000n],
];
for (const [api, input, units] of cases) {
  eq(M.qty(api), units, `API ${api}`);
  eq(M.inputUnits(input), units, `Eingabe ${input}`);
  eq(M.qtyText(units), api, `Payload für ${input}`);
  eq(M.inputUnits(M.inputText(units)), units, `Eingabefeld-Rundlauf ${input} (${M.inputText(units)})`);
}
eq(M.inputUnits("1000"), 1000000n, "Eingabe 1000");
eq(M.inputUnits("1.000,5"), 1000500n, "Eingabe 1.000,5");
eq(M.inputUnits("7.5"), 7500n, "Eingabe 7.5 (Punkt kann kein Tausendertrenner sein)");
eq(M.inputUnits("0,0005"), null, "mehr als drei Nachkommastellen werden abgewiesen");
eq(M.inputUnits("abc"), null, "ungültige Eingabe");
eq(M.inputText(1000000n), "1000", "Eingabefeld ohne Tausendertrenner");
let thrown = false;
try { M.qty("1.000,00"); } catch { thrown = true; }
assert(thrown, "lokalisierte Texte werden als API-Wert abgewiesen");

// --- 3. Auswahl und Summen im Praxisfall -------------------------------------------------------------
const data = practiceData();
let model = M.create(data);
eq(model.summary().lines, 0, "keine Vorauswahl beim normalen Öffnen");
eq(model.tableCheck().state, "none", "Tabellencheckbox leer");

const am3 = model.measurements.find((entry) => entry.number === "AM202612003");
model.setMeasurement(am3, true);
let result = model.summary();
eq(result.lines, 2, "nur AM3: 2 Abrechnungspositionen");
eq(M.moneyText(result.total), "454.20", "nur AM3: 454,20 €");
eq(model.measurementCheck(am3).state, "all", "AM3 vollständig ausgewählt");
eq(model.groupCheck("measurements").state, "some", "Gruppe Aufmaße teilweise");

const report = model.reports[0];
model.setReport(report, true);
result = model.summary();
eq(M.moneyText(result.total), "804.20", "AM3 und Rapport: 804,20 €");
eq(result.measurements, 1, "1 Aufmaß");
eq(result.reports, 1, "1 Rapport");

model = M.create(data);
model.setReport(model.reports[0], true);
eq(M.moneyText(model.summary().total), "350.00", "nur Rapport: 350,00 €");
eq(model.groupCheck("measurements").state, "none", "Aufmaßgruppe bleibt leer");

model = M.create(data);
model.selectAll(true, "measurements");
result = model.summary();
eq(result.lines, 9, "alle Aufmaße: 9 Abrechnungspositionen");
eq(M.moneyText(result.total), "5403.34", "alle Aufmaße: 5.403,34 €");
eq(M.moneyText(result.groups.overrun), "467.26", "davon anerkannte Mehrmengen 467,26 €");
eq(M.moneyText(result.groups.contract), "4936.08", "davon Vertragsleistungen 4.936,08 €");

model.selectAll(true);
result = model.summary();
eq(result.lines, 11, "alle Leistungen: 11 Abrechnungspositionen");
eq(M.moneyText(result.total), "5753.34", "alle Leistungen: 5.753,34 €");
eq(model.tableCheck().state, "all", "Tabellencheckbox vollständig");
eq(model.suggestKind(), "invoice", "alles eines vollständig ausgeführten Auftrags ohne Rechnungen: Rechnung");

// Teilmenge: 1.04 aus AM3 auf 30 m reduzieren → AM3 teilweise, Betrag 30 × 5,93.
const segment = am3.segments.find((entry) => entry.key.endsWith("1.04"));
model.setSegment(segment, M.inputUnits("30"));
eq(model.measurementCheck(am3).state, "some", "AM3 teilweise ausgewählt");
eq(M.moneyText(model.measurementSelected(am3)), "276.30", "AM3 teilweise: 177,90 + 98,40");
eq(model.suggestKind(), "partial", "Teilmengen: Teilrechnung");
const payload = model.payload("partial");
eq(payload.items.find((item) => item.segment === segment.id).quantity, "30.000", "Payload kanonisch 30.000");
eq(payload.reportItems.length, 2, "Rapportpositionen im Payload");
eq(payload.reportItems[0].quantity, "5.000", "Rapportmenge kanonisch 5.000");

// Mehr als verfügbar wird begrenzt, nie überschritten.
model.setSegment(segment, M.inputUnits("1.000"));
eq(model.state.selection.get(segment.id), 60000n, "1.000 m Eingabe wird auf verfügbare 60 m begrenzt");

// Rapport-Teilmenge: 2 h statt 5 h → 120,00 €; Positionen ohne Einzelpreis nur vollständig.
model = M.create(data);
const hours = model.reports[0].items[0];
model.setItem(hours, M.inputUnits("2"));
eq(M.moneyText(model.reportSelected(model.reports[0])), "120.00", "Rapport 2 h × 60 €");
eq(model.reportCheck(model.reports[0]).state, "some", "Rapport teilweise");

// --- 4. Rundung D10 über mehrere Teilmengen derselben Preisgrundlage ---------------------------------
const pot = [...model.pots.values()].find((entry) => entry.key.endsWith("2.01"));
const consumed = { ...pot, consumedQuantity: "0.500" };
model.pots.set(pot.id, consumed);
eq(model.potValue(pot.id, M.inputUnits("0,5")), 164n, "2 × 0,5 m × 3,29 €: zweite Teilmenge 1,64 € (Summe 3,29 €)");

// --- 5. Zielentwurf: bereits enthaltene Mengen werden nicht erneut angeboten ------------------------
const withDraft = practiceData();
const am3Segments = withDraft.segments.filter((entry) => entry.rootId === "m3");
withDraft.drafts = [{ id: "d1", title: "Teilrechnung", kind: "partial", kindLabel: "Teilrechnung", lineCount: 2, netTotal: "454.20",
  createdAt: "2026-12-22T08:00:00Z", updatedAt: "2026-12-22T08:00:00Z", measurementIds: ["m3"],
  segments: Object.fromEntries(am3Segments.map((entry) => [entry.id, entry.available])), reportItems: {} }];
model = M.create(withDraft);
model.setMeasurement(model.measurements.find((entry) => entry.id === "m3"), true);
eq(model.overlaps().length, 1, "Überschneidung mit bestehendem Entwurf erkannt");
eq(model.overlaps()[0].full, true, "vollständig enthalten");
model.setTarget("d1");
eq(model.summary().lines, 0, "im Zielentwurf enthaltene Mengen sind nicht erneut auswählbar");
eq(model.draftsWithMeasurement(model.measurements.find((entry) => entry.id === "m3")).length, 1, "Hinweis „In Entwurf enthalten“");

// Auswahlerhalt: Zielwechsel zurück, neue Auswahl, Zustand bleibt bei weiteren Aktionen.
model.setTarget("");
model.setMeasurement(model.measurements.find((entry) => entry.id === "m1"), true);
model.setReport(model.reports[0], true);
const before = model.summary().total;
model.untilDate("2026-12-31");
eq(model.summary().reports, 1, "Auswahlhilfe ersetzt nur die Aufmaßauswahl, Rapporte bleiben");
assert(model.summary().total >= before, "Auswahlhilfe erweitert die Aufmaßauswahl");

// Abrechnungseditor: inDraft des geöffneten Entwurfs wird abgezogen.
const editorData = practiceData();
editorData.segments.forEach((entry) => { if (entry.rootId === "m3") entry.inDraft = entry.available; });
model = M.create(editorData, { billingId: "d9" });
model.setMeasurement(model.measurements.find((entry) => entry.id === "m3"), true);
eq(model.summary().lines, 0, "Editor: bereits enthaltene Mengen nicht doppelt");

// Regieauftrag: nur Rapporte, keine Aufmaßgruppe.
const regie = { order: { id: "o2", type: "regie" }, measurements: [], segments: [], pots: [], positions: [], sources: [], drafts: [], summary: {},
  workReports: { reports: [{ id: "r1", number: "RP202612001", status: "processed", selectable: true, superseded: false, availableAmount: "1060.00",
    items: [{ id: "i1", description: "Arbeitszeit", availableQuantity: "16.000", availableAmount: "960.00", unit: "h", unitPrice: "60.0000" },
      { id: "i2", description: "Kabel", availableQuantity: "20.000", availableAmount: "100.00", unit: "m", unitPrice: "5.0000" }] }] } };
model = M.create(regie);
model.selectAll(true);
eq(M.moneyText(model.summary().total), "1060.00", "Regie: 1.060,00 €");
eq(model.summary().lines, 2, "Regie: 2 Positionen");
eq(model.measurements.length, 0, "Regie: keine Aufmaße");

// Vorauswahl über Einstieg: nur dieses Aufmaß bzw. dieser Rapport.
model = M.create(practiceData(), { measurement: "m2" });
eq(model.summary().measurements, 1, "Einstieg Aufmaß: genau ein Aufmaß vorausgewählt");
eq(model.summary().reports, 0, "Einstieg Aufmaß: kein Rapport");
model = M.create(practiceData(), { report: "r2" });
eq(model.summary().reports, 1, "Einstieg Rapport");
eq(model.summary().measurements, 0, "Einstieg Rapport: kein Aufmaß");

if (failures) {
  console.error(`${failures} Fehler`);
  process.exit(1);
}
console.log("services-model: alle Prüfungen bestanden");

// Phase 5.5.2.3: gemeinsamer Abrechnungsstand für Aufmaße und Rapporte.
{
  const S = globalThis.CalightServicesModel.billingStage;
  const same = (actual, expected, label) => { if (actual !== expected) throw new Error(`${label}: ${actual} ≠ ${expected}`); };
  same(S({ billable: "454.20", available: "454.20" }).key, "billable", "Aufmaß vollständig verfügbar");
  same(S({ ready: true, billable: "350.00", available: "350.00" }).key, "billable", "Rapport vollständig verfügbar = gleicher Stand");
  same(S({ ready: false, billable: "350.00" }).key, "pending", "Rapport nicht bewertet");
  same(S({ billable: "100.00", reserved: "40.00", available: "60.00" }).key, "partly-prepared", "teilweise vorbereitet");
  same(S({ billable: "100.00", reserved: "100.00" }).key, "prepared", "vorbereitet");
  same(S({ billable: "100.00", billed: "30.00", reserved: "20.00", available: "50.00" }).key, "partly-billed", "gemischt");
  same(S({ billable: "100.00", billed: "30.00", reserved: "20.00", available: "50.00" }).detail, "abgerechnet 30,00\u00a0€ · vorbereitet 20,00\u00a0€ · verfügbar 50,00\u00a0€", "gemischt Detail");
  same(S({ billable: "100.00", billed: "100.00" }).key, "billed", "abgerechnet");
  same(S({ billable: "0.00" }).key, "none", "nicht abrechenbar");
  // Phase 5.5.5: bewusst nicht berechnete Leistungen.
  same(S({ billable: "100.00", waived: "100.00" }).key, "waived", "vollständig nicht berechnet");
  same(S({ billable: "100.00", waived: "100.00" }).label, "Nicht berechnet", "Bezeichnung nicht berechnet");
  same(S({ billable: "100.00", billed: "60.00", waived: "40.00" }).key, "settled", "gemischt erledigt");
  same(S({ billable: "100.00", billed: "60.00", waived: "40.00" }).detail, "abgerechnet 60,00\u00a0€ · nicht berechnet 40,00\u00a0€", "gemischt erledigt Detail");
  same(S({ billable: "100.00", billed: "30.00", waived: "40.00", available: "30.00" }).key, "partly-billed", "teilweise abgerechnet, teilweise nicht berechnet");
  same(S({ billable: "100.00", waived: "40.00", available: "60.00" }).key, "billable", "teilweise nicht berechnet, Rest abrechenbar");
  same(S({ billable: "100.00", waived: "40.00", reserved: "60.00" }).key, "prepared", "teilweise nicht berechnet, Rest vorbereitet");
  same(S({ billable: "100.00", billed: "60.00", waived: "40.00", reserved: "0.00" }).label, "Erledigt", "Bezeichnung erledigt");
  console.log("services-model: Abrechnungsstand bestanden");
}
