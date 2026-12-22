// Auftragsreiter „Abrechnung“ (Phase 5.2, überarbeitet in 5.2.1): Kennzahlen aus BillingCalculator
// passend zur Auftragsart, bewertete Rapporte als gesonderte Information, Belege, Prüfstand des
// Altbestands [E11] und Rechnungsempfänger. Unbekannte Werte werden nie als 0 € angezeigt.
// Phase 5.4: abrechenbare Leistungen aus Rapporten mit Auswahl („Auswahl abrechnen“) und
// nachträglicher Zuordnung zu erfassten Rechnungen.
(() => {
  "use strict";

  const panel = document.querySelector("[data-order-billing]");
  if (!panel) return;
  const { esc, api, format, notify } = Calight;
  const B = CalightBilling;
  const orderId = panel.dataset.orderId;
  const orderNumber = panel.dataset.billingOrderNumber;
  const orderTitle = panel.dataset.billingOrderTitle;
  let data = null;
  let showBilled = false;

  function render() {
    const s = data.summary;
    const p = data.permissions;
    const message = [];
    if (data.review.pending) {
      message.push(`<div class="notice notice-warning billing-review"><p><strong>Abrechnungsstand ungeprüft.</strong> Dieser Auftrag stammt aus der Zeit vor der Abrechnungsverwaltung. Bereits erstellte Rechnungen können hier nacherfasst werden; anschließend den Stand als geprüft markieren. Bis dahin werden keine Restwerte berechnet.</p>${p.review ? '<button class="button button-light button-small" type="button" data-review data-icon="check">Abrechnungsstand als geprüft markieren</button>' : ""}</div>`);
    }
    if (!data.moduleEnabled) message.push('<p class="notice">Das Modul „Abrechnung“ ist deaktiviert. Erfasste Rechnungen bleiben lesbar; vorbereitete Abrechnungen können noch erfasst oder verworfen werden.</p>');
    if (data.closed) message.push(`<p class="notice">Der Auftrag ist kaufmännisch abgeschlossen (${esc(format.date(data.closedAt))}). Neue Abrechnungen sind nicht möglich; Rechnungen bis zum Abschlussdatum können nacherfasst werden.</p>`);
    if (s.counts.prepared > 0) message.push(`<p class="notice notice-warning">${esc(format.count(s.counts.prepared, "vorbereitete Abrechnung wartet", "vorbereitete Abrechnungen warten"))} auf die erfasste Rechnung. Vorher ist kein kaufmännischer Abschluss möglich.</p>`);

    panel.innerHTML = `
      ${message.join("")}
      ${data.positionBilling ? offerSummary(s, data.positionBilling) : `<section class="order-value-summary billing-summary" aria-label="Abrechnungsstand">${metrics(s).join("")}</section>`}
      ${reportSection()}
      <section class="card">
        <div class="section-heading">
          <div><h2><span class="section-icon" data-icon="badge-euro" aria-hidden="true"></span>Abrechnungen und Rechnungen (${data.billings.length})</h2><span class="muted">${esc(s.state.label)}</span></div>
          <div class="form-actions">
            ${p.record ? '<button class="button button-light" type="button" data-record data-icon="file-up">Bestehende Rechnung erfassen</button>' : ""}
            ${p.create ? '<button class="button" type="button" data-new data-icon="plus">Abrechnung vorbereiten</button>' : ""}
            ${p.writeOff ? '<details class="context-menu"><summary class="button button-light" data-icon="menu">Weitere Aktionen</summary><div class="context-menu-panel"><button type="button" data-write-off data-icon="x">Nicht berechnen (Ausbuchung)</button></div></details>' : ""}
          </div>
        </div>
        ${data.billings.length ? `<div class="offer-detail-list">${data.billings.map((billing) => `
          <div class="offer-detail-row order-list-row billing-row${billing.status === "discarded" ? " billing-discarded" : ""}">
            <a class="offer-detail-main" href="${B.href(billing)}"><strong>${esc(billing.title)}</strong><small>${esc(B.numberLabel(billing))} · ${esc(billing.kindLabel)}${billing.externalNumber ? ` · Rechnung ${esc(billing.externalNumber)}` : ""}</small></a>
            <span class="purchase-status-stack">${B.statusBadge(billing)}${B.flags(billing)}</span>
            <strong class="order-list-amount">${B.amountHtml(billing)}</strong>
            <time title="${billing.externalDate ? "Rechnungsdatum" : billing.status === "draft" ? "Zuletzt geändert" : billing.preparedAt ? "Vorbereitet am" : "Zuletzt geändert"}">${esc(format.date(billing.externalDate || (billing.status === "draft" ? billing.updatedAt : billing.preparedAt) || billing.updatedAt))}</time>
            <a class="table-action" data-icon="eye" href="${B.href(billing)}">Öffnen</a>
          </div>`).join("")}</div>` : '<p class="empty-state">Noch keine Abrechnungen oder erfassten Rechnungen.</p>'}
      </section>
      <section class="card form-stack">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="user" aria-hidden="true"></span>Rechnungsempfänger</h2>
          <span class="muted">${data.recipient ? "Abweichend vom Auftragskunden" : "Auftragskunde"} · gilt für neue Abrechnungen</span></div>
          ${p.recipient ? '<button class="button button-light button-small" type="button" data-recipient data-icon="square-pen">Ändern</button>' : ""}</div>
        <div class="billing-recipient-view">${B.recipientHtml(data.effectiveRecipient)}${data.recipient && !data.recipient.active ? '<small class="billing-hint">Empfänger nicht mehr aktiv</small>' : ""}</div>
      </section>
      ${data.review.reviewedAt ? `<p class="muted">Abrechnungsstand geprüft am ${esc(format.dateTime(data.review.reviewedAt))}${data.review.reviewedByName ? ` von ${esc(data.review.reviewedByName)}` : ""}.</p>` : ""}`;
  }

  /**
   * Angebotsaufträge (Phase 5.5.2.1): kompakte kaufmännische Übersicht in drei Gruppen – Leistung,
   * Abrechnung, offene Punkte. Werte stammen aus denselben Berechnungen wie Auftragsübersicht,
   * Leistungsauswahl und Aufmaßstände (OrderProgress, PositionBillingState, BillingCalculator).
   */
  function offerSummary(s, pb) {
    const t = pb.progress || {};
    const money = (value) => esc(B.money(value));
    const nonZero = (value) => value !== null && value !== undefined && Number(value) !== 0;
    const row = (label, value, note = "", cls = "") => `<div class="billing-fact${cls ? ` ${cls}` : ""}"><dt>${esc(label)}</dt><dd>${value}${note ? `<small>${note}</small>` : ""}</dd></div>`;
    const adjusted = nonZero(t.omittedValue) ? row("Bereinigter Vertragswert", money(t.adjustedContractValue), `${money(t.omittedValue)} entfallen`) : "";
    const canBill = data.permissions.create && !data.review.pending;
    const open = [
      nonZero(t.unclarifiedOverrunValue) ? `<li>${money(t.unclarifiedOverrunValue)} Mehrmengen ungeklärt · <button class="text-link" type="button" data-order-tab-link="services:lv">Mengen klären</button></li>` : "",
      nonZero(pb.overbilledValue) ? `<li class="is-warning">Überabrechnung ${money(pb.overbilledValue)} (${esc(format.count(pb.overbilledCount, "Position", "Positionen"))})</li>` : "",
      nonZero(s.progressNetTotal) ? `<li>Abschläge ${money(s.progressNetTotal)} – Verrechnung mit der Schlussrechnung</li>` : "",
      nonZero(s.unassignedNetTotal) ? `<li>${money(s.unassignedNetTotal)} erfasste Rechnungsbeträge ohne Leistungszuordnung</li>` : "",
      nonZero(pb.byContractAvailableValue) ? `<li>${money(pb.byContractAvailableValue)} Vertragsleistungen ohne Aufmaß (nur mit Bestätigung nach Vertrag abrechenbar)</li>` : "",
    ].filter(Boolean);
    const remaining = s.remainingContractNetTotal === null ? '<span class="muted">ungeprüft</span>' : money(s.remainingContractNetTotal);
    return `<section class="card billing-overview" aria-label="Abrechnungsstand">
      <div class="billing-overview-now">
        <span>Jetzt abrechenbar</span><strong>${money(pb.availableValue)}</strong>
        <small>ausgeführt, nicht reserviert oder berechnet</small>
        ${canBill && Number(pb.availableValue) > 0 ? '<button class="button button-small" type="button" data-services-open data-icon="badge-euro">Leistungen abrechnen</button>' : ""}
      </div>
      <dl class="billing-overview-group"><div class="billing-overview-title">Leistung</div>
        ${row("Vertragswert", money(t.contractValue ?? s.currentContractNetTotal), nonZero(s.acceptedAddendaNetTotal) ? `inkl. Nachträge ${money(s.acceptedAddendaNetTotal)}` : "")}
        ${adjusted}
        ${row("Aufgemessen", money(t.measuredValue ?? "0"))}
        ${nonZero(t.recognizedOverrunValue) ? row("Anerkannte Mehrmengen", money(t.recognizedOverrunValue)) : ""}
        ${nonZero(t.unclarifiedOverrunValue) ? row("Ungeklärte Mehrmengen", money(t.unclarifiedOverrunValue), "", "is-warning") : ""}
      </dl>
      <dl class="billing-overview-group"><div class="billing-overview-title">Abrechnung</div>
        ${row("Vorbereitet (reserviert)", money(s.preparedNetTotal))}
        ${row("Berechnet", money(s.invoicedNetTotal), esc(format.count(s.counts.invoices ?? s.counts.booked, "erfasste Rechnung", "erfasste Rechnungen")))}
        ${row("Restlicher Vertragswert", remaining, nonZero(s.contractOverrunNetTotal) ? `${money(s.contractOverrunNetTotal)} über dem Vertragswert berechnet` : "", "is-total")}
      </dl>
      ${open.length ? `<div class="billing-overview-group billing-overview-open"><div class="billing-overview-title">Offene Punkte</div><ul>${open.join("")}</ul></div>` : ""}
    </section>`;
  }

  /** Abrechenbare Leistungen aus Rapporten (Phase 5.4): Auswahl, Bewertung, Zuordnung. */
  function reportSection() {
    const overview = data.workReportBilling;
    if (!overview || !overview.reports.length) return "";
    const done = ["billed", "not_billable", "included"];
    const visible = overview.reports.filter((report) => showBilled || (!done.includes(report.billingStatus) && !report.superseded));
    const hidden = overview.reports.length - visible.length;
    const canBill = overview.permissions.create;
    const invoices = data.billings.some((billing) => billing.status === "booked");
    return `<section class="card form-stack" data-report-section>
      <div class="section-heading">
        <div><h2><span class="section-icon" data-icon="clipboard-check" aria-hidden="true"></span>Abrechenbare Leistungen aus Rapporten</h2>
          <span class="muted">${esc(B.money(overview.totals.availableAmount))} noch abrechenbar${overview.totals.pendingCount ? ` · ${esc(format.count(overview.totals.pendingCount, "Rapport", "Rapporte"))} noch nicht bewertet` : ""}</span></div>
        <div class="form-actions">
          ${hidden || showBilled ? `<label class="check-inline"><input type="checkbox" data-show-billed${showBilled ? " checked" : ""}> Vollständig abgerechnete anzeigen${hidden ? ` (${hidden})` : ""}</label>` : ""}
          ${canBill ? '<button class="button" type="button" data-bill-selection data-icon="check" disabled>Auswahl abrechnen</button>' : ""}
        </div>
      </div>
      ${overview.reviewPending ? '<p class="notice notice-warning">Vor der Abrechnung von Rapporten bitte bestehende externe Rechnungen dieses Altauftrags klären: erfassen, Rapportleistungen zuordnen („Rechnung zuordnen“) und den Abrechnungsstand als geprüft markieren.</p>' : ""}
      <div data-report-table>${B.reportTable(visible, { selectable: canBill, evaluate: overview.permissions.evaluate, allocate: invoices && data.permissions.record })}</div>
    </section>`;
  }

  /**
   * Kennzahlen nach Auftragsart: mit vereinbarter Summe Vertragswerte und Restwert; ohne Summe
   * (Regie) keine Platzhalter, sondern bewertete Rapporte, Berechnetes und Vorbereitetes.
   */
  function metrics(s) {
    const tile = (label, value, note = "", total = false) => `<div${total ? ' class="total"' : ""}><span>${esc(label)}</span><strong>${value}</strong>${note ? `<small class="muted">${note}</small>` : ""}</div>`;
    const invoicedNote = `${esc(format.count(s.counts.invoices ?? s.counts.booked, "erfasste Rechnung", "erfasste Rechnungen"))}${s.invoicedComplete ? "" : " · bekannte Teilsumme"}`
      + (s.progressNetTotal !== "0.00" ? ` · davon Abschläge ${esc(B.money(s.progressNetTotal))}` : "")
      + (s.unassignedNetTotal !== "0.00" ? ` · ${esc(B.money(s.unassignedNetTotal))} noch ohne Leistungszuordnung` : "")
      + (s.counts.corrections ? ` · ${esc(format.count(s.counts.corrections, "Korrektur bzw. Storno", "Korrekturen bzw. Stornos"))} (${esc(B.money(s.correctionsNetTotal))})` : "");
    const tiles = [];
    const reports = data.workReportBilling?.totals;
    const hasReports = Boolean(data.workReportBilling?.reports.length);
    if (s.currentContractNetTotal !== null) {
      tiles.push(tile("Auftragswert netto", esc(B.money(s.currentContractNetTotal)),
        `Auftrag ${esc(B.money(s.originalNetTotal))} + Nachträge ${esc(B.money(s.acceptedAddendaNetTotal))}`));
    } else if (hasReports) {
      // Regie: bewertete Leistungen und noch abrechenbarer Anteil, jeweils aus den Rapporten nachvollziehbar.
      tiles.push(tile("Bewertete Leistungen", esc(B.money(reports.evaluatedAmount)),
        `abrechenbar ${esc(B.money(reports.billableAmount))}${reports.pendingCount ? ` · ${esc(format.count(reports.pendingCount, "Rapport", "Rapporte"))} noch nicht bewertet` : ""}`));
    }
    tiles.push(tile("Bereits berechnet", esc(B.money(s.invoicedNetTotal)), invoicedNote));
    if (s.counts.prepared || s.currentContractNetTotal !== null) tiles.push(tile("Zur Abrechnung vorbereitet", esc(B.money(s.preparedNetTotal))));
    if (s.currentContractNetTotal !== null) {
      const deviation = (s.preparedDeviationNetTotal !== "0.00" ? ` · Abweichungen zu vorbereiteten Beträgen ${esc(B.money(s.preparedDeviationNetTotal))}` : "")
        + (s.reductionNetTotal !== "0.00" ? ` · gewährte Nachlässe ${esc(B.money(s.reductionNetTotal))}` : "")
        + (s.settledDifferenceNetTotal && s.settledDifferenceNetTotal !== "0.00" ? ` · erledigte Differenzen ${esc(B.money(s.settledDifferenceNetTotal))}` : "")
        + (s.openDifferenceNetTotal && s.openDifferenceNetTotal !== "0.00" ? ` · davon aus Teilabrechnungen offen ${esc(B.money(s.openDifferenceNetTotal))}` : "")
        + (s.unclassifiedDifferenceNetTotal && s.unclassifiedDifferenceNetTotal !== "0.00" ? ` · ungeklärte Differenzen ${esc(B.money(s.unclassifiedDifferenceNetTotal))}` : "")
        + (s.waivedNetTotal !== "0.00" ? ` · nicht berechnet ${esc(B.money(s.waivedNetTotal))}` : "");
      const remaining = s.remainingContractNetTotal === null ? '<span class="muted">Abrechnungsstand ungeprüft</span>' : esc(B.money(s.remainingContractNetTotal));
      const note = s.contractOverrunNetTotal && s.contractOverrunNetTotal !== "0.00"
        ? `${esc(B.money(s.contractOverrunNetTotal))} über dem Auftragswert berechnet` : `Auftragswert abzüglich berechneter Beträge, Nachlässe und Ausbuchungen${deviation}`;
      tiles.push(tile("Restlicher Auftragswert netto", remaining, note, true));
    } else if (hasReports) {
      tiles.push(tile("Noch abrechenbar", esc(B.money(reports.availableAmount)),
        `Rapportleistungen: abgerechnet ${esc(B.money(reports.billedAmount))} · vorbereitet ${esc(B.money(reports.reservedAmount))}${reports.waivedAmount && reports.waivedAmount !== "0.00" ? ` · nicht berechnet ${esc(B.money(reports.waivedAmount))}` : ""}`, true));
    }
    return tiles;
  }

  const order = () => ({ id: orderId, number: orderNumber, title: orderTitle });
  const load = async () => { data = await api(`/api/billings/order/${encodeURIComponent(orderId)}`); render(); };
  const fail = (exception) => {
    let box = panel.querySelector("[data-billing-message]");
    if (!box) { box = document.createElement("div"); box.dataset.billingMessage = ""; box.className = "notice"; panel.prepend(box); }
    notify(box, exception.message);
  };

  function recipientDialog() {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    const current = data.recipient;
    form.innerHTML = `<p class="muted">Leer lassen, um den Auftragskunden zu verwenden. Objektkontakte werden nie automatisch übernommen.</p>
      ${B.field("Abweichender Rechnungsempfänger", `<select name="recipientCustomerId">${current ? `<option value="${esc(current.customerId)}" selected>${esc(current.number ? `${current.number} · ${current.name}` : current.name)}</option>` : ""}</select>`)}
      ${B.field("Anschrift", `<select name="recipientAddressKey"><option value="${esc(current?.addressKey ?? "")}" selected>Standardanschrift</option></select>`)}
      <p class="field-error" data-dialog-error hidden></p>`;
    CalightPartnerPicker.attach(form.elements.recipientCustomerId, { purpose: "billings" });
    CalightPartnerPicker.details(form.elements.recipientCustomerId, { purpose: "billings", address: form.elements.recipientAddressKey });
    Calight.createDialog({
      title: "Rechnungsempfänger",
      form,
      submitLabel: "Speichern",
      discardMessage: "Die Änderung verwerfen?",
      initialFocus: ".partner-picker input",
      submit: async () => {
        data = await api(`/api/billings/order/${encodeURIComponent(orderId)}/recipient`, { method: "PUT",
          body: { recipientCustomerId: form.elements.recipientCustomerId.value, recipientAddressKey: form.elements.recipientAddressKey.value } });
        render();
      },
    });
  }

  panel.addEventListener("change", (event) => {
    if (event.target.matches("[data-show-billed]")) {
      showBilled = event.target.checked;
      render();
      return;
    }
    const button = panel.querySelector("[data-bill-selection]");
    const table = event.target.closest("[data-report-table]");
    if (table && event.target.matches("[data-report-all]")) table.querySelectorAll("[data-report]").forEach((box) => (box.checked = event.target.checked));
    if (button && table) {
      const count = B.selectedReports(panel.querySelector("[data-report-table]")).length;
      button.disabled = count === 0;
      button.textContent = count > 1 ? `Auswahl abrechnen (${count})` : "Auswahl abrechnen";
    }
  });

  panel.addEventListener("click", async (event) => {
    const button = event.target.closest("button");
    if (!button) return;
    button.closest("details.context-menu")?.removeAttribute("open");
    try {
      if (button.matches("[data-bill-selection]")) {
        const reportIds = B.selectedReports(panel.querySelector("[data-report-table]"));
        if (reportIds.length) await B.billReports({ orderId, reportIds, openDrafts: data.workReportBilling.openDrafts, onDone: (billing) => location.assign(B.href(billing)) });
      }
      if (button.matches("[data-allocate-report]")) {
        await B.allocationDialog({ orderId, reportId: button.dataset.allocateReport, onDone: () => { Calight.toast("Leistungen zugeordnet."); load().catch(fail); } });
      }
      if (button.matches("[data-new]") && globalThis.CalightServices) CalightServices.open({ orderId });
      else if (button.matches("[data-new]")) B.newDraftDialog({ order: order(), context: data, kinds: data.kinds, onDone: (billing) => location.assign(B.href(billing)) });
      if (button.matches("[data-write-off]")) CalightBillingCorrections.writeOffDialog(data, { onDone: () => { Calight.toast("Ausbuchung erfasst."); load().catch(fail); } });
      if (button.matches("[data-record]")) B.recordDialog({ order: order(), context: data, kinds: data.recordKinds || data.kinds, onDone: () => { Calight.toast("Rechnung erfasst."); load().catch(fail); } });
      if (button.matches("[data-recipient]")) recipientDialog();
      if (button.matches("[data-review]")) {
        if (!await CalightModal.confirm({ title: "Abrechnungsstand prüfen", content: "Bestätigen, dass alle bisherigen Rechnungen zu diesem Auftrag erfasst sind? Danach werden Restwerte berechnet.", confirmLabel: "Als geprüft markieren" })) return;
        data = await api(`/api/billings/order/${encodeURIComponent(orderId)}/review`, { method: "POST", body: {} });
        render();
      }
    } catch (exception) {
      fail(exception);
    }
  });
  load().catch(fail);
})();
