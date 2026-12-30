// Abrechnungen (Phase 5.2, überarbeitet in 5.2.1): gemeinsame Darstellung und Dialoge für
// Übersicht, Abrechnungsseite und den Auftragsreiter „Abrechnung“. Standard ist die externe Rechnung
// (beliebige Buchhaltungssoftware, manuell erstellte Rechnungen); optional erstellt Calight eigene
// Rechnungen als PDF (Phase 5.7.3, Modul „Eigene Rechnungen erstellen“). Kennzahlen stammen
// ausschließlich vom Server (BillingCalculator).
(() => {
  "use strict";

  const { esc, api, format } = Calight;
  const href = (billing) => `/billings/${encodeURIComponent(billing.id)}`;
  const money = (value) => (value === null || value === undefined || value === "" ? "–" : format.money(value));
  const amountInput = (value) => String(value ?? "").trim().replace(/\s/g, "").replace(/\.(?=\d{3}(\D|$))/g, "").replace(",", ".");
  const today = () => {
    const now = new Date();
    return new Date(now - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  };
  const csrf = () => document.querySelector("[data-csrf]")?.dataset.csrf ?? "";

  const statusBadge = (billing) => `<span class="status-badge status-billing-${esc(billing.status)}">${esc(billing.statusLabel)}</span>`;
  /** Hinweise zu einem Beleg (Differenz, ohne PDF, ohne Leistungszuordnung, nach Abschluss erfasst). */
  const flags = (billing) => [
    billing.hasDifference ? '<span class="status-badge status-billing-flag" title="Rechnungsbetrag weicht vom vorbereiteten Betrag ab">Differenz</span>' : "",
    // Leistungszuordnung (Phase 5.3.1): ohne bzw. teilweise; vollständig zugeordnete Belege erhalten keine Warnung.
    billing.assignment?.key === "none" ? `<span class="status-badge status-billing-flag" title="Rechnungsbetrag ohne Leistungszuordnung: ${esc(money(billing.assignment.unassignedNetTotal))}">Ohne Leistungszuordnung</span>` : "",
    billing.assignment?.key === "partial" ? `<span class="status-badge status-billing-flag" title="Zugeordnet ${esc(money(billing.assignment.assignedNetTotal))}, noch nicht zugeordnet ${esc(money(billing.assignment.unassignedNetTotal))}">Teilweise zugeordnet · ${esc(money(billing.assignment.unassignedNetTotal))} offen</span>` : "",
    billing.unclassifiedDifference ? '<span class="status-badge status-billing-flag" title="Unterschreitung des vorbereiteten Betrags ohne fachliche Einordnung">Differenz ungeklärt</span>' : "",
    billing.status === "booked" && !billing.hasFile ? '<span class="status-badge status-billing-muted">Ohne PDF</span>' : "",
    billing.recordedAfterClosure ? '<span class="status-badge status-billing-muted" title="Nach dem kaufmännischen Abschluss nacherfasst">Nach Abschluss erfasst</span>' : "",
    // Korrekturkennzeichen: storniert, korrigiert, Bezug auf den Ursprungsbeleg, Aussteller Auftraggeber.
    billing.cancellationCount ? '<span class="status-badge status-billing-flag" title="Beleg wurde storniert">Storniert</span>' : "",
    !billing.cancellationCount && billing.correctionCount ? '<span class="status-badge status-billing-flag" title="Zu diesem Beleg gibt es Rechnungskorrekturen">Korrigiert</span>' : "",
    billing.relatedLabel ? `<span class="status-badge status-billing-muted" title="Bezieht sich auf">zu ${esc(billing.relatedLabel)}</span>` : "",
    billing.issuer === "customer" ? '<span class="status-badge status-billing-muted" title="Beleg des Auftraggebers (Gutschriftsverfahren)">Aussteller Auftraggeber</span>' : "",
  ].join("");
  /** Maßgeblicher Betrag: erfasster Rechnungsbetrag, sonst vorbereiteter bzw. Entwurfsbetrag. */
  const amount = (billing) => billing.externalNetTotal ?? billing.preparedNetTotal ?? billing.draftNetTotal;
  /** Entwürfe ohne Positionen zeigen keinen Pseudo-Betrag; tatsächliche 0,00 € bleiben sichtbar. */
  const emptyDraft = (billing) => billing.status === "draft" && !billing.lineCount;
  const amountText = (billing) => (emptyDraft(billing) ? "Keine Positionen" : money(amount(billing)));
  const amountHtml = (billing) => (emptyDraft(billing) ? '<span class="muted">Keine Positionen</span>' : esc(money(amount(billing))));
  const numberLabel = (billing) => billing.number || "Entwurf";
  // Ein einzelner Tag erscheint einmal (nicht „02.11.2026 – 02.11.2026“).
  const period = (from, to) => (from && from === to ? format.date(from) : from || to ? `${from ? format.date(from) : "…"} – ${to ? format.date(to) : "…"}` : "");

  /** Anfrage mit optionaler Datei (multipart) bzw. JSON; Fehler tragen status und result. */
  async function send(path, fields, { file = null, method = "POST" } = {}) {
    let options;
    if (file) {
      const data = new FormData();
      for (const [key, value] of Object.entries(fields)) {
        if (value !== undefined && value !== null) data.append(key, typeof value === "boolean" ? (value ? "1" : "0") : String(value));
      }
      data.append("file", file);
      options = { method, body: data, headers: { "X-CSRF-Token": csrf(), Accept: "application/json" } };
    } else {
      options = { method, body: JSON.stringify(fields), headers: { "X-CSRF-Token": csrf(), Accept: "application/json", "Content-Type": "application/json" } };
    }
    const response = await fetch(path, { credentials: "same-origin", ...options });
    const result = await response.json().catch(() => ({}));
    if (!response.ok) {
      const error = new Error((Array.isArray(result.details) ? result.details.join(" ") : "") || result.error || `Anfrage fehlgeschlagen (HTTP ${response.status}).`);
      error.status = response.status;
      error.result = result;
      throw error;
    }
    return result.data ?? result;
  }

  /** Vorgang senden; Hinweise ohne Sperre (409 requiresConfirmation) ausdrücklich bestätigen lassen. */
  async function withConfirmation(operation) {
    try {
      return await operation(false);
    } catch (error) {
      if (error.status !== 409 || !error.result?.requiresConfirmation) throw error;
      const content = document.createElement("div");
      content.innerHTML = `<ul>${(error.result.details || []).map((text) => `<li>${esc(text)}</li>`).join("")}</ul><p>Trotzdem fortfahren?</p>`;
      const confirmed = await CalightModal.confirm({ title: "Bitte bestätigen", content, confirmLabel: "Trotzdem fortfahren" });
      if (!confirmed) throw new Error("Abgebrochen. Es wurde nichts gespeichert.");
      return operation(true);
    }
  }

  const field = (label, control, { required = false, hint = "", span = false, attributes = "" } = {}) =>
    `<label${span ? ' class="span-all"' : ""}${attributes ? ` ${attributes}` : ""}><span class="field-label">${esc(label)}${required ? ' <span aria-hidden="true">*</span>' : ""}</span>${control}${hint ? `<small class="muted">${hint}</small>` : ""}</label>`;
  const facts = (rows) => `<dl class="billing-context">${rows.filter(Boolean).map(([label, value]) => `<div><dt>${esc(label)}</dt><dd>${value}</dd></div>`).join("")}</dl>`;

  // --- Externe Rechnung (anbieterneutral) -----------------------------------
  const fileInput = '<input name="file" type="file" accept="application/pdf,image/jpeg,image/png,image/webp">';
  /** Angaben, die bei der Erfassung im Vordergrund stehen. */
  const externalMain = (values = {}, { fileLabel = "Rechnungs-PDF (optional)" } = {}) => `
      ${field("Rechnungsnummer", `<input name="externalNumber" maxlength="100" autocomplete="off" required value="${esc(values.externalNumber ?? "")}">`, { required: true })}
      ${field("Rechnungsdatum", `<input name="externalDate" type="date" required value="${esc(values.externalDate ?? today())}">`, { required: true })}
      ${field("Rechnungsbetrag netto", `<input name="externalNetTotal" inputmode="decimal" required placeholder="0,00" value="${esc(values.externalNetTotal ?? "")}">`, { required: true })}
      ${field(fileLabel, fileInput)}`;
  /** Ergänzende Angaben (aufklappbar). */
  const externalMore = (values = {}) => `
      ${field("Rechnungsbetrag brutto", `<input name="externalGrossTotal" inputmode="decimal" placeholder="0,00" value="${esc(values.externalGrossTotal ?? "")}">`)}
      ${field("Externe Referenz", `<input name="externalReference" maxlength="200" autocomplete="off" value="${esc(values.externalReference ?? "")}">`, { hint: "z. B. Belegkennung in der Buchhaltungssoftware" })}
      ${cumulativeFields(values)}`;
  /**
   * Kumulierte Fremdrechnung (D11): Gesamtleistungsstand und bereits berücksichtigte Rechnungen; als
   * Rechnungsbetrag zählt nur die Differenz (zusätzlicher Erlös). Der Server prüft die Rechnung exakt.
   */
  const cumulativeFields = (values = {}) => {
    const active = values.cumulativeNetTotal !== null && values.cumulativeNetTotal !== undefined && values.cumulativeNetTotal !== "";
    const text = (value) => (value === null || value === undefined ? "" : String(value).replace(".", ","));
    return `<div class="span-all billing-cumulative" data-cumulative>
        <label class="check-inline"><input type="checkbox" name="cumulative"${active ? " checked" : ""}> Kumulierte Rechnung (weist den Gesamtleistungsstand aus)</label>
        <div class="dialog-form-grid" data-cumulative-fields${active ? "" : " hidden"}>
          ${field("Kumulierter Leistungsstand netto", `<input name="cumulativeNetTotal" inputmode="decimal" placeholder="0,00" value="${esc(text(values.cumulativeNetTotal))}">`)}
          ${field("Davon bereits berücksichtigt netto", `<input name="cumulativePreviousNetTotal" inputmode="decimal" placeholder="0,00" value="${esc(text(values.cumulativePreviousNetTotal))}">`)}
          <p class="span-all muted" data-cumulative-result></p>
        </div>
      </div>`;
  };
  /** Gesamtstand − bereits berücksichtigt = neu berechneter Betrag; übernimmt ihn als Rechnungsbetrag. */
  if (typeof document !== "undefined") document.addEventListener("input", (event) => {
    const box = event.target.closest?.("[data-cumulative]");
    if (!box) return;
    const form = box.closest("form");
    const fields = box.querySelector("[data-cumulative-fields]");
    fields.hidden = !form.elements.cumulative.checked;
    const total = amountInput(form.elements.cumulativeNetTotal.value);
    const previous = amountInput(form.elements.cumulativePreviousNetTotal.value);
    const result = box.querySelector("[data-cumulative-result]");
    if (!form.elements.cumulative.checked || !Calight.exact.DECIMAL_PATTERN.test(total) || !Calight.exact.DECIMAL_PATTERN.test(previous)) { result.textContent = ""; return; }
    const current = Calight.exact.fromUnits(Calight.exact.toUnits(total, 2) - Calight.exact.toUnits(previous, 2), 2);
    result.textContent = `Neu berechnet und als Rechnungsbetrag erfasst: ${money(current)}. Nur dieser Betrag zählt als zusätzlicher Erlös.`;
    if (form.elements.externalNetTotal) form.elements.externalNetTotal.value = current.replace(".", ",");
  });
  if (typeof document !== "undefined") document.addEventListener("change", (event) => {
    if (event.target.name === "cumulative" && event.target.closest("[data-cumulative]")) event.target.dispatchEvent(new Event("input", { bubbles: true }));
  });
  const moreSection = (content, { open = false } = {}) =>
    `<details class="billing-more"${open ? " open" : ""}><summary>Weitere Angaben (optional)</summary><div class="dialog-form-grid">${content}</div></details>`;

  const readExternal = (form) => ({
    externalNumber: form.elements.externalNumber.value.trim(),
    externalDate: form.elements.externalDate.value,
    externalNetTotal: amountInput(form.elements.externalNetTotal.value),
    externalGrossTotal: amountInput(form.elements.externalGrossTotal.value),
    externalReference: form.elements.externalReference.value.trim(),
    cumulative: form.elements.cumulative?.checked === true,
    cumulativeNetTotal: form.elements.cumulative?.checked ? amountInput(form.elements.cumulativeNetTotal.value) : "",
    cumulativePreviousNetTotal: form.elements.cumulative?.checked ? amountInput(form.elements.cumulativePreviousNetTotal.value) : "",
  });
  const fileOf = (form) => form.elements.file?.files?.[0] ?? null;

  // --- Auftragsauswahl und Auftragskontext ----------------------------------
  /** Auftrag über die Auftragsliste suchen (nur wenn nicht schon festgelegt). */
  function orderSearch(form, onChoose) {
    const input = form.querySelector("[data-order-search]");
    const list = form.querySelector("[data-order-results]");
    if (!input) return;
    Calight.suggest({
      input, list,
      load: async (query) => (await api(`/api/orders?q=${encodeURIComponent(query)}&per_page=10`)).items,
      render: (order) => `<strong>${esc(order.orderNumber)}</strong> · ${esc(order.title)}<small class="muted"> · ${esc(order.customerName)}</small>`,
      choose: (order) => {
        input.value = `${order.orderNumber} · ${order.title}`;
        form.elements.orderId.value = order.id;
        onChoose?.(order.id);
      },
      empty: "Kein passender Auftrag.",
    });
    input.addEventListener("input", () => {
      if (!form.elements.orderId.value) return;
      form.elements.orderId.value = "";
      onChoose?.(null);
    });
  }
  const orderField = (order) => order
    ? `<input type="hidden" name="orderId" value="${esc(order.id)}">`
    : `<input type="hidden" name="orderId">${field("Auftrag", '<input data-order-search autocomplete="off" placeholder="Auftragsnummer, Bezeichnung oder Kunde …"><div data-order-results hidden></div>', { required: true, span: true })}`;

  /** Auftragskontext über den Reiter-Endpunkt (gleiche Rechte und Kennzahlen wie im Auftrag). */
  const loadContext = (orderId) => api(`/api/billings/order/${encodeURIComponent(orderId)}`);
  /** Rechnungsempfänger mit Anschrift; Hinweis, wenn keine geeignete Rechnungsanschrift existiert. */
  const recipientHtml = (recipient) => {
    if (!recipient) return '<span class="muted">Nicht festgelegt</span>';
    const name = esc(recipient.number ? `${recipient.number} · ${recipient.name}` : recipient.name);
    const lines = recipient.addressLines?.length ? `<small>${recipient.addressLines.map(esc).join("<br>")}</small>` : "";
    const hint = recipient.addressStatus === "delivery_only"
      ? '<small class="billing-hint">Nur Lieferadresse vorhanden. Bitte Anschrift auswählen.</small>'
      : recipient.addressStatus === "none" ? '<small class="muted">Keine Anschrift hinterlegt</small>' : "";
    return `${name}${lines}${hint}`;
  };

  /** Kompakter Auftragskontext; nur zuverlässig ermittelte Werte, nie fiktive Summen. */
  function contextHtml(context, mode) {
    const { order, summary } = context;
    const booked = context.billings.filter((billing) => billing.status === "booked");
    const rows = [
      ["Auftrag", `${esc(order.number)} · ${esc(order.title)}<small>${esc(order.typeLabel)} · ${esc(order.statusLabel)}</small>`],
      ["Kunde", esc(order.customerNumber ? `${order.customerNumber} · ${order.customerName}` : order.customerName)],
      order.objectName ? ["Objekt", esc(order.objectNumber ? `${order.objectNumber} · ${order.objectName}` : order.objectName)] : null,
      ["Kaufmännischer Status", esc(context.closureLabel || summary.state.label)],
    ];
    if (mode === "draft") {
      if (summary.currentContractNetTotal !== null) rows.push(["Auftragssumme netto", esc(money(summary.currentContractNetTotal))]);
      if (booked.length) {
        rows.push(["Bereits berechnet", `${esc(money(summary.invoicedNetTotal))}<small>${esc(format.count(booked.length, "Rechnung", "Rechnungen"))}${summary.invoicedComplete ? "" : " · bekannte Teilsumme"}</small>`]);
      }
      if (summary.counts.prepared) rows.push(["Zur Abrechnung vorbereitet", esc(money(summary.preparedNetTotal))]);
      const totals = context.workReportBilling?.totals;
      if (totals && totals.evaluatedAmount !== "0.00") {
        rows.push(["Rapportleistungen", `${esc(money(totals.availableAmount))} noch abrechenbar<small>bewertet ${esc(money(totals.evaluatedAmount))} · abgerechnet ${esc(money(totals.billedAmount))} · vorbereitet ${esc(money(totals.reservedAmount))}</small>`]);
      }
    } else {
      rows.push(["Rechnungsempfänger", recipientHtml(context.effectiveRecipient)]);
      const list = booked.slice(0, 3).map((billing) => `${esc(billing.externalNumber)} vom ${esc(format.date(billing.externalDate))}`);
      if (booked.length > 3) list.push(`und ${booked.length - 3} weitere`);
      rows.push(["Erfasste Rechnungen", booked.length ? `${esc(money(summary.invoicedNetTotal))}<small>${list.join("<br>")}</small>` : '<span class="muted">Noch keine</span>']);
    }
    return facts(rows);
  }

  /** Verlinkte Belegliste im Dialog (öffnet die Abrechnung). */
  const billingLinks = (billings, title) => (billings.length ? `
    <div class="billing-context-list"><strong>${esc(title)}</strong><ul>${billings.map((billing) => `
      <li><a href="${href(billing)}">${esc(numberLabel(billing))} · ${esc(billing.title)}</a><span>${amountHtml(billing)}</span>
      <small class="muted">${esc(billing.kindLabel)} · geändert ${esc(format.date(billing.updatedAt))}</small></li>`).join("")}</ul></div>` : "");

  const kindOptions = (kinds, selected = "invoice") => Object.entries(kinds).map(([key, label]) => `<option value="${esc(key)}"${key === selected ? " selected" : ""}>${esc(label)}</option>`).join("");

  /**
   * Kontextbereich eines Dialogs: lädt nach der Auftragswahl (oder nutzt bereits geladene Daten)
   * und ruft render(context) auf. Spätere Antworten überschreiben keine neuere Auswahl.
   */
  function contextLoader(form, initial, render) {
    let ticket = 0;
    return async (orderId) => {
      const current = ++ticket;
      if (!orderId) {
        render(null);
        return;
      }
      try {
        const context = initial && initial.orderId === orderId ? initial : await loadContext(orderId);
        if (current === ticket) render(context);
      } catch (exception) {
        if (current !== ticket) return;
        render(null);
        const error = form.querySelector("[data-dialog-error]");
        error.textContent = exception.message;
        error.hidden = false;
      }
    };
  }

  // --- Rapportabrechnung (Phase 5.4) ----------------------------------------
  const workReportHref = (report, anchor = "") => `/work-reports/${encodeURIComponent(report.id)}${anchor}`;
  const quantityText = (value) => format.quantity(value);
  /** Abrechnungsstatus eines Rapports (getrennt vom Bearbeitungsstatus). */
  const reportBillingBadge = (report) => `<span class="status-badge status-report-billing-${esc(report.billingStatus)}">${esc(report.billingStatusLabel)}</span>`;
  const reportPeriod = (report) => (report.workDateTo && report.workDateTo !== report.workDate
    ? `${format.date(report.workDate)} – ${format.date(report.workDateTo)}` : format.date(report.workDate));

  /**
   * Tabelle abrechenbarer Rapporte mit Einzel- und Gesamtauswahl. Nicht bewertete Rapporte führen
   * direkt zur Leistungsbewertung; ausgewählt werden kann nur, was noch verfügbar ist.
   */
  function reportTable(reports, { selectable = true, selected = [], evaluate = false, allocate = false } = {}) {
    if (!reports.length) return '<p class="empty-state">Keine Rapporte in dieser Ansicht.</p>';
    const any = selectable && reports.some((report) => report.selectable);
    return `<div class="measurement-table-wrap"><table class="measurement-totals billing-report-table">
      <thead><tr>${any ? '<th class="billing-col-check"><input type="checkbox" data-report-all aria-label="Alle verfügbaren Rapporte auswählen"></th>' : ""}
        <th>Rapport</th><th>Leistungszeitraum</th><th>Arbeiten</th><th>Bewertung</th><th class="m-num">Bewertet netto</th>
        <th class="m-num">Abgerechnet</th><th class="m-num">Vorbereitet</th><th class="m-num">Noch abrechenbar</th><th>Abrechnungsstatus</th></tr></thead>
      <tbody>${reports.map((report) => `<tr>
        ${any ? `<td>${report.selectable ? `<input type="checkbox" data-report value="${esc(report.id)}"${selected.includes(report.id) ? " checked" : ""} aria-label="Rapport ${esc(report.number)} auswählen">` : ""}</td>` : ""}
        <td><a href="${workReportHref(report)}">${esc(report.number)}</a>${report.superseded ? '<small class="muted">ersetzt</small>' : ""}</td>
        <td>${esc(reportPeriod(report))}</td>
        <td class="billing-line-text">${esc(report.title || "–")}${report.correctionOfBilled ? `<small class="billing-hint">Korrektur zu bereits abgerechnetem Rapport ${esc(report.correctionOfBilled.numbers.join(", "))}</small>` : ""}</td>
        <td>${report.status === "processed" ? esc(report.billingModeLabel) : evaluate
          ? `<a class="table-action" data-icon="square-pen" href="${workReportHref(report, "#leistungsbewertung")}">Bewerten</a>` : '<span class="muted">Noch nicht bewertet</span>'}</td>
        <td class="m-num">${report.status === "processed" ? esc(money(report.evaluatedAmount)) : "–"}</td>
        <td class="m-num">${esc(money(report.billedAmount))}</td>
        <td class="m-num">${esc(money(report.reservedAmount))}</td>
        <td class="m-num"><strong>${report.status === "processed" ? esc(money(report.availableAmount)) : "–"}</strong></td>
        <td>${reportBillingBadge(report)}${allocate && report.status === "processed" && report.availableAmount !== "0.00"
          ? `<button class="table-action" type="button" data-allocate-report="${esc(report.id)}" data-icon="link">Rechnung zuordnen</button>` : ""}</td>
      </tr>`).join("")}</tbody></table></div>`;
  }

  /** Auswahlverhalten einer Rapporttabelle (Gesamtauswahl, Anzahl). */
  function bindReportSelection(container, onChange = () => {}) {
    container.addEventListener("change", (event) => {
      const boxes = [...container.querySelectorAll("[data-report]")];
      if (event.target.matches("[data-report-all]")) boxes.forEach((box) => (box.checked = event.target.checked));
      const all = container.querySelector("[data-report-all]");
      if (all) all.checked = boxes.length > 0 && boxes.every((box) => box.checked);
      onChange(boxes.filter((box) => box.checked).map((box) => box.value));
    });
  }
  const selectedReports = (container) => [...container.querySelectorAll("[data-report]:checked")].map((box) => box.value);

  /** Vorauswahl: genau ein vollständig verfügbarer Rapport eines geprüften Regieauftrags. */
  function preselectReports(overview, orderType) {
    if (!overview || overview.reviewPending || orderType !== "regie") return [];
    const candidates = overview.reports.filter((report) => report.selectable);
    return candidates.length === 1 && candidates[0].fullyAvailable && !candidates[0].correctionOfBilled ? [candidates[0].id] : [];
  }

  /**
   * Ausgewählte Rapporte abrechnen: neuer Entwurf oder (falls vorhanden) Übernahme in einen
   * bestehenden Entwurf. Ohne bestehenden Entwurf entsteht der Entwurf direkt ohne Zwischendialog.
   */
  async function billReports({ orderId, reportIds, openDrafts = [], kind = "invoice", title = "", onDone }) {
    let billingId = "";
    if (openDrafts.length) {
      const content = document.createElement("form");
      content.className = "form-stack";
      content.innerHTML = `<p>Zu diesem Auftrag gibt es bereits ${openDrafts.length === 1 ? "einen Entwurf" : "Entwürfe"}. Die Rapportleistungen können dort übernommen werden.</p>
        <fieldset class="billing-choice"><legend>Übernehmen in</legend>${openDrafts.map((draft, index) => `
          <label class="check-inline billing-choice-option"><input type="radio" name="target" value="${esc(draft.id)}"${index === 0 ? " checked" : ""}>
            <span><strong>${esc(draft.title)}</strong><small class="muted">${esc(draft.kindLabel)} · ${esc(format.count(draft.lineCount, "Position", "Positionen"))} · geändert ${esc(format.date(draft.updatedAt))}</small></span></label>`).join("")}
          <label class="check-inline billing-choice-option"><input type="radio" name="target" value=""><span>Neuen Entwurf anlegen</span></label></fieldset>`;
      const ok = await CalightModal.open({ title: "Rapporte abrechnen", content, actions: [{ label: "Abbrechen", value: false }, { label: "Übernehmen", value: true, primary: true }] });
      if (!ok) return null;
      billingId = content.querySelector("[name=target]:checked")?.value ?? "";
    }
    const billing = await withConfirmation((confirm) => send("/api/billings/from-work-reports", { orderId, reportIds, billingId, kind, title, confirm }));
    onDone?.(billing);
    return billing;
  }

  /**
   * Nachträgliche Leistungszuordnung zu einer erfassten Rechnung: keine neue Rechnung, kein
   * zusätzlicher Erlös, Rechnungsbetrag unverändert. Aufruf aus Rapport, Auftrag, Abrechnungsseite
   * und nach dem Erfassen einer Rechnung.
   */
  async function allocationDialog({ orderId, billingId = "", reportId = "", onDone }) {
    const context = await api(`/api/billings/order/${encodeURIComponent(orderId)}`);
    const invoices = context.billings.filter((billing) => billing.status === "booked" && billing.kind !== "write_off");
    const reports = (context.workReportBilling?.reports ?? []).filter((report) => report.status === "processed"
      && report.items.some((item) => item.availableQuantity !== "0.000") && (!reportId || report.id === reportId));
    if (!invoices.length) throw new Error("Zu diesem Auftrag ist noch keine Rechnung erfasst. Bitte zuerst die Rechnung erfassen.");
    // Phase 5.5.4: gemeinsame Leistungsauswahl (Aufmaße, Rapporte, gemischt) im Zuordnungsmodus.
    if (globalThis.CalightServices) {
      const open = context.billings.filter((billing) => billing.status === "booked" && billing.unassigned && billing.kind !== "progress");
      const chosen = billingId ? context.billings.filter((billing) => billing.id === billingId) : open;
      if (!chosen.length) throw new Error("Zu diesem Auftrag gibt es keine erfasste Rechnung mit offener Leistungszuordnung. Bitte zuerst die Rechnung erfassen oder deren Zuordnung wieder öffnen.");
      await CalightServices.open({ orderId, report: reportId, allocate: { billingId, invoices: chosen, onDone } });
      return true;
    }
    if (!reports.length) throw new Error("Es gibt keine bewerteten Rapportleistungen, die noch zugeordnet werden können.");
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    const invoiceLabel = (billing) => `${billing.externalNumber} vom ${format.date(billing.externalDate)} · ${money(billing.externalNetTotal)} netto`;
    form.innerHTML = `
      <p class="muted">Die Leistungen gelten anschließend als abgerechnet. Es entsteht keine neue Rechnung; Rechnungsbetrag und Belegdaten bleiben unverändert. Jede Zuordnung wird protokolliert und kann nur begründet aufgehoben werden.</p>
      ${billingId ? facts([["Rechnung", esc(invoiceLabel(invoices.find((billing) => billing.id === billingId) ?? { externalNumber: "", externalDate: null, externalNetTotal: null }))]])
        : field("Rechnung", `<select name="billingId" required>${invoices.map((billing) => `<option value="${esc(billing.id)}">${esc(invoiceLabel(billing))}</option>`).join("")}</select>`, { required: true })}
      <div class="measurement-table-wrap"><table class="measurement-totals billing-allocation-table">
        <thead><tr><th class="billing-col-check"></th><th>Rapport</th><th>Leistung</th><th class="m-num">Verfügbar</th><th class="m-num">Zuordnen</th><th>Einheit</th><th class="m-num">Einzelpreis</th></tr></thead>
        <tbody>${reports.flatMap((report) => report.items.filter((item) => item.availableQuantity !== "0.000").map((item) => `<tr data-item="${esc(item.id)}">
          <td><input type="checkbox" data-take checked aria-label="Leistung zuordnen"></td>
          <td>${esc(report.number)}<small class="muted">${esc(reportPeriod(report))}</small></td>
          <td class="billing-line-text">${esc(item.description)}</td>
          <td class="m-num">${esc(quantityText(item.availableQuantity))}</td>
          <td><input name="quantity" inputmode="decimal" value="${esc(quantityText(item.availableQuantity))}" aria-label="Zuzuordnende Menge"></td>
          <td>${esc(item.unit)}</td><td class="m-num">${esc(money(item.unitPrice))}</td></tr>`)).join("")}</tbody></table></div>
      ${field("Begründung / Hinweis (optional)", '<input name="reason" maxlength="500" autocomplete="off" placeholder="z. B. Rechnung vor Einführung der Abrechnungsverwaltung erstellt">', { span: true })}
      <p class="field-error" data-dialog-error hidden></p>`;
    Calight.createDialog({
      title: "Rapportleistungen einer Rechnung zuordnen",
      form,
      wide: true,
      submitLabel: "Zuordnen",
      discardMessage: "Die Zuordnung abbrechen?",
      submit: async () => {
        const items = [...form.querySelectorAll("[data-item]")].filter((row) => row.querySelector("[data-take]").checked)
          .map((row) => ({ itemId: row.dataset.item, quantity: amountInput(row.querySelector("[name=quantity]").value) }));
        if (!items.length) throw new Error("Bitte mindestens eine Leistung auswählen.");
        const target = billingId || form.elements.billingId.value;
        const result = await withConfirmation((confirm) => send(`/api/billings/${encodeURIComponent(target)}/allocations`, { items, reason: form.elements.reason.value.trim(), confirm }));
        onDone?.(result);
      },
    });
    return true;
  }

  // --- Abrechnung vorbereiten ------------------------------------------------
  /**
   * Neue Abrechnung vorbereiten (Entwurf ohne Nummer). Nach der Auftragswahl zeigt der Dialog den
   * Auftragskontext sowie bestehende Entwürfe und vorbereitete Abrechnungen; die Bezeichnung wird
   * aus dem Auftrag vorbelegt. Abrechenbare Rapporte werden angeboten (Phase 5.4); genau ein
   * vollständig verfügbarer Rapport eines geprüften Regieauftrags ist vorausgewählt.
   */
  function newDraftDialog({ order = null, context = null, kinds, onDone, manual = false, kind = "" }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `
      ${orderField(order)}
      <div class="billing-dialog-context" data-context hidden></div>
      <div data-open-progress hidden></div>
      <div class="dialog-form-grid">
        ${field("Belegart", `<select name="kind">${kindOptions(Object.fromEntries(Object.entries(kinds).filter(([key]) => key !== "final")))}</select>`, { required: true })}
        <label data-amount hidden><span class="field-label">Abschlagsbetrag netto</span><input name="amount" inputmode="decimal" placeholder="0,00"></label>
        ${field("Bezeichnung", '<input name="title" maxlength="200" autocomplete="off" placeholder="Leer = Auftragsbezeichnung">', { span: true })}
      </div>
      <section class="form-stack billing-dialog-reports" data-reports hidden></section>
      <p class="field-error" data-dialog-error hidden></p>`;
    let creatable = true;
    let overview = null;
    const reportBox = form.querySelector("[data-reports]");
    bindReportSelection(reportBox);
    let titleTouched = false;
    form.elements.title.addEventListener("input", () => (titleTouched = true));
    const progressBox = form.querySelector("[data-open-progress]");
    const sync = () => {
      form.querySelector("[data-amount]").hidden = form.elements.kind.value !== "progress";
      // RC-040: Hinweis auf nicht vollständig verrechnete Abschläge nur bei Rechnung und Teilrechnung.
      progressBox.hidden = !progressBox.innerHTML.trim() || !["invoice", "partial"].includes(form.elements.kind.value);
      // Leistungen (Rapporte, Aufmaße) wählt die gemeinsame Leistungsauswahl; hier nur Abschlag bzw. freie Abrechnung.
      reportBox.hidden = manual || !!globalThis.CalightServices || !overview || form.elements.kind.value === "progress" || !overview.reports.some((report) => report.selectable || report.status === "submitted");
    };
    form.elements.kind.addEventListener("change", sync);
    // Vorbelegung aus „Weitere Aktionen“ (Abschlagsrechnung bzw. freie Abrechnung).
    if (kind && [...form.elements.kind.options].some((option) => option.value === kind)) form.elements.kind.value = kind;
    sync();
    const box = form.querySelector("[data-context]");
    const show = contextLoader(form, context, (data) => {
      box.hidden = !data;
      creatable = !data || data.permissions.create;
      if (!data) {
        box.innerHTML = "";
        progressBox.innerHTML = "";
        sync();
        return;
      }
      if (!titleTouched) form.elements.title.value = data.order.title;
      progressBox.innerHTML = data.permissions.create ? globalThis.CalightServices?.openProgressNotice?.(data.openProgress) ?? "" : "";
      const drafts = data.billings.filter((billing) => billing.status === "draft");
      const prepared = data.billings.filter((billing) => billing.status === "prepared");
      overview = data.workReportBilling;
      const offered = (overview?.reports ?? []).filter((report) => report.selectable || (report.status === "submitted" && !report.superseded));
      reportBox.innerHTML = offered.length ? `<strong>Abrechenbare Leistungen aus Rapporten</strong>
        ${overview.reviewPending ? '<p class="notice notice-warning">Abrechnungsstand ungeprüft: Bitte zuerst bestehende Rechnungen erfassen bzw. Rapporten zuordnen und den Stand als geprüft markieren.</p>' : ""}
        ${reportTable(offered, { selectable: !overview.reviewPending, selected: preselectReports(overview, data.order.type), evaluate: overview.permissions.evaluate })}
        <small class="muted">Übernommen werden Positionen, Mengen, Preise und der Leistungszeitraum; bereits vorbereitete oder abgerechnete Leistungen nicht erneut. Weitere Positionen können im Entwurf ergänzt werden.</small>` : "";
      sync();
      box.innerHTML = `${contextHtml(data, "draft")}
        ${data.permissions.create ? "" : '<p class="notice notice-warning">Für diesen Auftrag können keine neuen Abrechnungen angelegt werden (kaufmännisch abgeschlossen, Modul deaktiviert oder keine Berechtigung).</p>'}
        ${drafts.length && data.permissions.create ? '<p class="notice">Es gibt bereits einen Entwurf zu diesem Auftrag. Bitte möglichst diesen weiterbearbeiten; ein weiterer Entwurf bleibt möglich.</p>' : ""}
        ${billingLinks(drafts, "Bestehende Entwürfe")}${billingLinks(prepared, "Bereits vorbereitet")}`;
    });
    orderSearch(form, show);
    if (order) show(order.id);
    Calight.createDialog({
      title: kind === "progress" ? "Abschlagsrechnung" : manual ? "Freie Abrechnung" : "Abrechnung vorbereiten",
      form,
      wide: true,
      submitLabel: "Entwurf anlegen",
      discardMessage: "Das Anlegen abbrechen?",
      initialFocus: order ? "[name=kind]" : "[data-order-search]",
      submit: async () => {
        if (!form.elements.orderId.value) throw new Error("Bitte einen Auftrag auswählen.");
        if (!creatable) throw new Error("Für diesen Auftrag können keine neuen Abrechnungen angelegt werden.");
        const reportIds = reportBox.hidden ? [] : selectedReports(reportBox);
        if (reportIds.length) {
          // Mit Rapporten: Bezeichnung nur, wenn sie bewusst geändert wurde (sonst „Auftrag – Rapport …“).
          const billing = await withConfirmation((confirm) => send("/api/billings/from-work-reports", { orderId: form.elements.orderId.value, reportIds,
            kind: form.elements.kind.value, title: titleTouched ? form.elements.title.value.trim() : "", confirm }));
          onDone?.(billing);
          return;
        }
        const billing = await api("/api/billings", { method: "POST", body: { orderId: form.elements.orderId.value, kind: form.elements.kind.value,
          title: form.elements.title.value.trim(), amount: amountInput(form.elements.amount.value) } });
        onDone?.(billing);
      },
    });
  }

  // --- Bestehende Rechnung erfassen -----------------------------------------
  /**
   * Einordnung einer Rechnungsdifferenz (Phase 5.3.1). Die Wirkung berechnet ausschließlich der Server;
   * hier nur Auswahl und Erläuterung. Rundung nur innerhalb der Rundungstoleranz.
   */
  const DIFFERENCE_KINDS = {
    rounding: ["Rundungsdifferenz", "Gilt nicht als offen."],
    discount: ["Preisnachlass", "Der Unterschied ist ein gewährter Nachlass und bleibt nicht offen."],
    goodwill: ["Kulanz", "Der Unterschied ist ein Kulanznachlass und bleibt nicht offen."],
    partial: ["Teilabrechnung – Restbetrag bleibt offen", "Der Unterschied bleibt als noch nicht berechneter Betrag offen. Leistungsmengen werden nicht freigegeben."],
    other: ["Sonstiges", "Begründung erforderlich. Gilt nicht als offen."],
  };
  const differenceMarkup = `<div class="notice notice-warning form-stack billing-difference" data-difference hidden>
      <p>Der Rechnungsbetrag weicht vom vorbereiteten Betrag ab: <strong data-difference-amount></strong></p>
      <fieldset class="billing-choice" data-difference-kinds><legend>Art der Differenz</legend>${Object.entries(DIFFERENCE_KINDS).map(([key, [label]]) =>
        `<label class="check-inline billing-choice-option" data-kind-option="${key}"><input type="radio" name="differenceKind" value="${key}"><span><strong>${esc(label)}</strong><small class="muted" data-kind-effect></small></span></label>`).join("")}</fieldset>
      ${field("Begründung der Differenz", '<input name="differenceReason" maxlength="500" autocomplete="off">', { hint: "Bei „Sonstiges“ Pflicht" })}
    </div>`;

  /**
   * Differenzfeld [E5]: erscheint, sobald der Rechnungsbetrag vom vorbereiteten Betrag abweicht.
   * Unterschreitung: Einordnung Pflicht. Überschreitung und Abschläge: Rundung oder Begründung.
   */
  function differenceField(form, preparedOf, tolerance, current = "", { currentKind = null, kindOf = () => "" } = {}) {
    const box = form.querySelector("[data-difference]");
    const sync = () => {
      const prepared = preparedOf();
      const net = amountInput(form.elements.externalNetTotal.value);
      const differs = prepared !== null && prepared !== undefined && net !== "" && !Number.isNaN(Number(net)) && Number(net).toFixed(2) !== Number(prepared).toFixed(2);
      box.hidden = !differs;
      if (!differs) return;
      const diff = Number(net) - Number(prepared);
      const small = Math.abs(diff) <= Number(tolerance) + 1e-9;
      const under = diff < 0 && kindOf() !== "progress";
      box.querySelector("[data-difference-amount]").textContent = `${diff > 0 ? "+" : ""}${format.money(diff)} gegenüber ${format.money(prepared)}`;
      const allowed = under ? ["discount", "goodwill", "partial", "other"] : ["other"];
      if (small) allowed.unshift("rounding");
      box.querySelectorAll("[data-kind-option]").forEach((option) => {
        const key = option.dataset.kindOption;
        const input = option.querySelector("input");
        option.hidden = !allowed.includes(key);
        input.disabled = option.hidden;
        if (option.hidden) input.checked = false;
        const effect = key === "partial" ? `${format.money(-diff)} bleiben offen. Leistungsmengen werden nicht freigegeben.`
          : ["discount", "goodwill"].includes(key) ? `Erlös ${format.money(Number(net))}, Nachlass ${format.money(-diff)}, kein offener Rest.` : DIFFERENCE_KINDS[key][1];
        option.querySelector("[data-kind-effect]").textContent = effect;
      });
      // Einzige Möglichkeit bzw. kleine Abweichung: sinnvoll vorbelegen.
      if (!box.querySelector("[name=differenceKind]:checked")) {
        const preset = small ? "rounding" : allowed.length === 1 ? allowed[0] : "";
        if (preset) box.querySelector(`[name=differenceKind][value=${preset}]`).checked = true;
      }
      const kind = box.querySelector("[name=differenceKind]:checked")?.value ?? "";
      form.elements.differenceReason.required = kind === "other" || (!under && kind !== "rounding");
    };
    form.elements.differenceReason.value = current;
    if (currentKind) {
      const radio = form.querySelector(`[name=differenceKind][value=${currentKind}]`);
      if (radio) radio.checked = true;
    }
    form.elements.externalNetTotal.addEventListener("input", sync);
    box.addEventListener("change", sync);
    sync();
    return sync;
  }

  /** Eingaben des Differenzfelds (leer, solange keine Differenz besteht). */
  const readDifference = (form) => {
    const box = form.querySelector("[data-difference]");
    if (!box || box.hidden) return { differenceReason: form.elements.differenceReason?.value.trim() ?? "" };
    // Ohne Auswahl wird keine Einordnung gesendet; eine bestehende (auch fehlende) Einordnung bleibt dann unverändert.
    const kind = box.querySelector("[name=differenceKind]:checked")?.value ?? "";
    return { ...(kind ? { differenceKind: kind } : {}), differenceReason: form.elements.differenceReason.value.trim() };
  };

  /**
   * Bestehende Rechnung erfassen. Gibt es zum Auftrag vorbereitete Abrechnungen, wird angeboten,
   * die Rechnung dort zu erfassen (keine zusätzliche unabhängige Abrechnung); sonst Nacherfassung
   * als Betrag ohne Leistungszuordnung bzw. als Abschlagsbetrag. Freitexte werden nie ausgewertet.
   */
  function recordDialog({ order = null, context = null, kinds, kind = "invoice", onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    const recordOnly = "data-record-only";
    form.innerHTML = `
      ${orderField(order)}
      <div class="billing-dialog-context" data-context hidden></div>
      <fieldset class="billing-choice" data-prepared-choice hidden>
        <legend>Gehört die Rechnung zu einer vorbereiteten Abrechnung?</legend>
        <div data-prepared-options></div>
      </fieldset>
      <div class="dialog-form-grid">
        ${field("Belegart", `<select name="kind">${kindOptions(kinds, kind)}</select>`, { required: true, attributes: recordOnly })}
        ${externalMain()}
      </div>
      <fieldset class="billing-choice" data-record-deductions ${recordOnly} hidden><legend>Verrechnete Abschläge</legend><div data-record-deduction-rows></div>
        <small class="muted">Rechnungsbetrag = Leistungen abzüglich verrechneter Abschläge. Die Leistungen werden anschließend wie bei jeder erfassten Rechnung zugeordnet.</small></fieldset>
      ${differenceMarkup}
      ${moreSection(`
        ${field("Bezeichnung", '<input name="title" maxlength="200" autocomplete="off" placeholder="Leer = Auftragsbezeichnung">', { span: true, attributes: recordOnly })}
        ${externalMore()}
        ${field("Leistungszeitraum von", '<input name="periodFrom" type="date">', { attributes: recordOnly })}
        ${field("Leistungszeitraum bis", '<input name="periodTo" type="date">', { attributes: recordOnly })}
        ${field("Bemerkung", '<textarea name="notes" rows="2" maxlength="2000"></textarea>', { span: true, attributes: recordOnly })}`)}
      <p class="field-error" data-dialog-error hidden></p>`;
    let prepared = [];
    let prefilled = "";
    let tolerance = context?.roundingTolerance ?? "0.05";
    const selected = () => prepared.find((billing) => billing.id === (form.querySelector("[name=preparedId]:checked")?.value ?? "")) ?? null;
    const difference = differenceField(form, () => selected()?.preparedNetTotal ?? null, tolerance, "", { kindOf: () => selected()?.kind ?? "" });
    // Phase 5.6.1: extern erstellte Schlussrechnung – verrechnete Abschläge (verrechenbarer Betrag vorgeschlagen).
    const deductionBox = form.querySelector("[data-record-deductions]");
    const renderDeductions = (offsets) => {
      deductionBox.querySelector("[data-record-deduction-rows]").innerHTML = offsets.length ? offsets.map((offset) => `
        <label class="billing-record-deduction"><input type="checkbox" data-record-deduction="${esc(offset.lineId)}" checked>
          <span>${esc(offset.label)} <small class="muted">verrechenbar ${esc(money(offset.open))}</small></span>
          <input name="recordDeduction" data-line="${esc(offset.lineId)}" inputmode="decimal" value="${esc(String(offset.open).replace(".", ","))}" aria-label="Verrechnet ${esc(offset.label)}"></label>`).join("")
        : '<p class="muted">Keine verrechenbaren Abschläge vorhanden.</p>';
    };
    const applyKind = () => {
      deductionBox.hidden = Boolean(selected()) || form.elements.kind.value !== "final";
    };
    const readDeductions = () => form.elements.kind.value !== "final" ? [] : [...form.querySelectorAll("[data-record-deduction]")].filter((box) => box.checked)
      .map((box) => ({ relatedLineId: box.dataset.recordDeduction, amount: amountInput(form.querySelector(`[name=recordDeduction][data-line="${CSS.escape(box.dataset.recordDeduction)}"]`).value) }))
      .filter((entry) => entry.amount !== "");
    const applyChoice = () => {
      const billing = selected();
      form.querySelectorAll(`[${recordOnly}]`).forEach((element) => (element.hidden = Boolean(billing)));
      applyKind();
      // Betrag der vorbereiteten Abrechnung vorbelegen, solange er nicht von Hand geändert wurde.
      const net = form.elements.externalNetTotal;
      if (net.value === prefilled) {
        prefilled = billing ? String(billing.preparedNetTotal).replace(".", ",") : "";
        net.value = prefilled;
      }
      difference();
    };
    const box = form.querySelector("[data-context]");
    const choice = form.querySelector("[data-prepared-choice]");
    let loaded = null;
    const show = contextLoader(form, context, (data) => {
      loaded = data;
      box.hidden = !data;
      prepared = data ? data.billings.filter((billing) => billing.status === "prepared") : [];
      tolerance = data?.roundingTolerance ?? tolerance;
      renderDeductions(data?.progressOffsets ?? []);
      choice.hidden = !prepared.length;
      box.innerHTML = data ? `${contextHtml(data, "record")}
        ${data.closed ? `<p class="notice notice-warning">Der Auftrag ist kaufmännisch abgeschlossen (${esc(format.date(data.closedAt))}). Erfasst werden können nur Rechnungen bis zu diesem Datum; der Abschluss bleibt bestehen.</p>` : ""}
        ${data.description ? `<details class="billing-description"><summary>Auftragsbeschreibung (nur zur Information)</summary><p>${esc(data.description).replace(/\n/g, "<br>")}</p></details>` : ""}` : "";
      // Genau eine vorbereitete Abrechnung ist zur Übernahme vorgewählt (änderbar).
      choice.querySelector("[data-prepared-options]").innerHTML = prepared.length ? prepared.map((billing, index) => `
        <label class="check-inline billing-choice-option"><input type="radio" name="preparedId" value="${esc(billing.id)}"${prepared.length === 1 && index === 0 ? " checked" : ""}>
          <span><strong>${esc(billing.number)}</strong> · ${esc(billing.title)} · ${esc(money(billing.preparedNetTotal))} netto
          <small class="muted">${esc(billing.kindLabel)}${period(billing.periodFrom, billing.periodTo) ? ` · Leistungszeitraum ${esc(period(billing.periodFrom, billing.periodTo))}` : ""}</small></span></label>`).join("")
        + '<label class="check-inline billing-choice-option"><input type="radio" name="preparedId" value=""><span>Nein, als eigenständige Rechnung erfassen</span></label>' : "";
      applyChoice();
    });
    form.addEventListener("change", (event) => {
      if (event.target.name === "preparedId") applyChoice();
      if (event.target.name === "kind") applyKind();
      if (event.target.matches("[data-record-deduction]")) {
        const input = form.querySelector(`[name=recordDeduction][data-line="${CSS.escape(event.target.dataset.recordDeduction)}"]`);
        input.disabled = !event.target.checked;
      }
    });
    orderSearch(form, show);
    if (order) show(order.id);
    else applyChoice();
    Calight.createDialog({
      title: "Bestehende Rechnung erfassen",
      form,
      wide: true,
      submitLabel: "Rechnung erfassen",
      discardMessage: "Die Erfassung abbrechen?",
      initialFocus: order ? "[name=externalNumber]" : "[data-order-search]",
      submit: async () => {
        if (!form.elements.orderId.value) throw new Error("Bitte einen Auftrag auswählen.");
        const billing = selected();
        const external = readExternal(form);
        const file = fileOf(form);
        const result = billing
          ? await withConfirmation((confirm) => send(`/api/billings/${encodeURIComponent(billing.id)}/book`, { version: billing.version, ...external,
            ...readDifference(form), confirm }, { file }))
          : await withConfirmation((confirm) => send("/api/billings/record", { orderId: form.elements.orderId.value, kind: form.elements.kind.value,
            title: form.elements.title.value.trim(), ...external, periodFrom: form.elements.periodFrom.value, periodTo: form.elements.periodTo.value,
            notes: form.elements.notes.value.trim(), ...(form.elements.kind.value === "final" ? { deductions: JSON.stringify(readDeductions()) } : {}), confirm }, { file }));
        onDone?.(result);
        // Phase 5.4: noch nicht abgerechnete Rapportleistungen direkt dieser Rechnung zuordnen (optional).
        const open = loaded?.workReportBilling?.totals?.availableAmount;
        if (!billing && result?.id && result.status === "booked" && open && open !== "0.00" && result.permissions?.allocate) {
          setTimeout(async () => {
            const ok = await CalightModal.confirm({ title: "Rapportleistungen zuordnen?", content: `Zu diesem Auftrag sind noch Rapportleistungen über ${money(open)} netto nicht abgerechnet. Sollen Leistungen dieser Rechnung zugeordnet werden? Der Rechnungsbetrag bleibt unverändert.`, confirmLabel: "Leistungen zuordnen" });
            if (ok) await allocationDialog({ orderId: result.orderId, billingId: result.id, onDone }).catch((exception) => Calight.toast(exception.message, { type: "error" }));
          }, 0);
        }
      },
    });
  }

  // --- Rechnung zu einer vorbereiteten Abrechnung, Berichtigung, Verwerfen ----
  /** Externe Rechnung zu einer vorbereiteten Abrechnung erfassen. */
  function bookDialog(billing, { onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    // Kopf (Phase 5.5.4, 14.2): Nummer und Bezeichnung über die volle Breite, darunter Betrag und Zeitraum.
    form.innerHTML = `<div class="billing-book-head">
        <p class="billing-book-title"><strong>${esc(billing.number)}</strong> ${esc(billing.title)}</p>
        <p class="billing-book-facts"><span><span class="muted">Vorbereitet netto</span> <strong>${esc(money(billing.preparedNetTotal))}</strong></span>${period(billing.periodFrom, billing.periodTo)
          ? `<span><span class="muted">Leistungszeitraum</span> ${esc(period(billing.periodFrom, billing.periodTo))}</span>` : ""}</p>
      </div>
      <div class="dialog-form-grid">${externalMain({ externalNetTotal: String(billing.preparedNetTotal ?? "").replace(".", ",") })}</div>
      ${differenceMarkup}
      ${moreSection(externalMore())}
      <p class="field-error" data-dialog-error hidden></p>`;
    differenceField(form, () => billing.preparedNetTotal, billing.roundingTolerance ?? "0.05", "", { kindOf: () => billing.kind });
    Calight.createDialog({
      title: "Rechnung erfassen",
      form,
      wide: true,
      submitLabel: "Rechnung erfassen",
      discardMessage: "Die Erfassung abbrechen?",
      initialFocus: "[name=externalNumber]",
      submit: async () => {
        const fields = { version: billing.version, ...readExternal(form), ...readDifference(form) };
        const result = await withConfirmation((confirm) => send(`/api/billings/${encodeURIComponent(billing.id)}/book`, { ...fields, confirm }, { file: fileOf(form) }));
        onDone?.(result);
      },
    });
  }

  /** Berichtigung falsch übertragener Referenzdaten: Begründung Pflicht, Verlauf mit Vorher/Nachher. */
  function correctDialog(billing, { onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `<p class="muted">Nur für Übertragungsfehler. Fachliche Änderungen der Rechnung (z. B. Gutschrift, Storno) werden in der Buchhaltungssoftware als eigener Beleg erstellt. Die bisherigen Werte bleiben im Verlauf sichtbar.</p>
      <div class="dialog-form-grid">${externalMain(billing, { fileLabel: "Neues Rechnungs-PDF (optional, ersetzt das bisherige)" })}</div>
      ${billing.preparedNetTotal !== null ? differenceMarkup : '<input type="hidden" name="differenceReason">'}
      ${moreSection(externalMore(billing), { open: Boolean(billing.externalGrossTotal || billing.externalReference || billing.cumulativeNetTotal) })}
      ${field("Begründung der Berichtigung", '<textarea name="reason" rows="2" maxlength="500" required></textarea>', { required: true })}
      <p class="field-error" data-dialog-error hidden></p>`;
    if (billing.preparedNetTotal !== null) differenceField(form, () => billing.preparedNetTotal, billing.roundingTolerance, billing.differenceReason, { currentKind: billing.differenceKind, kindOf: () => billing.kind });
    Calight.createDialog({
      title: "Referenzdaten berichtigen",
      form,
      wide: true,
      submitLabel: "Berichtigen",
      discardMessage: "Die Berichtigung abbrechen?",
      initialFocus: "[name=externalNumber]",
      submit: async () => {
        const reason = form.elements.reason.value.trim();
        if (!reason) throw new Error("Bitte die Berichtigung begründen.");
        const result = await send(`/api/billings/${encodeURIComponent(billing.id)}/correct`, { version: billing.version, ...readExternal(form),
          ...readDifference(form), reason }, { file: fileOf(form) });
        onDone?.(result);
      },
    });
  }

  /** Vorbereitete Abrechnung verwerfen (Nummer und Verlauf bleiben erhalten). */
  function discardDialog(billing, { onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `<p>Die Abrechnung ${esc(billing.number)} wird verworfen. Die Nummer bleibt vergeben und der Vorgang im Verlauf sichtbar.</p>
      ${field("Begründung", '<textarea name="reason" rows="2" maxlength="500" required></textarea>', { required: true })}
      <p class="field-error" data-dialog-error hidden></p>`;
    Calight.createDialog({
      title: "Abrechnung verwerfen",
      form,
      submitLabel: "Verwerfen",
      discardMessage: "Abbrechen?",
      initialFocus: "[name=reason]",
      submit: async () => {
        const reason = form.elements.reason.value.trim();
        if (!reason) throw new Error("Bitte begründen, warum die Abrechnung verworfen wird.");
        onDone?.(await api(`/api/billings/${encodeURIComponent(billing.id)}/discard`, { method: "POST", body: { version: billing.version, reason } }));
      },
    });
  }

  /** Rechnungsdifferenz nachträglich einordnen (z. B. ungeklärte Bestandsdifferenz); Betrag bleibt unverändert. */
  function classifyDifferenceDialog(billing, { onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `${facts([["Vorbereitet netto", esc(money(billing.preparedNetTotal))], ["Rechnungsbetrag netto", esc(money(billing.externalNetTotal))],
        ["Bisherige Einordnung", esc(billing.differenceKindLabel || "Nicht eingeordnet")]])}
      <input type="hidden" name="externalNetTotal" value="${esc(String(billing.externalNetTotal ?? "").replace(".", ","))}">
      ${differenceMarkup}
      ${field("Begründung der Einordnung", '<textarea name="reason" rows="2" maxlength="500" required></textarea>', { required: true })}
      <p class="field-error" data-dialog-error hidden></p>`;
    differenceField(form, () => billing.preparedNetTotal, billing.roundingTolerance ?? "0.05", billing.differenceReason, { currentKind: billing.differenceKind, kindOf: () => billing.kind });
    Calight.createDialog({
      title: "Differenz einordnen", form, submitLabel: "Einordnen", discardMessage: "Die Einordnung abbrechen?", initialFocus: "[name=differenceKind]",
      submit: async () => {
        const reason = form.elements.reason.value.trim();
        if (!reason) throw new Error("Bitte die Einordnung begründen.");
        onDone?.(await api(`/api/billings/${encodeURIComponent(billing.id)}/difference`, { method: "POST", body: { version: billing.version, ...readDifference(form), reason } }));
      },
    });
  }

  /**
   * Rechnungstext für die externe Rechnung (Phase 5.7.2): Vorschlag aus den Abrechnungsdaten, vor dem Kopieren
   * anpassbar (nicht gespeichert). Bezeichnung, Beschreibung und Nettobetrag einzeln kopierbar; der Betrag ohne
   * Währungszeichen und Tausendertrennzeichen für die direkte Eingabe.
   */
  async function invoiceTextDialog(billing) {
    const url = (variant) => `/api/billings/${encodeURIComponent(billing.id)}/statement-text${variant ? `?variant=${encodeURIComponent(variant)}` : ""}`;
    let text = await api(url(billing.statement?.defaultVariant));
    const form = document.createElement("form");
    form.className = "form-stack invoice-text";
    form.noValidate = true;
    const copyButton = (name, label) => `<button class="button button-light button-small" type="button" data-copy-field="${name}" data-icon="copy" title="${esc(label)} kopieren">Kopieren</button>`;
    const variants = Object.entries(text.variants || {});
    form.innerHTML = `${variants.length ? field("Grundlage", `<select name="variant">${variants.map(([value, label]) => `<option value="${esc(value)}"${value === text.variant ? " selected" : ""}>${esc(label)}</option>`).join("")}</select>`,
        { hint: "Passend zur beigefügten Leistungsaufstellung wählen." }) : ""}
      <p class="muted">Vorschlag aus den Abrechnungsdaten. Vor dem Kopieren anpassbar; Änderungen werden nicht gespeichert.</p>
      ${field("Bezeichnung", `<div class="copy-field"><input name="title" maxlength="300">${copyButton("title", "Bezeichnung")}</div>`)}
      ${field("Beschreibung", `<div class="copy-field"><textarea name="description" rows="9"></textarea>${copyButton("description", "Beschreibung")}</div>`)}
      ${field("Betrag netto", `<div class="copy-field"><input name="amount" readonly aria-readonly="true">${copyButton("amount", "Betrag")}</div>`, { hint: "Berechneter Betrag dieser Aufstellung; ohne Währungszeichen und Tausendertrennzeichen." })}
      <p class="muted small">Arbeitshilfe: Ob eine zusammengefasste Rechnungsposition im Einzelfall genügt, ist im Rechnungsprogramm zu prüfen; Umsatzsteuer und Pflichtangaben entstehen dort.</p>
      <p class="field-error" data-dialog-error hidden></p>`;
    const fill = () => {
      form.elements.title.value = text.title;
      form.elements.description.value = text.description;
      form.elements.amount.value = text.amountPlain;
      const hint = form.elements.amount.closest("label")?.querySelector("small");
      if (hint) hint.textContent = `Berechneter Betrag dieser Aufstellung (${text.amount}); nicht änderbar, ohne Währungszeichen und Tausendertrennzeichen.`;
    };
    fill();
    form.addEventListener("change", async (event) => {
      if (event.target.name !== "variant") return;
      try {
        text = await api(url(event.target.value));
        fill();
      } catch (exception) {
        const error = form.querySelector("[data-dialog-error]");
        error.textContent = exception.message;
        error.hidden = false;
      }
    });
    form.addEventListener("click", async (event) => {
      const button = event.target.closest("[data-copy-field]");
      if (!button) return;
      try {
        await Calight.copyText(form.elements[button.dataset.copyField].value);
        button.classList.add("is-copied");
        button.textContent = "Kopiert";
        setTimeout(() => { button.classList.remove("is-copied"); button.textContent = "Kopieren"; }, 1500);
      } catch (exception) {
        Calight.notify(form.querySelector("[data-dialog-error]"), exception.message);
      }
    });
    form.addEventListener("submit", (event) => event.preventDefault());
    CalightModal.open({ title: "Rechnungstext", content: form, context: [billing.number, billing.kindLabel].filter(Boolean).join(" · "), actions: [{ label: "Schließen", value: null }] });
  }

  // --- Eigene Rechnung (Phase 5.7.3, optional; Gestaltung 5.7.3.1) ---------------
  /**
   * Rechnung zu einer vorbereiteten Abrechnung erstellen. Gruppiert in Rechnung, Leistung und Steuer;
   * Summenübersicht vom Server (dieselbe Berechnung wie bei der Erstellung); Fehler am betroffenen Feld,
   * sobald die Eingabe gültig ist, verschwinden sie. Die Aktionsleiste bleibt sichtbar: links PDF-Vorschau
   * (ENTWURF, ohne Nummer), rechts Abbrechen und Rechnung erstellen (mit bewusster Bestätigung).
   * Die serverseitige Prüfung bleibt vollständig erhalten; steuerlich eingeordnet wird nichts automatisch.
   */
  async function invoiceDialog(billing, { onDone }) {
    const data = await api(`/api/billings/${encodeURIComponent(billing.id)}/invoice-form`);
    const form = document.createElement("form");
    form.className = "invoice-dialog";
    form.noValidate = true;
    const options = (entries, selected) => Object.entries(entries).map(([value, label]) => `<option value="${esc(value)}"${value === selected ? " selected" : ""}>${esc(label)}</option>`).join("");
    const fieldError = (name) => `<small class="field-error invoice-field-error" data-error-for="${esc(name)}" hidden></small>`;
    const singleDay = !data.serviceTo || data.serviceTo === data.serviceFrom;
    const recipientAddress = data.recipient.addressLines.filter(Boolean).join(", ");
    const deductions = data.deductions.length ? `<section class="invoice-group span-all"><h3>Verrechnete Abschläge</h3>
        <p class="muted invoice-group-hint">Abgezogen werden nur tatsächlich vereinnahmte Abschläge – bitte je Abschlag den Zahlungseingang bestätigen.</p>
        <div class="invoice-deductions">${data.deductions.map((entry) => `<div class="invoice-deduction" data-deduction="${esc(entry.lineId)}">
          <div class="invoice-deduction-doc"><strong>${esc(entry.document)}</strong><small class="muted">verrechnet ${esc(money(entry.net))} netto${entry.invoiceGross ? ` · Rechnung ${esc(money(entry.invoiceGross))} brutto` : ""}</small></div>
          <select name="receiptStatus" data-line="${esc(entry.lineId)}" aria-label="Zahlungseingang ${esc(entry.document)}"><option value="">Zahlungseingang wählen</option><option value="full">Vollständig bezahlt</option><option value="partial">Teilweise bezahlt</option><option value="none">Nicht bezahlt</option></select>
          <input name="receiptAmount" data-line="${esc(entry.lineId)}" inputmode="decimal" placeholder="Eingang brutto" hidden aria-label="Eingegangener Betrag brutto">
          <small class="field-error invoice-field-error span-row" data-error-for="receipt:${esc(entry.lineId)}" hidden></small>
        </div>`).join("")}</div></section>` : "";
    form.innerHTML = `
      <div class="invoice-head span-all">
        <p><strong>${esc(data.label)}</strong> <span class="muted">zu ${esc(data.billingNumber)}</span></p>
        <span class="invoice-number-preview" title="Wird erst beim Erstellen vergeben">Nr. ${esc(data.numberPreview)} <small>Vorschau</small></span>
      </div>
      ${data.issuerMissing.length ? `<p class="notice notice-warning span-all">Für eine Rechnung fehlen Unternehmensangaben: ${esc(data.issuerMissing.join(", "))}. Bitte unter Einstellungen → Unternehmen ergänzen.</p>` : ""}
      <label class="span-all"><span class="field-label">Bezeichnung <span aria-hidden="true">*</span></span><input name="title" maxlength="200" value="${esc(data.title)}">${fieldError("title")}</label>

      <section class="invoice-group">
        <h3>Rechnung</h3>
        <div class="invoice-recipient"><span class="field-label">Empfänger</span><strong>${esc(data.recipient.name)}</strong>${recipientAddress ? `<span class="muted">${esc(recipientAddress)}</span>` : ""}${data.recipient.number ? `<small class="muted">Kunden-Nr. ${esc(data.recipient.number)}</small>` : ""}</div>
        <div class="invoice-row">
          <label><span class="field-label">Rechnungsdatum <span aria-hidden="true">*</span></span><input name="invoiceDate" type="date" value="${esc(data.invoiceDate)}">${fieldError("invoiceDate")}</label>
          <label><span class="field-label">Zahlungsziel</span><span class="input-suffix"><input name="paymentDays" type="number" min="0" max="365" value="${esc(String(data.paymentDays))}"><span>Tage</span></span>${fieldError("paymentDays")}</label>
        </div>
      </section>

      <section class="invoice-group">
        <h3>Leistung</h3>
        <div class="invoice-row">
          <label><span class="field-label" data-from-label>${singleDay ? "Leistungsdatum" : "Beginn"} <span aria-hidden="true">*</span></span><input name="serviceFrom" type="date" value="${esc(data.serviceFrom ?? "")}"></label>
          <label data-service-to${singleDay ? " hidden" : ""}><span class="field-label">Ende</span><input name="serviceTo" type="date" value="${esc(singleDay ? "" : data.serviceTo ?? "")}"></label>
        </div>
        <label class="check-inline"><input type="checkbox" name="singleDay"${singleDay ? " checked" : ""}> Einzelner Leistungstag</label>
        ${fieldError("service")}
        ${data.periodSources.length ? `<small class="muted">Aus ${esc(data.periodSources.join(" · "))}</small>` : ""}
        ${data.periodHints.map((hint) => `<small class="invoice-hint">${esc(hint)}</small>`).join("")}
      </section>

      <section class="invoice-group span-all">
        <h3>Steuer</h3>
        <div class="invoice-tax">
          <fieldset class="invoice-choice"><legend class="field-label">Rechnungsempfänger ist <span aria-hidden="true">*</span></legend>
            ${Object.entries(data.recipientTypes).map(([value, label]) => `<label class="check-inline"><input type="radio" name="recipientType" value="${esc(value)}" > ${esc(label)}</label>`).join("")}
            ${fieldError("recipientType")}
          </fieldset>
          <label><span class="field-label">Steuerliche Behandlung</span><select name="taxMode">${options(data.taxModes, data.taxMode)}</select>${fieldError("taxMode")}</label>
          <label data-vat-rate><span class="field-label">Umsatzsteuer</span><span class="input-suffix"><input name="vatRate" inputmode="decimal" value="${esc(String(data.vatRate).replace(".", ","))}"><span>%</span></span>${fieldError("vatRate")}</label>
          <label data-vat-id hidden><span class="field-label">USt-IdNr. des Empfängers</span><input name="recipientVatId" maxlength="40" autocomplete="off" placeholder="optional"></label>
        </div>
        <small class="muted" data-tax-hint hidden></small>
      </section>

      ${deductions}

      <section class="invoice-summary span-all" aria-live="polite" data-invoice-summary></section>

      <details class="billing-more invoice-more span-all"><summary>Weitere Angaben (optional)</summary>
        <div class="invoice-more-grid">
          ${field("Einleitung", `<textarea name="introText" rows="3">${esc(data.introText)}</textarea>`)}
          ${field("Schlusstext", `<textarea name="closingText" rows="3">${esc(data.closingText)}</textarea>`)}
          ${field("Zahlungsbedingungen", `<textarea name="paymentTerms" rows="3">${esc(data.paymentTerms)}</textarea>`)}
          ${field("Hinweise", `<textarea name="notes" rows="3">${esc(data.notes)}</textarea>`)}
          ${field("PDF-Vorlage", `<select name="layout">${options(data.layouts, data.layout)}</select>`)}
          <label class="check-inline"><input type="checkbox" name="showLongTexts"${data.showLongTexts ? " checked" : ""}> Positionslangtexte anzeigen</label>
        </div>
      </details>

      <p class="invoice-einvoice span-all"><span aria-hidden="true">ⓘ</span> ${esc(data.eInvoiceNote)}</p>
      <p class="field-error span-all" data-dialog-error hidden></p>`;

    const el = form.elements;
    const $ = (selector) => form.querySelector(selector);
    const setError = (name, text) => {
      const target = form.querySelector(`[data-error-for="${CSS.escape(name)}"]`);
      if (!target) return;
      target.textContent = text || "";
      target.hidden = !text;
    };
    const recipientType = () => form.querySelector("[name=recipientType]:checked")?.value ?? "";
    const receiptLines = () => [...form.querySelectorAll("[name=receiptStatus]")];
    const receiptAmount = (line) => form.querySelector(`[name=receiptAmount][data-line="${CSS.escape(line)}"]`);

    // Unzulässige Kombinationen gar nicht erst anbieten: § 13b nur bei Unternehmern, USt-IdNr. nur bei Unternehmern.
    const applyRules = () => {
      const consumer = recipientType() === "consumer";
      const reverse = el.taxMode.querySelector('option[value="reverse_charge"]');
      if (reverse) {
        reverse.disabled = consumer;
        if (consumer && el.taxMode.value === "reverse_charge") el.taxMode.value = "standard";
      }
      $("[data-vat-id]").hidden = recipientType() !== "business";
      const standard = el.taxMode.value === "standard";
      $("[data-vat-rate]").hidden = !standard;
      const hint = $("[data-tax-hint]");
      hint.hidden = standard;
      hint.textContent = el.taxMode.value === "reverse_charge"
        ? "Ohne Umsatzsteuerausweis, mit Hinweis „Steuerschuldnerschaft des Leistungsempfängers“. Ob § 13b UStG anwendbar ist, prüfen Sie bitte selbst."
        : "Ohne Umsatzsteuerausweis, mit Hinweis auf § 19 UStG.";
      const single = el.singleDay.checked;
      $("[data-service-to]").hidden = single;
      $("[data-from-label]").firstChild.textContent = single ? "Leistungsdatum " : "Beginn ";
      if (single) el.serviceTo.value = "";
      receiptLines().forEach((select) => { receiptAmount(select.dataset.line).hidden = select.value !== "partial"; });
    };

    // Feldprüfung im Dialog (ergänzend; maßgeblich bleibt der Server). touched: nur bereits bearbeitete Felder melden.
    const touched = new Set();
    const validate = (all = false) => {
      const show = (name, text) => { if (all || touched.has(name)) setError(name, text); else if (!text) setError(name, ""); };
      const problems = {};
      if (!el.title.value.trim()) problems.title = "Bitte eine Bezeichnung angeben.";
      if (!el.invoiceDate.value) problems.invoiceDate = "Bitte das Rechnungsdatum angeben.";
      else if (el.invoiceDate.value > today()) problems.invoiceDate = "Das Rechnungsdatum darf nicht in der Zukunft liegen.";
      const days = Number(el.paymentDays.value);
      if (el.paymentDays.value === "" || !Number.isInteger(days) || days < 0 || days > 365) problems.paymentDays = "0 bis 365 Tage.";
      if (!el.serviceFrom.value) problems.service = "Bitte das Leistungsdatum bzw. den Leistungszeitraum angeben.";
      else if (!el.singleDay.checked && el.serviceTo.value && el.serviceTo.value < el.serviceFrom.value) problems.service = "Das Ende liegt vor dem Beginn.";
      if (!recipientType()) problems.recipientType = "Bitte angeben, ob der Empfänger Unternehmer bzw. juristische Person oder Privatperson ist.";
      if (el.taxMode.value === "standard" && !/^(0|[1-9]\d?)([.,]\d{1,2})?$/.test(el.vatRate.value.trim()) || el.taxMode.value === "standard" && Number(amountInput(el.vatRate.value)) <= 0) {
        problems.vatRate = "Bitte einen Satz über 0 % angeben.";
      }
      for (const name of ["title", "invoiceDate", "paymentDays", "service", "recipientType", "vatRate"]) show(name, problems[name] ?? "");
      receiptLines().forEach((select) => {
        const key = `receipt:${select.dataset.line}`;
        let text = summaryIssues[select.dataset.line] ?? "";
        if (!select.value) text = "Bitte den Zahlungseingang bestätigen.";
        else if (select.value === "partial" && !/^\d+([.,]\d{1,2})?$/.test(amountInput(receiptAmount(select.dataset.line).value))) text = "Bitte den eingegangenen Betrag (brutto) angeben.";
        if (text) problems[key] = text;
        show(key, text);
      });
      return problems;
    };

    // Summenübersicht vom Server (dieselbe Berechnung wie bei der Erstellung).
    let summaryIssues = {};
    let summaryRequest = 0;
    let summaryTimer = null;
    const summaryBox = $("[data-invoice-summary]");
    const renderSummary = (result) => {
      if (!result.valid) {
        summaryBox.innerHTML = `<p class="muted">${esc(result.error || "Rechnungsbetrag wird nach gültiger Eingabe angezeigt.")}</p>`;
        return;
      }
      const standard = result.taxMode === "standard";
      const line = (label, value, cls = "") => `<div class="invoice-summary-row ${cls}"><span>${esc(label)}</span><span>${esc(money(value))}</span></div>`;
      let html = "";
      if (result.settlement) {
        // Schlussrechnung mit Verrechnung: Gesamtleistung und jeder Abzug mit Netto (und Steuer), dann Zahlbetrag.
        html += `<table class="invoice-settlement"><thead><tr><th></th><th>Netto</th>${standard ? `<th>USt</th><th>Brutto</th>` : ""}</tr></thead><tbody>`
          + result.rows.slice(0, -1).map((row) => `<tr class="${row.style === "subtotal" ? "is-subtotal" : ""}"><td>${esc(row.label)}</td><td>${esc(money(row.net))}</td>${standard ? `<td>${esc(money(row.tax))}</td><td>${esc(money(row.gross))}</td>` : ""}</tr>`).join("")
          + "</tbody></table>";
      }
      const label = result.settlement ? "Zahlbetrag" : "Rechnungsbetrag";
      html += standard
        ? line(`${label} netto`, result.net) + line(result.taxLabel, result.tax) + line(`${label} brutto`, result.gross, "is-total")
        : line(label, result.net, "is-total") + `<p class="muted invoice-summary-note">${esc(result.taxNote)}</p>`;
      summaryBox.innerHTML = html;
      summaryIssues = result.issues ?? {};
      if (summaryIssues.general) summaryBox.insertAdjacentHTML("beforeend", `<p class="invoice-hint">${esc(summaryIssues.general)}</p>`);
    };
    renderSummary({ ...data.totals });
    const refreshSummary = () => {
      clearTimeout(summaryTimer);
      summaryTimer = setTimeout(async () => {
        const request = ++summaryRequest;
        try {
          const result = await send(`/api/billings/${encodeURIComponent(billing.id)}/invoice-totals`, {
            taxMode: el.taxMode.value, vatRate: amountInput(el.vatRate.value), deductionReceipts: fields().deductionReceipts });
          if (request !== summaryRequest) return;
          renderSummary(result);
          validate();
        } catch (exception) {
          if (request === summaryRequest) summaryBox.innerHTML = `<p class="field-error">${esc(exception.message)}</p>`;
        }
      }, 250);
    };

    const fields = () => {
      const receipts = {};
      receiptLines().forEach((select) => {
        receipts[select.dataset.line] = { status: select.value, amount: amountInput(receiptAmount(select.dataset.line).value) };
      });
      return {
        invoiceDate: el.invoiceDate.value, title: el.title.value.trim(), serviceFrom: el.serviceFrom.value, serviceTo: el.singleDay.checked ? "" : el.serviceTo.value,
        recipientType: recipientType(), taxMode: el.taxMode.value, vatRate: amountInput(el.vatRate.value), paymentDays: el.paymentDays.value,
        recipientVatId: recipientType() === "business" ? el.recipientVatId.value.trim() : "", introText: el.introText.value, paymentTerms: el.paymentTerms.value, notes: el.notes.value,
        closingText: el.closingText.value, layout: el.layout.value, showLongTexts: el.showLongTexts.checked, deductionReceipts: receipts,
      };
    };
    const fieldKey = (target) => (target.name === "serviceFrom" || target.name === "serviceTo" || target.name === "singleDay" ? "service"
      : target.name === "receiptStatus" || target.name === "receiptAmount" ? `receipt:${target.dataset.line}` : target.name);
    const onEdit = (event) => {
      touched.add(fieldKey(event.target));
      if (event.target.name === "serviceTo" && event.target.value && event.target.value === el.serviceFrom.value) el.singleDay.checked = true;
      applyRules();
      validate();
      $("[data-dialog-error]").hidden = true;
      if (["taxMode", "vatRate", "recipientType", "receiptStatus", "receiptAmount"].includes(event.target.name)) refreshSummary();
    };
    form.addEventListener("input", onEdit);
    form.addEventListener("change", onEdit);
    applyRules();

    const showError = (text) => {
      const error = $("[data-dialog-error]");
      error.textContent = text;
      error.hidden = !text;
    };
    const firstProblem = (problems) => {
      const key = Object.keys(problems)[0];
      if (!key) return false;
      form.querySelector(`[data-error-for="${CSS.escape(key)}"]`)?.closest("label, fieldset, .invoice-deduction, section")?.scrollIntoView({ block: "center", behavior: "smooth" });
      return true;
    };
    // PDF-Vorschau: Wasserzeichen ENTWURF, keine Nummer, nichts gespeichert.
    const preview = async () => {
      showError("");
      const target = window.open("", "_blank");
      try {
        const response = await fetch(`/api/billings/${encodeURIComponent(billing.id)}/invoice-preview`, { method: "POST", credentials: "same-origin",
          headers: { "X-CSRF-Token": csrf(), "Content-Type": "application/json", Accept: "application/pdf, application/json" }, body: JSON.stringify(fields()) });
        if (!response.ok) {
          const result = await response.json().catch(() => ({}));
          throw new Error((Array.isArray(result.details) ? result.details.join(" ") : "") || result.error || `Vorschau fehlgeschlagen (HTTP ${response.status}).`);
        }
        const url = URL.createObjectURL(await response.blob());
        if (target) target.location.href = url;
        else location.assign(url);
        setTimeout(() => URL.revokeObjectURL(url), 60000);
      } catch (exception) {
        target?.close();
        showError(exception.message);
      }
      return false;
    };
    Calight.createDialog({
      title: "Rechnung erstellen",
      form,
      size: "invoice",
      submitLabel: "Rechnung erstellen",
      discardMessage: "Die Rechnungserstellung abbrechen? Es wurde nichts gespeichert.",
      initialFocus: "[name=recipientType]",
      extraActions: [{ label: "PDF-Vorschau", start: true, icon: "eye", onClick: () => preview() }],
      submit: async () => {
        if (firstProblem(validate(true))) throw new Error("Bitte die markierten Angaben prüfen.");
        const values = fields();
        const ok = await CalightModal.confirm({
          title: "Rechnung verbindlich erstellen",
          content: "Die Rechnung erhält jetzt eine fortlaufende Rechnungsnummer, alle Angaben werden festgeschrieben und das PDF wird archiviert. Danach ist sie nur noch über eine Rechnungskorrektur bzw. ein Storno änderbar.",
          confirmLabel: "Verbindlich erstellen",
        });
        if (!ok) throw new Error("Abgebrochen. Es wurde nichts gespeichert.");
        const result = await withConfirmation((confirm) => send(`/api/billings/${encodeURIComponent(billing.id)}/invoice`, { ...values, confirmIssue: true, confirm }));
        onDone?.(result);
      },
    });
  }

  globalThis.CalightBilling = Object.freeze({ href, money, amountInput, statusBadge, flags, amount, amountText, amountHtml, numberLabel, period, send,
    withConfirmation, field, facts, recipientHtml, today, recordDialog, newDraftDialog, bookDialog, correctDialog, discardDialog, classifyDifferenceDialog,
    reportTable, bindReportSelection, selectedReports, reportBillingBadge, reportPeriod, quantityText, billReports, allocationDialog, workReportHref, invoiceTextDialog, invoiceDialog });
})();
