// Auftragsreiter „Abrechnung“ (Phase 5.2): Kennzahlen aus BillingCalculator, Belege, Prüfstand
// des Altbestands [E11], abweichender Rechnungsempfänger. Unbekannte Werte werden nie als 0 €
// angezeigt; offene Leistungen werden in 5.2 nicht berechnet.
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

  const value = (amount, unknown) => (amount === null || amount === undefined ? `<span class="muted">${esc(unknown)}</span>` : esc(B.money(amount)));

  function render() {
    const s = data.summary;
    const p = data.permissions;
    const remainingUnknown = s.remainingReason === "no_contract" ? "Keine vereinbarte Summe" : "Abrechnungsstand ungeprüft";
    const message = [];
    if (data.review.pending) {
      message.push(`<div class="notice notice-warning billing-review"><p><strong>Abrechnungsstand ungeprüft.</strong> Dieser Auftrag stammt aus der Zeit vor der Abrechnungsverwaltung. Bereits erstellte Rechnungen können hier nacherfasst werden; anschließend den Stand als geprüft markieren. Bis dahin werden keine Restwerte berechnet.</p>${p.review ? '<button class="button button-light button-small" type="button" data-review data-icon="check">Abrechnungsstand als geprüft markieren</button>' : ""}</div>`);
    }
    if (!data.moduleEnabled) message.push('<p class="notice">Das Modul „Abrechnung“ ist deaktiviert. Erfasste Rechnungen bleiben lesbar.</p>');
    if (data.closed) message.push(`<p class="notice">Der Auftrag ist kaufmännisch abgeschlossen (${esc(format.date(data.closedAt))}). Neue Abrechnungen sind nicht möglich; Rechnungen bis zum Abschlussdatum können nacherfasst werden.</p>`);
    if (s.counts.prepared > 0) message.push(`<p class="notice notice-warning">${esc(format.count(s.counts.prepared, "vorbereitete Abrechnung wartet", "vorbereitete Abrechnungen warten"))} auf die erfasste Rechnung. Vorher ist kein kaufmännischer Abschluss möglich.</p>`);

    panel.innerHTML = `
      ${message.join("")}
      <section class="order-value-summary billing-summary" aria-label="Abrechnungsstand">
        <div><span>Aktueller Auftragswert netto</span><strong>${value(s.currentContractNetTotal, "Keine vereinbarte Summe")}</strong>${s.currentContractNetTotal !== null ? `<small class="muted">Auftrag ${esc(B.money(s.originalNetTotal))} + Nachträge ${esc(B.money(s.acceptedAddendaNetTotal))}</small>` : data.orderType === "regie" ? '<small class="muted">Regieauftrag – abgerechnet wird nach Leistung</small>' : ""}</div>
        <div><span>Berechnet netto</span><strong>${esc(B.money(s.invoicedNetTotal))}</strong><small class="muted">${esc(format.count(s.counts.booked, "erfasste Rechnung", "erfasste Rechnungen"))}${s.invoicedComplete ? "" : " · bekannte Teilsumme"}</small></div>
        <div><span>davon Abschläge</span><strong>${esc(B.money(s.progressNetTotal))}</strong>${s.unassignedNetTotal !== "0.00" ? `<small class="muted">${esc(B.money(s.unassignedNetTotal))} ohne Leistungszuordnung</small>` : ""}</div>
        <div><span>Vorbereitet, Rechnung fehlt</span><strong>${esc(B.money(s.preparedNetTotal))}</strong></div>
        <div class="total"><span>Restlicher Auftragswert netto</span><strong>${value(s.remainingContractNetTotal, remainingUnknown)}</strong>${s.contractOverrunNetTotal && s.contractOverrunNetTotal !== "0.00" ? `<small class="muted">${esc(B.money(s.contractOverrunNetTotal))} über dem Auftragswert berechnet</small>` : '<small class="muted">Auftragswert abzüglich berechneter Beträge – keine Aussage über offene Leistungen</small>'}</div>
      </section>
      <section class="card">
        <div class="section-heading">
          <div><h2><span class="section-icon" data-icon="badge-euro" aria-hidden="true"></span>Abrechnungen und Rechnungen</h2><span class="muted">${esc(s.state.label)}</span></div>
          <div class="form-actions">
            ${p.record ? '<button class="button button-light" type="button" data-record data-icon="file-up">Bestehende Rechnung erfassen</button>' : ""}
            ${p.create ? '<button class="button" type="button" data-new data-icon="plus">Abrechnung vorbereiten</button>' : ""}
          </div>
        </div>
        ${data.billings.length ? `<div class="offer-detail-list">${data.billings.map((billing) => `
          <div class="offer-detail-row billing-row${billing.status === "discarded" ? " billing-discarded" : ""}">
            <a class="offer-detail-main" href="${B.href(billing)}"><strong>${esc(billing.title)}</strong><small>${esc(B.numberLabel(billing))} · ${esc(billing.kindLabel)}${billing.externalNumber ? ` · Rechnung ${esc(billing.externalNumber)}` : ""}</small></a>
            <span class="purchase-status-stack">${B.statusBadge(billing)}${B.flags(billing)}</span>
            <strong class="order-change-order-total">${esc(B.money(B.amount(billing)))}</strong>
            <time${billing.date ? ` datetime="${esc(billing.date)}"` : ""}>${esc(format.date(billing.date))}</time>
            <a class="table-action" data-icon="eye" href="${B.href(billing)}">Öffnen</a>
          </div>`).join("")}</div>` : '<p class="empty-state">Noch keine Abrechnungen oder erfassten Rechnungen.</p>'}
      </section>
      <section class="card form-stack">
        <div class="section-heading"><div><h2><span class="section-icon" data-icon="user" aria-hidden="true"></span>Rechnungsempfänger</h2>
          <span class="muted">${data.recipient ? `Abweichend: ${esc(data.recipient.number ? `${data.recipient.number} · ${data.recipient.name}` : data.recipient.name)}${data.recipient.active ? "" : " (nicht mehr aktiv)"}` : "Auftragskunde mit Rechnungsanschrift"}</span></div>
          ${p.recipient ? '<button class="button button-light button-small" type="button" data-recipient data-icon="square-pen">Ändern</button>' : ""}</div>
        <p class="muted">Gilt für neue Abrechnungen. Bereits vorbereitete oder erfasste Belege behalten ihren Empfänger.</p>
      </section>
      ${data.review.reviewedAt ? `<p class="muted">Abrechnungsstand geprüft am ${esc(format.dateTime(data.review.reviewedAt))}${data.review.reviewedByName ? ` von ${esc(data.review.reviewedByName)}` : ""}.</p>` : ""}`;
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
      if (button.matches("[data-new]")) B.newDraftDialog({ order: order(), kinds: data.kinds, onDone: (billing) => location.assign(B.href(billing)) });
      if (button.matches("[data-record]")) B.recordDialog({ order: order(), kinds: data.kinds, description: data.description, closedAt: data.closedAt, onDone: () => { Calight.toast("Rechnung erfasst."); load().catch(fail); } });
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
