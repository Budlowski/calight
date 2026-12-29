// Dokumente (Phase 3.4.2): gemeinsame Darstellung für Übersicht und Objektbereiche.
import "../../public/assets/calight.js";

const assert = (condition, message) => {
  if (!condition) throw new Error(message);
};

globalThis.document = { querySelector: () => null, querySelectorAll: () => [] };
await import("../../public/assets/documents.js");
const { title, objects, date, checkable, checkButton, integrity } = globalThis.CalightDocuments;

const pdf = { title: 'Abnahme <script>', url: "/api/attachments/1", mimeType: "application/pdf", objects: [{ label: "Kunde Müller & Co", href: "/customers/1" }, { label: "Auftrag A1", href: "/orders/2" }], date: "2026-11-19T10:00:00Z" };
const link = title(pdf);
assert(link.includes('href="/api/attachments/1"') && link.includes('target="_blank"') && link.includes('rel="noopener"'), "title opens the document in a new tab");
assert(link.includes("&lt;script&gt;") && !link.includes("<script>"), "title is escaped");
assert(link.includes('data-icon="file-text"'), "PDFs use the document icon");
assert(title({ ...pdf, mimeType: "image/png" }).includes('data-icon="file-down"'), "other files use the download icon");
const related = objects(pdf);
assert(related.includes('href="/customers/1"') && related.includes("Müller &amp; Co") && related.includes('href="/orders/2"'), "related objects link to their pages");
assert(date(pdf) === "19.11.2026", `date uses German format: ${date(pdf)}`);
assert(date({ date: null }) === "–", "missing date renders a dash");

// Phase 5.7.5: Integritätsprüfung nur für archivierte Originale, nie für allgemeine Anhänge.
assert(checkable({ type: "work_report" }) && checkable({ type: "offer" }) && !checkable({ type: "attachment" }) && !checkable({ type: "daily_report" }), "only archived originals are checkable");
assert(checkButton({ type: "attachment", id: "attachment:1" }) === "", "attachments get no integrity button");
assert(checkButton({ type: "measurement", id: 'measurement:"x' }).includes('data-integrity="measurement:&quot;x"'), "integrity button is escaped");
const hash = "a".repeat(64);
const verified = integrity({ checkedAt: "2026-12-27T10:00:00Z", entries: [{ status: "verified", statusLabel: "Integrität bestätigt", archivedAt: "2026-12-01T09:00:00Z", createdBy: "Büro <b>", sha256: hash, fileName: "Rapport.pdf" }] });
assert(verified.includes("Dokumentintegrität bestätigt") && verified.includes(`data-copy="${hash}"`) && verified.includes(`<code>${hash}</code>`), "verified result shows and copies the full hash");
assert(checkButton({ type: "offer", id: "o1", title: "A" }).includes('data-icon="shield-check"') && !checkButton({ type: "offer", id: "o1", title: "A" }).includes("Integrität prüfen<"), "integrity check is an icon button");
assert(verified.includes("Büro &lt;b&gt;") && verified.includes("Geprüft"), "creator is escaped and the check time is shown");
const mismatch = integrity({ checkedAt: "2026-12-27T10:00:00Z", entries: [{ status: "mismatch", statusLabel: "Abweichende Prüfsumme", archivedAt: "2026-12-01T09:00:00Z", createdBy: null, sha256: hash, fileName: "" }] });
assert(mismatch.includes("Dokumentintegrität verletzt") && mismatch.includes("is-violated") && !mismatch.includes("bestätigt"), "a mismatch never shows the positive state");
assert(integrity({ checkedAt: "x", entries: [] }).includes("Noch kein archiviertes Original"), "documents without an archived original are reported as such");

// Der Objektbereich lädt sich nur bei vorhandenen Abschnitten.
await import("../../public/assets/document-section.js");

console.log("documents.test.js ok");
