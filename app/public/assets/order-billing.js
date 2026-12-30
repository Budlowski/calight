// Auftragsreiter „Abrechnung“ (Phase 5.2, neu gegliedert in 5.5.2.2) – zentrale Arbeitsoberfläche:
//   1. Kennzahlen (aus Aufmaßen, aus Rapporten, vorbereitet, abgerechnet, jetzt abrechenbar) mit
//      aufklappbaren Berechnungsdetails,
//   2. Abrechenbare Leistungen – gemeinsame Auswahl von Aufmaßen und Rapporten (CalightServices.mount),
//   3. Abrechnungen und Rechnungen mit Sonderfunktionen unter „Weitere Aktionen“,
//   4. Rechnungsempfänger.
// Alle Werte stammen aus denselben Serverberechnungen wie Auftragsübersicht und Leistungsauswahl
// (BillingCalculator, PositionBillingState, WorkReportBillingState). Unbekannte Werte werden nie als 0 € gezeigt.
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
  let services = null;
  let servicesError = "";

  const money = (value) => esc(B.money(value));
  const cents = (value) => Math.round(Number(value || 0) * 100);
  const nonZero = (value) => value !== null && value !== undefined && Number(value) !== 0;

  function render() {
    const s = data.summary;
    const p = data.permissions;
    const message = [];
    if (data.review.pending) {
      message.push(`<div class="notice notice-warning billing-review"><p><strong>Abrechnungsstand ungeprüft.</strong> Dieser Auftrag stammt aus der Zeit vor der Abrechnungsverwaltung. Bereits erstellte Rechnungen hier nacherfassen und anschließend den Stand als geprüft markieren. Bis dahin werden keine Restwerte berechnet.</p>${p.review ? '<button class="button button-light button-small" type="button" data-review data-icon="check">Abrechnungsstand als geprüft markieren</button>' : ""}</div>`);
    }
    if (!data.moduleEnabled) message.push('<p class="notice">Das Modul „Abrechnung“ ist deaktiviert. Erfasste Rechnungen bleiben lesbar; vorbereitete Abrechnungen können noch erfasst oder verworfen werden.</p>');
    if (data.closed) message.push(`<p class="notice">Der Auftrag ist kaufmännisch abgeschlossen (${esc(format.date(data.closedAt))}). Neue Abrechnungen sind nicht möglich; Rechnungen bis zum Abschlussdatum können nacherfasst werden.</p>`);

    panel.innerHTML = `
      ${message.join("")}
      <section class="billing-kpi-box" aria-label="Abrechnungskennzahlen">${kpis(s)}${details(s)}</section>
      <section class="card billing-services" aria-labelledby="billing-services-title">
        <div class="section-heading"><h2 id="billing-services-title"><span class="section-icon" data-icon="clipboard-check" aria-hidden="true"></span>Abrechenbare Leistungen</h2><div class="section-actions" data-services-menu></div></div>
        <div data-services-host>${servicesError ? `<p class="notice notice-warning">${esc(servicesError)}</p>` : ""}</div>
      </section>
      <section class="card">
        <div class="section-heading">
          <h2><span class="section-icon" data-icon="badge-euro" aria-hidden="true"></span>Abrechnungen und Rechnungen (${data.billings.length})</h2>
          <div class="section-actions">
            ${p.record ? '<button class="button button-light button-small" type="button" data-record data-icon="file-up">Bestehende Rechnung erfassen</button>' : ""}
            ${moreActions()}
          </div>
        </div>
        ${data.billings.length ? `<div class="offer-detail-list billing-list">${data.billings.map(billingRow).join("")}</div>` : '<p class="empty-state">Noch keine Abrechnungen oder erfassten Rechnungen.</p>'}
      </section>
      <section class="card">
        <div class="section-heading"><h2><span class="section-icon" data-icon="user" aria-hidden="true"></span>Rechnungsempfänger</h2>
          ${p.recipient ? '<div class="section-actions"><button class="button button-light button-small" type="button" data-recipient data-icon="square-pen">Ändern</button></div>' : ""}</div>
        <div class="billing-recipient-view">${B.recipientHtml(data.effectiveRecipient)}<small class="muted">${data.recipient ? "Abweichend vom Auftragskunden" : "Auftragskunde"} · gilt für neue Abrechnungen</small>${data.recipient && !data.recipient.active ? '<small class="billing-hint">Empfänger nicht mehr aktiv</small>' : ""}</div>
      </section>
      ${data.review.reviewedAt ? `<p class="muted">Abrechnungsstand geprüft am ${esc(format.dateTime(data.review.reviewedAt))}${data.review.reviewedByName ? ` von ${esc(data.review.reviewedByName)}` : ""}.</p>` : ""}`;
    if (services && globalThis.CalightServices) {
      // Vorauswahl aus einem Einstieg (Aufmaß, Rapport, LV-Position): einmalig übernehmen, dann aus der Adresse entfernen.
      const preset = new URLSearchParams(location.search).get("bill") || "";
      const [presetKind, presetId] = [preset.slice(0, 2), preset.slice(2)];
      if (preset) history.replaceState(null, "", `${location.pathname}${location.hash}`);
      CalightServices.mount(panel.querySelector("[data-services-host]"), { orderId, data: services, inline: true,
        measurement: presetKind === "m:" ? presetId : "", report: presetKind === "r:" ? presetId : "", position: presetKind === "p:" ? presetId : "", menuHost: panel.querySelector("[data-services-menu]"), onConflict: () => load().catch(fail) });
      if (preset) requestAnimationFrame(() => panel.querySelector(".billing-services")?.scrollIntoView({ block: "start", behavior: "smooth" }));
    }
  }

  // --- 1. Kennzahlen -----------------------------------------------------------------------------------
  /** Herleitung der bewerteten Rapportleistung (Serverwerte, nur Anzeige): abrechenbar, nicht abrechenbar, ausgebucht. */
  function reportValueHint(t) {
    const parts = [`davon abrechenbar ${B.money(t.billableAmount)}`];
    const notBillable = cents(t.evaluatedAmount) - cents(t.billableAmount);
    if (notBillable > 0) parts.push(`nicht abrechenbar ${B.money((notBillable / 100).toFixed(2))}`);
    if (nonZero(t.waivedAmount)) parts.push(`ausgebucht ${B.money(t.waivedAmount)}`);
    return parts.join(" · ");
  }

  /** Kompakte Kennzahlenleiste wie in der Auftragsübersicht; irrelevante Kennzahlen entfallen. */
  function kpis(s) {
    const isOffer = services?.order?.type === "offer" || !!data.positionBilling;
    const reportSource = services?.workReports?.reports?.length ? services.workReports : data.workReportBilling;
    const reports = reportSource?.reports?.length ? reportSource.totals : null;
    const fromMeasurements = isOffer ? services?.totals?.availableValue ?? data.positionBilling?.availableValue ?? null : null;
    const fromReports = reports ? reports.availableAmount : null;
    const tiles = [];
    // RC-010: Leistungsstand statt doppelter Restwerte – bewertete Rapportleistung mit Herleitung, der noch abrechenbare
    // Rest steht nur in der letzten Kennzahl (Aufteilung nach Herkunft nur, wenn beide Quellen vorkommen).
    if (fromMeasurements !== null && fromReports !== null) tiles.push(["Aus Aufmaßen", money(fromMeasurements), "noch abrechenbar, netto"]);
    if (reports) tiles.push(["Bewertete Rapporte", money(reports.evaluatedAmount), reportValueHint(reports)]);
    tiles.push(["Vorbereitet", money(s.preparedNetTotal), format.count(s.counts.prepared, "Abrechnung", "Abrechnungen")]);
    // Phase 5.6: Abschläge sind Erlös ohne Leistungsbezug – noch nicht verrechnete Abschläge im Hinweis, kein eigener Wert.
    tiles.push(["Abgerechnet", money(s.invoicedNetTotal), `${format.count(s.counts.invoices ?? s.counts.booked, "Rechnung", "Rechnungen")}${s.invoicedComplete ? "" : " · bekannte Teilsumme"}${nonZero(s.openProgressNetTotal) ? ` · davon Abschläge offen ${B.money(s.openProgressNetTotal)}` : ""}`]);
    if (services) {
      const total = (cents(fromMeasurements) + cents(fromReports)) / 100;
      tiles.push(["Noch abrechenbar", money(total.toFixed(2)), fromMeasurements !== null && fromReports !== null ? `netto · davon Rapporte ${B.money(fromReports)}` : "netto"]);
    }
    return `<div class="order-ledger kpis-${tiles.length} billing-kpis">${tiles.map(([label, value, hint], index) => `
      <div class="order-kpi${index === tiles.length - 1 && services ? " is-total" : ""}"><span class="order-kpi-label">${esc(label)}</span><strong class="order-kpi-value">${value}</strong><span class="order-kpi-hint">${esc(hint)}</span></div>`).join("")}</div>`;
  }

  /** Erwarteter Erlös aus Rapporten (Server, unabhängig von Entwurf/Vorbereitung/Rechnung). */
  const reportForecast = () => (data.workReportBilling?.reports?.length ? data.workReportBilling.totals.forecastAmount ?? "0.00" : "0.00");
  /** Auftragsprognose = Vertrags-/Mengenprognose + zusätzliche Rapportleistungen (gleiche Rechnung wie Auftragsübersicht). */
  // Phase 5.5.3: zentrale Erlösprognose des Servers (abzüglich endgültiger Nachlässe aus Korrekturen).
  const forecast = (t) => data.forecast?.total ?? ((cents(t.forecastValue) + cents(reportForecast())) / 100).toFixed(2);
  const forecastNote = (t) => ["Vertrag", nonZero(t.recognizedOverrunValue ?? t.overrunValue) ? "Mehrmengen" : "", nonZero(reportForecast()) ? "Rapporte" : ""].filter(Boolean).join(" + ")
    + (nonZero(data.forecast?.deductionValue) ? ` − Nachlässe ${money(data.forecast.deductionValue)}` : "");

  /**
   * Herleitung der Erlösprognose (Phase 5.5.4) aus den Serverwerten: jede Zeile ist ein Summand, die Summe ergibt
   * exakt den angezeigten Gesamterlös (Server: Leistungsprognose + Rapporte − endgültige Abzüge + zusätzlicher Erlös).
   * Nur Bestandteile ungleich 0; abgeleitete Zeilen (Ursprungswert, weitere Leistungen, Differenzen) schließen die
   * Rechnung, sodass nichts doppelt gezählt wird.
   */
  function forecastBreakdown(t, s) {
    const f = data.forecast;
    if (!f) return "";
    const rows = [];
    const add = (label, value, note = "") => { if (value !== 0) rows.push([label, value, note]); };
    const contract = cents(t.contractValue);
    const addenda = cents(s.acceptedAddendaNetTotal);
    const omitted = cents(t.omittedValue);
    const recognized = cents(t.recognizedContractPriceValue ?? t.recognizedOverrunValue);
    const deviating = cents(t.recognizedDeviatingValue);
    const reduction = cents(s.reductionNetTotal);
    const waived = cents(f.waivedValue);
    add("Ursprünglicher Vertragswert", contract - addenda);
    add("Angenommene Nachträge", addenda);
    add("Entfallene Leistungen", -omitted);
    add("Anerkannte Mehrmengen", recognized, "zum Vertragspreis");
    add("Abweichende Preisvereinbarungen", deviating, "anerkannte Mehrmengen zu vereinbartem Preis");
    add("Weitere ausgeführte Leistungen", cents(f.performanceValue) - (contract - omitted + recognized + deviating), "Bedarfs- und bestätigte Alternativpositionen");
    add("Zusätzliche Rapportleistungen", cents(f.reportValue));
    add("Preisnachlässe und Kulanz", -reduction);
    add("Endgültige Rechnungsdifferenzen", -(cents(f.deductionValue) - reduction - waived), "Rundung bzw. sonstige erledigte Differenzen");
    add("Endgültige Ausbuchungen", -waived);
    add("Zusätzlicher Erlös", cents(f.additionalValue), "bestätigter Mehrbetrag erfasster Rechnungen");
    const amount = (value, index) => `${index === 0 ? "" : value < 0 ? "− " : "+ "}${money((Math.abs(value) / 100).toFixed(2))}`;
    return `<table class="billing-forecast"><caption>Herleitung der Erlösprognose</caption><tbody>${rows.map(([label, value, note], index) => `<tr><th scope="row">${esc(label)}${note ? `<small>${esc(note)}</small>` : ""}</th>
        <td class="m-num">${amount(value, index)}</td></tr>`).join("")}</tbody>
      <tfoot><tr><th scope="row">Prognostizierter Gesamterlös</th><td class="m-num">${money(f.total)}</td></tr></tfoot></table>`;
  }

  /** Kaufmännische Aufschlüsselung (Vertragswert, Mehrmengen, Restwert, offene Punkte) – bei Bedarf aufklappbar. */
  function details(s) {
    const pb = data.positionBilling;
    const fact = (label, value, note = "", cls = "") => `<div class="billing-fact${cls ? ` ${cls}` : ""}"><dt>${esc(label)}</dt><dd>${value}</dd>${note ? `<small>${note}</small>` : ""}</div>`;
    let body;
    if (pb) {
      const t = pb.progress || {};
      const remaining = s.remainingContractNetTotal === null ? '<span class="muted">ungeprüft</span>' : money(s.remainingContractNetTotal);
      const open = [
        nonZero(t.unclarifiedOverrunValue) ? `<li>${money(t.unclarifiedOverrunValue)} Mehrmengen ungeklärt · <button class="text-link" type="button" data-order-tab-link="services:lv">Mengen klären</button></li>` : "",
        nonZero(pb.overbilledValue) ? `<li class="is-warning">Überabrechnung ${money(pb.overbilledValue)} (${esc(format.count(pb.overbilledCount, "Position", "Positionen"))})</li>` : "",
        nonZero(s.openProgressNetTotal) ? `<li>Abschläge ${money(s.progressNetTotal)}, davon noch nicht verrechnet ${money(s.openProgressNetTotal)} – Verrechnung mit der Schlussrechnung</li>` : "",
        nonZero(s.unassignedNetTotal) ? `<li>${money(s.unassignedNetTotal)} erfasste Rechnungsbeträge ohne Leistungszuordnung</li>` : "",
        nonZero(pb.byContractAvailableValue) ? `<li>${money(pb.byContractAvailableValue)} Vertragsleistungen ohne Aufmaß (über „Weitere Aktionen → Nach Vertrag abrechnen“)</li>` : "",
      ].filter(Boolean);
      body = `<dl class="billing-facts">
          ${fact("Vertragswert", money(t.contractValue ?? s.currentContractNetTotal), nonZero(s.acceptedAddendaNetTotal) ? `inkl. Nachträge ${money(s.acceptedAddendaNetTotal)}` : "")}
          ${nonZero(t.adjustmentValue) ? fact("Bereinigung", money(t.adjustmentValue), "entfallene bzw. geänderte Mengen") : ""}
          ${nonZero(t.forecastValue) && !data.forecast ? fact("Prognostizierter Auftragswert", money(forecast(t)), forecastNote(t)) : ""}
          ${nonZero(reportForecast()) && !data.forecast ? fact("Zusätzliche Rapportleistungen", money(reportForecast()), "abrechenbar bewertet, unabhängig vom Abrechnungsstand") : ""}
          ${fact("Aufgemessen", money(t.measuredValue ?? "0"))}
          ${nonZero(t.recognizedOverrunValue) ? fact("Anerkannte Mehrmengen", money(t.recognizedOverrunValue), "im Aufgemessenen enthalten") : ""}
          ${nonZero(t.unclarifiedOverrunValue) ? fact("Ungeklärte Mehrmengen", money(t.unclarifiedOverrunValue), "", "is-warning") : ""}
          ${s.counts.corrections ? fact("Korrekturen bzw. Stornos", money(s.correctionsNetTotal), [esc(format.count(s.counts.corrections, "Beleg", "Belege")),
            nonZero(s.reductionNetTotal) ? `davon endgültige Nachlässe ${money(s.reductionNetTotal)}` : "", nonZero(s.releasedNetTotal) ? `wieder abrechenbar ${money(s.releasedNetTotal)}` : ""].filter(Boolean).join(" · ")) : ""}
          ${fact("Restvertragswert", `<span title="Vertragswert abzüglich bereits abgerechneter Vertragsleistung. Zusätzliche Rapporte und anerkannte Mehrmengen können den abrechenbaren Betrag darüber hinaus erhöhen.">${remaining}</span>`, nonZero(s.contractOverrunNetTotal) ? `${money(s.contractOverrunNetTotal)} über dem Vertragswert berechnet` : "kein abrechenbarer Betrag")}
        </dl>${forecastBreakdown(t, s)}${open.length ? `<ul class="billing-open-points">${open.join("")}</ul>` : ""}`;
    } else {
      // Phase 5.8.1.1: Regieauftrag – vorläufige Erlösprognose aus bewerteten Rapporten (zentrale Serverberechnung).
      const regieForecast = data.forecast?.basis === "reports"
        ? fact("Erlösprognose (vorläufig)", money(data.forecast.total), "bisher bewertete, abrechenbare Rapportleistungen abzüglich Nachlässen und Ausbuchungen – keine Hochrechnung") : "";
      body = `<dl class="billing-facts">${regieForecast}${metrics(s).join("")}</dl>`;
    }
    return `<details class="billing-kpi-details"><summary><span>Berechnungsdetails</span><span class="billing-kpi-details-hint">Vertragswert, Prognose, Restvertragswert</span></summary>${body}</details>`;
  }

  /** Regie- und Altaufträge: bewertete Leistungen, Berechnetes, Vorbereitetes und ggf. Restwert. */
  function metrics(s) {
    const fact = (label, value, note = "") => `<div class="billing-fact"><dt>${esc(label)}</dt><dd>${value}</dd>${note ? `<small>${note}</small>` : ""}</div>`;
    const reports = data.workReportBilling?.totals;
    const facts = [];
    if (s.currentContractNetTotal !== null) facts.push(fact("Auftragswert", money(s.currentContractNetTotal), `Auftrag ${money(s.originalNetTotal)} + Nachträge ${money(s.acceptedAddendaNetTotal)}`));
    if (reports && data.workReportBilling.reports.length) {
      facts.push(fact("Bewertete Leistungen", money(reports.evaluatedAmount), `abrechenbar ${money(reports.billableAmount)}${reports.pendingCount ? ` · ${esc(format.count(reports.pendingCount, "Rapport", "Rapporte"))} noch nicht bewertet` : ""}`));
      if (nonZero(reports.waivedAmount)) facts.push(fact("Nicht berechnet", money(reports.waivedAmount)));
    }
    if (nonZero(s.progressNetTotal)) facts.push(fact("Davon Abschläge", money(s.progressNetTotal), `noch nicht verrechnet ${money(s.openProgressNetTotal)}`));
    if (nonZero(s.unassignedNetTotal)) facts.push(fact("Ohne Leistungszuordnung", money(s.unassignedNetTotal)));
    if (s.counts.corrections) facts.push(fact("Korrekturen bzw. Stornos", money(s.correctionsNetTotal), esc(format.count(s.counts.corrections, "Beleg", "Belege"))));
    if (s.currentContractNetTotal !== null) {
      facts.push(fact("Restlicher Auftragswert", s.remainingContractNetTotal === null ? '<span class="muted">ungeprüft</span>' : money(s.remainingContractNetTotal),
        nonZero(s.contractOverrunNetTotal) ? `${money(s.contractOverrunNetTotal)} über dem Auftragswert berechnet` : "kein abrechenbarer Betrag"));
    }
    return facts;
  }

  // --- 3. Abrechnungen und Rechnungen ------------------------------------------------------------------
  function moreActions() {
    const p = data.permissions;
    const kinds = data.kinds ?? {};
    const isOffer = services?.order?.type === "offer";
    const contract = isOffer && (services?.pots ?? []).some((pot) => pot.byContract);
    const invoices = data.billings.some((billing) => billing.status === "booked" && billing.kind !== "write_off");
    const reportsOpen = (data.workReportBilling?.reports ?? []).some((report) => report.status === "processed" && report.items?.some((item) => item.availableQuantity !== "0.000"));
    const entries = [
      p.create ? '<button type="button" data-manual data-icon="square-pen">Freie Abrechnung</button>' : "",
      p.create && "progress" in kinds ? '<button type="button" data-progress data-icon="badge-euro">Abschlagsrechnung</button>' : "",
      // Phase 5.6: Schlussrechnung mit allen noch verfügbaren Leistungen und Abschlagsverrechnung (vorhandener Entwurf wird geöffnet).
      // Phase 5.6.1: Neben einer wirksamen Schlussrechnung keine zweite; später hinzugekommene Leistungen als Rechnung abrechnen.
      p.create && "final" in kinds && !data.effectiveFinal ? `<button type="button" data-final data-icon="file-text">${data.billings.some((billing) => billing.kind === "final" && billing.status === "draft") ? "Schlussrechnungsentwurf öffnen" : "Schlussrechnung"}</button>` : "",
      p.create && contract ? '<button type="button" data-contract data-icon="file-text">Nach Vertrag abrechnen</button>' : "",
      p.record && invoices && reportsOpen ? '<button type="button" data-allocate data-icon="link">Rapportleistungen einer Rechnung zuordnen</button>' : "",
    ].filter(Boolean);
    // Trennlinie vor „Nicht berechnen“ (kein Abrechnungsbeleg, sondern bewusster Verzicht).
    if (p.writeOff) entries.push(...(entries.length ? ["<hr>"] : []), '<button type="button" data-write-off data-icon="x">Nicht berechnen</button>');
    return entries.length ? `<details class="context-menu"><summary class="button button-light button-small" data-icon="menu">Weitere Aktionen</summary><div class="context-menu-panel">${entries.join("")}</div></details>` : "";
  }

  /** Belege; Entwürfe unterscheidbar über Änderungszeitpunkt, Positionsanzahl und enthaltene Nachweise. */
  function billingRow(billing) {
    const draft = billing.status === "draft" ? (services?.drafts ?? []).find((entry) => entry.id === billing.id) : null;
    const proofs = draft ? draftProofs(draft) : "";
    const date = billing.externalDate || (billing.status === "draft" ? billing.updatedAt : billing.preparedAt) || billing.updatedAt;
    const dateLabel = billing.externalDate ? "Rechnungsdatum" : billing.status === "draft" ? "Zuletzt geändert" : billing.preparedAt ? "Vorbereitet am" : "Zuletzt geändert";
    return `<div class="offer-detail-row order-list-row billing-row${billing.status === "discarded" ? " billing-discarded" : ""}">
      <a class="offer-detail-main" href="${B.href(billing)}"><strong>${esc(billing.title)}</strong><small>${esc([B.numberLabel(billing), billing.kindLabel, billing.externalNumber ? `Rechnung ${billing.externalNumber}` : "",
        draft ? format.count(draft.lineCount, "Position", "Positionen") : "", proofs].filter(Boolean).join(" · "))}</small></a>
      <span class="purchase-status-stack">${B.statusBadge(billing)}${B.flags(billing)}</span>
      <strong class="order-list-amount">${B.amountHtml(billing)}</strong>
      <time title="${esc(dateLabel)}" datetime="${esc(date || "")}">${esc(billing.status === "draft" ? format.dateTime(date) : format.date(date))}</time>
      <a class="table-action" data-icon="eye" href="${B.href(billing)}">Öffnen</a>
    </div>`;
  }
  const draftProofs = (draft) => {
    const measurements = (services?.measurements ?? []).filter((entry) => (draft.measurementIds ?? []).includes(entry.id)).map((entry) => entry.number);
    const reports = (services?.workReports?.reports ?? []).filter((report) => (report.items ?? []).some((item) => item.id in (draft.reportItems ?? {}))).map((report) => report.number);
    return [...measurements, ...reports].join(", ");
  };

  // --- Laden und Aktionen ------------------------------------------------------------------------------
  const order = () => ({ id: orderId, number: orderNumber, title: orderTitle });
  async function load() {
    const [billingData, servicesData] = await Promise.all([
      api(`/api/billings/order/${encodeURIComponent(orderId)}`),
      globalThis.CalightServices ? CalightServices.load({ orderId }).catch((exception) => { servicesError = exception.message; return null; }) : null,
    ]);
    data = billingData;
    services = servicesData;
    if (services) servicesError = "";
    render();
  }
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
      size: "md",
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
    if (!button || button.closest("[data-services-host]")) return;
    button.closest("details.context-menu")?.removeAttribute("open");
    try {
      if (button.matches("[data-manual]")) CalightServices.manualDraft(order());
      if (button.matches("[data-progress]")) CalightServices.manualDraft(order(), "progress");
      if (button.matches("[data-final]")) {
        button.disabled = true;
        const draft = await api("/api/billings", { method: "POST", body: { orderId, kind: "final" } });
        window.location.assign(`/billings/${encodeURIComponent(draft.id)}`);
      }
      if (button.matches("[data-contract]")) CalightServices.open({ orderId, mode: "contract" });
      if (button.matches("[data-allocate]")) await B.allocationDialog({ orderId, onDone: () => { Calight.toast("Leistungen zugeordnet."); load().catch(fail); } });
      if (button.matches("[data-write-off]")) CalightBillingCorrections.writeOffDialog(data, { onDone: () => { Calight.toast("Ausbuchung erfasst."); load().catch(fail); } });
      if (button.matches("[data-record]")) B.recordDialog({ order: order(), context: data, kinds: data.recordKinds || data.kinds, onDone: () => { Calight.toast("Rechnung erfasst."); load().catch(fail); } });
      if (button.matches("[data-recipient]")) recipientDialog();
      if (button.matches("[data-review]")) {
        if (!await CalightModal.confirm({ title: "Abrechnungsstand prüfen", size: "sm", content: "Bestätigen, dass alle bisherigen Rechnungen zu diesem Auftrag erfasst sind? Danach werden Restwerte berechnet.", confirmLabel: "Als geprüft markieren" })) return;
        await api(`/api/billings/order/${encodeURIComponent(orderId)}/review`, { method: "POST", body: {} });
        await load();
      }
    } catch (exception) {
      fail(exception);
    }
  });
  load().catch(fail);
})();
