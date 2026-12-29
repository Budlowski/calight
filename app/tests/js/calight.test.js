import "../../public/assets/calight.js";

const assert = (condition, message) => {
  if (!condition) throw new Error(message);
};
const { esc, format, matches, normalize, api } = globalThis.Calight;

assert(esc(`<a href="x">'&'</a>`) === "&lt;a href=&quot;x&quot;&gt;&#39;&amp;&#39;&lt;/a&gt;", "esc escapes HTML");
assert(esc(null) === "" && esc(undefined) === "", "esc handles empty values");

assert(format.date("2026-11-10") === "10.11.2026", `calendar dates stay on the same day: ${format.date("2026-11-10")}`);
assert(format.date("") === "–", "empty date renders a dash");
assert(format.hours("7.5").replace(/\s/g, " ") === "7,5 h", `hours drop trailing zeros: ${format.hours("7.5")}`);
assert(format.quantity("2.500").replace(/\s/g, " ") === "2,5", `quantity drops trailing zeros: ${format.quantity("2.500")}`);
assert(format.quantity("350", "m").replace(/\s/g, " ") === "350 m", `quantity with unit: ${format.quantity("350", "m")}`);
assert(format.quantity("1234.125").replace(/\s/g, " ") === "1.234,125", `quantity keeps significant decimals: ${format.quantity("1234.125")}`);
assert(format.money("1234.5").replace(/\s/g, " ") === "1.234,50 €", `money uses German format: ${format.money("1234.5")}`);
assert(format.number("1.23456", 4) === "1,2346", "number rounds to digits");
assert(format.duration(450).replace(/\s/g, " ") === "7:30 h", `duration as h:mm: ${format.duration(450)}`);
assert(format.duration(5).replace(/\s/g, " ") === "0:05 h", `duration pads minutes: ${format.duration(5)}`);
assert(format.percent("19.00").replace(/\s/g, " ") === "19 %", `percent drops zeros: ${format.percent("19.00")}`);
assert(format.percent("12.5").replace(/\s/g, " ") === "12,5 %", `percent keeps decimals: ${format.percent("12.5")}`);

const query = normalize("MÜLLER");
assert(matches(query, "AU1", null, "Elektro Müller GmbH"), "matches ignores case and empty fields");
assert(!matches(query, "AU1", "Meier"), "matches rejects missing terms");
assert(matches("", "anything"), "empty query matches everything");

// API-Fehler: Validierungsdetails haben Vorrang vor der allgemeinen Meldung.
globalThis.document = { querySelector: () => ({ dataset: { csrf: "token" } }) };
let lastRequest;
globalThis.fetch = async (path, options) => {
  lastRequest = { path, options };
  return { ok: false, status: 422, json: async () => ({ error: "Validierung fehlgeschlagen.", details: ["Titel fehlt."] }) };
};
let message = "";
try {
  await api("/api/test", { method: "POST", body: { a: 1 } });
} catch (exception) {
  message = exception.message;
}
assert(message === "Titel fehlt.", `api surfaces validation details: ${message}`);
assert(lastRequest.options.headers["X-CSRF-Token"] === "token", "api sends CSRF token on writes");
assert(lastRequest.options.body === '{"a":1}', "api serializes JSON body");

globalThis.fetch = async () => ({ ok: true, status: 200, json: async () => ({ data: { id: "1" } }) });
assert((await api("/api/test")).id === "1", "api unwraps data");

// Exakte Dezimalvorschau (Aufmaß, Rapport): gleiche Rundung wie der Server, keine Gleitkommazahlen.
const { toUnits, fromUnits, lineCents, DECIMAL_PATTERN } = globalThis.Calight.exact;
for (const [quantity, price, expected] of [["0,333", "2.50", "0.83"], ["3,5", "85.00", "297.50"], ["-2,5", "2.50", "-6.25"], ["1.005", "1.00", "1.01"], ["2", "19.995", "39.99"]]) {
  const cents = fromUnits(lineCents(toUnits(quantity, 3), price), 2);
  assert(cents === expected, `${quantity} × ${price} = ${cents}, erwartet ${expected}`);
}
assert(fromUnits(toUnits("0,1", 3) + toUnits("0,2", 3), 3) === "0.300", "0,1 + 0,2 bleibt exakt");
assert(DECIMAL_PATTERN.test("3,5") && !DECIMAL_PATTERN.test("3,5 h"), "decimal pattern");

// Bestellpositionen: Einkaufspreise mit bis zu 4 Nachkommastellen, Vorschau wie der Server (HalfUp auf Cent).
{
  const { exact } = globalThis.Calight;
  assert(exact.fromUnits(exact.lineCents(exact.toUnits("12", 3), "3.4567"), 2) === "41.48", "12 × 3,4567 € = 41,48 €");
  assert(exact.fromUnits(exact.lineCents(exact.toUnits("0,333", 3), "2.50"), 2) === "0.83", "0,333 × 2,50 € = 0,83 €");
  assert(exact.fromUnits(exact.lineCents(exact.toUnits("3", 3), "0.0050"), 2) === "0.02", "3 × 0,005 € = 0,015 € → 0,02 €");
}

// Vorschlagsliste in Dialogen: unterhalb des Feldes, bei zu wenig Platz nach oben, Höhe begrenzt.
{
  const { suggestPlacement } = globalThis.Calight;
  const below = suggestPlacement({ top: 100, bottom: 130, left: 20.4, width: 300 }, 200, 800);
  assert(!below.up && below.top === 132 && below.bottom === null && below.maxHeight === 300 && below.left === 20, `unterhalb: ${JSON.stringify(below)}`);
  const up = suggestPlacement({ top: 600, bottom: 630, left: 0, width: 200 }, 250, 700);
  assert(up.up && up.top === null && up.bottom === 102 && up.maxHeight === 300, `oberhalb bei Platzmangel (Dialogfuß): ${JSON.stringify(up)}`);
  const tight = suggestPlacement({ top: 60, bottom: 90, left: 0, width: 200 }, 400, 300);
  assert(!tight.up && tight.maxHeight === 200, `unten mehr Platz: begrenzte Höhe ${JSON.stringify(tight)}`);
  const tiny = suggestPlacement({ top: 10, bottom: 40, left: 0, width: 200 }, 50, 60);
  assert(tiny.maxHeight === 80, "Mindesthöhe bleibt bedienbar");
}

// Gemeinsames Kostenziel „Auftrag / Kostenstelle“: ein Feld, Wert mit Typ und ID.
{
  const { costTargetOptions, parseCostTarget } = globalThis.Calight;
  const targets = [
    { type: "order", id: "o1", number: "A20270015", label: "Gebäudeautomation Villa Müller", active: true },
    { type: "cost_center", id: "c1", number: "K100", label: "Verwaltung & Büro", active: true },
    { type: "cost_center", id: "c2", number: "K190", label: "Gewährleistung & Kulanz", active: false },
  ];
  const html = costTargetOptions(targets);
  assert(html.includes('value="order:o1"') && html.includes("A20270015 · Gebäudeautomation Villa Müller"), "Auftrag mit Nummer und Bezeichnung");
  assert(html.includes('value="cost_center:c1"') && html.includes("K100 · Verwaltung &amp; Büro (Kostenstelle)"), "Kostenstelle dezent gekennzeichnet, maskiert");
  assert(!html.includes("cost_center:c2"), "deaktivierte Kostenstellen nicht für neue Zuordnungen");
  const historic = costTargetOptions(targets, { costCenterId: "c2" });
  assert(historic.includes('value="cost_center:c2" selected') && historic.includes("deaktiviert"), "bestehende Zuordnung bleibt sichtbar");
  assert(costTargetOptions(targets, { orderId: "gone" }).includes('value="order:gone" selected>bisherige Zuordnung'), "unbekannte bisherige Zuordnung bleibt erhalten");
  assert(JSON.stringify(parseCostTarget("cost_center:c1")) === JSON.stringify({ orderId: "", costCenterId: "c1" }), "Typ und ID der Kostenstelle");
  assert(JSON.stringify(parseCostTarget("order:o1")) === JSON.stringify({ orderId: "o1", costCenterId: "" }), "Typ und ID des Auftrags");
  assert(JSON.stringify(parseCostTarget("")) === JSON.stringify({ orderId: "", costCenterId: "" }), "ohne Zuordnung");
  assert(parseCostTarget("K100").costCenterId === "" && parseCostTarget("K100").orderId === "", "nie anhand des Nummernpräfixes");
}

console.log("calight helper tests passed");
