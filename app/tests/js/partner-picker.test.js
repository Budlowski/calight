import "../../public/assets/contacts.js";
import "../../public/assets/partner-picker.js";

// Phase 4.3: reine Hilfsfunktionen der einheitlichen Geschäftspartnerauswahl.
const assert = (condition, message) => {
  if (!condition) throw new Error(message);
};
const same = (actual, expected, message) => assert(JSON.stringify(actual) === JSON.stringify(expected), `${message}: ${JSON.stringify(actual)}`);
const { label, personLabel, addressLabel, quickCard, TYPES } = globalThis.CalightPartnerPicker;
const { cardPayload } = globalThis.CalightContacts;

// Zwecke: Kunden für Vorgänge der Ausführung, des Vertriebs und der Abrechnung (Rechnungsempfänger), Lieferanten für Beschaffung und Artikel.
same(TYPES, { offers: "customer", orders: "customer", workreports: "customer", daily: "customer", purchases: "supplier", articles: "supplier", billings: "customer" }, "purposes");

// Kompakte Anzeige: Nummer · Name; ohne Nummer nur der Name.
same(label({ number: "K-1001", name: "Muster Bau GmbH" }), "K-1001 · Muster Bau GmbH", "label with number");
same(label({ number: "", name: "Muster Bau GmbH" }), "Muster Bau GmbH", "label without number");
same(personLabel({ name: "Erika Muster", function: "Bauleitung" }), "Erika Muster · Bauleitung", "person with function");
same(personLabel({ name: "Erika Muster", function: "" }), "Erika Muster", "person without function");

// Anschriften: Bezeichnung bzw. Zweck, Hauptanschrift erkennbar, Adresszusatz in den Zeilen.
same(addressLabel({ purpose: "invoice", label: "", main: true, lines: ["c/o Verwaltung", "Werkstraße 12", "71139 Ehningen"] }),
  "Rechnungsadresse (Haupt): c/o Verwaltung, Werkstraße 12, 71139 Ehningen", "invoice address label");
same(addressLabel({ purpose: "site", label: "Halle 2", main: false, lines: [] }), "Halle 2: ohne Angaben", "labelled site address");

// Schnellanlage: Organisation mit Rechnungsanschrift, leere Werte entfallen.
const org = quickCard({ kind: "org", organization: " Neu GmbH ", email: "info@neu.test", phone: "", street: "Weg", house_number: "1", postal_code: "70000", city: "Stuttgart", extension: "Hinterhaus" });
same([org.kind, org.organization, org.given_name, org.emails.length, org.phones.length], ["org", "Neu GmbH", "", 1, 0], "org quick card");
same(org.addresses, [{ purpose: "invoice", main: true, label: "", extension: "Hinterhaus", street: "Weg", house_number: "1", postal_code: "70000", city: "Stuttgart", country: "" }], "org address with extension");
const person = quickCard({ kind: "individual", given_name: "Erika", family_name: "Muster", organization: "ignoriert", function: "Bauleitung" });
same([person.kind, person.given_name, person.family_name, person.organization, person.title, person.addresses.length], ["individual", "Erika", "Muster", "", "Bauleitung", 0], "person quick card");

// Regression 4fdeacc: eine Anschrift nur mit Adresszusatz bleibt beim Speichern erhalten.
const payload = cardPayload({ kind: "org", organization: "X", addresses: [{ extension: "c/o Verwaltung", main: true }, { street: "", city: "" }] });
same(payload.addresses.length, 1, "address with only extension kept, empty dropped");
same(payload.addresses[0].extension, "c/o Verwaltung", "extension passed to API");

// Phase 4.4.4: Schnellanlage aus dem Kontakt – Vorauswahl aus der URL.
const { takeNewIntent } = globalThis.CalightPartnerPicker;
same(takeNewIntent("?new=1&partner=r1&partner_label=K-1%20%C2%B7%20Muster&person=p1&person_label=Erika"),
  { partner: "r1", partnerLabel: "K-1 · Muster", person: "p1", personLabel: "Erika" }, "new intent");
same(takeNewIntent("?partner=r1"), null, "no intent without new=1");
same(takeNewIntent(""), null, "no intent");

console.log("partner-picker.test.js: ok");

// Bestätigung „Als Kunde führen?“: reiner Text (keine HTML-Tags im Dialog), Namen unverändert (kein doppeltes Maskieren).
{
  const previous = { Calight: globalThis.Calight, CalightModal: globalThis.CalightModal };
  let asked = null;
  globalThis.Calight = { ...(globalThis.Calight || {}), api: async (path) => (path.endsWith("/customer") ? { customer: { id: "c1", number: "K-1", state: "active" }, displayName: "Müller & Söhne <GmbH>" } : { displayName: "Müller & Söhne <GmbH>", status: "active", customer: null }) };
  globalThis.CalightModal = { confirm: async (options) => { asked = options; return true; } };
  try {
    await globalThis.CalightPartnerPicker.ensureRole("customer", "k1");
  } catch { /* Folgeschritte brauchen weitere Daten; geprüft wird nur der Dialog. */ }
  assert(asked && asked.html === undefined, "Bestätigung ohne HTML");
  assert(!/<p>|<\/p>/.test(asked.content) && asked.content.startsWith("Müller & Söhne <GmbH> wird als Kunde geführt."), `Dialogtext: ${asked?.content}`);
  Object.assign(globalThis, previous);
}
