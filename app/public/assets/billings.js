// Abrechnungen › Belege: Übersicht mit Suche, Filtern, Zeitraum, Summen, Sortierung, Tabellen-/Kartenansicht
// und Schnellaktionen. Summen berechnet der Server über alle Treffer (nicht nur die Seite), nach Belegdatum.
(() => {
  "use strict";

  const root = document.querySelector("#billings-app[data-tab='documents']");
  if (!root) return;
  const { esc, api, format, notify } = Calight;
  const B = CalightBilling;
  const message = root.querySelector("[data-message]");
  const canWrite = root.dataset.canWrite === "1";
  let reference = { kinds: {} };

  // Karte: Auftragsbezeichnung nur, wenn sie sich von der Belegbezeichnung unterscheidet (keine Doppelung).
  const cardOrderLabel = (billing) => (!billing.orderId ? "–" : billing.orderTitle && billing.orderTitle !== billing.title
    ? `Auftrag ${billing.orderNumber} · ${billing.orderTitle}` : `Auftrag ${billing.orderNumber}`);
  const orderLabel = (billing) => (billing.orderId ? `${billing.orderNumber} · ${billing.orderTitle}` : "–");
  // Rechnungsdatum nur bei erfassten Rechnungen; Entwürfe und vorbereitete Abrechnungen haben keins.
  const invoiceDate = (billing) => (billing.externalDate ? esc(format.date(billing.externalDate)) : '<span class="muted">–</span>');
  const stateDate = (billing) => (billing.status === "booked" ? `Rechnung vom ${format.date(billing.externalDate)}`
    : billing.status === "prepared" ? `Vorbereitet am ${format.date(billing.preparedAt)}` : `Geändert am ${format.date(billing.updatedAt)}`);
  const quick = (billing) => (canWrite && billing.status === "prepared"
    ? `<button class="icon-button" type="button" data-book="${esc(billing.id)}" data-icon="clipboard-check" title="Rechnung erfassen" aria-label="Rechnung zu ${esc(B.numberLabel(billing))} erfassen"></button>` : "");

  // Belegart mit Herkunft und Bezug: Korrekturen und Stornos nennen ihren Ursprungsbeleg (bleibt in der Historie).
  const kindExtra = (billing) => [billing.isOwnInvoice ? "eigene Rechnung" : "", billing.relatedLabel ? `zu ${billing.relatedLabel}` : ""].filter(Boolean).join(" · ");
  const kindLine = (billing) => [billing.kindLabel, kindExtra(billing)].filter(Boolean).join(" · ");

  // Karte (5.8.1.2): Nummer bzw. Art · Status, Bezeichnung, Kunde und Auftrag, Rechnung mit Datum, Nettobetrag,
  // Hinweise. Entwürfe ohne künstliche Nummer (Art statt „Entwurf“, der Status nennt es bereits).
  const cardHead = (billing) => (billing.number
    ? `<span class="service-number">${esc(billing.number)}</span><span class="muted billing-card-kind">${esc(cardKind(billing))}</span>`
    : `<span class="billing-card-kind">${esc(cardKind(billing))}</span>`);
  // Bezug zum Ursprungsbeleg steht bereits als Kennzeichen (flags) – nicht doppelt im Kopf.
  const cardKind = (billing) => [billing.kindLabel, billing.isOwnInvoice ? "eigene Rechnung" : ""].filter(Boolean).join(" · ");
  const invoiceLine = (billing) => (billing.externalNumber
    ? `Rechnung ${esc(billing.externalNumber)}${billing.externalDate ? ` vom ${esc(format.date(billing.externalDate))}` : ""}`
    : esc(stateDate(billing)));
  const renderCard = (billing) => `
    <article class="overview-card billing-document-card${billing.status === "discarded" ? " billing-discarded" : ""}" tabindex="0" data-href="${B.href(billing)}">
<header class="billing-card-head">
      <div class="management-card-head"><span class="billing-card-ident">${cardHead(billing)}</span><span class="management-card-badges">${B.statusBadge(billing)}</span></div>
      <div class="overview-card-title" title="${esc(billing.title)}">${esc(billing.title)}</div>
      <div class="overview-card-meta">
        <span>${esc(billing.customerName)}${billing.orderId ? ` · ${esc(cardOrderLabel(billing))}` : ""}</span>
        <span>${invoiceLine(billing)}</span>
      </div>
      </header>
      <div class="billing-card-foot"><span class="management-card-badges">${B.flags(billing)}${quick(billing)}</span>
        <span class="billing-card-amount${billing.negative ? " is-negative" : ""}">${billing.status === "draft" && !billing.lineCount ? "" : '<span class="muted">netto</span> '}<strong class="billing-money">${billing.negative ? "−" : ""}${B.amountHtml(billing)}</strong></span></div>
    </article>`;

  // Phase 5.8.1: feste Spalten ohne horizontales Scrollen; Bezeichnung/Kunde und Rechnungsnummer/-datum gestapelt.
  const renderTable = (items, header) => `
    <colgroup><col class="col-number"><col class="col-title"><col class="col-number"><col class="col-invoice"><col class="col-status"><col class="col-money"><col class="col-actions"></colgroup>
    <thead><tr>
      ${header("number", "Nummer", "cell-number")}${header("customer", "Bezeichnung · Kunde", "cell-text cell-title")}${header("order", "Auftrag", "cell-number")}
      ${header("date", "Rechnung", "cell-text")}<th class="cell-status">Status</th>${header("amount", "Netto", "cell-money")}<th class="cell-actions"><span class="visually-hidden">Aktionen</span></th>
    </tr></thead>
    <tbody>${items.map((billing) => `
      <tr tabindex="0" data-href="${B.href(billing)}"${billing.status === "discarded" ? ' class="billing-discarded"' : ""}>
        <td class="cell-number">${billing.number ? `${esc(billing.number)}<small class="billing-order-status muted">${esc(billing.kindLabel)}</small>` : esc(billing.kindLabel)}</td>
        <td class="cell-text cell-title" title="${esc(billing.title)}"><span>${esc(billing.title)}</span><small class="muted" title="${esc(billing.customerName)}">${esc(billing.customerName)}${kindExtra(billing) ? ` · ${esc(kindExtra(billing))}` : ""}</small></td>
        <td class="cell-number" title="${esc(orderLabel(billing))}">${billing.orderId ? esc(billing.orderNumber) : "–"}</td>
        <td class="cell-text">${billing.externalNumber ? esc(billing.externalNumber) : '<span class="muted">–</span>'}<small class="muted">${invoiceDate(billing)}</small></td>
        <td class="cell-status"><span class="purchase-status-stack">${B.statusBadge(billing)}${B.flags(billing)}</span></td>
        <td class="cell-money${billing.negative ? " is-negative" : ""}"><span class="billing-money">${billing.negative ? '<span class="billing-sign" title="Mindert den Erlös">−</span>' : ""}${B.amountHtml(billing)}</span></td>
        <td class="cell-actions">${quick(billing)}</td>
      </tr>`).join("")}</tbody>`;

  const period = root.querySelector("[data-period]");
  const from = root.querySelector("[data-from-filter]");
  const to = root.querySelector("[data-to-filter]");
  // Eigene Datumseingabe bedeutet „Benutzerdefiniert“; Vorgaben rechnet der Server bezogen auf heute.
  for (const input of [from, to]) {
    input.addEventListener("change", () => {
      if (period.value !== "custom" && input.value) {
        period.value = "custom";
        period.dispatchEvent(new Event("change"));
      }
    });
  }

  // Summen der Auswahl (alle Seiten): Belegbewegungen nach Belegdatum, kein Zahlungsstand.
  function renderTotals(result) {
    const t = result.totals;
    if (!t) return;
    const c = t.counts;
    const money = (value) => format.money(value);
    CalightBillingKpis.render(root.querySelector("[data-kpis]"), [
      { key: "count", label: "Belege", value: String(c.documents), hint: [c.drafts ? format.count(c.drafts, "Entwurf", "Entwürfe") : "", c.writeOffs ? format.count(c.writeOffs, "Ausbuchung", "Ausbuchungen") : ""].filter(Boolean).join(" · ") || "in der Auswahl" },
      { key: "invoices", label: "Rechnungen netto", value: money(t.invoicesNet), hint: format.count(c.invoices, "Rechnung", "Rechnungen") + (c.unknown ? ` · ${c.unknown} ohne Betrag` : ""),
        title: "Erfasste Rechnungen, Abschlags-, Teil-, Schluss- und Ersatzrechnungen sowie Gutschriften des Auftraggebers mit ihrer Erlöswirkung (Gesamtschlussrechnung ohne verrechnete Abschläge)." },
      { key: "corrections", label: "Korrekturen/Stornos netto", value: money(t.correctionsNet), hint: format.count(c.corrections, "Beleg", "Belege"),
        title: "Rechnungskorrekturen und Stornos im Zeitraum ihres eigenen Belegdatums; frühere Zeiträume bleiben unverändert." },
      { key: "result", label: "Rechnungssumme netto", value: money(t.resultNet), hint: "nach Korrekturen und Stornos", total: true,
        title: "Rechnungen abzüglich Korrekturen und Stornos der Auswahl (je Belegdatum). Kein Zahlungseingang, kein offener Betrag." },
      { key: "prepared", label: "Vorbereitet", value: money(t.preparedNet), hint: format.count(c.prepared, "Abrechnung", "Abrechnungen") + " · noch kein Erlös",
        title: "Vorbereitete Abrechnungen ohne erfasste Rechnung (Belegdatum: Tag der Vorbereitung); getrennt ausgewiesen." },
    ]);
  }

  const list = CalightListView.createListPage({
    primaryFilters: ["period", "status"],
    root,
    module: "billings",
    endpoint: "/api/billings",
    results: root.querySelector("[data-list]"),
    search: root.querySelector("[data-search]"),
    filters: {
      period: period,
      status: root.querySelector("[data-status-filter]"),
      from: from,
      to: to,
      kind: root.querySelector("[data-kind-filter]"),
      source: root.querySelector("[data-source-filter]"),
      customer: root.querySelector("[data-customer-filter]"),
      order: root.querySelector("[data-order-filter]"),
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
    onLoad: renderTotals,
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
    root.querySelector("[data-customer-filter]").innerHTML = '<option value="">Alle Kunden</option>'
      + (reference.customers || []).map((customer) => `<option value="${esc(customer.id)}">${esc(customer.name)}${customer.number ? ` (${esc(customer.number)})` : ""}</option>`).join("");
    root.querySelector("[data-order-filter]").innerHTML = '<option value="">Alle Aufträge</option>'
      + (reference.orders || []).map((order) => `<option value="${esc(order.id)}">${esc(order.number)} · ${esc(order.title)}</option>`).join("");
    // Reiter: zuletzt verwendeten Listenstatus der Auftragsübersicht wiederherstellen.
    CalightListView.restoreListLinks(root, "/billings");
    list.start();
  })().catch((exception) => notify(message, exception.message));
})();
