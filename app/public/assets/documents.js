// Zentrale Dokumentenübersicht (nur lesend): Suche, Dokumentart, Sortierung, Seiten.
// Hochladen und Verwalten bleibt beim jeweiligen Geschäftsobjekt (document-section.js).
(() => {
  "use strict";

  const { esc, api, format, notify } = Calight;

  /** Gemeinsame Darstellung eines Dokuments (auch für die Bereiche der Geschäftsobjekte). */
  const icon = (document) => (document.mimeType === "application/pdf" ? "file-text" : "file-down");
  const title = (document) => `<a class="document-title" href="${esc(document.url)}" target="_blank" rel="noopener" data-icon="${icon(document)}" title="Öffnen">${esc(document.title)}</a>`;
  // Verweise auf Vorgänge als eindeutige Links (RC-025). Nennt der Dokumenttitel die Nummer bereits
  // (z. B. „Angebot AG2026…“), zeigt der Link nur noch die Bezeichnung des Vorgangs bzw. die Art;
  // der volle Text steht im Tooltip. Mehrere Verweise trennt ein Punkt, ohne abschließendes Pfeilsymbol.
  const links = (document) => document.links.map((link) => {
    const [noun, key = "", ...rest] = String(link.label).split(" ");
    const known = key && String(document.title || "").includes(key);
    const short = known ? (rest.join(" ").replace(/^·\s*/, "").trim() || noun) : link.label;
    return `<a class="document-ref" href="${esc(link.href)}" title="${esc(link.label)}">${esc(short)}</a>`;
  }).join("");
  const date = (document) => (document.date ? format.date(String(document.date).slice(0, 10)) : "–");
  // Phase 5.7.5: Integritätsprüfung archivierter Originale (ein Dokument je Klick, keine Prüfung beim Laden der Liste).
  const ARCHIVED = new Set(["offer", "change_order", "purchase_order", "supplier_document", "billing_invoice", "work_report", "work_report_evidence", "measurement", "daily_report_statement", "time_statement"]);
  const checkable = (document) => ARCHIVED.has(document.type);
  // Dezentes Schild-Icon; die Prüfung startet erst beim Klick, das Ergebnis erscheint im Dialog.
  const checkButton = (document) => (checkable(document)
    ? `<button class="icon-button document-integrity-check" type="button" data-integrity="${esc(document.id)}" data-title="${esc(document.title)}" data-icon="shield-check" title="Dokumentintegrität prüfen: vergleicht das archivierte Original mit der beim Festschreiben gespeicherten Prüfsumme" aria-label="Dokumentintegrität von ${esc(document.title)} prüfen"></button>`
    : "");
  // Dialoginhalt: Ergebnis mit Statussymbol, Archivierung, Prüfzeitpunkt und vollständige Prüfsumme.
  const integrity = (result) => {
    if (!result.entries.length) return '<p class="document-integrity muted">Noch kein archiviertes Original vorhanden – es wird beim ersten Abruf festgehalten.</p>';
    return result.entries.map((entry) => {
      const ok = entry.status === "verified";
      const head = ok ? "Dokumentintegrität bestätigt"
        : entry.status === "mismatch" ? "Dokumentintegrität verletzt. Die archivierte Datei stimmt nicht mit der ursprünglich gespeicherten Prüfsumme überein."
        : entry.status === "no_reference" ? "Ohne Referenzprüfsumme archiviert (Altbestand) – nicht geprüft"
        : entry.statusLabel;
      const facts = [
        result.entries.length > 1 && entry.fileName ? ["Datei", esc(entry.fileName)] : null,
        ["Archiviert", `${esc(format.dateTime(entry.archivedAt))}${entry.createdBy ? ` von ${esc(entry.createdBy)}` : ""}`],
        ["Geprüft", esc(format.dateTime(result.checkedAt))],
        entry.sha256 ? ["SHA-256", `<span class="document-integrity-hash"><code>${esc(entry.sha256)}</code><button class="icon-button" type="button" data-copy="${esc(entry.sha256)}" data-icon="copy" aria-label="Prüfsumme kopieren" title="Prüfsumme kopieren"></button></span>`] : null,
      ].filter(Boolean);
      return `<div class="document-integrity ${ok ? "is-verified" : "is-violated"}" role="status">
        <p class="document-integrity-head"><span class="ui-icon icon-${ok ? "shield-check" : "triangle-alert"}" aria-hidden="true"></span><strong>${esc(head)}</strong></p>
        <dl class="document-integrity-facts">${facts.map(([label, value]) => `<div><dt>${label}</dt><dd>${value}</dd></div>`).join("")}</dl></div>`;
    }).join("");
  };
  globalThis.CalightDocuments = Object.freeze({ title, links, date, checkable, checkButton, integrity });

  const root = document.querySelector("#documents-app");
  if (!root) return;
  const message = root.querySelector("[data-message]");
  const typeFilter = root.querySelector("[data-type-filter]");

  const renderTable = (items, header) => `
    <thead><tr>
      ${header("title", "Dokument", "cell-title document-cell-title")}${header("type", "Dokumentart", "cell-type document-cell-type")}
      <th class="cell-text document-cell-links">Zugeordnet zu</th>${header("date", "Stand vom", "cell-date document-cell-date")}
      <th class="cell-actions document-cell-actions"><span class="visually-hidden">Aktionen</span></th>
    </tr></thead>
    <tbody>${items.map((document) => `
      <tr>
        <td class="cell-title document-cell-title" title="${esc(document.fileName)}">${title(document)}</td>
        <td class="cell-type document-cell-type"><span class="status-badge">${esc(document.typeLabel)}</span></td>
        <td class="cell-text document-cell-links">${links(document)}</td>
        <td class="cell-date document-cell-date">${date(document)}</td>
        <td class="cell-actions document-cell-actions">${checkButton(document)}</td>
      </tr>`).join("")}</tbody>`;

  const renderCard = (document) => `
    <article class="overview-card document-card">
      <div class="management-card-head"><span class="status-badge">${esc(document.typeLabel)}</span><span class="document-card-date"><span class="muted" title="Datum der Festschreibung bzw. des Hochladens">vom ${date(document)}</span>${checkButton(document)}</span></div>
      <div class="overview-card-title">${title(document)}</div>
      ${document.links.length ? `<div class="document-card-refs">${links(document)}</div>` : ""}
    </article>`;

  // Prüfung auf Anforderung (je Klick erneut), Ergebnis im kleinen Dialog.
  root.addEventListener("click", async (event) => {
    const button = event.target.closest?.("[data-integrity]");
    if (!button) return;
    event.stopPropagation();
    button.disabled = true;
    const body = document.createElement("div");
    body.className = "document-integrity-dialog";
    try {
      const result = await api(`/api/documents/integrity?id=${encodeURIComponent(button.dataset.integrity)}`);
      body.innerHTML = integrity(result);
    } catch (exception) {
      body.innerHTML = `<div class="document-integrity is-violated" role="status"><p class="document-integrity-head"><span class="ui-icon icon-triangle-alert" aria-hidden="true"></span><strong>${esc(exception.message)}</strong></p></div>`;
    } finally {
      button.disabled = false;
    }
    // Dokumentbezeichnung im Inhalt (lange Namen brechen um, statt den Dialogkopf zu sprengen).
    body.insertAdjacentHTML("afterbegin", `<p class="document-integrity-title">${esc(button.dataset.title || "")}</p>`);
    CalightModal.open({ title: "Dokumentintegrität prüfen", content: body, size: "sm" });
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
      object: root.querySelector('[data-filter="object"]'),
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
      for (const key of ["customers", "objects", "orders"]) {
        const select = root.querySelector(`[data-filter="${key.slice(0, -1)}"]`);
        fill(select, reference[key].map((entry) => [entry.id, entry.label]), select.options[0].textContent);
      }
      list.start();
    })
    .catch((exception) => notify(message, exception.message));
})();
