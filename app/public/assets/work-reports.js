// Rapporte: Anlegen (Übersicht und Auftragsdetailseite) und zentrale Übersicht.
(() => {
  "use strict";

  const { esc, api, format, notify } = Calight;
  const STATUS_LABELS = { draft: "Entwurf", submitted: "Eingereicht", processed: "Bewertet" };
  const href = (report) => Calight.paths.workReport(report.id);
  const statusBadge = (report) => `<span class="status-badge status-work-${esc(report.status)}">${STATUS_LABELS[report.status] || esc(report.status)}</span>`;
  const confirmationBadge = (report) => (report.confirmationStatus === "confirmed" ? '<span class="status-badge status-work-confirmed">Bestätigt</span>' : "");
  const number = (report) => report.reportNumber || "Entwurf";
  // Kundenbestätigung (RC-034): bestätigt, ausstehend (eingereicht ohne Bestätigung) oder bei Entwürfen noch nicht möglich.
  const confirmationCell = (report) => (report.confirmationStatus === "confirmed" ? confirmationBadge(report)
    : report.status === "draft" ? '<span class="muted" title="Bestätigung erst nach dem Einreichen möglich">–</span>'
      : '<span class="muted" title="Noch keine Bestätigung des Kunden">Ausstehend</span>');
  // RC-034/035: Abrechnungsstand (nur mit Preisrecht) getrennt vom Bewertungsstatus.
  const BILLING_LABELS = { billable: "Abrechenbar", partial: "Teilweise abgerechnet", billed: "Abgerechnet", not_billable: "Nicht abrechenbar" };
  const billingBadge = (report) => (report.billingState ? `<span class="status-badge status-report-billing-${esc(report.billingState)}" title="Abrechnungsstand">${BILLING_LABELS[report.billingState] || esc(report.billingState)}</span>` : "");
  const workers = (report) => {
    const names = report.workerNames || [];
    return names.length <= 2 ? names.join(", ") : `${names.slice(0, 2).join(", ")} +${names.length - 2} weitere`;
  };
  const orderLabel = (report) => (report.orderId ? `${report.orderNumber} · ${report.orderTitle}` : "Ohne Auftrag");

  /**
   * Legt einen Entwurf an und öffnet ihn; die Erfassung erfolgt auf der Detailseite.
   * Pflicht ist der Kunde; ein Auftrag ist optional (eigenständiger Rapport).
   */
  async function create({ customerId = "", orderId = "", contactPersonId = "" }) {
    const report = await api("/api/work-reports", { method: "POST", body: { customerId, orderId, contactPersonId } });
    location.assign(href(report));
  }
  const createForOrder = (orderId) => create({ orderId });

  // Gemeinsamer Anlegedialog (Büro-Übersicht und mobile Übersicht): Kunden und Aufträge mit den
  // Freigaberegeln des Dienstes.
  let orders = [];
  let customers = [];
  let reference = null;
  async function loadReference() {
    if (reference) return reference;
    reference = await api("/api/work-reports/reference-data");
    orders = reference.orders;
    customers = reference.customers;
    return reference;
  }

  const customerOption = (customer, selected = "") => `<option value="${esc(customer.id)}"${customer.id === selected ? " selected" : ""}>${esc(customer.customerNumber || "Ohne Nr.")} · ${esc(customer.name)}</option>`;

  /** Anlegen: zuerst Kunde (Pflicht), dann optional ein Auftrag dieses Kunden. */
  async function newReport({ orderId = "", customerId = "" } = {}) {
    await loadReference();
    const preselectedOrder = orders.find((order) => order.id === orderId);
    const preselectedCustomer = preselectedOrder?.customerId || customerId;
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `
      <label><span class="field-label">Kunde <span aria-hidden="true">*</span></span>
        <select name="customerId" required><option value="">Kunde auswählen …</option>${customers.map((customer) => customerOption(customer, preselectedCustomer)).join("")}</select></label>
      <label><span class="field-label">Ansprechpartner (optional)</span>
        <select name="contactPersonId" disabled><option value="">Kein Ansprechpartner</option></select></label>
      <label><span class="field-label">Auftrag (optional)</span>
        <select name="orderId"><option value="">Ohne Auftrag</option></select></label>
      <p class="muted">Ein Rapport kann auch ohne Auftrag angelegt werden. Das Büro kann ihn später einem Auftrag des Kunden zuordnen.</p>
      <p class="field-error" data-dialog-error hidden></p>`;
    const syncOrders = () => {
      const customerId = form.elements.customerId.value;
      const available = orders.filter((order) => order.customerId === customerId);
      form.elements.orderId.innerHTML = '<option value="">Ohne Auftrag</option>' + available
        .map((order) => `<option value="${esc(order.id)}"${order.id === preselectedOrder?.id ? " selected" : ""}>${esc(order.orderNumber)} · ${esc(order.title)}</option>`)
        .join("");
      form.elements.orderId.disabled = available.length === 0;
    };
    form.elements.customerId.addEventListener("change", syncOrders);
    syncOrders();
    // Phase 4.3: serverseitige Kundensuche (nur aktive Kunden) und Ansprechpartner des Kunden.
    CalightPartnerPicker.attach(form.elements.customerId, { purpose: "workreports" });
    CalightPartnerPicker.details(form.elements.customerId, { purpose: "workreports", person: form.elements.contactPersonId });
    Calight.createDialog({
      title: "Rapport anlegen",
      form,
      submitLabel: "Anlegen",
      discardMessage: "Das Anlegen abbrechen?",
      initialFocus: ".suggest-select input",
      submit: () => create({ customerId: form.elements.customerId.value, orderId: form.elements.orderId.value, contactPersonId: form.elements.contactPersonId.value }),
    });
  }

  globalThis.CalightWorkReports = Object.freeze({ create, createForOrder, openCreateDialog: newReport, statusBadge, confirmationBadge, number, href, orderLabel });

  // Auftragsdetailseite: „Rapport anlegen“.
  document.querySelectorAll("[data-create-work-report]").forEach((button) => button.addEventListener("click", async () => {
    button.disabled = true;
    try {
      await createForOrder(button.dataset.createWorkReport);
    } catch (exception) {
      button.disabled = false;
      notify(document.querySelector("[data-work-report-message]"), exception.message);
    }
  }));

  const root = document.querySelector("#work-reports-app");
  if (!root) return;

  const message = root.querySelector("[data-message]");
  const orderFilter = root.querySelector("[data-order-filter]");
  const customerFilter = root.querySelector("[data-customer-filter]");
  const canProcess = root.dataset.canProcess === "1";

  // RC-035: Kopf Nummer/Status, Auftrag als Primärangabe, Kunde, Fuß mit Datum und Stunden, Ersteller,
  // Bestätigung und Abrechnungsstand sowie Netto-Betrag rechts.
  const renderCard = (report) => `
    <article class="overview-card" tabindex="0" data-href="${href(report)}">
      <div class="management-card-head"><span class="service-number">${esc(number(report))}</span><span class="management-card-badges">${statusBadge(report)}</span></div>
      <div class="overview-card-title" title="${esc(orderLabel(report))}">${report.orderId ? `${esc(report.orderTitle || report.orderNumber)}` : '<span class="muted">Ohne Auftrag</span>'}</div>
      <div class="overview-card-parties">
        <span title="${esc(report.customerName)}">${esc(report.customerName)}</span>
        <span class="muted">${report.orderId ? esc(report.orderNumber) : ""}${report.correctedNumber ? `${report.orderId ? " · " : ""}Korrektur zu ${esc(report.correctedNumber)}` : ""}</span>
      </div>
      <div class="overview-card-foot">
        <span class="overview-card-dates"><span>${format.date(report.workDate)} · ${format.hours(report.totalHours)}</span>${workers(report) ? `<span>Ausgeführt von ${esc(workers(report))}</span>` : ""}<span>Erstellt von ${esc(report.creatorName)}</span></span>
        ${canProcess && report.netTotal ? `<strong class="overview-card-amount">${format.money(report.netTotal)} <small>netto</small></strong>` : ""}
      </div>
      <div class="overview-card-state">${report.confirmationStatus === "confirmed" ? confirmationBadge(report) : report.status === "draft" ? "" : '<span class="overview-card-note">Bestätigung ausstehend</span>'}${billingBadge(report)}</div>
    </article>`;

  const renderTable = (items, header) => `
    <thead><tr>
      ${header("number", "Nummer", "cell-number")}${header("order", "Auftrag", "cell-title")}${header("customer", "Kunde", "cell-partner")}
      ${header("date", "Leistungsdatum", "cell-date is-long")}<th class="cell-count">Stunden</th><th class="cell-person">Ausgeführt von</th><th class="cell-person is-optional">Erstellt von</th>
      ${header("status", "Status", "cell-status")}<th class="cell-status" title="Bestätigung des Kunden">Bestätigung</th>${canProcess ? header("total", "Netto", "cell-money") : ""}
    </tr></thead>
    <tbody>${items.map((report) => `
      <tr tabindex="0" data-href="${href(report)}">
        <td class="cell-number">${esc(number(report))}</td>
        <td class="cell-title cell-ref" title="${esc(orderLabel(report))}">${report.orderId ? `<span class="cell-ref-number">${esc(report.orderNumber)}</span><small>${esc(report.orderTitle || "")}</small>` : '<span class="muted">Ohne Auftrag</span>'}</td>
        <td class="cell-partner" title="${esc(report.customerName)}">${esc(report.customerName)}</td>
        <td class="cell-date">${format.date(report.workDate)}</td>
        <td class="cell-count">${format.hours(report.totalHours)}</td>
        <td class="cell-person" title="${esc((report.workerNames || []).join(", "))}">${workers(report) ? esc(workers(report)) : '<span class="muted">–</span>'}</td>
        <td class="cell-person is-optional" title="${esc(report.creatorName)}">${esc(report.creatorName)}</td>
        <td class="cell-status">${statusBadge(report)}${report.billingState ? `<small>${esc(BILLING_LABELS[report.billingState] || "")}</small>` : ""}</td>
        <td class="cell-status">${confirmationCell(report)}</td>
        ${canProcess ? `<td class="cell-money">${report.netTotal ? format.money(report.netTotal) : "–"}</td>` : ""}
      </tr>`).join("")}</tbody>`;

  const sorts = {
    updated: { label: "Zuletzt geändert", type: "date", dir: "desc" },
    date: { label: "Leistungsdatum", type: "date", dir: "desc" },
    number: { label: "Nummer", dir: "asc" },
    order: { label: "Auftrag", dir: "asc" },
    customer: { label: "Kunde", dir: "asc" },
    status: { label: "Status", dir: "asc" },
  };
  if (canProcess) sorts.total = { label: "Nettobetrag", type: "number", dir: "desc" };

  const list = CalightListView.createListPage({
    primaryFilters: ["status"],
    root,
    module: "work-reports",
    endpoint: "/api/work-reports",
    results: root.querySelector("[data-list]"),
    search: root.querySelector("[data-search]"),
    filters: {
      status: root.querySelector("[data-status-filter]"),
      confirmation: root.querySelector("[data-confirmation-filter]"),
      order: orderFilter,
      customer: customerFilter,
      assignment: root.querySelector("[data-assignment-filter]"),
      // Abrechnungsstand (Phase 5.4), nur mit Preisrecht vorhanden.
      ...(root.querySelector("[data-billing-filter]") ? { billing: root.querySelector("[data-billing-filter]") } : {}),
    },
    sortSelect: root.querySelector("[data-sort]"),
    count: root.querySelector("[data-count]"),
    reset: root.querySelector("[data-reset]"),
    message,
    defaultSort: "updated",
    sorts,
    emptyText: "Noch keine Rapporte vorhanden.",
    noMatchText: "Keine Rapporte entsprechen der aktuellen Auswahl.",
    loadingText: "Rapporte werden geladen …",
    renderTable,
    renderCard,
  });

  async function init() {
    await loadReference();
    orderFilter.innerHTML = '<option value="">Alle Aufträge</option>' + orders
      .map((order) => `<option value="${esc(order.id)}">${esc(order.orderNumber)} · ${esc(order.title)}</option>`)
      .join("");
    customerFilter.innerHTML = '<option value="">Alle Kunden</option>' + customers.map((customer) => customerOption(customer)).join("");
    list.start();
  }

  root.querySelector("[data-new]")?.addEventListener("click", () => newReport({ orderId: orderFilter.value, customerId: customerFilter.value }).catch((exception) => notify(message, exception.message)));
  // Schnellaktion „… anlegen“ (Übersicht): „?new=1“ öffnet den Anlegedialog einmalig.
  const newIntent = CalightPartnerPicker.takeNewIntent();
  init().then(() => { if (newIntent && root.querySelector("[data-new]")) return newReport({ orderId: "", customerId: "" }); }).catch((exception) => notify(message, exception.message));
})();
