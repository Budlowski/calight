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
    billable: "Noch abrechenbar netto: ausgeführte, freigegebene und noch nicht abgerechnete oder vorbereitete Leistungen aus Aufmaßen und Rapporten. Ungeklärte Mengen und nicht berechnete Leistungen zählen nicht.",
  };

  const statusLine = (order) => `<span class="muted">${esc(order.statusLabel)}</span>`;
  // Hinweis-Symbol neben einem Betrag (vorläufig, Teilsumme): gleiche Zeilenhöhe, Erläuterung im Tooltip.
  const marker = (text) => `<span class="ui-icon icon-info billing-marker" role="img" title="${esc(text)}" aria-label="${esc(text)}"></span>`;

  const forecastHelp = (order) => (order.forecastBasis === "reports" ? HELP.regie : HELP.forecast);

  // Handlungsbedarf als Statusbadge der vorhandenen Statusfarben (BILLING_MEASUREMENT_CONCEPT 30.8). Direkte
  // Aktionen (abrechnen, Rechnung erfassen, klären) tragen ein Pfeilsymbol; reine Statusinformationen nicht.
  const BADGES = {
    billable: ["Abrechenbar", "status-report-billing-billable", true],
    billing_prepared: ["Rechnung erfassen", "status-billing-prepared", true],
    quantities_undecided: ["Mengen klären", "status-billing-flag", true],
    unassigned: ["Zuordnung offen", "status-billing-flag", true],
    difference: ["Differenz einordnen", "status-billing-flag", true],
    overbilled: ["Überabrechnung", "status-billing-flag", true],
    billing_review: ["Stand prüfen", "status-billing-flag", true],
    missing_file: ["PDF fehlt", "status-billing-flag", true],
    billing_drafts: ["Entwurf vorhanden", "status-billing-draft", false],
    open_progress: ["Abschläge offen", "status-billing-open", false],
  };
  const badgeOf = (item) => {
    const [label, css, action] = BADGES[item.key] || [item.label, "status-billing-open", false];
    // Hinweise (z. B. bei deaktiviertem Modul) bleiben neutral und ohne Aktionscharakter.
    return item.level === "info" ? [label, "status-billing-muted", false] : [label, css, action];
  };
  const badge = (item) => {
    const [label, css, action] = badgeOf(item);
    return `<span class="status-badge ${css}${action ? " billing-action-badge" : ""}" title="${esc(compactText(item, null))}">${esc(label)}</span>`;
  };
  const count = (n, one, many) => `${n} ${n === 1 ? one : many}`;
  // Kurzer Satz ohne Beträge – die Beträge stehen bereits in „Abrechenbare Leistungen“.
  function compactText(item, order) {
    const n = item.count || 0;
    const c = order?.counts || {};
    switch (item.key) {
      case "billable": {
        const parts = [c.measurements ? count(c.measurements, "Aufmaß", "Aufmaße") : "", c.reports ? count(c.reports, "Rapport", "Rapporte") : ""].filter(Boolean);
        const total = (c.measurements || 0) + (c.reports || 0);
        return parts.length ? `${parts.join(" und ")} ${total === 1 ? "steht" : "stehen"} zur Abrechnung bereit.` : "Leistungen stehen zur Abrechnung bereit.";
      }
      case "billing_prepared": return `${count(n, "vorbereitete Abrechnung", "vorbereitete Abrechnungen")}: Rechnung erfassen oder verwerfen.`;
      case "billing_drafts": return `${count(n, "Entwurf", "Entwürfe")} vorhanden: fertigstellen oder löschen.`;
      default: return item.label;
    }
  }
  const NEXT = { billable: "Abrechnen", billing_prepared: "Rechnung erfassen", billing_drafts: "Entwurf öffnen", quantities_undecided: "Mengen klären", unassigned: "Zuordnen" };

  // Tabelle/Karte: wichtigster Punkt als Badge, weitere als „+n“-Schaltfläche (öffnet die Details, Tooltip listet sie).
  function attention(order, target) {
    const primary = order.attention.primary;
    if (!primary) return order.commercial.closed ? `<span class="status-badge status-billing-booked" title="${esc(order.commercial.label)}">Abgeschlossen</span>` : '<span class="muted">–</span>';
    const others = order.attention.others || [];
    const names = others.map((item) => badgeOf(item)[0]);
    const more = others.length
      ? `<button class="status-badge billing-more-badge" type="button" data-toggle="${esc(order.id)}" data-target="${esc(target)}" title="Weitere: ${esc(names.join(" · "))}" aria-label="${others.length} weitere Punkte: ${esc(names.join(", "))} – Details anzeigen">+${others.length}</button>` : "";
    return `<span class="billing-attention">${badge(primary)}${more}</span>`;
  }

  // RC-040: „Noch abrechenbar“ ist Leistung vor Abschlagsverrechnung; offene Abschläge zieht erst die Schlussrechnung ab.
  const PROGRESS_NOTE = "Abschlagsrechnungen sind nicht Leistungen zugeordnet. Die Leistung bleibt deshalb abrechenbar; die offenen Abschläge werden mit der Schlussrechnung abgezogen.";
  const billableTitle = (order) => [HELP.billable, isZero(order.openProgress) ? "" : `Offene Abschläge ${money(order.openProgress)}: ${PROGRESS_NOTE}`].filter(Boolean).join(" ");
  const billableMarker = (order) => (isZero(order.openProgress) || isZero(order.billable) ? "" : marker(`Vor Abschlagsverrechnung. Offene Abschläge ${money(order.openProgress)} werden mit der Schlussrechnung abgezogen.`));

  const invoicedTitle = (order) => [HELP.invoiced, order.invoicedComplete ? "" : "Bekannte Teilsumme: mindestens ein Beleg ohne bekannten Betrag.",
    isZero(order.openProgress) ? "" : `Davon Abschläge noch nicht verrechnet: ${money(order.openProgress)}`].filter(Boolean).join(" ");

  const toggle = (order, target) => `<button class="icon-button billing-row-toggle" type="button" data-toggle="${esc(order.id)}" data-target="${esc(target)}" aria-expanded="false" aria-controls="${esc(target)}" title="Details anzeigen" aria-label="Details zu ${esc(order.number)} anzeigen" data-icon="chevron-right"></button>`;
  const toBilling = (order) => `<a class="icon-button" href="${orderHref(order, "billing")}" data-icon="badge-euro" title="Zur Abrechnung" aria-label="Zur Abrechnung von ${esc(order.number)}"></a>`;

  const renderTable = (items, header) => `
    <colgroup><col class="col-toggle"><col class="col-number"><col class="col-title"><col class="col-money"><col class="col-money"><col class="col-money"><col class="col-money col-billable"><col class="col-attention"><col class="col-actions"></colgroup>
    <thead><tr>
      <th class="cell-toggle"><span class="visually-hidden">Details</span></th>
      ${header("number", "Auftrag", "cell-number")}${header("title", "Bezeichnung · Kunde", "cell-text cell-title")}
      ${header("forecast", "Prognose", "cell-money")}${header("prepared", "Vorbereitet", "cell-money")}${header("invoiced", "Abgerechnet", "cell-money")}${header("billable", "Noch abrechenbar", "cell-money cell-billable")}
      ${header("action", "Handlungsbedarf", "cell-text")}<th class="cell-actions"><span class="visually-hidden">Aktionen</span></th>
    </tr></thead>
    <tbody>${items.map((order) => `
      <tr tabindex="0" data-href="${orderHref(order)}" data-order-row="${esc(order.id)}">
        <td class="cell-toggle">${toggle(order, `billing-detail-${order.id}`)}</td>
        <td class="cell-number"><a href="${orderHref(order)}">${esc(order.number)}</a><small class="billing-order-status">${statusLine(order)}</small></td>
        <td class="cell-text cell-title"><a class="billing-order-title" href="${orderHref(order)}" title="${esc(order.title)}">${esc(order.title)}</a><small class="muted" title="${esc(order.customerName)}">${esc(order.customerName)}${order.objectName ? ` · ${esc(order.objectName)}` : ""}</small></td>
        <td class="cell-money">${order.forecastBasis === "reports" ? marker(`Vorläufig. ${HELP.regie}`) : ""}${moneyCell(order.forecast, forecastHelp(order))}${order.forecastBasis === "reports" ? '<small class="billing-provisional">vorläufig</small>' : ""}</td>
        <td class="cell-money">${moneyCell(order.prepared, HELP.prepared)}</td>
        <td class="cell-money">${order.invoicedComplete ? "" : marker("Bekannte Teilsumme: mindestens ein Beleg ohne bekannten Betrag.")}${moneyCell(order.invoiced, invoicedTitle(order))}</td>
        <td class="cell-money cell-billable${isZero(order.billable) ? "" : " is-billable"}">${billableMarker(order)}${moneyCell(order.billable, billableTitle(order))}</td>
        <td class="cell-text cell-attention">${attention(order, `billing-detail-${order.id}`)}</td>
        <td class="cell-actions">${toBilling(order)}</td>
      </tr>
      <tr class="billing-detail-row" id="billing-detail-${esc(order.id)}" hidden><td colspan="9"><div class="billing-detail" data-detail-host></div></td></tr>`).join("")}</tbody>`;

  // Karte: Kopf (Nummer, Status, Bezeichnung, Kunde) · Kennzahlen (Beschriftung links, Betrag rechts) · Aktionen.
  const cardStatus = (order) => `<span class="status-badge status-${esc(order.status)}">${esc(order.statusLabel)}</span>${order.commercial.closed ? `<span class="status-badge status-billing-booked" title="${esc(order.commercial.label)}">Abgerechnet</span>` : ""}`;
  const figure = (label, title, value, extra = "", cls = "") => `<div class="${cls}"><dt title="${esc(title)}">${esc(label)}</dt><dd>${extra}${moneyCell(value)}</dd></div>`;
  const renderCard = (order) => `
    <article class="overview-card billing-order-card" tabindex="0" data-href="${orderHref(order)}">
      <header class="billing-card-head">
        <div class="management-card-head"><span class="service-number">${esc(order.number)}</span><span class="management-card-badges">${cardStatus(order)}</span></div>
        <div class="overview-card-title" title="${esc(order.title)}">${esc(order.title)}</div>
        <div class="overview-card-meta"><span>${esc(order.customerName)}${order.objectName ? ` · ${esc(order.objectName)}` : ""}</span></div>
      </header>
      <dl class="billing-card-figures">
        ${figure("Prognose", forecastHelp(order), order.forecast, order.forecastBasis === "reports" ? marker(`Vorläufig. ${HELP.regie}`) : "")}
        ${figure("Vorbereitet", HELP.prepared, order.prepared)}
        ${figure("Abgerechnet", HELP.invoiced, order.invoiced, order.invoicedComplete ? "" : marker("Bekannte Teilsumme: mindestens ein Beleg ohne bekannten Betrag."))}
        ${figure("Noch abrechenbar", billableTitle(order), order.billable, billableMarker(order), "is-total")}
      </dl>
      <div class="billing-card-foot">${attention(order, `billing-card-detail-${order.id}`)}<span class="billing-card-actions">
        <button class="button button-light button-small billing-card-toggle" type="button" data-toggle="${esc(order.id)}" data-target="billing-card-detail-${esc(order.id)}" aria-expanded="false" aria-controls="billing-card-detail-${esc(order.id)}">Details<span class="ui-icon icon-chevron-right" aria-hidden="true"></span></button>${toBilling(order)}</span></div>
      <div class="billing-detail billing-card-detail" id="billing-card-detail-${esc(order.id)}" data-detail-host hidden></div>
    </article>`;

  // Detailzeile (lazy), drei Bereiche nebeneinander: Auftragswerte · Abrechenbare Leistungen · Handlungsbedarf.
  const RESTVERTRAG = "Restvertragswert: Vertragswert abzüglich bereits abgerechneter Vertragsleistung. Zusätzliche Rapporte und anerkannte Mehrmengen können den abrechenbaren Betrag darüber hinaus erhöhen.";
  const metric = (label, value, { note = "", title = "", total = false, raw = false } = {}) => `
    <div class="offer-analysis-metric${total ? " is-total" : ""}"><span${title ? ` title="${esc(title)}"` : ""}>${esc(label)}${title ? ' <span class="ui-icon icon-info billing-marker" aria-hidden="true"></span>' : ""}${note ? ` <small class="muted">${esc(note)}</small>` : ""}</span><strong class="billing-money">${raw ? value : esc(money(value))}</strong></div>`;
  function detailHtml(order) {
    const b = order.breakdown;
    const c = order.contract || {};
    const n = order.counts || {};
    const values = [
      c.current !== null && c.current !== undefined ? metric("Vertragswert", c.current) : "",
      isZero(c.addenda) ? "" : metric("davon Nachträge", c.addenda),
      c.remaining !== null && c.remaining !== undefined && c.current !== null && c.current !== undefined ? metric("Restvertragswert", c.remaining, { title: RESTVERTRAG }) : "",
      isZero(order.openProgress) ? "" : metric("Nicht verrechnete Abschläge", order.openProgress),
      isZero(b.unassigned) ? "" : metric("Ohne Leistungszuordnung", b.unassigned),
    ].filter(Boolean);
    if (!values.length) values.push(`<p class="muted">${order.type === "offer" ? "Kein Vertragswert hinterlegt." : "Regieauftrag ohne Vertragswert."}</p>`);
    const services = [
      n.measurements ? metric(count(n.measurements, "Aufmaß", "Aufmaße"), b.billableMeasurements) : "",
      n.reports ? metric(count(n.reports, "Rapport", "Rapporte"), b.billableReports) : "",
      metric("Noch abrechenbar", order.billable, { total: true }),
      isZero(order.openProgress) || isZero(order.billable) ? "" : `<p class="muted billing-progress-note">Vor Abschlagsverrechnung: Offene Abschläge (${esc(money(order.openProgress))}) werden mit der Schlussrechnung abgezogen.</p>`,
    ].filter(Boolean);
    const items = order.attention.items || [];
    const line = (item) => {
      const action = badgeOf(item)[2] && NEXT[item.key] && order.moduleEnabled !== false;
      return `<span class="billing-detail-item is-${esc(item.level)}">${esc(compactText(item, order))}</span>`
        + (action ? ` <a class="billing-next-action" href="${orderHref(order, item.target || "billing")}">${esc(NEXT[item.key])} →</a>` : "");
    };
    const notes = [
      order.forecast === null ? "Keine Erlösprognose: noch keine bewerteten Leistungen." : "",
      order.forecastBasis === "reports" ? "Erlösprognose vorläufig (bewertete Rapporte)." : "",
      order.moduleEnabled === false ? "Abrechnungsmodul deaktiviert: Abrechenbares bleibt ein Hinweis." : "",
    ].filter(Boolean);
    const attentionHtml = items.length > 1
      ? `<ul class="billing-detail-attention">${items.map((item) => `<li>${line(item)}</li>`).join("")}</ul>`
      : items.length ? `<p class="billing-detail-single">${line(items[0])}</p>`
        : `<p class="muted">${order.commercial.closed ? esc(order.commercial.label) : "Kein Handlungsbedarf."}</p>`;
    return `
      <div class="billing-detail-grid">
        <section class="billing-detail-area"><h4>Auftragswerte</h4><div class="order-analysis-metrics">${values.join("")}</div></section>
        <section class="billing-detail-area"><h4>Abrechenbare Leistungen</h4><div class="order-analysis-metrics">${services.join("")}</div></section>
        <section class="billing-detail-area"><h4>Handlungsbedarf</h4>${attentionHtml}
          ${notes.length ? `<p class="muted billing-detail-notes">${notes.map(esc).join(" ")}</p>` : ""}</section>
      </div>
      <div class="billing-detail-links">
        <a class="button button-light button-small" href="${orderHref(order, "billing")}" data-icon="badge-euro">Zur Abrechnung</a>
        <a class="button button-light button-small" href="/billings/documents?order=${encodeURIComponent(order.id)}&status=all" data-icon="file-text">Belege</a>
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
    // „+n“ und Pfeil steuern dieselben Details; der Pfeil zeigt den Zustand.
    const arrow = root.querySelector(`:is(.billing-row-toggle, .billing-card-toggle)[data-target="${CSS.escape(button.dataset.target)}"]`) || button;
    arrow.setAttribute("aria-expanded", String(open));
    arrow.classList.toggle("is-open", open);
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

  // RC-039: Begriffe ohne Hovern zugänglich (einmal je Seite, eingeklappt).
  const kpiHelp = () => {
    if (kpiHost.nextElementSibling?.matches?.("[data-billing-terms]")) return;
    kpiHost.insertAdjacentHTML("afterend", `<details class="notice-compact billing-terms" data-billing-terms><summary>Was bedeuten Prognose, Vorbereitet, Abgerechnet und Noch abrechenbar?</summary>
      <dl>${[["Prognose", `${HELP.forecast} „vorläufig“: ${HELP.regie}`], ["Vorbereitet", HELP.prepared], ["Abgerechnet", HELP.invoiced], ["Noch abrechenbar", `${HELP.billable} ${PROGRESS_NOTE}`]]
        .map(([term, text]) => `<div><dt>${esc(term)}</dt><dd>${esc(text)}</dd></div>`).join("")}</dl></details>`);
  };
  function renderKpis(result) {
    kpiHelp();
    const t = result.totals;
    const c = t.counts;
    const orders = (count) => format.count(count, "Auftrag", "Aufträge");
    CalightBillingKpis.render(kpiHost, [
      { key: "forecast", label: "Erlösprognose", value: t.forecast === null ? "–" : money(t.forecast), title: `${HELP.forecast} Regieaufträge: ${HELP.regie}`,
        hint: [orders(c.forecast), c.provisional ? `davon ${c.provisional} vorläufig` : "", c.withoutForecast ? `${c.withoutForecast} ohne Prognose` : ""].filter(Boolean).join(" · ") },
      { key: "prepared", label: "Vorbereitet", value: money(t.prepared), title: HELP.prepared, hint: orders(c.prepared), filter: "prepared" },
      { key: "invoiced", label: "Abgerechnet", value: money(t.invoiced), title: HELP.invoiced,
        hint: `${orders(c.invoiced)}${c.incompleteInvoiced ? " · bekannte Teilsumme" : ""}` },
      { key: "billable", label: "Noch abrechenbar", value: money(t.billable), title: HELP.billable, hint: orders(c.billable), filter: "billable", total: true },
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
      billable: { label: "Noch abrechenbar", type: "number", dir: "desc" },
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
