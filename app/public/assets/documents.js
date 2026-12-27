// Zentrale Dokumentenübersicht (nur lesend): Suche, Dokumentart, Sortierung, Seiten.
// Hochladen und Verwalten bleibt beim jeweiligen Geschäftsobjekt (document-section.js).
(() => {
  "use strict";

  const { esc, api, format, notify } = Calight;

  /** Gemeinsame Darstellung eines Dokuments (auch für die Bereiche der Geschäftsobjekte). */
  const icon = (document) => (document.mimeType === "application/pdf" ? "file-text" : "file-down");
  const title = (document) => `<a class="document-title" href="${esc(document.url)}" target="_blank" rel="noopener" data-icon="${icon(document)}" title="Öffnen">${esc(document.title)}</a>`;
  // Verweise auf Vorgänge als eindeutige Links. Nennt der Dokumenttitel die Nummer bereits
  // (z. B. „Angebot A-2026-0012.pdf“), genügt die Art („Angebot“); der volle Text steht im Tooltip.
  const objects = (document) => document.objects.map((object) => {
    const [noun, key = ""] = String(object.label).split(" ");
    const short = key && String(document.title || "").includes(key) ? noun : object.label;
    return `<a class="document-ref" href="${esc(object.href)}" title="${esc(object.label)}">${esc(short)}</a>`;
  }).join("");
  const date = (document) => (document.date ? format.date(String(document.date).slice(0, 10)) : "–");
  // Phase 5.7.5: Integritätsprüfung archivierter Originale (ein Dokument je Klick, keine Prüfung beim Laden der Liste).
  const ARCHIVED = new Set(["offer", "change_order", "purchase_order", "supplier_document", "billing_invoice", "work_report", "work_report_evidence", "measurement", "daily_report_statement", "time_statement"]);
  const checkable = (document) => ARCHIVED.has(document.type);
  const checkButton = (document) => (checkable(document)
    ? `<button class="button button-light button-small document-integrity-check" type="button" data-integrity="${esc(document.id)}" data-icon="clipboard-check" title="Prüft die archivierte Datei gegen ihre bei der Archivierung gespeicherte SHA-256-Prüfsumme">Integrität prüfen</button>`
    : "");
  const shortHash = (hash) => `${hash.slice(0, 12)}…`;
  const integrity = (result) => {
    if (!result.entries.length) return '<div class="document-integrity muted">Noch kein archiviertes Original vorhanden – es wird beim ersten Abruf festgehalten.</div>';
    const checked = `Geprüft ${format.dateTime(result.checkedAt)}`;
    return result.entries.map((entry) => {
      const ok = entry.status === "verified";
      const head = ok ? "✓ Dokumentintegrität bestätigt"
        : entry.status === "mismatch" ? "Dokumentintegrität verletzt. Die archivierte Datei stimmt nicht mit der ursprünglich gespeicherten Prüfsumme überein."
        : entry.status === "no_reference" ? "Ohne Referenzprüfsumme archiviert (Altbestand) – nicht geprüft"
        : entry.statusLabel;
      const details = [
        result.entries.length > 1 && entry.fileName ? esc(entry.fileName) : "",
        `archiviert ${esc(format.dateTime(entry.archivedAt))}${entry.createdBy ? ` von ${esc(entry.createdBy)}` : ""}`,
        entry.sha256 ? `SHA-256 <code title="${esc(entry.sha256)}">${esc(shortHash(entry.sha256))}</code> <button class="button button-light button-small" type="button" data-copy="${esc(entry.sha256)}" data-icon="copy" aria-label="Vollständige Prüfsumme kopieren" title="Vollständige Prüfsumme kopieren">Kopieren</button>` : "",
        esc(checked),
      ].filter(Boolean).join(" · ");
      return `<div class="document-integrity ${ok ? "is-verified" : "is-violated"}" role="status"><strong>${esc(head)}</strong><div class="muted">${details}</div></div>`;
    }).join("");
  };
  globalThis.CalightDocuments = Object.freeze({ title, objects, date, checkable, checkButton, integrity });

  const root = document.querySelector("#documents-app");
  if (!root) return;
  const message = root.querySelector("[data-message]");
  const typeFilter = root.querySelector("[data-type-filter]");

  const renderTable = (items, header) => `
    <thead><tr>
      ${header("title", "Dokument", "cell-title document-cell-title")}${header("type", "Dokumentart", "cell-type")}
      <th class="cell-text document-cell-objects">Zugeordnet zu</th>${header("date", "Datum", "cell-date")}
    </tr></thead>
    <tbody>${items.map((document) => `
      <tr>
        <td class="cell-title document-cell-title" title="${esc(document.fileName)}">${title(document)}${checkButton(document)}</td>
        <td class="cell-type"><span class="status-badge">${esc(document.typeLabel)}</span></td>
        <td class="cell-text document-cell-objects">${objects(document)}</td>
        <td class="cell-date">${date(document)}</td>
      </tr>`).join("")}</tbody>`;

  const renderCard = (document) => `
    <article class="overview-card document-card">
      <div class="management-card-head"><span class="status-badge">${esc(document.typeLabel)}</span><span class="muted">${date(document)}</span></div>
      <div class="overview-card-title">${title(document)}</div>
      <div class="overview-card-meta">${objects(document)}</div>
      ${checkButton(document)}
    </article>`;

  // Prüfung auf Anforderung: Ergebnis direkt unter dem Dokument, erneuter Klick prüft erneut.
  root.addEventListener("click", async (event) => {
    const button = event.target.closest?.("[data-integrity]");
    if (!button) return;
    const host = button.parentElement;
    host.querySelectorAll(".document-integrity").forEach((element) => element.remove());
    button.disabled = true;
    try {
      const result = await api(`/api/documents/integrity?id=${encodeURIComponent(button.dataset.integrity)}`);
      button.insertAdjacentHTML("afterend", integrity(result));
    } catch (exception) {
      button.insertAdjacentHTML("afterend", `<div class="document-integrity is-violated" role="status">${esc(exception.message)}</div>`);
    } finally {
      button.disabled = false;
    }
  });

  const list = CalightListView.createListPage({
    root,
    module: "documents",
    endpoint: "/api/documents",
    results: root.querySelector("[data-list]"),
    search: root.querySelector("[data-search]"),
    filters: {
      type: typeFilter,
      customer: root.querySelector('[data-filter="customer"]'),
      project: root.querySelector('[data-filter="project"]'),
      order: root.querySelector('[data-filter="order"]'),
      period: root.querySelector('[data-filter="period"]'),
      format: root.querySelector('[data-filter="format"]'),
    },
    sortSelect: root.querySelector("[data-sort]"),
    count: root.querySelector("[data-count]"),
    reset: root.querySelector("[data-reset]"),
    message,
    defaultSort: "date",
    sorts: {
      date: { label: "Datum", type: "date", dir: "desc" },
      title: { label: "Titel A–Z", dir: "asc" },
      type: { label: "Dokumentart", dir: "asc" },
    },
    emptyText: "Noch keine Dokumente vorhanden.",
    noMatchText: "Keine Dokumente entsprechen der aktuellen Auswahl.",
    loadingText: "Dokumente werden geladen …",
    renderTable,
    renderCard,
  });

  // Auswahllisten füllen; leere Listen (fehlendes Leserecht) blenden den Filter aus.
  const fill = (select, entries, empty) => {
    select.innerHTML = `<option value="">${esc(empty)}</option>` + entries.map(([value, label]) => `<option value="${esc(value)}">${esc(label)}</option>`).join("");
    if (!entries.length) select.closest("label")?.remove() ?? select.remove();
  };
  api("/api/documents/reference-data")
    .then((reference) => {
      fill(typeFilter, Object.entries(reference.types), "Alle Dokumentarten");
      fill(root.querySelector('[data-filter="period"]'), Object.entries(reference.periods), "Gesamter Zeitraum");
      fill(root.querySelector('[data-filter="format"]'), Object.entries(reference.formats), "Alle Dateitypen");
      for (const key of ["customers", "projects", "orders"]) {
        const select = root.querySelector(`[data-filter="${key.slice(0, -1)}"]`);
        fill(select, reference[key].map((entry) => [entry.id, entry.label]), select.options[0].textContent);
      }
      list.start();
    })
    .catch((exception) => notify(message, exception.message));
})();
