// Auftragsreiter „Abrechnung“ (Phase 5.2, überarbeitet in 5.2.1): Kennzahlen aus BillingCalculator
// passend zur Auftragsart, bewertete Rapporte als gesonderte Information, Belege, Prüfstand des
// Altbestands [E11] und Rechnungsempfänger. Unbekannte Werte werden nie als 0 € angezeigt; offene
// oder noch abrechenbare Leistungen werden erst mit der Rapport-/Aufmaßintegration ermittelt.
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
      <section class="order-value-summary billing-summary" aria-label="Abrechnungsstand">${metrics(s).join("")}</section>
      <section class="card">
        <div class="section-heading">
          <div><h2><span class="section-icon" data-icon="badge-euro" aria-hidden="true"></span>Abrechnungen und Rechnungen (${data.billings.length})</h2><span class="muted">${esc(s.state.label)}</span></div>
          <div class="form-actions">
            ${p.record ? '<button class="button button-light" type="button" data-record data-icon="file-up">Bestehende Rechnung erfassen</button>' : ""}
            ${p.create ? '<button class="button" type="button" data-new data-icon="plus">Abrechnung vorbereiten</button>' : ""}
          </div>
        </div>
        ${data.billings.length ? `<div class="offer-detail-list">${data.billings.map((billing) => `
          <div class="offer-detail-row billing-row${billing.status === "discarded" ? " billing-discarded" : ""}">
            <a class="offer-detail-main" href="${B.href(billing)}"><strong>${esc(billing.title)}</strong><small>${esc(B.numberLabel(billing))} · ${esc(billing.kindLabel)}${billing.externalNumber ? ` · Rechnung ${esc(billing.externalNumber)} vom ${esc(format.date(billing.externalDate))}` : billing.status === "draft" ? ` · geändert ${esc(format.date(billing.updatedAt))}` : billing.preparedAt ? ` · vorbereitet ${esc(format.date(billing.preparedAt))}` : ""}</small></a>
            <span class="purchase-status-stack">${B.statusBadge(billing)}${B.flags(billing)}</span>
            <strong class="order-change-order-total">${B.amountHtml(billing)}</strong>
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
   * Kennzahlen nach Auftragsart: mit vereinbarter Summe Vertragswerte und Restwert; ohne Summe
   * (Regie) keine Platzhalter, sondern bewertete Rapporte, Berechnetes und Vorbereitetes.
   */
  function metrics(s) {
    const tile = (label, value, note = "", total = false) => `<div${total ? ' class="total"' : ""}><span>${esc(label)}</span><strong>${value}</strong>${note ? `<small class="muted">${note}</small>` : ""}</div>`;
    const invoicedNote = `${esc(format.count(s.counts.booked, "erfasste Rechnung", "erfasste Rechnungen"))}${s.invoicedComplete ? "" : " · bekannte Teilsumme"}`
      + (s.progressNetTotal !== "0.00" ? ` · davon Abschläge ${esc(B.money(s.progressNetTotal))}` : "")
      + (s.unassignedNetTotal !== "0.00" ? ` · ${esc(B.money(s.unassignedNetTotal))} ohne Leistungszuordnung` : "");
    const tiles = [];
    const reports = data.workReports;
    if (s.currentContractNetTotal !== null) {
      tiles.push(tile("Auftragswert netto", esc(B.money(s.currentContractNetTotal)),
        `Auftrag ${esc(B.money(s.originalNetTotal))} + Nachträge ${esc(B.money(s.acceptedAddendaNetTotal))}`));
    } else if (reports?.evaluatedCount) {
      tiles.push(tile("Bewertete Rapporte", esc(B.money(reports.evaluatedNetTotal)),
        `${esc(format.count(reports.evaluatedCount, "gültiger Rapport", "gültige Rapporte"))}${reports.pendingCount ? ` · ${esc(format.count(reports.pendingCount, "weiterer unbewertet", "weitere unbewertet"))}` : ""} · kein offener Betrag`));
    }
    tiles.push(tile("Bereits berechnet", esc(B.money(s.invoicedNetTotal)), invoicedNote));
    if (s.counts.prepared || s.currentContractNetTotal !== null) tiles.push(tile("Zur Abrechnung vorbereitet", esc(B.money(s.preparedNetTotal))));
    if (s.currentContractNetTotal !== null) {
      const deviation = s.preparedDeviationNetTotal !== "0.00" ? ` · Abweichungen zu vorbereiteten Beträgen ${esc(B.money(s.preparedDeviationNetTotal))}` : "";
      const remaining = s.remainingContractNetTotal === null ? '<span class="muted">Abrechnungsstand ungeprüft</span>' : esc(B.money(s.remainingContractNetTotal));
      const note = s.contractOverrunNetTotal && s.contractOverrunNetTotal !== "0.00"
        ? `${esc(B.money(s.contractOverrunNetTotal))} über dem Auftragswert berechnet` : `Auftragswert abzüglich berechneter Beträge${deviation}`;
      tiles.push(tile("Restlicher Auftragswert netto", remaining, note, true));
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

  panel.addEventListener("click", async (event) => {
    const button = event.target.closest("button");
    if (!button) return;
    try {
      if (button.matches("[data-new]")) B.newDraftDialog({ order: order(), context: data, kinds: data.kinds, onDone: (billing) => location.assign(B.href(billing)) });
      if (button.matches("[data-record]")) B.recordDialog({ order: order(), context: data, kinds: data.kinds, onDone: () => { Calight.toast("Rechnung erfasst."); load().catch(fail); } });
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
