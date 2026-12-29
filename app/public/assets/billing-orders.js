// Abrechnungen › Auftragsübersicht (Phase 5.8.1): eine Zeile je Auftrag mit den Kennzahlen des Reiters
// „Abrechnung“. Alle Werte, Filter, Summen und Sortierungen berechnet der Server über die gesamte gefilterte
// Menge; die Oberfläche zeigt nur an. Keine Bearbeitung in der Übersicht.
(() => {
  "use strict";

  const root = document.querySelector("#billings-app[data-tab='orders']");
  if (!root) return;
  const { esc, api, format, notify } = Calight;
  const B = CalightBilling;
  const message = root.querySelector("[data-message]");
  const stateFilter = root.querySelector("[data-state-filter]");
  const kpiHost = root.querySelector("[data-kpis]");
  const details = new Map();

  const money = (value) => (value === null || value === undefined ? "–" : format.money(value));
  const moneyCell = (value, title = "") => `<span class="billing-money"${title ? ` title="${esc(title)}"` : ""}>${value === null || value === undefined ? '<span class="muted">–</span>' : esc(money(value))}</span>`;
  const orderHref = (order, tab = "") => `/orders/${encodeURIComponent(order.id)}${tab ? `#${tab}` : ""}`;
  const isZero = (value) => value === null || value === undefined || Number(value) === 0;

  // Erläuterungen der Kennzahlen (Tooltip in Kopf, Zelle und Kennzahlenleiste; BILLING_MEASUREMENT_CONCEPT 30.3).
  const HELP = {
    forecast: "Erlösprognose netto: Vertrag und anerkannte Mehrmengen abzüglich Entfall plus abrechenbare Rapportleistungen, abzüglich endgültiger Nachlässe und Verzichte. Ohne Bewertungsgrundlage „–“.",
    regie: "Vorläufige Erlösprognose (Regieauftrag ohne Vertragswert): bisher bewertete, abrechenbare Rapportleistungen abzüglich Nachlässen und Ausbuchungen – keine Hochrechnung künftiger Leistungen.",
    invoiced: "Abgerechnet netto: wirksame Beträge erfasster Rechnungen einschließlich Korrekturen und Stornos; Abschläge zählen nur einmal. Kein Zahlungsstand.",
    prepared: "Vorbereitet netto: vorbereitete Abrechnungen ohne erfasste Rechnung. Reserviert Leistungen; zählt nicht als abrechenbar. Entwürfe reservieren nichts.",
    billable: "Jetzt abrechenbar netto: ausgeführte, freigegebene und noch nicht abgerechnete oder vorbereitete Leistungen aus Aufmaßen und Rapporten. Ungeklärte Mengen und nicht berechnete Leistungen zählen nicht.",
  };

  const commercialBadge = (order) => order.commercial.closed
    ? `<span class="status-badge status-billing-booked" title="${esc(order.commercial.label)}">Abgeschlossen</span>`
    : "";
  const statusLine = (order) => `<span class="muted">${esc(order.statusLabel)}</span>${commercialBadge(order)}`;

  const forecastHelp = (order) => (order.forecastBasis === "reports" ? HELP.regie : HELP.forecast);

  // Handlungsbedarf: der wichtigste Punkt, weitere als kompaktes „+n“-Badge mit Tooltip; vollständig in den Details.
  function attention(order) {
    const primary = order.attention.primary;
    if (!primary) return order.commercial.closed ? "" : '<span class="muted">–</span>';
    const others = order.attention.others || [];
    const more = others.length
      ? ` <span class="status-badge billing-more-badge" title="${esc(others.map(shortLabel).join(" · "))}" aria-label="${others.length} weitere: ${esc(others.map(shortLabel).join(", "))}">+${others.length}</span>` : "";
    return `<span class="billing-attention is-${esc(primary.level)}" title="${esc(primary.label)}">${esc(shortLabel(primary))}</span>${more}`;
  }
  // Kurzform für die Tabelle; der vollständige Text steht im Tooltip und in der Detailzeile.
  const SHORT = {
    billing_review: "Stand prüfen", overbilled: "Überabrechnung", quantities_undecided: "Mengen klären",
    unassigned: "Zuordnung offen", difference: "Differenz einordnen", billing_prepared: "Rechnung erfassen",
    billable: "Abrechnen", billing_drafts: "Entwurf", missing_file: "PDF fehlt", open_progress: "Abschläge offen",
  };
  const shortLabel = (item) => (SHORT[item.key] || item.label) + (item.count > 1 && !["billable", "open_progress"].includes(item.key) ? ` (${item.count})` : "");

  const invoicedTitle = (order) => [HELP.invoiced, order.invoicedComplete ? "" : "Bekannte Teilsumme: mindestens ein Beleg ohne bekannten Betrag.",
    isZero(order.openProgress) ? "" : `Davon Abschläge noch nicht verrechnet: ${money(order.openProgress)}`].filter(Boolean).join(" ");

  const toggle = (order, target) => `<button class="icon-button billing-row-toggle" type="button" data-toggle="${esc(order.id)}" data-target="${esc(target)}" aria-expanded="false" aria-controls="${esc(target)}" title="Details anzeigen" aria-label="Details zu ${esc(order.number)} anzeigen" data-icon="chevron-right"></button>`;
  const toBilling = (order) => `<a class="icon-button" href="${orderHref(order, "billing")}" data-icon="badge-euro" title="Zur Abrechnung" aria-label="Zur Abrechnung von ${esc(order.number)}"></a>`;

  const renderTable = (items, header) => `
    <colgroup><col class="col-toggle"><col class="col-number"><col class="col-title"><col class="col-money"><col class="col-money"><col class="col-money"><col class="col-money col-billable"><col class="col-attention"><col class="col-actions"></colgroup>
    <thead><tr>
      <th class="cell-toggle"><span class="visually-hidden">Details</span></th>
      ${header("number", "Auftrag", "cell-number")}${header("title", "Bezeichnung · Kunde", "cell-text cell-title")}
      ${header("forecast", "Prognose", "cell-money")}${header("prepared", "Vorbereitet", "cell-money")}${header("invoiced", "Abgerechnet", "cell-money")}${header("billable", "Jetzt abrechenbar", "cell-money")}
      ${header("action", "Handlungsbedarf", "cell-text")}<th class="cell-actions"><span class="visually-hidden">Aktionen</span></th>
    </tr></thead>
    <tbody>${items.map((order) => `
      <tr tabindex="0" data-href="${orderHref(order)}" data-order-row="${esc(order.id)}">
        <td class="cell-toggle">${toggle(order, `billing-detail-${order.id}`)}</td>
        <td class="cell-number"><a href="${orderHref(order)}">${esc(order.number)}</a><small class="billing-order-status">${statusLine(order)}</small></td>
        <td class="cell-text cell-title"><a class="billing-order-title" href="${orderHref(order)}" title="${esc(order.title)}">${esc(order.title)}</a><small class="muted" title="${esc(order.customerName)}">${esc(order.customerName)}${order.projectName ? ` · ${esc(order.projectName)}` : ""}</small></td>
        <td class="cell-money">${moneyCell(order.forecast, forecastHelp(order))}${order.forecastBasis === "reports" ? `<small class="muted" title="${esc(HELP.regie)}">vorläufig</small>` : ""}</td>
        <td class="cell-money">${moneyCell(order.prepared, HELP.prepared)}</td>
        <td class="cell-money">${moneyCell(order.invoiced, invoicedTitle(order))}${order.invoicedComplete ? "" : '<small class="muted">Teilsumme</small>'}</td>
        <td class="cell-money${isZero(order.billable) ? "" : " is-billable"}">${moneyCell(order.billable, HELP.billable)}</td>
        <td class="cell-text cell-attention">${attention(order)}</td>
        <td class="cell-actions">${toBilling(order)}</td>
      </tr>
      <tr class="billing-detail-row" id="billing-detail-${esc(order.id)}" hidden><td colspan="9"><div class="billing-detail" data-detail-host></div></td></tr>`).join("")}</tbody>`;

  const renderCard = (order) => `
    <article class="overview-card billing-order-card" tabindex="0" data-href="${orderHref(order)}">
      <div class="management-card-head"><span class="service-number">${esc(order.number)}</span><span class="management-card-badges">${statusLine(order)}</span></div>
      <div class="overview-card-title" title="${esc(order.title)}">${esc(order.title)}</div>
      <div class="overview-card-meta"><span>${esc(order.customerName)}${order.projectName ? ` · ${esc(order.projectName)}` : ""}</span></div>
      <dl class="billing-card-figures">
        <div><dt title="${esc(forecastHelp(order))}">${order.forecastBasis === "reports" ? "Prognose (vorläufig)" : "Prognose"}</dt><dd>${moneyCell(order.forecast)}</dd></div>
        <div><dt title="${esc(HELP.prepared)}">Vorbereitet</dt><dd>${moneyCell(order.prepared)}</dd></div>
        <div><dt title="${esc(HELP.invoiced)}">Abgerechnet</dt><dd>${moneyCell(order.invoiced)}</dd></div>
        <div class="is-total"><dt title="${esc(HELP.billable)}">Jetzt abrechenbar</dt><dd>${moneyCell(order.billable)}</dd></div>
      </dl>
      <div class="billing-card-foot"><span>${attention(order)}</span><span class="billing-card-actions">${toggle(order, `billing-card-detail-${order.id}`)}${toBilling(order)}</span></div>
      <div class="billing-detail billing-card-detail" id="billing-card-detail-${esc(order.id)}" data-detail-host hidden></div>
    </article>`;

  // Detailzeile (lazy): Herleitung „Jetzt abrechenbar“, Abschläge, Zuordnung und vollständiger Handlungsbedarf.
  function detailHtml(order) {
    const b = order.breakdown;
    // Aufteilung nur bei zwei Quellen mit Wert; „Jetzt abrechenbar“ steht bereits in der Zeile.
    const rows = !isZero(b.billableMeasurements) && !isZero(b.billableReports)
      ? [["Aus Aufmaßen", b.billableMeasurements], ["Aus Rapporten", b.billableReports], ["Jetzt abrechenbar", order.billable, true]] : [];
    const notes = [
      isZero(b.unassigned) ? "" : `Rechnungsbetrag ohne Leistungszuordnung: ${money(b.unassigned)}`,
      order.counts.drafts ? format.count(order.counts.drafts, "Entwurf (reserviert nichts)", "Entwürfe (reservieren nichts)") : "",
      order.counts.invoices ? format.count(order.counts.invoices, "erfasste Rechnung", "erfasste Rechnungen") : "",
      order.forecast === null ? "Keine Erlösprognose: noch keine bewerteten Leistungen." : "",
      order.moduleEnabled === false ? "Abrechnungsmodul deaktiviert: Abrechenbares bleibt ein Hinweis." : "",
    ].filter(Boolean);
    // Vertragssicht nur bei Angebotsaufträgen bzw. vorhandenen Werten; keine Kopie des Abrechnungsreiters.
    const c = order.contract || {};
    const facts = [
      c.current !== null && c.current !== undefined ? ["Vertragswert", c.current, isZero(c.addenda) ? "" : `inkl. Nachträge ${money(c.addenda)}`] : null,
      c.remaining !== null && c.remaining !== undefined && c.current !== null ? ["Restwert", c.remaining, "Vertragswert − abgerechnete Leistung"] : null,
      isZero(order.openProgress) ? null : ["Nicht verrechnete Abschläge", order.openProgress, ""],
    ].filter(Boolean);
    const items = order.attention.items || [];
    return `
      <div class="billing-detail-grid">
        <div class="order-analysis-metrics">
          ${facts.map(([label, value, note]) => `<div class="offer-analysis-metric"><span>${esc(label)}${note ? ` <small class="muted">${esc(note)}</small>` : ""}</span><strong>${esc(money(value))}</strong></div>`).join("")}
          ${rows.map(([label, value, total]) => `<div class="offer-analysis-metric${total ? " is-total" : ""}"><span>${esc(label)}</span><strong>${esc(money(value))}</strong></div>`).join("")}
        </div>
        <div>
          ${items.length ? `<ul class="billing-detail-attention">${items.map((item) => `<li class="is-${esc(item.level)}">${esc(item.label)}</li>`).join("")}</ul>`
            : `<p class="muted">${order.commercial.closed ? esc(order.commercial.label) : "Kein Handlungsbedarf."}</p>`}
          ${notes.length ? `<p class="muted billing-detail-notes">${notes.map(esc).join(" · ")}</p>` : ""}
        </div>
        <div class="billing-detail-links">
          <a class="button button-light button-small" href="${orderHref(order, "billing")}" data-icon="badge-euro">Zur Abrechnung</a>
          <a class="button button-light button-small" href="/billings/documents?order=${encodeURIComponent(order.id)}&status=all" data-icon="file-text">Belege des Auftrags</a>
        </div>
      </div>`;
  }

  root.querySelector("[data-list]").addEventListener("click", async (event) => {
    const button = event.target.closest("[data-toggle]");
    if (!button) return;
    // Tabelle und Karten: dieselbe Datenquelle und Darstellung (detailHtml).
    const id = button.dataset.toggle;
    const target = document.getElementById(button.dataset.target);
    if (!target) return;
    const open = target.hidden;
    target.hidden = !open;
    button.setAttribute("aria-expanded", String(open));
    button.classList.toggle("is-open", open);
    if (!open) return;
    const host = target.matches("[data-detail-host]") ? target : target.querySelector("[data-detail-host]");
    if (details.has(id)) {
      host.innerHTML = detailHtml(details.get(id));
      return;
    }
    host.innerHTML = '<p class="muted">Details werden geladen …</p>';
    try {
      const detail = await api(`/api/billings/overview/${encodeURIComponent(id)}`);
      details.set(id, detail);
      host.innerHTML = detailHtml(detail);
    } catch (exception) {
      host.innerHTML = `<p class="notice notice-warning">${esc(exception.message)}</p>`;
    }
  });

  function renderKpis(result) {
    const t = result.totals;
    const c = t.counts;
    const orders = (count) => format.count(count, "Auftrag", "Aufträge");
    CalightBillingKpis.render(kpiHost, [
      { key: "forecast", label: "Erlösprognose", value: t.forecast === null ? "–" : money(t.forecast), title: `${HELP.forecast} Regieaufträge: ${HELP.regie}`,
        hint: c.withoutForecast ? `${orders(c.forecast)} · ${c.withoutForecast} ohne Prognose` : orders(c.forecast) },
      { key: "prepared", label: "Vorbereitet", value: money(t.prepared), title: HELP.prepared, hint: orders(c.prepared), filter: "prepared" },
      { key: "invoiced", label: "Abgerechnet", value: money(t.invoiced), title: HELP.invoiced,
        hint: `${orders(c.invoiced)}${c.incompleteInvoiced ? " · bekannte Teilsumme" : ""}` },
      { key: "billable", label: "Jetzt abrechenbar", value: money(t.billable), title: HELP.billable, hint: orders(c.billable), filter: "billable", total: true },
    ], { active: result.state, onSelect: (filter) => { stateFilter.value = filter; stateFilter.dispatchEvent(new Event("change")); } });
  }

  const list = CalightListView.createListPage({
    primaryFilters: ["state"],
    root,
    module: "billing-orders",
    endpoint: "/api/billings/overview",
    results: root.querySelector("[data-list]"),
    search: root.querySelector("[data-search]"),
    filters: {
      state: stateFilter,
      customer: root.querySelector("[data-customer-filter]"),
      type: root.querySelector("[data-type-filter]"),
      status: root.querySelector("[data-status-filter]"),
    },
    sortSelect: root.querySelector("[data-sort]"),
    reset: root.querySelector("[data-reset]"),
    message,
    defaultSort: "action",
    sorts: {
      action: { label: "Handlungsbedarf", type: "number", dir: "desc" },
      number: { label: "Auftragsnummer", type: "number", dir: "desc" },
      customer: { label: "Kunde", dir: "asc" },
      title: { label: "Bezeichnung", dir: "asc" },
      forecast: { label: "Prognose", type: "number", dir: "desc" },
      invoiced: { label: "Abgerechnet", type: "number", dir: "desc" },
      prepared: { label: "Vorbereitet", type: "number", dir: "desc" },
      billable: { label: "Jetzt abrechenbar", type: "number", dir: "desc" },
      updated: { label: "Letzte Änderung", type: "date", dir: "desc" },
    },
    emptyText: "Keine kaufmännisch offenen Aufträge.",
    noMatchText: "Keine Aufträge entsprechen der aktuellen Auswahl.",
    loadingText: "Aufträge werden geladen …",
    renderTable,
    renderCard,
    onLoad: (result) => { details.clear(); renderKpis(result); },
  });

  root.querySelector("[data-new]")?.addEventListener("click", () => (globalThis.CalightServices
    ? CalightServices.chooseOrder()
    : B.newDraftDialog({ kinds: {}, onDone: (billing) => location.assign(B.href(billing)) })));
  root.querySelector("[data-record]")?.addEventListener("click", async () => {
    try {
      const reference = await api("/api/billings/reference-data");
      B.recordDialog({ kinds: reference.recordKinds || reference.kinds, onDone: (billing) => location.assign(B.href(billing)) });
    } catch (exception) {
      notify(message, exception.message);
    }
  });

  (async () => {
    const reference = await api("/api/billings/reference-data");
    root.querySelector("[data-customer-filter]").innerHTML = '<option value="">Alle Kunden</option>'
      + reference.customers.map((customer) => `<option value="${esc(customer.id)}">${esc(customer.name)}${customer.number ? ` (${esc(customer.number)})` : ""}</option>`).join("");
    // Reiter: zuletzt verwendeten Listenstatus des anderen Reiters wiederherstellen.
    CalightListView.restoreListLinks(root, "/billings/documents");
    list.start();
  })().catch((exception) => notify(message, exception.message));
})();
