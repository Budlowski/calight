// Abrechnungen: Übersicht mit Suche, Filtern, Sortierung, Tabellen-/Kartenansicht und Schnellaktionen.
(() => {
  "use strict";

  const root = document.querySelector("#billings-app");
  if (!root) return;
  const { esc, api, format, notify } = Calight;
  const B = CalightBilling;
  const message = root.querySelector("[data-message]");
  const canWrite = root.dataset.canWrite === "1";
  let reference = { kinds: {} };

  const orderLabel = (billing) => (billing.orderId ? `${billing.orderNumber} · ${billing.orderTitle}` : "–");
  // Rechnungsdatum nur bei erfassten Rechnungen; Entwürfe und vorbereitete Abrechnungen haben keins.
  const invoiceDate = (billing) => (billing.externalDate ? esc(format.date(billing.externalDate)) : '<span class="muted">–</span>');
  const stateDate = (billing) => (billing.status === "booked" ? `Rechnung vom ${format.date(billing.externalDate)}`
    : billing.status === "prepared" ? `Vorbereitet am ${format.date(billing.preparedAt)}` : `Geändert am ${format.date(billing.updatedAt)}`);
  const quick = (billing) => (canWrite && billing.status === "prepared"
    ? `<button class="table-action" type="button" data-book="${esc(billing.id)}" data-icon="clipboard-check">Rechnung erfassen</button>` : "");

  const renderCard = (billing) => `
    <article class="overview-card${billing.status === "discarded" ? " billing-discarded" : ""}" tabindex="0" data-href="${B.href(billing)}">
      <div class="management-card-head"><span class="service-number">${esc(B.numberLabel(billing))}</span><span class="management-card-badges">${B.statusBadge(billing)}</span></div>
      <div class="overview-card-title" title="${esc(billing.title)}">${esc(billing.title)}</div>
      <div class="overview-card-meta">
        <span>${esc(billing.kindLabel)}${billing.externalNumber ? ` · Rechnung ${esc(billing.externalNumber)}` : ""}</span>
        <span>${esc(billing.customerName)}</span>
        <span>${esc(orderLabel(billing))}</span>
        <span>${B.amountHtml(billing)}${billing.status === "draft" && !billing.lineCount ? "" : " netto"} · ${esc(stateDate(billing))}</span>
      </div>
      <div class="management-card-badges">${B.flags(billing)}${quick(billing)}</div>
    </article>`;

  const renderTable = (items, header) => `
    <thead><tr>
      ${header("number", "Nummer", "cell-number")}<th class="cell-text cell-title">Bezeichnung</th>${header("customer", "Kunde", "cell-text cell-customer")}${header("order", "Auftrag", "cell-number")}
      <th class="cell-text">Rechnung</th>${header("date", "Rechnungsdatum", "cell-date")}${header("updated", "Geändert", "cell-date")}<th class="cell-status">Status</th>${header("amount", "Netto", "cell-money")}<th class="cell-actions"></th>
    </tr></thead>
    <tbody>${items.map((billing) => `
      <tr tabindex="0" data-href="${B.href(billing)}"${billing.status === "discarded" ? ' class="billing-discarded"' : ""}>
        <td class="cell-number">${esc(B.numberLabel(billing))}</td>
        <td class="cell-text cell-title" title="${esc(billing.title)}"><span>${esc(billing.title)}</span><small class="muted">${esc(billing.kindLabel)}</small></td>
        <td class="cell-text cell-customer" title="${esc(billing.customerName)}">${esc(billing.customerName)}</td>
        <td class="cell-number" title="${esc(orderLabel(billing))}">${billing.orderId ? esc(billing.orderNumber) : "–"}</td>
        <td class="cell-text">${billing.externalNumber ? esc(billing.externalNumber) : '<span class="muted">–</span>'}</td>
        <td class="cell-date">${invoiceDate(billing)}</td>
        <td class="cell-date">${esc(format.date(billing.updatedAt))}</td>
        <td class="cell-status"><span class="purchase-status-stack">${B.statusBadge(billing)}${B.flags(billing)}</span></td>
        <td class="cell-money">${B.amountHtml(billing)}</td>
        <td class="cell-actions">${quick(billing)}</td>
      </tr>`).join("")}</tbody>`;

  const list = CalightListView.createListPage({
    primaryFilters: ["status"],
    root,
    module: "billings",
    endpoint: "/api/billings",
    results: root.querySelector("[data-list]"),
    search: root.querySelector("[data-search]"),
    filters: {
      status: root.querySelector("[data-status-filter]"),
      kind: root.querySelector("[data-kind-filter]"),
      issue: root.querySelector("[data-issue-filter]"),
      correction: root.querySelector("[data-correction-filter]"),
    },
    sortSelect: root.querySelector("[data-sort]"),
    // Ergebnisanzeige wie in den Rapporten: Bereich und Gesamtzahl unter der Liste.
    reset: root.querySelector("[data-reset]"),
    message,
    defaultSort: "updated",
    sorts: {
      updated: { label: "Zuletzt geändert", type: "date", dir: "desc" },
      date: { label: "Rechnungsdatum", type: "date", dir: "desc" },
      number: { label: "Nummer", dir: "asc" },
      customer: { label: "Kunde", dir: "asc" },
      order: { label: "Auftrag", dir: "asc" },
      amount: { label: "Betrag", type: "number", dir: "desc" },
    },
    emptyText: "Noch keine Abrechnungen vorhanden.",
    noMatchText: "Keine Abrechnungen entsprechen der aktuellen Auswahl.",
    loadingText: "Abrechnungen werden geladen …",
    renderTable,
    renderCard,
  });

  // Schnellaktion „Rechnung erfassen“ für vorbereitete Abrechnungen.
  root.querySelector("[data-list]").addEventListener("click", async (event) => {
    const button = event.target.closest("[data-book]");
    if (!button) return;
    try {
      const billing = await api(`/api/billings/${encodeURIComponent(button.dataset.book)}`);
      B.bookDialog(billing, { onDone: () => { Calight.toast?.("Rechnung erfasst."); list.reload(); } });
    } catch (exception) {
      notify(message, exception.message);
    }
  });
  root.querySelector("[data-new]")?.addEventListener("click", () => (globalThis.CalightServices
    ? CalightServices.chooseOrder()
    : B.newDraftDialog({ kinds: reference.kinds, onDone: (billing) => location.assign(B.href(billing)) })));
  root.querySelector("[data-record]")?.addEventListener("click", () => B.recordDialog({ kinds: reference.recordKinds || reference.kinds, onDone: (billing) => location.assign(B.href(billing)) }));

  (async () => {
    reference = await api("/api/billings/reference-data");
    root.querySelector("[data-kind-filter]").innerHTML = '<option value="">Alle Belegarten</option>'
      + Object.entries(reference.allKinds || reference.kinds).map(([key, label]) => `<option value="${esc(key)}">${esc(label)}</option>`).join("");
    list.start();
  })().catch((exception) => notify(message, exception.message));
})();
