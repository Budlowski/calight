import "../../public/assets/contacts.js";
import "../../public/assets/contact-books.js";

const assert = (condition, message) => {
  if (!condition) throw new Error(message);
};
const same = (actual, expected, message) => assert(JSON.stringify(actual) === JSON.stringify(expected), `${message}: ${JSON.stringify(actual)}`);
const { telHref, mapHref, roleBadges, initials, cardPayload, suggestedName, placeLine } = globalThis.CalightContacts;
const { bookRow } = globalThis.CalightContactBooks;
const esc = (value) => String(value ?? "").replace(/[&<>"']/g, (char) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char]);

// Kommunikationslinks: tel: nur mit Ziffern und Plus, Kartenlink ohne leere Teile.
same(telHref("+49 (0)711 / 12-34"), "tel:+4907111234", "tel link");
same(telHref("–"), "", "no tel link without digits");
same(mapHref({ street: "Werkstraße", house_number: "12", postal_code: "71139", city: "Ehningen", country: "" }),
  "https://www.openstreetmap.org/search?query=Werkstra%C3%9Fe%2012%2C%2071139%20Ehningen", "map link");
same(mapHref({}), "", "no map link without address");
same(placeLine({ postalCode: "71139", city: "Ehningen" }), "71139 Ehningen", "place line");

// Rollenbadges: aktive Rollen mit Nummer, beendete gedämpft, ohne Rolle nichts; Inhalte maskiert.
const both = roleBadges({ customer: { number: "K-1", state: "active" }, supplier: { number: "L<1>", state: "ended" } });
assert(both.includes("Kunde K-1") && both.includes("contact-role-customer") && !both.includes("Kunde K-1 · beendet"), "active customer badge");
assert(both.includes("Lieferant L&lt;1&gt; · beendet") && both.includes("is-ended"), "ended supplier badge escaped");
same(roleBadges({ customer: null, supplier: null }), "", "no badge without role");

// Initialen für den Fotoplatzhalter.
same(initials("Erika Muster"), "EM", "initials");
same(initials("Müller & Söhne GmbH"), "MG", "initials skip symbols");
same(initials(""), "?", "initials fallback");

// Editorinhalt: leere Zeilen entfallen, genau ein bevorzugter Wert, Kategorien als Liste.
const payload = cardPayload({
  kind: "org", organization: " Muster GmbH ", categories: "Architekt, Stammkunde, Architekt, ",
  phones: [{ ref: "TEL:0", value: " 0711 1 ", type: "work", pref: true }, { value: "", type: "cell", pref: false }, { value: "0170", type: "cell", pref: true }],
  emails: [{ value: "a@b.de", pref: false }],
  addresses: [{ street: "", city: "", main: true }, { ref: "ADR:1", street: "Weg", city: "Ort", main: true }, { street: "Gasse", main: true }],
  websites: [{ value: "" }],
});
same(payload.kind, "org", "kind");
same(payload.organization, "Muster GmbH", "trimmed organization");
same(payload.categories, ["Architekt", "Stammkunde"], "categories");
same(payload.phones.map((row) => [row.ref, row.pref]), [["TEL:0", true], [undefined, false]], "one preferred phone, empty dropped");
same(payload.addresses.map((row) => [row.ref, row.main]), [["ADR:1", true], [undefined, false]], "one main address, empty dropped");
same(payload.websites, [], "empty website dropped");
same(cardPayload({ kind: "x" }).kind, "individual", "unknown kind falls back to person");

// Anzeigename-Vorschlag.
same(suggestedName({ kind: "individual", given_name: "Erika", family_name: "Muster" }), "Erika Muster", "person name");
same(suggestedName({ kind: "individual", organization: "Firma" }), "Firma", "person without name uses organization");
same(suggestedName({ kind: "org", organization: "Firma", given_name: "X" }), "Firma", "organization name");

// Kontaktbücher: Standardbuch ohne Entfernen, belegte Bücher nicht entfernbar, entfernte ohne Aktionen.
const defaultRow = bookRow({ id: "b1", name: "Calight", kind: "local", isDefault: true, contactCount: 3, officeAccess: "write", archivedAt: null }, esc);
assert(defaultRow.includes("Standardbuch") && !defaultRow.includes("data-remove-book") && defaultRow.includes("Lesen und schreiben"), "default book row");
const usedRow = bookRow({ id: "b2", name: "Partner", kind: "local", isDefault: false, contactCount: 2, officeAccess: "read", archivedAt: null }, esc);
assert(usedRow.includes('data-remove-book="b2"') && usedRow.includes("disabled") && usedRow.includes("data-default-book"), "used book cannot be removed");
const emptyRow = bookRow({ id: "b3", name: "<Leer>", kind: "local", isDefault: false, contactCount: 0, officeAccess: "none", archivedAt: null }, esc);
assert(emptyRow.includes("&lt;Leer&gt;") && !/data-remove-book="b3"[^>]*disabled/.test(emptyRow) && emptyRow.includes("Kein Zugriff"), "empty book removable");
const removedRow = bookRow({ id: "b4", name: "Alt", kind: "local", isDefault: false, contactCount: 0, officeAccess: "none", archivedAt: "2026-01-01" }, esc);
assert(removedRow.includes("Entfernt") && !removedRow.includes("data-edit-book"), "removed book without actions");

// Externe Bücher: Quelle, Abgleichstatus mit Zusammenfassung, Aktionen je Zustand.
const { summaryText } = globalThis.CalightContactBooks;
same(summaryText({ created: 3, updated: 0, removed: 1, failed: 0 }), "3 neu, 1 entfernt", "sync summary");
same(summaryText({ created: 0, updated: 0 }), "keine Änderungen", "no changes");
same(summaryText({}), "", "never synced");
const externalRow = bookRow({ id: "b5", name: "Geschäftlich", kind: "carddav", isDefault: false, contactCount: 12, officeAccess: "read", archivedAt: null,
  external: { connectionName: "Radicale", remoteName: "Geschäftlich Kontakte", state: "ok", stateLabel: "Aktuell", lastSyncSuccessAt: "2026-12-17T10:00:00Z", pausedAt: null, summary: { created: 12 } } }, esc);
assert(externalRow.includes("CardDAV · Radicale") && externalRow.includes("Server: Geschäftlich Kontakte") && externalRow.includes("Aktuell") && externalRow.includes("12 neu"), "external row");
assert(externalRow.includes('data-sync-book="b5"') && externalRow.includes('data-pause-book="b5"') && externalRow.includes('data-convert-book="b5"') && !externalRow.includes("data-default-book"), "external actions");
const pausedRow = bookRow({ id: "b6", name: "P", kind: "carddav", contactCount: 0, officeAccess: "none", archivedAt: null,
  external: { state: "paused", stateLabel: "Pausiert", pausedAt: "2026-12-17" } }, esc);
assert(/data-sync-book="b6"[^>]*disabled/.test(pausedRow) && pausedRow.includes('data-resume-book="b6"'), "paused book");

// Schreibfreigabe getrennt vom Bürozugriff.
const { accessText } = globalThis.CalightContactBooks;
same(accessText({ kind: "carddav", writeEnabled: false, officeAccess: "read", external: { remoteAccess: "write" } }), "Nur lesen · Büro: Lesen", "external not released");
assert(accessText({ kind: "carddav", writeEnabled: true, officeAccess: "read", external: { remoteAccess: "write" } }).startsWith("Schreiben freigegeben · Büro: "), "external released");
assert(accessText({ kind: "carddav", writeEnabled: true, officeAccess: "read", external: { remoteAccess: "read" } }).startsWith("Server nur lesend"), "server read only");

// Phase 4.4.4: Initialen aus erstem und letztem Wort (gleiche Regel wie VCardDocument::initials).
same(initials("Max Peter Tester"), "MT", "initials first and last word");
// Abteilung wird mitgesendet (zweite ORG-Komponente).
same(cardPayload({ kind: "individual", given_name: "A", department: " Einkauf " }).department, "Einkauf", "department in payload");

console.log("contacts.test.js: ok");
