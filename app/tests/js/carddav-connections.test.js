import "../../public/assets/carddav-connections.js";

const assert = (condition, message) => {
  if (!condition) throw new Error(message);
};
const same = (actual, expected, message) => assert(JSON.stringify(actual) === JSON.stringify(expected), `${message}: ${JSON.stringify(actual)}`);
const { stateLabel, serverLabel, payload, connectionCard } = globalThis.CalightCardDav;
const esc = (value) => String(value ?? "").replace(/[&<>"']/g, (char) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char]);
const dateTime = (value) => (value ? "17.12.2026, 10:00" : "–");

// Verständliche Zustände, unbekannte fallen auf „Noch nicht geprüft“ zurück.
same(stateLabel("credentials_missing"), "Zugangsdaten neu eingeben", "credentials missing");
same(stateLabel("disabled"), "Anbindung deaktiviert", "module off");
same(stateLabel("irgendwas"), "Noch nicht geprüft", "fallback");
same(serverLabel("http://192.168.1.10:5232/"), "192.168.1.10:5232", "server label");
same(serverLabel("https://cloud.example.de/remote.php/dav/"), "cloud.example.de", "server without path");
same(serverLabel("http://radicale:5232/anna/0f1e-uuid/"), "radicale:5232", "host and port only");

// Formularwerte: leeres Passwort bleibt leer (= unverändert), lokales Netz nur mit Bestätigung.
const data = payload({ name: " Radicale ", baseUrl: " http://radicale:5232/ ", username: "anna", password: "", privateNetwork: true, tlsDisabled: false }, { id: "c1" });
same([data.name, data.baseUrl, data.password, data.networkScope, data.privateConfirmed, data.tlsVerify, data.id], ["Radicale", "http://radicale:5232/", "", "private", true, true, "c1"], "payload");
same(payload({ name: "x", baseUrl: "y" }).networkScope, "public", "public by default");

// Karte: Bücher mit Rechten, Fehlertext maskiert, kein Passwort, Aktionen je Zustand.
const card = connectionCard({
  id: "c1", name: "Radicale <Büro>", baseUrl: "http://radicale:5232/", username: "anna", state: "error", lastError: "Anmeldung <abgelehnt> (401)",
  lastCheckedAt: "2026-12-17T10:00:00Z", networkScope: "private", tlsVerify: true, secretSet: true, authScheme: "basic", pausedAt: null,
  books: [{ name: "Kontakte", access: "write", url: "http://radicale:5232/anna/kontakte/", vcardVersions: ["4.0"] }, { name: "Geteilt", access: "read", url: "u", vcardVersions: [] }],
}, { esc, dateTime, moduleEnabled: true });
assert(card.includes("Radicale &lt;Büro&gt;") && card.includes("Anmeldung &lt;abgelehnt&gt; (401)"), "escaped");
assert(card.includes("Lesen und schreiben") && card.includes("Nur lesen") && card.includes("2 Adressbücher"), "books");
assert(card.includes("Passwort gespeichert") && !card.includes("geheim"), "no password");
assert(card.includes('data-pause="c1"') && !card.includes('data-test="c1" data-icon="refresh-cw" disabled'), "active actions");
const off = connectionCard({ id: "c2", name: "Aus", baseUrl: "https://x/", state: "disabled", books: [], pausedAt: null, tlsVerify: true }, { esc, dateTime, moduleEnabled: false });
assert(off.includes("disabled>Verbindung testen") && !off.includes("data-pause") && off.includes('data-remove="c2"'), "module off: only remove");

// Phase 4.4.2: Adressbuchtabelle mit „Einbinden“ bzw. Verweis, http-Warnung statt Zertifikatsangabe.
const withBooks = connectionCard({
  id: "c3", name: "Radicale", baseUrl: "http://radicale:5232/", username: "anna", state: "ok", lastCheckedAt: "2026-12-17T10:00:00Z",
  networkScope: "private", tlsVerify: true, secretSet: true, authScheme: "basic", pausedAt: null,
  books: [{ name: "Geschäftlich", access: "write", url: "http://radicale:5232/anna/0f1e-uuid/" }, { name: "Privat", access: "read", url: "http://radicale:5232/anna/abcd/" }],
  integrated: [{ id: "b9", name: "Geschäftskontakte", url: "http://radicale:5232/anna/0f1e-uuid/" }],
}, { esc, dateTime, moduleEnabled: true });
assert(withBooks.includes("Geschäftskontakte") && withBooks.includes("Eingebunden") && withBooks.includes('data-integrate="http://radicale:5232/anna/abcd/"'), "integration state");
assert(!withBooks.includes('data-integrate="http://radicale:5232/anna/0f1e-uuid/"'), "no double integration");
assert(withBooks.includes("Unverschlüsselte Verbindung (http)") && !withBooks.includes("Zertifikat wird geprüft"), "http warning");
assert(withBooks.includes('data-icon="pause"') && withBooks.includes("Letzter Verbindungstest"), "pause icon and check label");
assert(withBooks.split("0f1e-uuid").length - 1 === 1 && withBooks.indexOf("0f1e-uuid") > withBooks.indexOf("Technische Details"), "full URL only in details");
const pausedCard = connectionCard({ id: "c4", name: "P", baseUrl: "https://x/", state: "paused", pausedAt: "2026-12-17", books: [{ name: "B", access: "read", url: "https://x/b/" }], tlsVerify: true }, { esc, dateTime, moduleEnabled: true });
assert(/data-integrate="https:\/\/x\/b\/"[^>]*disabled/.test(pausedCard) && pausedCard.includes('data-resume="c4"'), "paused: no integration");

// Phase 4.4.4: Adressbuchadressen ohne doppelte Serveradresse.
const { bookPath } = globalThis.CalightCardDav;
same(bookPath("https://dav.test/user/kontakte/", "https://dav.test/"), "/user/kontakte/", "book path relative to server");
same(bookPath("https://other.test/a/", "https://dav.test/"), "https://other.test/a/", "foreign host stays complete");

console.log("carddav-connections ok");

// RC-006: Hinweise je nach Lage – lokales Netz mit HTTPS ohne Klartextwarnung, http mit Klartextwarnung,
// abgeschaltete Zertifikatsprüfung mit eigener Warnung.
const { networkHints } = globalThis.CalightCardDav;
const localHttps = networkHints({ baseUrl: "https://dav.home.arpa/", privateNetwork: true, tlsDisabled: false });
same(localHttps.map((hint) => hint.level), ["info"], "local https: one info hint");
assert(!localHttps[0].text.includes("Klartext") && localHttps[0].text.includes("HTTPS verschlüsselt") && localHttps[0].text.includes("CA-Zertifikat"), "local https text");
const localHttp = networkHints({ baseUrl: "http://192.168.1.10:5232/", privateNetwork: true });
same(localHttp.map((hint) => hint.level), ["warning", "warning"], "local http: network and plaintext warning");
assert(localHttp[1].text.includes("Klartext") && !localHttp[0].text.includes("HTTPS"), "local http text");
const noTls = networkHints({ baseUrl: "https://dav.home.arpa/", privateNetwork: true, tlsDisabled: true });
assert(noTls.length === 2 && noTls[1].text.startsWith("Zertifikatsprüfung abgeschaltet") && !noTls[1].text.includes("Klartext"), "tls disabled warning");
same(networkHints({ baseUrl: "https://cloud.example.de/", privateNetwork: false }), [], "public https: no hint");
assert(networkHints({ baseUrl: "http://example.de/", tlsDisabled: true }).every((hint) => !hint.text.startsWith("Zertifikatsprüfung")), "http: certificate check irrelevant");
const tlsCard = connectionCard({ id: "c2", name: "Radicale", baseUrl: "https://dav.home.arpa/", username: "anna", state: "ok", lastError: null, lastCheckedAt: null,
  networkScope: "private", tlsVerify: false, secretSet: true, authScheme: "basic", pausedAt: null, books: [] }, { esc, dateTime, moduleEnabled: true });
assert(tlsCard.includes("Zertifikatsprüfung abgeschaltet") && !tlsCard.includes("Klartext"), "card: tls hint without plaintext");
console.log("carddav network hints passed");
