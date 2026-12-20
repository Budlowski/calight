// Abrechnungen (Phase 5.2): gemeinsame Darstellung und Dialoge für Übersicht, Abrechnungsseite
// und den Auftragsreiter „Abrechnung“. Calight erzeugt keine externen Rechnungsnummern; erfasst
// werden Rechnungen aus beliebiger Buchhaltungssoftware oder manuell erstellte Rechnungen.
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
  const numberLabel = (billing) => billing.number || "Entwurf";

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

  /** Vorgang senden; Warnungen ohne Sperre (409 requiresConfirmation) ausdrücklich bestätigen lassen. */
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

  const field = (label, control, { required = false, hint = "", span = false } = {}) =>
    `<label${span ? ' class="span-all"' : ""}><span class="field-label">${esc(label)}${required ? ' <span aria-hidden="true">*</span>' : ""}</span>${control}${hint ? `<small class="muted">${hint}</small>` : ""}</label>`;

  /** Felder einer externen Rechnung (anbieterneutral). */
  const externalFields = (values = {}, { withFile = true, fileLabel = "Rechnungs-PDF (optional)" } = {}) => `
    <div class="dialog-form-grid">
      ${field("Rechnungsnummer", `<input name="externalNumber" maxlength="100" autocomplete="off" required value="${esc(values.externalNumber ?? "")}">`, { required: true, hint: "Externe Belegnummer aus der Buchhaltungssoftware bzw. der Rechnung." })}
      ${field("Belegdatum", `<input name="externalDate" type="date" required value="${esc(values.externalDate ?? today())}">`, { required: true })}
      ${field("Rechnungsbetrag netto", `<input name="externalNetTotal" inputmode="decimal" required placeholder="0,00" value="${esc(values.externalNetTotal ?? "")}">`, { required: true })}
      ${field("Rechnungsbetrag brutto (optional)", `<input name="externalGrossTotal" inputmode="decimal" placeholder="0,00" value="${esc(values.externalGrossTotal ?? "")}">`)}
      ${field("Externe Referenz (optional)", `<input name="externalReference" maxlength="200" autocomplete="off" value="${esc(values.externalReference ?? "")}">`, { hint: "z. B. Belegkennung in der Buchhaltungssoftware" })}
      ${withFile ? field(fileLabel, '<input name="file" type="file" accept="application/pdf,image/jpeg,image/png,image/webp">') : ""}
    </div>`;
  const readExternal = (form) => ({
    externalNumber: form.elements.externalNumber.value.trim(),
    externalDate: form.elements.externalDate.value,
    externalNetTotal: amountInput(form.elements.externalNetTotal.value),
    externalGrossTotal: amountInput(form.elements.externalGrossTotal.value),
    externalReference: form.elements.externalReference.value.trim(),
  });
  const fileOf = (form) => form.elements.file?.files?.[0] ?? null;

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
        onChoose?.(order);
      },
      empty: "Kein passender Auftrag.",
    });
    input.addEventListener("input", () => (form.elements.orderId.value = ""));
  }
  const orderField = (order) => order
    ? `<input type="hidden" name="orderId" value="${esc(order.id)}"><p class="muted">Auftrag ${esc(order.number ?? "")}${order.title ? ` · ${esc(order.title)}` : ""}</p>`
    : `<input type="hidden" name="orderId">${field("Auftrag", '<input data-order-search autocomplete="off" placeholder="Auftragsnummer, Bezeichnung oder Kunde …"><div data-order-results hidden></div>', { required: true, span: true })}`;

  const kindOptions = (kinds, selected = "invoice") => Object.entries(kinds).map(([key, label]) => `<option value="${esc(key)}"${key === selected ? " selected" : ""}>${esc(label)}</option>`).join("");

  /**
   * Bestehende Rechnung nacherfassen (Ablauf B): wenige Pflichtangaben, Betrag ohne
   * Leistungszuordnung bzw. als Abschlagsbetrag. Die Auftragsbeschreibung wird nur angezeigt.
   */
  function recordDialog({ order = null, kinds, description = "", closedAt = null, kind = "invoice", onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `
      ${orderField(order)}
      ${closedAt ? `<p class="notice notice-warning">Der Auftrag ist kaufmännisch abgeschlossen (${esc(format.date(closedAt))}). Nacherfasst werden können nur Rechnungen bis zu diesem Datum; der Abschluss bleibt bestehen.</p>` : ""}
      ${description ? `<details class="billing-description"><summary>Auftragsbeschreibung (nur zur Information)</summary><p>${esc(description).replace(/\n/g, "<br>")}</p></details>` : ""}
      <div class="dialog-form-grid">
        ${field("Belegart", `<select name="kind">${kindOptions(kinds, kind)}</select>`, { required: true })}
        ${field("Bezeichnung (optional)", '<input name="title" maxlength="200" autocomplete="off" placeholder="Leer = Auftragsbezeichnung">')}
      </div>
      ${externalFields()}
      <div class="dialog-form-grid">
        ${field("Leistungszeitraum von (optional)", '<input name="periodFrom" type="date">')}
        ${field("Leistungszeitraum bis (optional)", '<input name="periodTo" type="date">')}
      </div>
      ${field("Bemerkung (optional)", '<textarea name="notes" rows="2" maxlength="2000"></textarea>')}
      <p class="muted">Der Betrag wird ohne Zuordnung zu einzelnen Leistungen gespeichert. Erfasste Rechnungen können nicht gelöscht, sondern nur mit Begründung berichtigt werden.</p>
      <p class="field-error" data-dialog-error hidden></p>`;
    orderSearch(form);
    Calight.createDialog({
      title: "Bestehende Rechnung erfassen",
      form,
      wide: true,
      submitLabel: "Rechnung erfassen",
      discardMessage: "Die Erfassung abbrechen?",
      initialFocus: order ? "[name=externalNumber]" : "[data-order-search]",
      submit: async () => {
        if (!form.elements.orderId.value) throw new Error("Bitte einen Auftrag auswählen.");
        const fields = { orderId: form.elements.orderId.value, kind: form.elements.kind.value, title: form.elements.title.value.trim(), ...readExternal(form),
          periodFrom: form.elements.periodFrom.value, periodTo: form.elements.periodTo.value, notes: form.elements.notes.value.trim() };
        const billing = await withConfirmation((confirm) => send("/api/billings/record", { ...fields, confirm }, { file: fileOf(form) }));
        onDone?.(billing);
      },
    });
  }

  /** Neue Abrechnung vorbereiten (Entwurf ohne Nummer). */
  function newDraftDialog({ order = null, kinds, onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `
      ${orderField(order)}
      <div class="dialog-form-grid">
        ${field("Belegart", `<select name="kind">${kindOptions(kinds)}</select>`, { required: true })}
        ${field("Bezeichnung (optional)", '<input name="title" maxlength="200" autocomplete="off" placeholder="Leer = Auftragsbezeichnung">')}
        <label data-amount hidden><span class="field-label">Abschlagsbetrag netto</span><input name="amount" inputmode="decimal" placeholder="0,00"></label>
      </div>
      <p class="muted">Der Entwurf erhält noch keine Nummer. Positionen, Empfänger und Leistungszeitraum ergänzen Sie auf der Abrechnungsseite.</p>
      <p class="field-error" data-dialog-error hidden></p>`;
    const sync = () => (form.querySelector("[data-amount]").hidden = form.elements.kind.value !== "progress");
    form.elements.kind.addEventListener("change", sync);
    sync();
    orderSearch(form);
    Calight.createDialog({
      title: "Abrechnung vorbereiten",
      form,
      submitLabel: "Entwurf anlegen",
      discardMessage: "Das Anlegen abbrechen?",
      initialFocus: order ? "[name=kind]" : "[data-order-search]",
      submit: async () => {
        if (!form.elements.orderId.value) throw new Error("Bitte einen Auftrag auswählen.");
        const billing = await api("/api/billings", { method: "POST", body: { orderId: form.elements.orderId.value, kind: form.elements.kind.value,
          title: form.elements.title.value.trim(), amount: amountInput(form.elements.amount.value) } });
        onDone?.(billing);
      },
    });
  }

  /** Differenzfeld: erscheint, sobald der Rechnungsbetrag vom vorbereiteten Betrag abweicht [E5]. */
  function differenceField(form, prepared, tolerance, current = "") {
    const box = form.querySelector("[data-difference]");
    const sync = () => {
      const net = amountInput(form.elements.externalNetTotal.value);
      const differs = prepared !== null && prepared !== undefined && net !== "" && !Number.isNaN(Number(net)) && Number(net).toFixed(2) !== Number(prepared).toFixed(2);
      box.hidden = !differs;
      form.elements.differenceReason.required = differs;
      if (differs) {
        const diff = Number(net) - Number(prepared);
        box.querySelector("[data-difference-amount]").textContent = `${diff > 0 ? "+" : ""}${format.money(diff)} gegenüber ${format.money(prepared)} vorbereitet`;
        if (form.elements.differenceReason.value === "" && Math.abs(diff) <= Number(tolerance)) form.elements.differenceReason.value = "Rundungsdifferenz";
      }
    };
    form.elements.differenceReason.value = current;
    form.elements.externalNetTotal.addEventListener("input", sync);
    sync();
  }
  const differenceMarkup = `<div class="notice notice-warning form-stack" data-difference hidden>
      <p>Der Rechnungsbetrag weicht ab: <strong data-difference-amount></strong></p>
      ${field("Begründung der Differenz", '<input name="differenceReason" maxlength="500" autocomplete="off" placeholder="z. B. Rundungsdifferenz, Skonto-Anpassung, Nachberechnung">', { required: true })}
    </div>`;

  /** Ablauf A: externe Rechnung zu einer vorbereiteten Abrechnung erfassen. */
  function bookDialog(billing, { onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `<p>Vorbereitet: <strong>${esc(money(billing.preparedNetTotal))}</strong> netto (${esc(billing.number)}).</p>
      ${externalFields({ externalNetTotal: billing.preparedNetTotal })}
      ${differenceMarkup}
      <p class="field-error" data-dialog-error hidden></p>`;
    differenceField(form, billing.preparedNetTotal, billing.roundingTolerance);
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
      ${externalFields(billing, { fileLabel: "Neues Rechnungs-PDF (optional, ersetzt das bisherige)" })}
      ${billing.preparedNetTotal !== null ? differenceMarkup : '<input type="hidden" name="differenceReason">'}
      ${field("Begründung der Berichtigung", '<textarea name="reason" rows="2" maxlength="500" required></textarea>', { required: true })}
      <p class="field-error" data-dialog-error hidden></p>`;
    if (billing.preparedNetTotal !== null) differenceField(form, billing.preparedNetTotal, billing.roundingTolerance, billing.differenceReason);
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

  globalThis.CalightBilling = Object.freeze({ href, money, amountInput, statusBadge, flags, amount, numberLabel, send, withConfirmation, field, today,
    recordDialog, newDraftDialog, bookDialog, correctDialog, discardDialog });
})();
