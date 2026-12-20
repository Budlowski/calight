// Abrechnungen (Phase 5.2, überarbeitet in 5.2.1): gemeinsame Darstellung und Dialoge für
// Übersicht, Abrechnungsseite und den Auftragsreiter „Abrechnung“. Calight erzeugt keine externen
// Rechnungsnummern; erfasst werden Rechnungen aus beliebiger Buchhaltungssoftware oder manuell
// erstellte Rechnungen. Kennzahlen stammen ausschließlich vom Server (BillingCalculator).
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
    billing.status === "booked" && billing.unassigned ? '<span class="status-badge status-billing-flag" title="Betrag ohne Leistungszuordnung">Ohne Leistungszuordnung</span>' : "",
    billing.status === "booked" && !billing.hasFile ? '<span class="status-badge status-billing-muted">Ohne PDF</span>' : "",
    billing.recordedAfterClosure ? '<span class="status-badge status-billing-muted" title="Nach dem kaufmännischen Abschluss nacherfasst">Nach Abschluss erfasst</span>' : "",
  ].join("");
  /** Maßgeblicher Betrag: erfasster Rechnungsbetrag, sonst vorbereiteter bzw. Entwurfsbetrag. */
  const amount = (billing) => billing.externalNetTotal ?? billing.preparedNetTotal ?? billing.draftNetTotal;
  /** Entwürfe ohne Positionen zeigen keinen Pseudo-Betrag; tatsächliche 0,00 € bleiben sichtbar. */
  const emptyDraft = (billing) => billing.status === "draft" && !billing.lineCount;
  const amountText = (billing) => (emptyDraft(billing) ? "Keine Positionen" : money(amount(billing)));
  const amountHtml = (billing) => (emptyDraft(billing) ? '<span class="muted">Keine Positionen</span>' : esc(money(amount(billing))));
  const numberLabel = (billing) => billing.number || "Entwurf";
  const period = (from, to) => (from || to ? `${from ? format.date(from) : "…"} – ${to ? format.date(to) : "…"}` : "");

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
      ${field("Externe Referenz", `<input name="externalReference" maxlength="200" autocomplete="off" value="${esc(values.externalReference ?? "")}">`, { hint: "z. B. Belegkennung in der Buchhaltungssoftware" })}`;
  const moreSection = (content, { open = false } = {}) =>
    `<details class="billing-more"${open ? " open" : ""}><summary>Weitere Angaben (optional)</summary><div class="dialog-form-grid">${content}</div></details>`;

  const readExternal = (form) => ({
    externalNumber: form.elements.externalNumber.value.trim(),
    externalDate: form.elements.externalDate.value,
    externalNetTotal: amountInput(form.elements.externalNetTotal.value),
    externalGrossTotal: amountInput(form.elements.externalGrossTotal.value),
    externalReference: form.elements.externalReference.value.trim(),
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
      ? '<small class="billing-hint">Nur eine Lieferadresse hinterlegt – Anschrift bitte bewusst wählen.</small>'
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
      order.projectName ? ["Objekt", esc(order.projectNumber ? `${order.projectNumber} · ${order.projectName}` : order.projectName)] : null,
      ["Kaufmännischer Status", esc(context.closureLabel || summary.state.label)],
    ];
    if (mode === "draft") {
      if (summary.currentContractNetTotal !== null) rows.push(["Auftragssumme netto", esc(money(summary.currentContractNetTotal))]);
      if (booked.length) {
        rows.push(["Bereits berechnet", `${esc(money(summary.invoicedNetTotal))}<small>${esc(format.count(booked.length, "Rechnung", "Rechnungen"))}${summary.invoicedComplete ? "" : " · bekannte Teilsumme"}</small>`]);
      }
      if (summary.counts.prepared) rows.push(["Zur Abrechnung vorbereitet", esc(money(summary.preparedNetTotal))]);
      const reports = context.workReports;
      if (reports?.evaluatedCount) {
        rows.push(["Bewertete Rapporte", `${esc(money(reports.evaluatedNetTotal))}<small>${esc(format.count(reports.evaluatedCount, "Rapport", "Rapporte"))} · werden nicht automatisch übernommen</small>`]);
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

  // --- Abrechnung vorbereiten ------------------------------------------------
  /**
   * Neue Abrechnung vorbereiten (Entwurf ohne Nummer). Nach der Auftragswahl zeigt der Dialog den
   * Auftragskontext sowie bestehende Entwürfe und vorbereitete Abrechnungen; die Bezeichnung wird
   * aus dem Auftrag vorbelegt. Hier setzt in Phase 5.4 die Auswahl abrechenbarer Rapport- und
   * Aufmaßleistungen an (docs/BILLING_CONCEPT.md, Abschnitt 20).
   */
  function newDraftDialog({ order = null, context = null, kinds, onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `
      ${orderField(order)}
      <div class="billing-dialog-context" data-context hidden></div>
      <div class="dialog-form-grid">
        ${field("Belegart", `<select name="kind">${kindOptions(kinds)}</select>`, { required: true })}
        <label data-amount hidden><span class="field-label">Abschlagsbetrag netto</span><input name="amount" inputmode="decimal" placeholder="0,00"></label>
        ${field("Bezeichnung", '<input name="title" maxlength="200" autocomplete="off" placeholder="Leer = Auftragsbezeichnung">', { span: true })}
      </div>
      <p class="field-error" data-dialog-error hidden></p>`;
    let creatable = true;
    let titleTouched = false;
    form.elements.title.addEventListener("input", () => (titleTouched = true));
    const sync = () => (form.querySelector("[data-amount]").hidden = form.elements.kind.value !== "progress");
    form.elements.kind.addEventListener("change", sync);
    sync();
    const box = form.querySelector("[data-context]");
    const show = contextLoader(form, context, (data) => {
      box.hidden = !data;
      creatable = !data || data.permissions.create;
      if (!data) {
        box.innerHTML = "";
        return;
      }
      if (!titleTouched) form.elements.title.value = data.order.title;
      const drafts = data.billings.filter((billing) => billing.status === "draft");
      const prepared = data.billings.filter((billing) => billing.status === "prepared");
      box.innerHTML = `${contextHtml(data, "draft")}
        ${data.permissions.create ? "" : '<p class="notice notice-warning">Für diesen Auftrag können keine neuen Abrechnungen angelegt werden (kaufmännisch abgeschlossen, Modul deaktiviert oder keine Berechtigung).</p>'}
        ${drafts.length && data.permissions.create ? '<p class="notice">Es gibt bereits einen Entwurf zu diesem Auftrag. Bitte möglichst diesen weiterbearbeiten; ein weiterer Entwurf bleibt möglich.</p>' : ""}
        ${billingLinks(drafts, "Bestehende Entwürfe")}${billingLinks(prepared, "Bereits vorbereitet")}`;
    });
    orderSearch(form, show);
    if (order) show(order.id);
    Calight.createDialog({
      title: "Abrechnung vorbereiten",
      form,
      wide: true,
      submitLabel: "Entwurf anlegen",
      discardMessage: "Das Anlegen abbrechen?",
      initialFocus: order ? "[name=kind]" : "[data-order-search]",
      submit: async () => {
        if (!form.elements.orderId.value) throw new Error("Bitte einen Auftrag auswählen.");
        if (!creatable) throw new Error("Für diesen Auftrag können keine neuen Abrechnungen angelegt werden.");
        const billing = await api("/api/billings", { method: "POST", body: { orderId: form.elements.orderId.value, kind: form.elements.kind.value,
          title: form.elements.title.value.trim(), amount: amountInput(form.elements.amount.value) } });
        onDone?.(billing);
      },
    });
  }

  // --- Bestehende Rechnung erfassen -----------------------------------------
  const differenceMarkup = `<div class="notice notice-warning form-stack" data-difference hidden>
      <p>Der Rechnungsbetrag weicht vom vorbereiteten Betrag ab: <strong data-difference-amount></strong></p>
      ${field("Begründung der Differenz", '<input name="differenceReason" maxlength="500" autocomplete="off" placeholder="z. B. Rundungsdifferenz, Nachlass, Nachberechnung">', { required: true })}
    </div>`;

  /** Differenzfeld [E5]: erscheint, sobald der Rechnungsbetrag vom vorbereiteten Betrag abweicht. */
  function differenceField(form, preparedOf, tolerance, current = "") {
    const box = form.querySelector("[data-difference]");
    const sync = () => {
      const prepared = preparedOf();
      const net = amountInput(form.elements.externalNetTotal.value);
      const differs = prepared !== null && prepared !== undefined && net !== "" && !Number.isNaN(Number(net)) && Number(net).toFixed(2) !== Number(prepared).toFixed(2);
      box.hidden = !differs;
      form.elements.differenceReason.required = differs;
      if (differs) {
        const diff = Number(net) - Number(prepared);
        box.querySelector("[data-difference-amount]").textContent = `${diff > 0 ? "+" : ""}${format.money(diff)} gegenüber ${format.money(prepared)}`;
        if (form.elements.differenceReason.value === "" && Math.abs(diff) <= Number(tolerance)) form.elements.differenceReason.value = "Rundungsdifferenz";
      }
    };
    form.elements.differenceReason.value = current;
    form.elements.externalNetTotal.addEventListener("input", sync);
    sync();
    return sync;
  }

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
    const difference = differenceField(form, () => selected()?.preparedNetTotal ?? null, tolerance);
    const applyChoice = () => {
      const billing = selected();
      form.querySelectorAll(`[${recordOnly}]`).forEach((element) => (element.hidden = Boolean(billing)));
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
    const show = contextLoader(form, context, (data) => {
      box.hidden = !data;
      prepared = data ? data.billings.filter((billing) => billing.status === "prepared") : [];
      tolerance = data?.roundingTolerance ?? tolerance;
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
            differenceReason: form.elements.differenceReason.value.trim(), confirm }, { file }))
          : await withConfirmation((confirm) => send("/api/billings/record", { orderId: form.elements.orderId.value, kind: form.elements.kind.value,
            title: form.elements.title.value.trim(), ...external, periodFrom: form.elements.periodFrom.value, periodTo: form.elements.periodTo.value,
            notes: form.elements.notes.value.trim(), confirm }, { file }));
        onDone?.(result);
      },
    });
  }

  // --- Rechnung zu einer vorbereiteten Abrechnung, Berichtigung, Verwerfen ----
  /** Externe Rechnung zu einer vorbereiteten Abrechnung erfassen. */
  function bookDialog(billing, { onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `${facts([
        ["Abrechnung", `${esc(billing.number)} · ${esc(billing.title)}`],
        ["Vorbereitet netto", esc(money(billing.preparedNetTotal))],
        period(billing.periodFrom, billing.periodTo) ? ["Leistungszeitraum", esc(period(billing.periodFrom, billing.periodTo))] : null,
      ])}
      <div class="dialog-form-grid">${externalMain({ externalNetTotal: String(billing.preparedNetTotal ?? "").replace(".", ",") })}</div>
      ${differenceMarkup}
      ${moreSection(externalMore())}
      <p class="field-error" data-dialog-error hidden></p>`;
    differenceField(form, () => billing.preparedNetTotal, billing.roundingTolerance ?? "0.05");
    Calight.createDialog({
      title: "Rechnung erfassen",
      form,
      wide: true,
      submitLabel: "Rechnung erfassen",
      discardMessage: "Die Erfassung abbrechen?",
      initialFocus: "[name=externalNumber]",
      submit: async () => {
        const fields = { version: billing.version, ...readExternal(form), differenceReason: form.elements.differenceReason.value.trim() };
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
      ${moreSection(externalMore(billing), { open: Boolean(billing.externalGrossTotal || billing.externalReference) })}
      ${field("Begründung der Berichtigung", '<textarea name="reason" rows="2" maxlength="500" required></textarea>', { required: true })}
      <p class="field-error" data-dialog-error hidden></p>`;
    if (billing.preparedNetTotal !== null) differenceField(form, () => billing.preparedNetTotal, billing.roundingTolerance, billing.differenceReason);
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
          differenceReason: form.elements.differenceReason.value.trim(), reason }, { file: fileOf(form) });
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

  globalThis.CalightBilling = Object.freeze({ href, money, amountInput, statusBadge, flags, amount, amountText, amountHtml, numberLabel, period, send,
    withConfirmation, field, facts, recipientHtml, today, recordDialog, newDraftDialog, bookDialog, correctDialog, discardDialog });
})();
