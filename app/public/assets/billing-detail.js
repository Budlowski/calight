// Abrechnungsseite (Phase 5.2, überarbeitet in 5.2.1): Entwurf bearbeiten, vorbereiten (Nummer,
// unveränderlicher Stand), Rechnung erfassen, verwerfen, Referenzdaten berichtigen, Rechnungs-PDF
// und Verlauf. „Entwurf speichern“ und „Vorbereiten“ stehen gemeinsam in der Kopfleiste; vor dem
// Vorbereiten werden ungespeicherte Eingaben gespeichert, bei Fehlern bleiben sie erhalten.
// Phase 5.4: Rapportleistungen übernehmen (Herkunft je Zeile), Leistungsnachweise und nachträgliche
// Leistungszuordnung zu erfassten Rechnungen.
(() => {
  "use strict";

  const root = document.querySelector("#billing-detail");
  if (!root) return;
  const { esc, api, format, notify, exact } = Calight;
  const B = CalightBilling;
  const id = root.dataset.id;
  const message = root.querySelector("[data-message]");
  const dirtyHint = root.querySelector("[data-dirty-hint]");
  let billing = null;
  let dirty = false;

  const setDirty = (value) => {
    dirty = value;
    dirtyHint.hidden = !value;
  };
  const reload = async (notice = "") => {
    billing = await api(`/api/billings/${encodeURIComponent(id)}`);
    setDirty(false);
    render();
    if (notice) Calight.toast(notice);
  };
  const fail = (exception) => notify(message, exception.message);
  const form = () => root.querySelector("[data-draft]");

  // --- Korrekturen (Kontextaktionen am erfassten Beleg) ------------------------
  // Phase 5.3.1: eine Aktion „Rechnungskorrektur“ (Vorgang wird im Dialog gewählt); die Berichtigung von
  // Erfassungsfehlern und seltene Aktionen stehen unter „Weitere Aktionen“.
  function correctionActions() {
    const c = billing.correction?.permissions ?? {};
    const isCorrection = ["credit", "cancellation"].includes(billing.kind);
    const start = c.correct ? "correct" : c.cancel ? "cancel" : c.replace ? "cancel_replace" : "";
    return [
      start ? `<button class="button button-light" type="button" data-correction="${start}" data-icon="${isCorrection ? "x" : "square-pen"}">${isCorrection ? "Korrektur stornieren" : "Rechnungskorrektur"}</button>` : "",
      c.recordReplacement ? '<button class="button button-light" type="button" data-replacement data-icon="file-plus">Ersatzrechnung erfassen</button>' : "",
      c.reverseWriteOff ? '<button class="button button-light" type="button" data-reverse-write-off data-icon="undo-2">Ausbuchung aufheben</button>' : "",
    ];
  }
  function moreActions() {
    const p = billing.permissions;
    return [
      p.correct ? '<button type="button" data-correct data-icon="square-pen">Erfasste Rechnungsdaten berichtigen</button>' : "",
      p.classifyDifference ? '<button type="button" data-classify data-icon="badge-euro">Differenz einordnen</button>' : "",
      p.delete ? '<button type="button" data-delete data-icon="trash">Entwurf löschen</button>' : "",
    ].filter(Boolean);
  }
  /** Eine einzelne weitere Aktion steht direkt da; erst ab zwei Aktionen gibt es das Menü (wie Rapport und Aufmaß). */
  function moreMenu(items) {
    if (!items.length) return "";
    if (items.length === 1) return items[0].replace("<button ", `<button class="button ${items[0].includes("data-delete") ? "button-danger-light" : "button-light"}" `);
    return `<details class="context-menu"><summary class="button button-light" data-icon="menu">Weitere Aktionen</summary><div class="context-menu-panel">${items.join("")}</div></details>`;
  }

  function renderRelations() {
    const html = CalightBillingCorrections.relationsHtml(billing);
    root.querySelector("[data-relations-section]").hidden = !html;
    root.querySelector("[data-relations]").innerHTML = html;
  }

  // --- Kopf ----------------------------------------------------------------
  function renderHeader() {
    const draft = billing.status === "draft";
    root.querySelector("[data-number]").textContent = billing.number || "Entwurf ohne Nummer";
    root.querySelector("[data-title]").textContent = billing.title;
    root.querySelector("[data-current-crumb]").textContent = billing.number || "Entwurf";
    document.title = `${billing.number || "Entwurf"} · Abrechnungen`;
    // Herkunft nur, wenn sie etwas aussagt (nacherfasst, Altbestand).
    root.querySelector("[data-status-line]").innerHTML = `${B.statusBadge(billing)}<span>${esc(billing.kindLabel)}</span>`
      + `${billing.origin !== "prepared" ? `<span>${esc(billing.originLabel)}</span>` : ""}${B.flags(billing)}`;
    const p = billing.permissions;
    root.querySelector("[data-actions]").innerHTML = [
      p.edit ? '<button class="button button-light" type="button" data-save data-shortcut-save data-icon="save">Entwurf speichern</button>' : "",
      p.prepare ? '<button class="button" type="button" data-prepare data-icon="check">Vorbereiten</button>' : "",
      p.book ? '<button class="button" type="button" data-book data-icon="clipboard-check">Rechnung erfassen</button>' : "",
      p.discard ? '<button class="button button-light" type="button" data-discard data-icon="x">Verwerfen</button>' : "",
      ...correctionActions(),
      moreMenu(moreActions()),
    ].join("");
    const order = billing.order
      ? `<a href="/orders/${encodeURIComponent(billing.order.id)}#billing">${esc(billing.order.number)} · ${esc(billing.order.title)}</a>` : "–";
    const facts = [["Kunde", esc(billing.customerName)], ["Auftrag", order]];
    if (billing.projectName) facts.push(["Objekt", esc(billing.projectName)]);
    // Im bearbeitbaren Entwurf stehen Empfänger, Zeitraum und Summe im Editor (keine Doppelanzeige).
    if (!p.edit) {
      facts.push(["Rechnungsempfänger", `${B.recipientHtml(billing.recipient)}${billing.recipient?.historical ? "<small class=\"muted\">Stand bei Vorbereitung bzw. Erfassung</small>" : ""}`]);
      facts.push(["Leistungszeitraum", esc(B.period(billing.periodFrom, billing.periodTo) || "–")]);
      if (draft) facts.push(["Entwurf netto", B.amountHtml(billing)]);
      else if (billing.preparedNetTotal !== null) facts.push(["Vorbereitet netto", esc(B.money(billing.preparedNetTotal))]);
    }
    if (billing.status === "booked") {
      facts.push(["Rechnung", `${esc(billing.externalNumber)}<small>vom ${esc(format.date(billing.externalDate))}</small>`],
        ["Rechnungsbetrag netto", `${esc(B.money(billing.externalNetTotal))}${billing.externalGrossTotal !== null ? `<small>brutto ${esc(B.money(billing.externalGrossTotal))}</small>` : ""}`]);
      if (billing.hasDifference) {
        const kind = billing.differenceKindLabel ? esc(billing.differenceKindLabel) : (billing.unclassifiedDifference ? '<span class="status-badge status-billing-flag">Nicht eingeordnet</span>' : "");
        const reason = billing.differenceReason && billing.differenceReason !== billing.differenceKindLabel ? esc(billing.differenceReason) : "";
        facts.push(["Differenz zum vorbereiteten Betrag", `${esc(B.money(billing.difference))}<small>${[kind, reason].filter(Boolean).join(" · ")}</small>`]);
      }
      if (billing.externalReference) facts.push(["Externe Referenz", esc(billing.externalReference)]);
    }
    if (billing.status === "discarded") facts.push(["Verworfen", `${esc(format.dateTime(billing.discardedAt))}<small>${esc(billing.discardReason)}</small>`]);
    root.querySelector("[data-facts]").innerHTML = facts.map(([label, value]) => `<div><dt>${label}</dt><dd>${value}</dd></div>`).join("");
  }

  // --- Positionen (nur lesen) -------------------------------------------------
  const colgroup = (editable) => `<colgroup><col class="billing-col-pos"><col class="billing-col-kind"><col><col class="billing-col-qty"><col class="billing-col-unit">
    <col class="billing-col-money"><col class="billing-col-money">${editable ? '<col class="billing-col-remove">' : ""}</colgroup>`;
  const head = (editable) => `<thead><tr><th>Pos.</th><th>Art</th><th>Beschreibung</th><th class="m-num">Menge</th><th>Einheit</th>
    <th class="m-num">Einzelpreis</th><th class="m-num">Gesamt netto</th>${editable ? '<th><span class="visually-hidden">Aktionen</span></th>' : ""}</tr></thead>`;

  function linesTable(lines) {
    if (!lines.length) return '<p class="empty-state">Keine Positionen.</p>';
    if (billing.linesCompact) return compactLinesTable(lines);
    const total = lines.reduce((sum, line) => sum + exact.toUnits(line.lineTotal, 2), 0n);
    return `<div class="measurement-table-wrap"><table class="measurement-totals billing-lines-table">${colgroup(false)}${head(false)}
      <tbody>${lines.map((line, index) => `<tr><td>${index + 1}</td><td>${sourceLabel(line)}</td><td class="billing-line-text">${esc(line.description)}</td>
        <td class="m-num">${line.quantity !== null ? esc(format.number(line.quantity, 3)) : ""}</td><td>${esc(line.unit)}</td>
        <td class="m-num">${line.unitPrice !== null ? esc(B.money(line.unitPrice)) : ""}</td><td class="m-num">${esc(B.money(line.lineTotal))}</td></tr>`).join("")}</tbody>
      <tfoot><tr class="billing-total-row"><th colspan="6">Summe netto</th><th class="m-num">${esc(B.money(exact.fromUnits(total, 2)))}</th></tr></tfoot></table></div>`;
  }

  /** Nacherfasste Beträge ohne Einzelpositionen: Pos., Bezeichnung, Betrag – ohne leere Spalten. */
  function compactLinesTable(lines) {
    return `<div class="measurement-table-wrap"><table class="measurement-totals billing-lines-table billing-lines-compact">
      <colgroup><col class="billing-col-pos"><col><col class="billing-col-money"></colgroup>
      <thead><tr><th>Pos.</th><th>Bezeichnung</th><th class="m-num">Betrag netto</th></tr></thead>
      <tbody>${lines.map((line, index) => `<tr><td>${index + 1}</td><td class="billing-line-text"><strong>${esc(line.kindLabel)}</strong>${line.description ? `<small class="muted">${esc(line.description)}</small>` : ""}</td>
        <td class="m-num">${esc(B.money(line.lineTotal))}</td></tr>`).join("")}</tbody></table></div>`;
  }

  /** Art bzw. Herkunft einer Zeile; Rapportleistungen verweisen auf ihren Rapport. */
  const sourceLabel = (line) => (line.kind === "work_report_item" && line.workReportId
    ? `<a href="/work-reports/${encodeURIComponent(line.workReportId)}">Rapport ${esc(line.workReportNumber || "")}</a>${line.stale ? '<small class="billing-hint">Bewertung geändert</small>' : ""}`
    : esc(line.kindLabel));

  // --- Entwurf bearbeiten ---------------------------------------------------
  const decimalText = (value) => (value === null || value === undefined || value === "" ? "" : String(value).replace(/(\.\d*?)0+$/, "$1").replace(/\.$/, "").replace(".", ","));
  const moneyText = (value) => (value === null || value === undefined || value === "" ? "" : String(value).replace(".", ","));

  const lineRow = (line, kinds) => {
    if (line.kind === "work_report_item") return reportLineRow(line);
    if (line.kind === "position" && line.origin) return positionLineRow(line);
    if (line.system) return systemLineRow(line);
    const progress = line.kind === "progress_amount";
    // Rapportleistungen entstehen nur über „Rapporte übernehmen“, nie durch Umstellen der Art.
    const entries = Object.entries(kinds).filter(([key]) => key !== "work_report_item");
    const kind = entries.length > 1
      ? `<select name="kind" aria-label="Art">${entries.map(([key, label]) => `<option value="${esc(key)}"${key === line.kind ? " selected" : ""}>${esc(label)}</option>`).join("")}</select>`
      : `<input type="hidden" name="kind" value="${esc(entries[0]?.[0] ?? line.kind)}"><span class="muted">${esc(entries[0]?.[1] ?? "")}</span>`;
    return `<tr data-line>
      <td class="billing-line-number" data-line-number></td>
      <td>${kind}</td>
      <td><textarea name="description" rows="2" maxlength="500" aria-label="Beschreibung"${progress ? ' placeholder="Abschlag"' : ""}>${esc(line.description ?? "")}</textarea></td>
      <td>${progress ? "" : `<input name="quantity" inputmode="decimal" value="${esc(decimalText(line.quantity))}" aria-label="Menge"${line.kind === "flat" ? ' placeholder="1"' : ""}>`}</td>
      <td>${progress ? "" : `<input name="unit" maxlength="20" value="${esc(line.unit ?? "")}" aria-label="Einheit"${line.kind === "flat" ? ' placeholder="psch"' : ""}>`}</td>
      <td>${progress ? "" : `<input name="unitPrice" inputmode="decimal" value="${esc(moneyText(line.unitPrice))}" aria-label="Einzelpreis" placeholder="0,00">`}</td>
      <td class="m-num">${progress ? `<input name="lineTotal" inputmode="decimal" value="${esc(moneyText(line.lineTotal))}" aria-label="Betrag" placeholder="0,00">` : '<span data-line-total></span>'}</td>
      <td><button class="icon-button icon-button-danger" type="button" data-remove-line data-icon="trash" title="Position entfernen" aria-label="Position entfernen"></button></td>
    </tr>`;
  };
  /** Rapportleistung: Herkunft fest, Einheit und Preis aus der Leistungsbewertung; Menge für Teilabrechnung änderbar. */
  const reportLineRow = (line) => `<tr data-line data-report-line>
      <td class="billing-line-number" data-line-number></td>
      <td><input type="hidden" name="kind" value="work_report_item"><input type="hidden" name="workReportItemId" value="${esc(line.workReportItemId)}">
        <a href="/work-reports/${encodeURIComponent(line.workReportId)}" target="_blank" rel="noopener">Rapport ${esc(line.workReportNumber || "")}</a>
        ${line.stale ? '<small class="billing-hint">Bewertung geändert – bitte entfernen und neu übernehmen</small>' : ""}</td>
      <td><textarea name="description" rows="2" maxlength="500" aria-label="Beschreibung">${esc(line.description ?? "")}</textarea></td>
      <td><input name="quantity" inputmode="decimal" value="${esc(decimalText(line.quantity))}" aria-label="Menge">${line.availableQuantity !== null && line.availableQuantity !== undefined
        ? `<small class="muted">verfügbar ${esc(B.quantityText(line.availableQuantity))}</small>` : ""}</td>
      <td><input name="unit" value="${esc(line.unit ?? "")}" aria-label="Einheit" readonly tabindex="-1"></td>
      <td><input name="unitPrice" value="${esc(moneyText(line.unitPrice))}" aria-label="Einzelpreis (aus der Leistungsbewertung)" readonly tabindex="-1"></td>
      <td class="m-num"><span data-line-total></span></td>
      <td><button class="icon-button icon-button-danger" type="button" data-remove-line data-icon="trash" title="Position entfernen" aria-label="Position entfernen"></button></td>
    </tr>`;
  /** Vertragsposition aus Aufmaß bzw. Vertrag (Phase 5.5.2): Einheit und Preis geschützt, Menge und Text änderbar. */
  const originText = (origin) => [
    origin.titles?.length ? origin.titles.join(" › ") : "",
    origin.sourceLabel, origin.potLabel, origin.basisLabel,
  ].filter(Boolean).join(" · ");
  const originDetails = (origin) => origin.measurements?.length
    ? `<details class="billing-origin"><summary>Herkunft</summary><ul>${origin.measurements.map((entry) => `<li>${esc(entry.number)}${entry.title ? ` · ${esc(entry.title)}` : ""}: ${esc(B.quantityText(entry.quantity))}${entry.transferred ? " (übertragen)" : ""}</li>`).join("")}</ul></details>`
    : "";
  const conflictFor = (line) => (billing.positionConflicts || []).find((conflict) => conflict.key === line.origin?.key);
  const positionLineRow = (line) => {
    const conflict = conflictFor(line);
    return `<tr data-line data-position-line${conflict ? ' class="has-conflict"' : ""}>
      <td class="billing-line-number" data-line-number></td>
      <td><input type="hidden" name="kind" value="position"><input type="hidden" name="lineId" value="${esc(line.id)}">
        <strong>Pos. ${esc(line.origin.number)}</strong><small class="muted">${esc(originText(line.origin))}</small>${originDetails(line.origin)}</td>
      <td><textarea name="description" rows="2" maxlength="500" aria-label="Beschreibung">${esc(line.description || line.origin.shortText || "")}</textarea></td>
      <td><input name="quantity" inputmode="decimal" value="${esc(decimalText(line.quantity))}" aria-label="Menge"><small class="muted">verfügbar ${esc(B.quantityText(line.origin.available))}</small>
        ${conflict ? `<small class="billing-hint">${esc(conflict.message)}</small>` : ""}</td>
      <td><input name="unit" value="${esc(line.unit ?? "")}" aria-label="Einheit" readonly tabindex="-1"></td>
      <td><input name="unitPrice" value="${esc(moneyText(line.unitPrice))}" aria-label="Einzelpreis (aus dem Vertrag)" readonly tabindex="-1"></td>
      <td class="m-num"><span data-line-total></span></td>
      <td><button class="icon-button icon-button-danger" type="button" data-remove-line data-icon="trash" title="Position entfernen" aria-label="Position entfernen"></button></td>
    </tr>`;
  };
  /** Nachlass bzw. Aufschlag laut Angebot: wird beim Speichern aus den Positionszeilen neu berechnet. */
  const systemLineRow = (line) => `<tr data-line data-system-line>
      <td class="billing-line-number" data-line-number></td>
      <td><input type="hidden" name="kind" value="amount_correction"><span class="muted">Automatisch</span></td>
      <td class="billing-line-text">${esc(line.description)}<small class="muted">wird aus den Positionen berechnet</small></td>
      <td></td><td></td><td></td>
      <td class="m-num"><span data-system-total data-value="${esc(line.lineTotal)}">${esc(B.money(line.lineTotal))}</span></td>
      <td></td>
    </tr>`;
  const validDecimal = (value) => value !== "" && exact.DECIMAL_PATTERN.test(value);
  const readLine = (row) => row.hasAttribute("data-system-line") ? { kind: "amount_correction", system: true } : ({
    lineId: row.querySelector("[name=lineId]")?.value || undefined,
    workReportItemId: row.querySelector("[name=workReportItemId]")?.value || undefined,
    kind: row.querySelector("[name=kind]").value,
    description: row.querySelector("[name=description]").value.trim(),
    quantity: row.querySelector("[name=quantity]") ? B.amountInput(row.querySelector("[name=quantity]").value) : "",
    unit: row.querySelector("[name=unit]")?.value.trim() ?? "",
    unitPrice: row.querySelector("[name=unitPrice]") ? B.amountInput(row.querySelector("[name=unitPrice]").value) : "",
    lineTotal: row.querySelector("[name=lineTotal]") ? B.amountInput(row.querySelector("[name=lineTotal]").value) : "",
  });
  /** Vollständig leere Zeilen zählen nicht (der Server ignoriert sie ebenfalls). */
  const blank = (line) => !line.system && !line.description && !line.quantity && !line.unitPrice && !line.lineTotal;

  /** Vorschau der Summen (exakt in Cent); maßgeblich bleibt die Serverberechnung. */
  function previewTotals(editor) {
    let total = 0n;
    let number = 0;
    editor.querySelectorAll("[data-line]").forEach((row) => {
      const line = readLine(row);
      if (line.system) {
        row.querySelector("[data-line-number]").textContent = String(++number);
        total += exact.toUnits(row.querySelector("[data-system-total]").dataset.value, 2);
        return;
      }
      row.querySelector("[data-line-number]").textContent = blank(line) ? "" : String(++number);
      if (row.querySelector("[name=lineTotal]")) {
        if (validDecimal(line.lineTotal)) total += exact.toUnits(line.lineTotal, 2);
        return;
      }
      const quantity = line.quantity || (line.kind === "flat" ? "1" : "");
      const cell = row.querySelector("[data-line-total]");
      if (validDecimal(quantity) && validDecimal(line.unitPrice)) {
        const cents = exact.lineCents(exact.toUnits(quantity, 3), line.unitPrice);
        total += cents;
        cell.textContent = B.money(exact.fromUnits(cents, 2));
      } else {
        cell.textContent = blank(line) ? "" : "–";
      }
    });
    editor.querySelector("[data-draft-total]").textContent = number ? B.money(exact.fromUnits(total, 2)) : "Keine Positionen";
    return { total: exact.fromUnits(total, 2), count: number };
  }

  function renderEditor(container) {
    const kinds = billing.lineKinds;
    const firstKind = Object.keys(kinds)[0];
    const lines = billing.lines.length ? billing.lines : [{ kind: firstKind }];
    const recipient = billing.recipient;
    container.innerHTML = `<form class="form-stack billing-editor" data-draft novalidate>
      <div class="billing-editor-grid">
        ${B.field("Bezeichnung", `<input name="title" maxlength="200" required value="${esc(billing.title)}">`, { required: true })}
        <div class="billing-period"><span class="field-label">Leistungszeitraum</span>
          <div class="billing-period-fields">
            <input name="periodFrom" type="date" aria-label="Leistungszeitraum von" value="${esc(billing.periodFrom ?? "")}">
            <span aria-hidden="true">bis</span>
            <input name="periodTo" type="date" aria-label="Leistungszeitraum bis" value="${esc(billing.periodTo ?? "")}">
          </div>
        </div>
      </div>
      <div class="billing-recipient-group">
        <span class="field-label">Rechnungsempfänger</span>
        <div class="billing-recipient-grid">
          <label><span class="visually-hidden">Empfänger</span><select name="recipientCustomerId" required>${billing.recipientCustomerId
            ? `<option value="${esc(billing.recipientCustomerId)}" selected>${esc(recipient ? (recipient.number ? `${recipient.number} · ${recipient.name}` : recipient.name) : "")}</option>` : ""}</select></label>
          <label><span class="visually-hidden">Anschrift</span><select name="recipientAddressKey"><option value="${esc(billing.recipientAddressKey)}" selected>${esc(recipient?.addressLines?.join(", ") || "Anschrift")}</option></select></label>
        </div>
      </div>
      <div class="measurement-table-wrap"><table class="measurement-totals billing-lines-table billing-lines-edit">${colgroup(true)}${head(true)}
        <tbody data-lines>${lines.map((line) => lineRow(line, kinds)).join("")}</tbody>
        <tfoot><tr class="billing-total-row"><th colspan="6">Summe netto</th><th class="m-num" data-draft-total></th><th></th></tr></tfoot></table></div>
      <div class="form-actions billing-line-actions"><button class="button button-light button-small" type="button" data-add-line data-icon="plus">Position hinzufügen</button>
        ${billing.permissions.addPositions ? `<button class="button button-light button-small" type="button" data-services-open data-services-order="${esc(billing.order.id)}" data-services-billing="${esc(id)}" data-services-version="${esc(billing.version)}" data-icon="badge-euro">Aufmaßleistungen übernehmen</button>` : ""}
        ${billing.permissions.addWorkReports ? '<button class="button button-light button-small" type="button" data-add-reports data-icon="clipboard-check">Rapporte übernehmen</button>' : ""}</div>
      ${B.field("Interne Bemerkung (optional)", `<textarea name="notes" rows="2" maxlength="2000">${esc(billing.notes)}</textarea>`)}
      <p class="field-error" data-draft-error hidden></p>
    </form>`;
    if ((billing.positionConflicts || []).length) {
      container.querySelector("[data-draft]").insertAdjacentHTML("afterbegin", `<div class="notice notice-warning" data-position-conflicts><p><strong>Verfügbare Mengen haben sich geändert.</strong> ${esc(billing.positionConflicts.map((conflict) => conflict.message).join(" "))}</p>
        <button class="button button-light button-small" type="button" data-trim-positions data-icon="circle-alert">Auf verfügbare Mengen kürzen</button></div>`);
    }
    const periodHint = sessionStorage.getItem("calight.billing.periodHint");
    if (periodHint) {
      sessionStorage.removeItem("calight.billing.periodHint");
      container.querySelector(".billing-period").insertAdjacentHTML("beforeend", `<small class="billing-hint">${esc(periodHint)}</small>`);
    }
    const editor = form();
    CalightPartnerPicker.attach(editor.elements.recipientCustomerId, { purpose: "billings" });
    CalightPartnerPicker.details(editor.elements.recipientCustomerId, { purpose: "billings", address: editor.elements.recipientAddressKey });
    editor.addEventListener("input", () => { setDirty(true); previewTotals(editor); });
    editor.addEventListener("change", (event) => {
      setDirty(true);
      if (event.target.name === "kind") {
        const row = event.target.closest("[data-line]");
        row.outerHTML = lineRow({ ...readLine(row), kind: event.target.value }, kinds);
      }
      previewTotals(editor);
    });
    editor.addEventListener("click", (event) => {
      if (event.target.closest("[data-services-open]") && dirty) {
        // Übernahme arbeitet auf dem gespeicherten Stand: zuerst speichern.
        event.stopPropagation();
        save({ quiet: true }).then(() => form().querySelector("[data-services-open]")?.click()).catch(showDraftError);
        return;
      }
      if (event.target.closest("[data-trim-positions]")) {
        for (const conflict of billing.positionConflicts || []) {
          editor.querySelectorAll("[data-position-line]").forEach((row) => {
            const line = billing.lines.find((entry) => entry.id === row.querySelector("[name=lineId]").value);
            if (line?.origin?.key !== conflict.key) return;
            if (Number(conflict.available) > 0) row.querySelector("[name=quantity]").value = decimalText(conflict.available);
            else row.remove();
          });
        }
        setDirty(true);
        previewTotals(editor);
        save().catch(showDraftError);
        return;
      }
      if (event.target.closest("[data-add-reports]")) addReports(editor).catch(showDraftError);
      if (event.target.closest("[data-add-line]")) {
        editor.querySelector("[data-lines]").insertAdjacentHTML("beforeend", lineRow({ kind: firstKind }, kinds));
        editor.querySelector("[data-lines] [data-line]:last-child [name=description]").focus();
        previewTotals(editor);
      }
      const remove = event.target.closest("[data-remove-line]");
      if (remove) {
        remove.closest("[data-line]").remove();
        setDirty(true);
        if (!editor.querySelector("[data-line]")) editor.querySelector("[data-lines]").insertAdjacentHTML("beforeend", lineRow({ kind: firstKind }, kinds));
        previewTotals(editor);
      }
    });
    editor.addEventListener("submit", (event) => {
      event.preventDefault();
      save().catch(showDraftError);
    });
    previewTotals(editor);
    checkReports(editor);
  }

  /** „Rapporte übernehmen“ nur aktiv, wenn übernehmbare Rapportleistungen vorliegen (gleiche Auswahl wie addReports). */
  async function checkReports(editor) {
    const button = editor.querySelector("[data-add-reports]");
    if (!button) return;
    try {
      const overview = await api(`/api/billings/order/${encodeURIComponent(billing.order.id)}/work-reports`);
      const present = new Set([...editor.querySelectorAll("[name=workReportItemId]")].map((input) => input.value));
      const available = overview.reports.some((report) => report.selectable && report.items.some((item) => item.availableQuantity !== "0.000" && !present.has(item.id)));
      const hint = overview.reviewPending ? "Abrechnungsstand noch ungeprüft" : available ? "" : "Keine weiteren abrechenbaren Rapportleistungen";
      button.disabled = hint !== "";
      button.title = hint;
      editor.querySelectorAll("[data-reports-hint]").forEach((element) => element.remove());
      if (overview.reviewPending) {
        // Gesperrt mit Lösungsweg: Prüfung im Auftrag (neuer Tab), damit ungespeicherte Eingaben hier erhalten bleiben.
        button.closest(".billing-line-actions").insertAdjacentHTML("afterend", `<div class="notice notice-warning billing-reports-review" data-reports-hint>
          <p><strong>Rapportleistungen können noch nicht übernommen werden.</strong> Der Abrechnungsstand dieses Auftrags ist ungeprüft: Bereits gestellte Rechnungen erst im Auftrag erfassen bzw. zuordnen und den Stand als geprüft markieren.</p>
          <a class="button button-light button-small" href="${Calight.paths.order(billing.order.id)}#billing" target="_blank" rel="noopener" data-icon="clipboard-check">Abrechnungsstand prüfen</a>
          <small class="muted">Öffnet den Auftrag in einem neuen Tab; dieser Entwurf bleibt geöffnet. Nach der Prüfung wird die Aktion hier automatisch freigegeben.</small></div>`);
        if (!editor.dataset.reviewWatch) {
          editor.dataset.reviewWatch = "1";
          document.addEventListener("visibilitychange", () => { if (document.visibilityState === "visible" && editor.isConnected) checkReports(editor); });
        }
      } else if (hint) button.insertAdjacentHTML("afterend", `<small class="muted billing-reports-hint" data-reports-hint>${esc(hint)}</small>`);
    } catch {
      // Ohne Prüfergebnis bleibt die Aktion verfügbar; addReports meldet den Grund.
    }
  }

  /**
   * Rapporte übernehmen: verfügbare Leistungen des Auftrags auswählen und als Rapportzeilen anhängen.
   * Bereits im Entwurf enthaltene Positionen werden nicht doppelt übernommen; gespeichert wird mit dem Entwurf.
   */
  async function addReports(editor) {
    const overview = await api(`/api/billings/order/${encodeURIComponent(billing.order.id)}/work-reports`);
    const present = new Set([...editor.querySelectorAll("[name=workReportItemId]")].map((input) => input.value));
    const offered = overview.reports.filter((report) => report.selectable && report.items.some((item) => item.availableQuantity !== "0.000" && !present.has(item.id)));
    if (overview.reviewPending) throw new Error("Der Abrechnungsstand dieses Auftrags ist noch ungeprüft. Bitte zuerst bestehende Rechnungen klären.");
    if (!offered.length) throw new Error("Es gibt keine weiteren abrechenbaren Rapportleistungen zu diesem Auftrag.");
    const content = document.createElement("div");
    content.className = "form-stack";
    content.innerHTML = `${B.reportTable(offered, { selected: offered.length === 1 ? [offered[0].id] : [], evaluate: false })}
      <small class="muted">Übernommen wird je Position die noch verfügbare Menge; für eine Teilabrechnung die Menge anschließend anpassen.</small>`;
    B.bindReportSelection(content);
    const ok = await CalightModal.open({ title: "Rapporte übernehmen", content, wide: true, actions: [{ label: "Abbrechen", value: false }, { label: "Übernehmen", value: true, primary: true }] });
    if (!ok) return;
    const chosen = offered.filter((report) => B.selectedReports(content).includes(report.id));
    if (!chosen.length) return;
    const body = editor.querySelector("[data-lines]");
    // Vorbereitete leere Eingabezeile ersetzen.
    body.querySelectorAll("[data-line]").forEach((row) => { if (blank(readLine(row))) row.remove(); });
    for (const report of chosen) {
      for (const item of report.items) {
        if (item.availableQuantity === "0.000" || present.has(item.id)) continue;
        body.insertAdjacentHTML("beforeend", reportLineRow({ workReportItemId: item.id, workReportId: report.id, workReportNumber: report.number,
          description: item.description, quantity: item.availableQuantity, availableQuantity: item.availableQuantity, unit: item.unit, unitPrice: item.unitPrice }));
      }
      // Leistungszeitraum um die tatsächlichen Leistungstage erweitern.
      if (!editor.elements.periodFrom.value || report.workDate < editor.elements.periodFrom.value) editor.elements.periodFrom.value = report.workDate;
      const to = report.workDateTo || report.workDate;
      if (!editor.elements.periodTo.value || to > editor.elements.periodTo.value) editor.elements.periodTo.value = to;
    }
    setDirty(true);
    previewTotals(editor);
    Calight.toast(`${chosen.length === 1 ? "Rapport" : "Rapporte"} übernommen. Bitte den Entwurf speichern.`);
  }

  const showDraftError = (exception) => {
    const error = form()?.querySelector("[data-draft-error]");
    if (!error) return fail(exception);
    error.textContent = exception.message;
    error.hidden = false;
    error.scrollIntoView({ block: "nearest" });
  };

  /** Speichert den aktuellen Formularstand; bei Fehlern bleiben alle Eingaben stehen. */
  async function save({ quiet = false } = {}) {
    const editor = form();
    editor.querySelector("[data-draft-error]").hidden = true;
    const body = {
      version: billing.version, kind: billing.kind, title: editor.elements.title.value.trim(),
      periodFrom: editor.elements.periodFrom.value, periodTo: editor.elements.periodTo.value,
      recipientCustomerId: editor.elements.recipientCustomerId.value, recipientAddressKey: editor.elements.recipientAddressKey.value,
      notes: editor.elements.notes.value.trim(), lines: [...editor.querySelectorAll("[data-line]")].map(readLine).filter((line) => !blank(line)),
    };
    billing = await api(`/api/billings/${encodeURIComponent(id)}`, { method: "PUT", body });
    setDirty(false);
    render();
    if (!quiet) Calight.toast("Entwurf gespeichert.");
  }

  /** Auswirkungen des Vorbereitens verständlich zusammenfassen. */
  function prepareSummary() {
    const content = document.createElement("div");
    content.className = "form-stack";
    content.innerHTML = `${B.facts([
        ["Bezeichnung", esc(billing.title)],
        ["Rechnungsempfänger", B.recipientHtml(billing.recipient)],
        ["Leistungszeitraum", esc(B.period(billing.periodFrom, billing.periodTo) || "nicht angegeben")],
        ["Summe netto", `<strong>${B.amountHtml(billing)}</strong><small>${esc(format.count(billing.lines.length, "Position", "Positionen"))}</small>`],
      ])}
      <p>Mit dem Vorbereiten</p>
      <ul>
        <li>erhält die Abrechnung ihre interne Abrechnungsnummer,</li>
        <li>werden Positionen, Beträge, Leistungszeitraum und Rechnungsempfänger unveränderlich festgehalten,</li>
        <li>gilt der Betrag als „zur Abrechnung vorbereitet“, bis die Rechnung erfasst oder die Abrechnung begründet verworfen wird.</li>
      </ul>
      <p class="muted">Anschließend die Rechnung in der Buchhaltungssoftware erstellen und hier mit „Rechnung erfassen“ zuordnen. Der Auftrag kann erst danach kaufmännisch abgeschlossen werden.</p>`;
    return content;
  }

  async function prepare() {
    // Ungespeicherte Eingaben zuerst speichern; scheitert das, bleibt das Formular unverändert.
    if (dirty) {
      try {
        await save({ quiet: true });
      } catch (exception) {
        showDraftError(exception);
        return;
      }
    }
    if (!await CalightModal.confirm({ title: "Abrechnung vorbereiten", content: prepareSummary(), confirmLabel: "Vorbereiten" })) return;
    try {
      await B.withConfirmation((confirm) => api(`/api/billings/${encodeURIComponent(id)}/prepare`, { method: "POST", body: { version: billing.version, confirm } }));
    } catch (exception) {
      showDraftError(exception);
      return;
    }
    await reload("Abrechnung vorbereitet.");
  }

  function renderContent() {
    const container = root.querySelector("[data-content]");
    const hint = root.querySelector("[data-content-hint]");
    if (billing.permissions.edit) {
      hint.textContent = "";
      renderEditor(container);
      return;
    }
    hint.textContent = billing.status === "draft"
      ? (billing.order?.billingClosed ? "Nicht bearbeitbar: Auftrag kaufmännisch abgeschlossen." : "Nicht bearbeitbar.")
      : "Unveränderlicher Stand";
    container.innerHTML = `${linesTable(billing.lines)}${billing.notes ? `<p class="muted">Interne Bemerkung: ${esc(billing.notes)}</p>` : ""}`;
  }

  /**
   * Leistungsnachweise je Rapport (Phase 5.3.1): jeder Rapport genau einmal mit seinen Positionen und
   * nachträglichen Zuordnungen, Gegenüberstellung Rechnungsbetrag/zugeordnet und – falls nichts mehr
   * zuordenbar ist – deaktivierte Aktion mit Hinweis statt späterer Fehlermeldung.
   */
  function renderSources() {
    const section = root.querySelector("[data-sources-section]");
    const p = billing.permissions;
    section.hidden = !billing.evidence.length && !p.allocate;
    if (section.hidden) return;
    const allocation = billing.allocation ?? { available: false, hint: "" };
    root.querySelector("[data-sources-actions]").innerHTML = p.allocate
      ? `<button class="button button-light button-small" type="button" data-allocate data-icon="link"${allocation.available ? "" : ` disabled aria-describedby="billing-allocate-hint"`}>Rapportleistungen zuordnen</button>
        ${allocation.available ? "" : `<small class="muted billing-reports-hint" id="billing-allocate-hint">${esc(allocation.hint)}</small>`}` : "";
    const summary = billing.assignmentSummary;
    const summaryHtml = summary && billing.evidence.length ? `<dl class="billing-assignment-summary">
        <div><dt>Rechnungsbetrag</dt><dd>${esc(B.money(summary.invoiceNetTotal))}</dd></div>
        <div><dt>Zugeordnete Leistung</dt><dd>${esc(B.money(summary.assignedNetTotal))}</dd></div>
        <div class="${summary.differenceNetTotal !== "0.00" ? "is-warning" : ""}"><dt>Differenz</dt><dd>${esc(B.money(summary.differenceNetTotal))}${billing.assignment?.label ? `<small>${esc(billing.assignment.label)}</small>` : ""}</dd></div>
      </dl>` : "";
    const entryRow = (entry) => {
      const sign = entry.reversed ? '<small class="billing-hint">Aufgehoben</small>' : "";
      const who = entry.source === "allocation"
        ? `<small class="muted">${esc(entry.userName || "")} · ${esc(format.dateTime(entry.at))}${entry.reason ? ` · ${esc(entry.reason)}` : ""}</small>
          ${entry.reversal ? `<small class="muted">Aufgehoben: ${esc(entry.reversal.userName || "")} · ${esc(format.dateTime(entry.reversal.at))}${entry.reversal.reason ? ` · ${esc(entry.reversal.reason)}` : ""}</small>` : ""}` : "";
      return `<tr class="${entry.reversed ? "billing-discarded" : ""}">
        <td class="billing-line-text">${esc(entry.description || "")}</td>
        <td class="m-num">${entry.quantity !== null ? `${esc(B.quantityText(entry.quantity))} ${esc(entry.unit || "")}` : ""}</td>
        <td class="m-num">${entry.unitPrice !== null && entry.unitPrice !== undefined ? esc(B.money(entry.unitPrice)) : ""}</td>
        <td class="m-num">${esc(B.money(entry.amount))}</td>
        <td><span>${esc(entry.sourceLabel)}</span>${sign}${who}</td>
        <td>${entry.canReverse && p.reverseAllocation ? `<button class="table-action" type="button" data-reverse="${esc(entry.allocationId)}" data-icon="x">Aufheben</button>` : ""}</td></tr>`;
    };
    const reports = billing.evidence.map((report) => `<section class="billing-evidence">
        <header class="billing-evidence-head">
          <a href="/work-reports/${encodeURIComponent(report.id)}"><strong>Rapport ${esc(report.number)}</strong></a>
          <span class="muted">${esc(B.period(report.workDate, report.workDateTo || report.workDate))}${report.superseded ? " · durch Korrektur ersetzt" : ""}</span>
          <span class="billing-evidence-total">${esc(B.money(report.total))}</span>
          <a class="table-action" data-icon="file-down" href="${esc(report.pdfUrl)}" target="_blank" rel="noopener">PDF</a>
        </header>
        <div class="measurement-table-wrap"><table class="measurement-totals billing-evidence-table">
          <colgroup><col><col class="billing-col-qty-unit"><col class="billing-col-money"><col class="billing-col-money"><col class="billing-col-source"><col class="billing-col-action"></colgroup>
          <thead><tr><th>Leistung</th><th class="m-num">Menge</th><th class="m-num">Einzelpreis</th><th class="m-num">Netto</th><th>Zuordnung</th><th><span class="visually-hidden">Aktionen</span></th></tr></thead>
          <tbody>${report.entries.map(entryRow).join("")}</tbody></table></div>
      </section>`).join("");
    const closedHint = billing.evidence.some((report) => report.entries.some((entry) => entry.source === "allocation" && !entry.reversed)) && p.allocate && !p.reverseAllocation
      ? '<p class="muted">Zuordnungen können nicht aufgehoben werden, solange der Auftrag kaufmännisch abgeschlossen ist; dafür die Abrechnung des Auftrags wieder öffnen.</p>' : "";
    root.querySelector("[data-sources]").innerHTML = summaryHtml + (reports || '<p class="empty-state">Noch keine Leistungsnachweise zugeordnet.</p>') + closedHint;
  }

  function renderFiles() {
    const section = root.querySelector("[data-files-section]");
    section.hidden = billing.status === "draft" && !billing.files.length;
    root.querySelector("[data-files-actions]").innerHTML = billing.permissions.upload
      ? `<label class="button button-light button-small" data-icon="file-up">${billing.files.some((file) => file.current) ? "PDF ersetzen" : "PDF hochladen"}<input type="file" data-upload accept="application/pdf,image/jpeg,image/png,image/webp" hidden></label>` : "";
    root.querySelector("[data-files]").innerHTML = billing.files.length
      ? `<div class="offer-detail-list">${billing.files.map((file) => `<div class="offer-detail-row">
          <a class="offer-detail-main" href="${esc(file.url)}" target="_blank" rel="noopener"><strong>${esc(file.name)}</strong><small>${esc(format.dateTime(file.uploadedAt))}${file.uploadedByName ? ` · ${esc(file.uploadedByName)}` : ""}${file.current ? "" : ` · ersetzt am ${esc(format.dateTime(file.replacedAt))}`}</small></a>
          <span class="status-badge ${file.current ? "status-billing-booked" : "status-billing-muted"}">${file.current ? "Aktuell" : "Ersetzt"}</span>
          <a class="table-action" data-icon="download" href="${esc(file.url)}?download=1">Herunterladen</a></div>`).join("")}</div>`
      : '<p class="empty-state">Noch kein Rechnungs-PDF hinterlegt.</p>';
  }

  // Verlauf (Phase 5.3.1): Aktion, Benutzer, Zeitpunkt, Begründung und geänderte Werte als Vorher/Nachher,
  // deutsch formatiert; leere Werte werden ausgeblendet.
  const DATE_FIELDS = ["Belegdatum", "Rechnungsdatum"];
  const MONEY_FIELDS = ["Nettobetrag", "Bruttobetrag"];
  const historyValue = (key, value) => {
    if (value === null || value === undefined || value === "") return "–";
    if (DATE_FIELDS.includes(key) && /^\d{4}-\d{2}-\d{2}$/.test(String(value))) return format.date(value);
    if (MONEY_FIELDS.includes(key) && /^-?\d+(\.\d+)?$/.test(String(value))) return B.money(value);
    return String(value);
  };
  function historyChanges(event) {
    const keys = Object.keys({ ...(event.before || {}), ...(event.after || {}) })
      .filter((key) => !["", null, undefined].includes(event.after?.[key]) || !["", null, undefined].includes(event.before?.[key]))
      // Bei Änderungen nur tatsächlich geänderte Werte.
      .filter((key) => !event.before || String(event.before[key] ?? "") !== String(event.after?.[key] ?? ""));
    if (!keys.length) return "";
    return `<dl class="billing-history-changes">${keys.map((key) => `<div><dt>${esc(key)}</dt><dd>${event.before
      ? `<span class="billing-history-before">${esc(historyValue(key, event.before?.[key]))}</span><span aria-hidden="true"> → </span><span class="visually-hidden">geändert in</span>${esc(historyValue(key, event.after?.[key]))}`
      : esc(historyValue(key, event.after?.[key]))}</dd></div>`).join("")}</dl>`;
  }
  function renderHistory() {
    root.querySelector("[data-history]").innerHTML = billing.events.length ? `<ol class="billing-history">${billing.events.map((event) => `<li class="billing-history-entry">
        <div class="billing-history-head"><strong>${event.billingId ? `<a href="/billings/${encodeURIComponent(event.billingId)}">${esc(event.label)}</a>` : esc(event.label)}</strong>
          <span class="muted">${[event.userName ? esc(event.userName) : "", `<time datetime="${esc(event.at)}">${esc(format.dateTime(event.at))}</time>`].filter(Boolean).join(" · ")}</span></div>
        ${event.note ? `<p class="billing-history-note">${esc(event.note)}</p>` : ""}
        ${historyChanges(event)}
      </li>`).join("")}</ol>` : '<p class="empty-state">Noch keine Einträge.</p>';
  }

  function render() {
    renderHeader();
    renderContent();
    renderRelations();
    renderSources();
    renderFiles();
    renderHistory();
  }

  // --- Aktionen ------------------------------------------------------------
  root.querySelector("[data-actions]").addEventListener("click", async (event) => {
    const target = event.target.closest("button");
    if (!target) return;
    target.closest("details.context-menu")?.removeAttribute("open");
    try {
      if (target.matches("[data-save]")) {
        await save().catch(showDraftError);
      } else if (target.matches("[data-prepare]")) {
        await prepare();
      } else if (target.matches("[data-book]")) {
        B.bookDialog(billing, { onDone: () => reload("Rechnung erfasst.").catch(fail) });
      } else if (target.matches("[data-discard]")) {
        B.discardDialog(billing, { onDone: () => reload("Abrechnung verworfen.").catch(fail) });
      } else if (target.matches("[data-correction]")) {
        CalightBillingCorrections.correctionDialog(billing, target.dataset.correction, { onDone: () => reload("Beleg erfasst.").catch(fail) });
      } else if (target.matches("[data-replacement]")) {
        CalightBillingCorrections.replacementDialog(billing, { onDone: (result) => location.assign(`/billings/${encodeURIComponent(result.id)}`) });
      } else if (target.matches("[data-reverse-write-off]")) {
        CalightBillingCorrections.reverseWriteOffDialog(billing, { onDone: () => reload("Ausbuchung aufgehoben.").catch(fail) });
      } else if (target.matches("[data-correct]")) {
        B.correctDialog(billing, { onDone: () => reload("Rechnungsdaten berichtigt.").catch(fail) });
      } else if (target.matches("[data-classify]")) {
        B.classifyDifferenceDialog(billing, { onDone: () => reload("Differenz eingeordnet.").catch(fail) });
      } else if (target.matches("[data-delete]")) {
        if (!await CalightModal.confirm({ title: "Entwurf löschen", content: "Den Entwurf endgültig löschen? Entwürfe haben noch keine Nummer.", confirmLabel: "Löschen", danger: true })) return;
        await api(`/api/billings/${encodeURIComponent(id)}`, { method: "DELETE", body: { version: billing.version } });
        setDirty(false);
        location.assign(billing.order ? `/orders/${encodeURIComponent(billing.order.id)}#billing` : "/billings");
      }
    } catch (exception) {
      fail(exception);
    }
  });

  root.querySelector("[data-sources-section]").addEventListener("click", async (event) => {
    const target = event.target.closest("button");
    if (!target) return;
    try {
      if (target.matches("[data-allocate]")) {
        await B.allocationDialog({ orderId: billing.order.id, billingId: id, onDone: () => reload("Leistungen zugeordnet.").catch(fail) });
      } else if (target.matches("[data-reverse]")) {
        const reasonForm = document.createElement("form");
        reasonForm.className = "form-stack";
        reasonForm.innerHTML = `<p>Die Zuordnung bleibt sichtbar und wird durch eine Gegenbuchung aufgehoben. Die Leistung ist danach wieder abrechenbar.</p>${B.field("Begründung", '<textarea name="reason" rows="2" maxlength="500" required></textarea>', { required: true })}`;
        const confirmed = await CalightModal.open({ title: "Zuordnung aufheben", content: reasonForm, initialFocus: "[name=reason]",
          actions: [{ label: "Abbrechen", value: false }, { label: "Aufheben", value: true, primary: true, validate: true }] });
        if (!confirmed) return;
        await api(`/api/billings/${encodeURIComponent(id)}/allocations/${encodeURIComponent(target.dataset.reverse)}/reverse`, { method: "POST", body: { reason: reasonForm.elements.reason.value.trim() } });
        await reload("Zuordnung aufgehoben.");
      }
    } catch (exception) {
      fail(exception);
    }
  });

  root.querySelector("[data-files-actions]").addEventListener("change", async (event) => {
    const input = event.target.closest("[data-upload]");
    const file = input?.files?.[0];
    if (!file) return;
    try {
      let reason = "";
      if (billing.files.some((entry) => entry.current)) {
        const reasonForm = document.createElement("form");
        reasonForm.className = "form-stack";
        reasonForm.innerHTML = `<p>Das bisherige PDF bleibt als „ersetzt“ erhalten.</p>${B.field("Begründung", '<textarea name="reason" rows="2" maxlength="500" required></textarea>', { required: true })}`;
        const confirmed = await CalightModal.open({ title: "Rechnungs-PDF ersetzen", content: reasonForm, initialFocus: "[name=reason]",
          actions: [{ label: "Abbrechen", value: false }, { label: "Ersetzen", value: true, primary: true, validate: true }] });
        if (!confirmed) return;
        reason = reasonForm.elements.reason.value.trim();
      }
      await B.send(`/api/billings/${encodeURIComponent(id)}/files`, { reason }, { file });
      await reload("Rechnungs-PDF gespeichert.");
    } catch (exception) {
      fail(exception);
    } finally {
      input.value = "";
    }
  });

  window.addEventListener("beforeunload", (event) => {
    if (dirty) {
      event.preventDefault();
      event.returnValue = "";
    }
  });
  document.addEventListener("calight:billing-reload", () => reload().catch(fail));
  reload().catch(fail);
})();
