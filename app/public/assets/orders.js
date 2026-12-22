(() => {
  "use strict";

  const root = document.querySelector("#orders-page");
  if (!root) return;

  const { esc, api, format } = Calight;
  const labels = { open: "Offen", in_progress: "In Bearbeitung", completed: "Abgeschlossen" };

  const href = (order) => `/orders/${encodeURIComponent(order.id)}`;
  // Operativer Status; der kaufmännische Abschluss kommt nur mit Preisrecht (billingClosure sonst null).
  // Ein Statusbadge je Auftrag; der Abrechnungsabschluss steht als kleines Symbol daneben (Text im Tooltip),
  // damit Zeilen gleich hoch bleiben.
  const badge = (order) => `<span class="order-status-group"><span class="status-badge status-${esc(order.status)}">${esc(labels[order.status] || order.status)}</span>${order.billingClosure
    ? `<span class="order-billing-mark" role="img" title="${esc(order.billingClosure.label)}" aria-label="${esc(order.billingClosure.label)}"><span class="ui-icon icon-badge-euro" aria-hidden="true"></span></span>` : ""}</span>`;
  const billingSelect = root.querySelector("[data-billing]");
  // Frühere Links „status=invoiced“ (bis Phase 5.1): auf den Filter „Kaufmännisch abgeschlossen“ umstellen,
  // bevor die Liste ihren Zustand aus der Adresse liest. Ohne Preisrecht entfällt der Filter.
  {
    const params = new URLSearchParams(location.search);
    if (params.get("status") === "invoiced") {
      params.delete("status");
      if (billingSelect) params.set("billing", "closed");
      history.replaceState(null, "", `${location.pathname}${params.toString() ? `?${params}` : ""}${location.hash}`);
    }
  }
  // Preisrecht erkennbar am kaufmännischen Filter: ohne ihn weder Spalte noch Sortierung „Auftragssumme“.
  const commercial = Boolean(billingSelect);
  const total = (order) => (order.contractNetTotal === null ? "–" : format.money(order.contractNetTotal));
  const source = (order) => order.orderType === "offer"
    ? `Angebot ${order.sourceOfferNumber || "ohne Nummer"}${Number(order.sourceRevision) > 0 ? ` · Revision ${Number(order.sourceRevision)}` : ""}`
    : "Regieauftrag";

  const renderCard = (order) => `
    <article class="overview-card" tabindex="0" data-href="${href(order)}">
      <div class="management-card-head"><span class="service-number">${esc(order.orderNumber)}</span>${badge(order)}</div>
      <div class="overview-card-title" title="${esc(order.title)}">${esc(order.title)}</div>
      <div class="overview-card-meta">
        <span>${esc(order.customerName)}</span>
        <span>${esc(order.projectName || "Ohne Objekt")}</span>
        <span>${esc(source(order))}</span>
        <span>${format.date(order.orderDate)}</span>
        ${order.contractNetTotal !== null ? `<span>${total(order)} netto</span>` : ""}
      </div>
    </article>`;

  const renderTable = (orders, header) => `
    <thead><tr>
      ${header("number", "Auftragsnummer", "cell-number")}${header("title", "Bezeichnung", "cell-title")}${header("customer", "Kunde", "cell-text cell-customer")}
      <th class="cell-text">Objekt</th><th class="cell-text">Auftragsart</th>${header("status", "Status", "cell-status")}${header("date", "Auftragsdatum", "cell-date")}
      ${commercial ? header("total", "Auftragssumme", "cell-money") : ""}
    </tr></thead>
    <tbody>${orders.map((order) => `
      <tr tabindex="0" data-href="${href(order)}">
        <td class="cell-number">${esc(order.orderNumber)}</td>
        <td class="cell-title" title="${esc(order.title)}">${esc(order.title)}</td>
        <td class="cell-text cell-customer" title="${esc(order.customerName)}">${esc(order.customerName)}</td>
        <td class="cell-text" title="${esc(order.projectName || "")}">${esc(order.projectName || "Ohne Objekt")}</td>
        <td class="cell-text">${esc(source(order))}</td>
        <td class="cell-status">${badge(order)}</td>
        <td class="cell-date">${format.date(order.orderDate)}</td>
        ${commercial ? `<td class="cell-money">${total(order)}</td>` : ""}
      </tr>`).join("")}</tbody>`;

  const list = CalightListView.createListPage({
    root,
    module: "orders",
    endpoint: "/api/orders",
    results: root.querySelector("[data-list]"),
    search: root.querySelector("[data-search]"),
    filters: { status: root.querySelector("[data-status]"), type: root.querySelector("[data-type]"), ...(billingSelect ? { billing: billingSelect } : {}) },
    sortSelect: root.querySelector("[data-sort]"),
    count: root.querySelector("[data-count]"),
    reset: root.querySelector("[data-reset]"),
    message: root.querySelector("[data-message]"),
    defaultSort: "updated",
    sorts: {
      updated: { label: "Zuletzt geändert", type: "date", dir: "desc" },
      number: { label: "Auftragsnummer", dir: "asc" },
      title: { label: "Bezeichnung", dir: "asc" },
      customer: { label: "Kunde", dir: "asc" },
      status: { label: "Status", dir: "asc" },
      date: { label: "Auftragsdatum", type: "date", dir: "desc" },
      ...(commercial ? { total: { label: "Auftragssumme", type: "number", dir: "desc" } } : {}),
    },
    emptyText: "Noch keine Aufträge vorhanden.",
    noMatchText: "Keine Aufträge entsprechen der aktuellen Auswahl.",
    loadingText: "Aufträge werden geladen …",
    renderTable,
    renderCard,
  });

  function newOrder(intent = null) {
    const form = root.querySelector("[data-order-template]").content.firstElementChild.cloneNode(true);
    CalightPartnerPicker.preselect(form.elements.customerId, intent, form.elements.contactPersonId);
    // Objekte sind kundenunabhängig: jedes aktive Objekt ist wählbar.
    // Phase 4.3: einheitliche Kundenauswahl; der gewählte Ansprechpartner wird Hauptansprechpartner.
    CalightPartnerPicker.attach(form.elements.customerId, { purpose: "orders" });
    CalightPartnerPicker.details(form.elements.customerId, { purpose: "orders", person: form.elements.contactPersonId });
    Calight.searchableSelect(form.elements.projectId, { placeholder: "Objektnummer oder Bezeichnung eingeben …" });
    Calight.createDialog({
      title: "Regieauftrag anlegen",
      form,
      submitLabel: "Anlegen",
      discardMessage: "Den begonnenen Regieauftrag verwerfen?",
      initialFocus: ".suggest-select input",
      submit: async () => {
        const { contactPersonId, ...fields } = Object.fromEntries(new FormData(form));
        const person = form.elements.contactPersonId.value || contactPersonId || "";
        const order = await api("/api/orders", { method: "POST", body: { ...fields, contacts: person ? [{ id: person, primary: true }] : [] } });
        location.assign(href(order));
      },
    });
  }

  root.querySelector("[data-new-order]")?.addEventListener("click", () => newOrder());
  // Schnellanlage aus dem Kontakt: Regieauftrag mit vorausgewähltem Kunden (nur mit Schreibrecht).
  const orderIntent = CalightPartnerPicker.takeNewIntent();
  if (orderIntent && root.querySelector("[data-new-order]")) newOrder(orderIntent);
  list.start();
})();
