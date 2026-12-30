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
  /** Neuer Entwurf aus den freigegebenen Leistungen eines Korrekturbelegs; danach zum Entwurf wechseln. */
  async function rebillDraft(correctionId) {
    const draft = await B.send(`/api/billings/${encodeURIComponent(correctionId)}/rebill-draft`, {});
    location.assign(`/billings/${encodeURIComponent(draft.id)}`);
  }
  /** Nach einer Korrektur mit Freigabe: auf Wunsch sofort einen Entwurf mit den freigegebenen Leistungen anlegen. */
  async function afterCorrection(result) {
    const released = (result?.impact?.releasedItems || []).some((item) => item.direction === "release") && !result.impact.transfer;
    const correctionId = result?.createdIds?.[0];
    if (released && correctionId && !billing.order?.billingClosed && await CalightModal.confirm({
      title: "Freigegebene Leistungen abrechnen?",
      content: "Die freigegebenen Leistungen sind wieder abrechenbar. Jetzt einen neuen Abrechnungsentwurf mit genau diesen Leistungen anlegen?",
      confirmLabel: "Entwurf anlegen", cancelLabel: "Später",
    })) {
      await rebillDraft(correctionId);
      return;
    }
    await reload("Beleg erfasst.");
  }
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
      // Phase 5.5.3: freigegebene Leistungen über den normalen Ablauf neu abrechnen (neuer Entwurf, nur auf Wunsch).
      c.rebillReleased ? '<button class="button" type="button" data-rebill-draft data-icon="plus">Freigegebene Leistungen abrechnen</button>' : "",
    ];
  }
  /**
   * Phase 5.7.2: Leistungsaufstellung (Anlage zur externen Rechnung) und Rechnungstext. Schlussrechnung:
   * Standard Gesamtleistung, Restleistung im Menü; mit erfasster Rechnung zusätzlich mit Rechnungsangaben.
   */
  function statementActions() {
    const s = billing.statement;
    if (!s?.available) return [];
    const base = `/api/billings/${encodeURIComponent(billing.id)}/statement-pdf`;
    const href = (params) => (Object.keys(params).length ? `${base}?${new URLSearchParams(params)}` : base);
    const main = s.defaultVariant ? { variant: s.defaultVariant } : {};
    const outputs = Object.entries(s.variants || {}).filter(([value]) => value !== s.defaultVariant).map(([value, label]) => ({ href: href({ variant: value }), label }));
    if (s.withInvoice) outputs.push({ href: href({ ...main, invoice: "1" }), label: "Mit Rechnungsnummer" });
    const label = s.preview ? "Leistungsaufstellung (Vorschau)" : "Leistungsaufstellung";
    const title = s.defaultVariant ? `${s.variants[s.defaultVariant]} (Standard)` : "";
    return [
      Calight.pdfButton(href(main), label, { title, outputs }),
      s.text ? '<button class="button button-light" type="button" data-invoice-text data-icon="copy">Rechnungstext</button>' : "",
    ];
  }
  function moreActions() {
    const p = billing.permissions;
    return [
      p.correct ? '<button type="button" data-correct data-icon="file-text">Erfasste Rechnungsdaten berichtigen</button>' : "",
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
    // Ohne Nummer keine eigene Zeile: Status „Entwurf“ steht bereits im Badge (keine Doppelanzeige).
    root.querySelector("[data-number]").textContent = billing.number || "";
    root.querySelector("[data-number]").hidden = !billing.number;
    root.querySelector("[data-title]").textContent = billing.title;
    root.querySelector("[data-current-crumb]").textContent = billing.number || "Entwurf";
    document.title = `${billing.number || "Entwurf"} · Abrechnungen`;
    // Herkunft nur, wenn sie etwas aussagt (nacherfasst, Altbestand).
    // Im bearbeitbaren Entwurf steht die Belegart im Kopfeditor – hier nicht doppelt.
    root.querySelector("[data-status-line]").innerHTML = `${B.statusBadge(billing)}${billing.permissions.edit ? "" : `<span>${esc(billing.kindLabel)}</span>`}`
      + `${billing.origin !== "prepared" ? `<span>${esc(billing.originLabel)}</span>` : ""}${B.flags(billing)}`;
    const p = billing.permissions;
    root.querySelector("[data-actions]").innerHTML = [
      p.edit ? '<button class="button button-light" type="button" data-save data-shortcut-save data-icon="save">Entwurf speichern</button>' : "",
      // Phase 5.6.1: Schlussrechnung erst nach Erfassen/Verwerfen der übrigen vorbereiteten Abrechnungen (Grund im Hinweis darunter).
      p.prepare ? (billing.final?.prepared?.length
        ? '<button class="button" type="button" data-icon="check" disabled title="Erst möglich, wenn die übrigen vorbereiteten Abrechnungen erfasst oder verworfen sind (siehe Hinweis).">Vorbereiten</button>'
        : '<button class="button" type="button" data-prepare data-icon="check">Vorbereiten</button>') : "",
      // Phase 5.7.3: mit aktivem Modul zwei Wege – eigene Rechnung erstellen oder externe Rechnung erfassen.
      p.issueInvoice ? '<button class="button" type="button" data-issue-invoice data-icon="file-text">Rechnung erstellen</button>' : "",
      billing.ownInvoice ? Calight.pdfButton(billing.ownInvoice.pdfUrl, billing.ownInvoice.documentKind === "correction" ? "Korrekturbeleg (PDF)" : "Rechnung (PDF)", { title: "Archiviertes Original", variants: false }) : "",
      ...statementActions(),
      p.book ? `<button class="button${p.issueInvoice ? " button-light" : ""}" type="button" data-book data-icon="clipboard-check">${p.issueInvoice ? "Externe Rechnung erfassen" : "Rechnung erfassen"}</button>` : "",
      p.discard ? '<button class="button button-light" type="button" data-discard data-icon="x">Verwerfen</button>' : "",
      ...correctionActions(),
      moreMenu(moreActions()),
    ].join("");
    // Kunde und Auftrag kompakt: Auftragstitel nur, wenn er von der sichtbaren Bezeichnung abweicht.
    const sameTitle = billing.order && billing.title.trim().toLocaleLowerCase("de").includes(billing.order.title.trim().toLocaleLowerCase("de"));
    const order = billing.order
      ? `<a href="/orders/${encodeURIComponent(billing.order.id)}#billing"${sameTitle ? ` title="${esc(billing.order.title)}"` : ""}>${esc(billing.order.number)}${sameTitle ? "" : ` · ${esc(billing.order.title)}`}</a>` : "–";
    const facts = [["Kunde · Auftrag", `${esc(billing.customerName)} · ${order}`]];
    if (billing.objectName) facts.push(["Objekt", esc(billing.objectName)]);
    // Im bearbeitbaren Entwurf stehen Empfänger, Zeitraum und Summe im Editor (keine Doppelanzeige).
    if (!p.edit) {
      facts.push(["Rechnungsempfänger", `${B.recipientHtml(billing.recipient)}${billing.recipient?.historical ? "<small class=\"muted\">Stand bei Vorbereitung bzw. Erfassung</small>" : ""}`]);
      facts.push(["Leistungszeitraum", esc(B.period(billing.periodFrom, billing.periodTo) || "–")]);
      if (draft) facts.push(["Entwurf netto", B.amountHtml(billing)]);
      // Kompakter Kopf (14.4): bei erfasster Rechnung steht der vorbereitete Betrag beim Rechnungsbetrag.
      else if (billing.preparedNetTotal !== null && billing.status !== "booked") facts.push(["Vorbereitet netto", esc(B.money(billing.preparedNetTotal))]);
    }
    if (billing.status === "booked") {
      facts.push([billing.ownInvoice ? "In Calight erstellt" : "Rechnung", `${esc(billing.externalNumber)}<small>vom ${esc(format.date(billing.externalDate))}${billing.ownInvoice
        ? ` · ${esc(billing.ownInvoice.taxModeLabel)}${billing.ownInvoice.taxMode === "standard" ? ` · USt ${esc(B.money(billing.ownInvoice.taxTotal))}` : ""}` : ""}</small>`],
        ["Rechnungsbetrag netto", `${esc(B.money(billing.externalNetTotal))}<small>${[billing.externalGrossTotal !== null ? `brutto ${esc(B.money(billing.externalGrossTotal))}` : "",
          billing.preparedNetTotal !== null ? `vorbereitet ${esc(B.money(billing.preparedNetTotal))}` : ""].filter(Boolean).join(" · ")}</small>`]);
      if (billing.hasDifference) {
        const kind = billing.differenceKindLabel ? esc(billing.differenceKindLabel) : (billing.unclassifiedDifference ? '<span class="status-badge status-billing-flag">Nicht eingeordnet</span>' : "");
        const reason = billing.differenceReason && billing.differenceReason !== billing.differenceKindLabel ? esc(billing.differenceReason) : "";
        facts.push(["Differenz zum vorbereiteten Betrag", `${esc(B.money(billing.difference))}<small>${[kind, reason].filter(Boolean).join(" · ")}</small>`]);
      }
      if (billing.cumulativeNetTotal !== null && billing.cumulativeNetTotal !== undefined) {
        facts.push(["Kumulierte Rechnung", `${esc(B.money(billing.cumulativeNetTotal))} Leistungsstand<small>abzüglich bereits berücksichtigt ${esc(B.money(billing.cumulativePreviousNetTotal))} = ${esc(B.money(billing.externalNetTotal))} neu berechnet</small>`]);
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
        <td class="m-num">${line.quantity !== null ? esc(format.quantity(line.quantity)) : ""}</td><td>${esc(line.unit)}</td>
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

  // --- Entwurf bearbeiten (Phase 5.5.2.1: kompakter, gruppierter Positionseditor) ----------------------
  const decimalText = (value) => (value === null || value === undefined || value === "" ? "" : String(value).replace(/(\.\d*?)0+$/, "$1").replace(/\.$/, "").replace(".", ","));
  const moneyText = (value) => (value === null || value === undefined || value === "" ? "" : String(value).replace(".", ","));
  const removeButton = '<button class="icon-button billing-line-remove" type="button" data-remove-line data-icon="trash" title="Position entfernen" aria-label="Position entfernen"></button>';
  const describe = (line, placeholder = "") => `<textarea name="description" rows="1" data-autogrow maxlength="500" aria-label="Beschreibung"${placeholder ? ` placeholder="${esc(placeholder)}"` : ""}>${esc(line.description ?? "")}</textarea>`;

  /** Freie (manuelle) Position: Art, Text, Menge, Einheit und Preis frei bearbeitbar. */
  const lineRow = (line, kinds) => {
    if (line.kind === "work_report_item") return reportLineRow(line);
    if (line.kind === "position" && line.origin) return positionLineRow(line);
    if (line.system) return systemLineRow(line);
    const progress = line.kind === "progress_amount";
    // Rapportleistungen entstehen nur über „Leistungen übernehmen“, nie durch Umstellen der Art.
    const entries = Object.entries(kinds).filter(([key]) => !["work_report_item", "position", "progress_deduction"].includes(key));
    const kind = entries.length > 1
      ? `<select name="kind" class="billing-kind-select" aria-label="Art">${entries.map(([key, label]) => `<option value="${esc(key)}"${key === line.kind ? " selected" : ""}>${esc(label)}</option>`).join("")}</select>`
      : `<input type="hidden" name="kind" value="${esc(entries[0]?.[0] ?? line.kind)}">`;
    return `<tr data-line data-manual-line data-path="manual">
      <td class="billing-line-number" data-line-number></td>
      <td class="billing-line-main"><div class="billing-line-text-edit">${kind}${describe(line, progress ? "Abschlag" : "Beschreibung")}</div></td>
      <td>${progress ? "" : `<input name="quantity" inputmode="decimal" value="${esc(decimalText(line.quantity))}" aria-label="Menge"${line.kind === "flat" ? ' placeholder="1"' : ""}>`}</td>
      <td>${progress ? "" : `<input name="unit" maxlength="20" value="${esc(line.unit ?? "")}" aria-label="Einheit"${line.kind === "flat" ? ' placeholder="psch"' : ""}>`}</td>
      <td>${progress ? "" : `<input name="unitPrice" inputmode="decimal" value="${esc(moneyText(line.unitPrice))}" aria-label="Einzelpreis" placeholder="0,00">`}</td>
      <td class="m-num">${progress ? `<input name="lineTotal" inputmode="decimal" value="${esc(moneyText(line.lineTotal))}" aria-label="Betrag" placeholder="0,00">` : '<span data-line-total></span>'}</td>
      <td>${removeButton}</td>
    </tr>`;
  };
  /** Rapportleistung: Herkunft fest, Einheit und Preis aus der Leistungsbewertung; Menge für Teilabrechnung änderbar. */
  const reportLineRow = (line) => `<tr data-line data-report-line data-path="report|${esc(line.workReportId)}" data-search="${esc(`${line.workReportNumber || ""} ${line.description || ""}`)}">
      <td class="billing-line-number" data-line-number></td>
      <td class="billing-line-main"><input type="hidden" name="kind" value="work_report_item"><input type="hidden" name="workReportItemId" value="${esc(line.workReportItemId)}">
        ${describe(line)}${line.stale ? '<small class="billing-hint">Bewertung geändert – bitte entfernen und neu übernehmen</small>' : ""}</td>
      <td><input name="quantity" inputmode="decimal" value="${esc(decimalText(line.quantity))}" aria-label="Menge"${line.availableQuantity !== null && line.availableQuantity !== undefined ? ` title="verfügbar ${esc(format.quantity(line.availableQuantity))}"` : ""}></td>
      <td class="billing-fixed"><input type="hidden" name="unit" value="${esc(line.unit ?? "")}">${esc(line.unit ?? "")}</td>
      <td class="m-num billing-fixed"><input type="hidden" name="unitPrice" value="${esc(moneyText(line.unitPrice))}">${line.unitPrice !== null && line.unitPrice !== undefined ? esc(B.money(line.unitPrice)) : ""}</td>
      <td class="m-num"><span data-line-total></span></td>
      <td>${removeButton}</td>
    </tr>`;
  /**
   * Konflikte gruppiert (Phase 5.5.4, 13.1): je Art eine Zeile mit Anzahl und passender Aktion, Einzelheiten aufklappbar.
   */
  const CONFLICT_TYPES = {
    shorten: ["Mengenüberschreitung", "Auf verfügbare Mengen kürzen", "data-trim-positions", "circle-alert"],
    missing: ["ohne gültige Aufmaßzuordnung", "Neu übernehmen", "data-retake-positions", "refresh-cw"],
    unavailable: ["nicht mehr verfügbar", "Betroffene Positionen entfernen", "data-remove-conflicts", "trash"],
    review: ["mit sonstigen Abweichungen", "Details prüfen", "data-review-conflicts", "eye"],
  };
  const conflictNotice = (conflicts) => {
    const groups = new Map();
    for (const conflict of conflicts) {
      const type = CONFLICT_TYPES[conflict.type] ? conflict.type : "review";
      groups.set(type, [...(groups.get(type) ?? []), conflict]);
    }
    return `<div class="notice notice-warning billing-conflicts" data-position-conflicts><p><strong>Verfügbare Mengen haben sich geändert.</strong> Bitte vor dem Speichern bereinigen.</p>
      ${[...groups].map(([type, list]) => {
        const [label, action, attribute, icon] = CONFLICT_TYPES[type];
        const count = new Set(list.map((conflict) => conflict.lineId || conflict.key || conflict.message)).size;
        return `<details class="billing-conflict-group"><summary><span>${esc(format.count(count, "Position", "Positionen"))} ${esc(type === "shorten" ? "mit Mengenüberschreitung" : label)}</span>
          <button class="button button-light button-small" type="button" ${attribute} data-icon="${icon}">${esc(action)}</button></summary>
          <ul>${list.map((conflict) => `<li>${esc(conflict.message)}</li>`).join("")}</ul></details>`;
      }).join("")}</div>`;
  };
  const conflictFor = (line) => (billing.positionConflicts || []).find((conflict) => conflict.key === line.origin?.key);
  const titlePath = (origin) => [origin.sourceLabel || "Auftragsgrundlage", ...(origin.titles ?? [])];
  /** Übernommene Vertragsposition: Nummer, Text, Menge direkt; Einheit und EP geschützt; Herkunft per Aufklapppfeil. */
  const positionLineRow = (line) => {
    const conflict = conflictFor(line);
    const origin = line.origin;
    return `<tr data-line data-position-line data-path="${esc(titlePath(origin).join("|"))}" data-search="${esc(`${origin.number} ${origin.shortText} ${line.description}`)}"${conflict ? ' class="has-conflict"' : ""}>
      <td class="billing-line-number"><button type="button" class="tree-toggle" data-line-details="${esc(line.id)}" aria-expanded="false" aria-label="Herkunft anzeigen"></button>${esc(origin.number)}</td>
      <td class="billing-line-main"><input type="hidden" name="kind" value="position"><input type="hidden" name="lineId" value="${esc(line.id)}">
        ${describe({ description: line.description || origin.shortText })}${origin.basis === "contract" ? '<span class="status-badge status-billing-muted">nach Vertrag</span>' : ""}${origin.decision ? `<span class="status-badge status-billing-flag">${esc(origin.potLabel)}</span>` : ""}
        ${conflict ? `<small class="billing-hint">${esc(conflict.message)}</small>` : ""}</td>
      <td><input name="quantity" inputmode="decimal" value="${esc(decimalText(line.quantity))}" aria-label="Menge ${esc(origin.number)}"></td>
      <td class="billing-fixed">${esc(line.unit ?? "")}</td>
      <td class="m-num billing-fixed"><input type="hidden" name="unitPrice" value="${esc(moneyText(line.unitPrice))}">${esc(B.money(line.unitPrice))}</td>
      <td class="m-num"><span data-line-total></span></td>
      <td>${removeButton}</td>
    </tr>
    <tr class="billing-line-detail" data-detail-for="${esc(line.id)}" hidden><td></td><td colspan="6">${originDetail(line)}</td></tr>`;
  };
  /** Herkunft: Vertragsgrundlage, Preisgrundlage, Mengenstand und Aufmaßbeiträge getrennt nach Vertrags- und Mehrmenge. */
  const originDetail = (line) => {
    const origin = line.origin;
    const unit = origin.unit || line.unit || "";
    const price = line.unitPrice;
    const parts = (origin.measurements ?? []).flatMap((entry) => [
      Number(entry.withinQuantity) > 0 ? [entry, "Vertragsmenge", entry.withinQuantity] : null,
      Number(entry.overrunQuantity) > 0 ? [entry, origin.decision ? "Mehrmenge" : "Mehrmenge anerkannt", entry.overrunQuantity] : null,
      Number(entry.withinQuantity) <= 0 && Number(entry.overrunQuantity) <= 0 ? [entry, "Menge", entry.quantity] : null,
    ].filter(Boolean));
    const amount = (quantity) => B.money(exact.fromUnits(exact.lineCents(exact.toUnits(quantity, 3), price), 2));
    return `<div class="billing-origin-detail">
      <dl class="billing-origin-facts">
        <div><dt>Vertragsposition</dt><dd>${esc(origin.number)} ${esc(origin.shortText)}</dd></div>
        <div><dt>Grundlage</dt><dd>${esc([origin.sourceLabel, origin.potLabel, origin.basisLabel].filter(Boolean).join(" · "))}</dd></div>
        ${origin.agreedQuantity !== null ? `<div><dt>Vereinbart</dt><dd>${esc(format.quantity(origin.agreedQuantity, unit))}</dd></div>` : ""}
        <div><dt>Abgerechnet · reserviert</dt><dd>${esc(format.quantity(origin.billed, unit))} · ${esc(format.quantity(origin.reserved, unit))}</dd></div>
        <div><dt>Noch verfügbar</dt><dd>${esc(format.quantity(origin.available, unit))}</dd></div>
        ${origin.decision ? `<div><dt>Mehrmengenentscheidung</dt><dd>${esc(origin.decision.label)}${origin.decision.reason ? ` · ${esc(origin.decision.reason)}` : ""}</dd></div>` : ""}
      </dl>
      ${parts.length ? `<table class="billing-origin-table"><tbody>${parts.map(([entry, label, quantity]) => `<tr>
          <td><a href="/measurements/${encodeURIComponent(entry.id)}" target="_blank" rel="noopener">${esc(entry.number)}</a>${entry.transferred ? ' <span class="muted">(Übertrag)</span>' : ""}</td>
          <td>${esc(label)}</td><td class="m-num">${esc(format.quantity(quantity, unit))}</td><td class="m-num">${esc(amount(quantity))}</td></tr>`).join("")}</tbody>
        <tfoot><tr><td colspan="2">Gesamt</td><td class="m-num">${esc(format.quantity(line.quantity, unit))}</td><td class="m-num">${esc(B.money(line.lineTotal))}</td></tr></tfoot></table>` : ""}
    </div>`;
  };
  /** Nachlass bzw. Aufschlag laut Angebot: wird beim Speichern aus den Positionszeilen neu berechnet. */
  const systemLineRow = (line) => `<tr data-line data-system-line data-path="system">
      <td class="billing-line-number" data-line-number></td>
      <td class="billing-line-main">${esc(line.description)} <small class="muted">automatisch aus den Positionen</small></td>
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

  /**
   * Gruppierung wie im Leistungsverzeichnis des Auftrags: Vertragsgrundlage, Titel und Untertitel als
   * Gruppenzeilen mit Summe; Rapporte je Rapport; freie Positionen; zuletzt Nachlass bzw. Aufschlag.
   */
  function groupedRows(lines, kinds) {
    const rows = [];
    // Reihenfolge des Leistungsverzeichnisses (stabil): später ergänzte Leistungen erscheinen unter ihrem
    // vorhandenen Titel statt den Titel ein zweites Mal zu öffnen (Phase 5.5.4, Abschnitt 22).
    const lvOrder = (line) => (Number.isFinite(line.origin?.lvOrder) ? line.origin.lvOrder : Number.MAX_SAFE_INTEGER);
    const positions = lines.map((line, index) => [line, index]).filter(([line]) => line.kind === "position" && line.origin)
      .sort(([a, ai], [b, bi]) => lvOrder(a) - lvOrder(b) || ai - bi).map(([line]) => line);
    const reports = lines.filter((line) => line.kind === "work_report_item");
    const system = lines.filter((line) => line.system);
    // Verrechnete Abschläge stehen im eigenen Abschnitt „Abschlagsverrechnung“ (Phase 5.6).
    const manual = lines.filter((line) => !positions.includes(line) && !reports.includes(line) && !system.includes(line) && line.kind !== "progress_deduction");
    let last = [];
    for (const line of positions) {
      const path = titlePath(line.origin);
      path.forEach((title, depth) => {
        if (last.slice(0, depth + 1).join("|") === path.slice(0, depth + 1).join("|")) return;
        const id = path.slice(0, depth + 1).join("|");
        rows.push(`<tr class="billing-group depth-${depth}${depth === 0 ? " is-source" : ""}" data-group="${esc(id)}">
          <td>${depth > 0 ? `<button type="button" class="tree-toggle" data-group-toggle="${esc(id)}" aria-expanded="true" aria-label="${esc(title)} ein- oder ausklappen"></button>` : ""}</td>
          <td colspan="4">${depth === 0 ? esc(title) : `<strong>${esc(title)}</strong>`}</td><td class="m-num" data-group-total="${esc(id)}"></td><td></td></tr>`);
      });
      last = path;
      rows.push(positionLineRow(line));
    }
    const byReport = new Map();
    for (const line of reports) byReport.set(line.workReportId, [...(byReport.get(line.workReportId) ?? []), line]);
    for (const [reportId, list] of byReport) {
      const id = `report|${reportId}`;
      rows.push(`<tr class="billing-group depth-0 is-source" data-group="${esc(id)}"><td><button type="button" class="tree-toggle" data-group-toggle="${esc(id)}" aria-expanded="true" aria-label="Rapport ein- oder ausklappen"></button></td>
        <td colspan="4"><a href="/work-reports/${encodeURIComponent(reportId)}" target="_blank" rel="noopener">Rapport ${esc(list[0].workReportNumber || "")}</a></td><td class="m-num" data-group-total="${esc(id)}"></td><td></td></tr>`);
      rows.push(...list.map(reportLineRow));
    }
    rows.push(`<tr class="billing-group depth-0 is-source" data-group="manual" data-manual-head${manual.length ? "" : " hidden"}><td></td><td colspan="4">Weitere Positionen</td><td class="m-num" data-group-total="manual"></td><td></td></tr>`);
    rows.push(`</tbody><tbody data-lines>${manual.map((line) => lineRow(line, kinds)).join("")}</tbody><tbody data-system-lines>${system.map(systemLineRow).join("")}`);
    return rows.join("");
  }

  /** Vorschau der Summen (exakt in Cent) inkl. Titelsummen; maßgeblich bleibt die Serverberechnung. */
  function previewTotals(editor) {
    let total = 0n;
    const groups = new Map();
    // Nummerierung je Gruppe (Phase 5.5.2.3): Vertragspositionen zeigen ihre LV-Nummer, Rapportleistungen und
    // weitere Positionen zählen innerhalb ihrer Gruppe ab 1. Reine Anzeige – keine IDs oder Belegnummern.
    const counters = new Map();
    let number = 0;
    let lineCount = 0;
    editor.querySelectorAll("[data-line]").forEach((row) => {
      const line = readLine(row);
      const numberCell = row.querySelector("[data-line-number]");
      const groupKey = (row.dataset.path || "").startsWith("report|") ? row.dataset.path.split("|").slice(0, 2).join("|") : line.system ? "system" : "manual";
      number = counters.get(groupKey) ?? 0;
      const advance = () => { counters.set(groupKey, ++number); return number; };
      if (!blank(line)) lineCount += 1;
      let cents = 0n;
      if (line.system) {
        if (numberCell) numberCell.textContent = String(advance());
        cents = exact.toUnits(row.querySelector("[data-system-total]").dataset.value, 2);
      } else if (row.querySelector("[name=lineTotal]")) {
        if (numberCell) numberCell.textContent = blank(line) ? "" : String(advance());
        if (validDecimal(line.lineTotal)) cents = exact.toUnits(line.lineTotal, 2);
      } else {
        if (numberCell) numberCell.textContent = blank(line) ? "" : String(advance());
        const quantity = line.quantity || (line.kind === "flat" ? "1" : "");
        const cell = row.querySelector("[data-line-total]");
        if (validDecimal(quantity) && validDecimal(line.unitPrice)) {
          cents = exact.lineCents(exact.toUnits(quantity, 3), line.unitPrice);
          cell.textContent = B.money(exact.fromUnits(cents, 2));
        } else {
          cell.textContent = blank(line) ? "" : "–";
        }
      }
      total += cents;
      const parts = (row.dataset.path || "").split("|");
      for (let depth = 1; depth <= parts.length; depth++) {
        const key = parts.slice(0, depth).join("|");
        groups.set(key, (groups.get(key) ?? 0n) + cents);
      }
    });
    editor.querySelectorAll("[data-group-total]").forEach((cell) => {
      const value = groups.get(cell.dataset.groupTotal);
      cell.textContent = value !== undefined ? B.money(exact.fromUnits(value, 2)) : "";
    });
    const head = editor.querySelector("[data-manual-head]");
    if (head) head.hidden = !editor.querySelector("[data-lines] [data-line]");
    editor.querySelector("[data-draft-total]").textContent = lineCount ? B.money(exact.fromUnits(total, 2)) : "Keine Positionen";
    const count = editor.querySelector("[data-line-count]");
    if (count) count.textContent = lineCount ? `(${lineCount})` : "";
    updateFinal(editor, total);
    return { total: exact.fromUnits(total, 2), count: lineCount };
  }

  /** Suche und Ein-/Ausklappen wirken nur auf die Anzeige; Summen betreffen immer den ganzen Entwurf. */
  function applyVisibility(editor) {
    const query = Calight.normalize(editor.querySelector("[data-line-search]")?.value.trim() ?? "");
    const closed = [...editor.querySelectorAll('[data-group-toggle][aria-expanded="false"]')].map((button) => button.dataset.groupToggle);
    const hiddenBy = (path) => closed.some((id) => path === id || path.startsWith(`${id}|`));
    editor.querySelectorAll("[data-line]").forEach((row) => {
      const match = !query || Calight.normalize(row.dataset.search || row.querySelector("[name=description]")?.value || "").includes(query);
      row.hidden = !match || (!query && hiddenBy(row.dataset.path || ""));
      const detail = row.nextElementSibling?.matches?.(".billing-line-detail") ? row.nextElementSibling : null;
      if (detail) detail.hidden = row.hidden || row.querySelector("[data-line-details]")?.getAttribute("aria-expanded") !== "true";
    });
    editor.querySelectorAll("tr.billing-group[data-group]").forEach((row) => {
      if (row.hasAttribute("data-manual-head")) return;
      const id = row.dataset.group;
      const parent = id.split("|").slice(0, -1).join("|");
      row.hidden = (!query && parent !== "" && hiddenBy(parent))
        || (query && ![...editor.querySelectorAll("[data-line]")].some((line) => !line.hidden && ((line.dataset.path || "") === id || (line.dataset.path || "").startsWith(`${id}|`))));
    });
    Calight.autosize(editor);
  }

  /** Abrechnungsdaten (Belegart, Bezeichnung, Zeitraum, Empfänger) im Kopf; gehören zum Formular „billing-draft“. */
  function renderHeadEditor() {
    const head = root.querySelector("[data-head-editor]");
    const recipient = billing.recipient;
    head.hidden = false;
    head.innerHTML = `<div class="billing-head-grid">
        <div class="billing-head-field"><span class="field-label">Belegart</span><span class="billing-head-value">${esc(billing.kindLabel)}</span></div>
        <label class="billing-head-title"><span class="field-label">Bezeichnung <span aria-hidden="true">*</span></span><input name="title" form="billing-draft" maxlength="200" required value="${esc(billing.title)}"></label>
        <div class="billing-period"><span class="field-label">Leistungszeitraum</span>
          <div class="billing-period-fields">
            <input name="periodFrom" form="billing-draft" type="date" aria-label="Leistungszeitraum von" value="${esc(billing.periodFrom ?? "")}">
            <span aria-hidden="true">bis</span>
            <input name="periodTo" form="billing-draft" type="date" aria-label="Leistungszeitraum bis" value="${esc(billing.periodTo ?? "")}">
          </div>
          <span data-period-hint></span>
        </div>
        <div class="billing-recipient-group">
          <span class="field-label">Rechnungsempfänger und Anschrift</span>
          <div class="billing-recipient-grid">
            <label><span class="visually-hidden">Empfänger</span><select name="recipientCustomerId" form="billing-draft" required>${billing.recipientCustomerId
              ? `<option value="${esc(billing.recipientCustomerId)}" selected>${esc(recipient ? (recipient.number ? `${recipient.number} · ${recipient.name}` : recipient.name) : "")}</option>` : ""}</select></label>
            <label><span class="visually-hidden">Anschrift</span><select name="recipientAddressKey" form="billing-draft"><option value="${esc(billing.recipientAddressKey)}" selected>${esc(recipient?.addressLines?.join(", ") || "Anschrift")}</option></select></label>
          </div>
        </div>
      </div>`;
    sessionStorage.removeItem("calight.billing.periodHint");
    head.querySelector("[data-period-hint]").innerHTML = periodNotice();
  }

  /**
   * Leistungszeitraum (Phase 5.5.2.3): kompakter Sammelhinweis bei fehlenden Zeiträumen, Einzelheiten aufklappbar.
   * Grundlage sind die Leistungsnachweise des Entwurfs; es werden keine Zeiträume erfunden.
   */
  function periodNotice() {
    const sources = [
      ...(billing.measurementEvidence ?? []).map((entry) => ({ label: `Aufmaß ${entry.number}`, from: entry.serviceFrom, to: entry.serviceTo })),
      ...(billing.evidence ?? []).filter((report) => !report.superseded).map((report) => ({ label: `Rapport ${report.number}`, from: report.workDate, to: report.workDateTo || report.workDate })),
    ];
    const missing = sources.filter((source) => !source.from || !source.to);
    if (!missing.length) return "";
    const measurementsMissing = missing.filter((source) => source.label.startsWith("Aufmaß")).length;
    const known = sources.filter((source) => source.from && source.to);
    const text = `Leistungszeitraum unvollständig. ${format.count(missing.length, measurementsMissing === missing.length ? "Aufmaß" : "Nachweis", measurementsMissing === missing.length ? "Aufmaße" : "Nachweise")} ohne Zeitraum.`;
    const rows = sources.map((source) => `<li>${esc(source.label)}: ${source.from && source.to ? esc(B.period(source.from, source.to)) : "<em>kein Zeitraum erfasst</em>"}</li>`).join("");
    const basis = known.length ? `Vorgeschlagener Zeitraum aus ${esc(known.map((source) => source.label).join(", "))} – bitte prüfen.` : "Bitte den Leistungszeitraum manuell erfassen.";
    return `<span class="billing-period-notice"><small class="billing-hint">${esc(text)}</small>
      <details class="billing-period-details"><summary>Details</summary><ul>${rows}</ul><small class="muted">${basis}</small></details></span>`;
  }

  // --- Schlussrechnung (Phase 5.6): Abschlagsverrechnung, Zusammenfassung, offene Restmengen -----------
  const units = (value) => exact.toUnits(value ?? "0", 2);
  const euroUnits = (value) => B.money(exact.fromUnits(value, 2));

  /** Offene Vertragsmengen ohne Entscheidung: kompakte Zusammenfassung, Einzelansicht, Sammelbestätigung. */
  function remainderNotice() {
    const remainders = billing.final?.remainders;
    if (!remainders?.count) return "";
    const rows = remainders.positions.map((position) => `<tr><td>${esc(position.number)}</td><td>${esc(position.shortText)}${position.pending ? ' <span class="status-badge status-billing-muted">zurückgestellt</span>' : ""}</td>
      <td class="m-num">${esc(format.quantity(position.openQuantity, position.unit))}</td><td class="m-num">${esc(B.money(position.value))}</td></tr>`).join("");
    return `<div class="notice billing-final-remainders" data-final-remainders>
      <p>Bei ${esc(format.count(remainders.count, "Position", "Positionen"))} bestehen noch nicht ausgeführte Vertragsmengen im Wert von ${esc(B.money(remainders.value))} netto. Sie sind in dieser Schlussrechnung nicht enthalten.</p>
      <details class="billing-final-list"><summary>Positionen anzeigen</summary>
        <div class="measurement-table-wrap"><table class="measurement-totals billing-final-table"><thead><tr><th>Pos.</th><th>Kurztext</th><th class="m-num">Nicht ausgeführt</th><th class="m-num">Wert netto</th></tr></thead>
          <tbody>${rows}</tbody></table></div></details>
      <div class="billing-final-actions">
        ${billing.permissions.omitRemaining ? '<button class="button button-light button-small" type="button" data-omit-remaining data-icon="x">Alle als entfallen bestätigen</button>' : ""}
        <a class="button button-light button-small" href="${Calight.paths.order(billing.order.id)}#services:lv:open" target="_blank" rel="noopener" data-icon="eye">Einzeln entscheiden</a>
      </div>
      <small class="muted">Nur als entfallen bestätigte Mengen mindern die Prognose. Nichts entfällt automatisch; die Schlussrechnung kann auch mit offenen Restmengen vorbereitet werden.</small>
    </div>`;
  }

  /** Abschläge des Auftrags: ursprünglich, bereits verrechnet, verrechenbar und aktuelle Verrechnung (änderbar im Entwurf). */
  function deductionTable(editable) {
    const offsets = billing.final?.offsets ?? [];
    const current = new Map(billing.lines.filter((line) => line.kind === "progress_deduction").map((line) => [line.relatedLineId, String(line.lineTotal).replace("-", "")]));
    const shown = editable ? offsets : offsets.filter((offset) => current.has(offset.lineId));
    if (!shown.length) return "";
    const rows = shown.map((offset) => {
      const value = current.get(offset.lineId);
      // Unveränderlicher Stand: „bereits verrechnet“ ohne den Betrag dieser Rechnung.
      const used = units(offset.deducted) + units(offset.reserved) - (!editable && value ? units(value) : 0n);
      const notes = [
        offset.state === "cancelled" ? "storniert" : offset.state === "corrected" || offset.state === "fully_corrected" ? `korrigiert, wirksam ${B.money(offset.effective)}` : "",
        editable && units(offset.reserved) > 0n ? `${B.money(offset.reserved)} in vorbereiteter Abrechnung` : "",
        offset.lineId ? "" : "ohne Abschlagszeile erfasst – nicht verrechenbar",
      ].filter(Boolean);
      const enabled = editable && offset.lineId && (offset.deductible || value);
      const label = `<a href="/billings/${encodeURIComponent(offset.billingId)}" target="_blank" rel="noopener">${esc(offset.number || offset.billingNumber || "Abschlag")}</a>`;
      return `<tr data-deduction="${esc(offset.lineId ?? "")}" data-open="${esc(offset.open)}">
        <td>${editable ? `<label class="billing-deduction-check"><input type="checkbox" data-deduction-include${value ? " checked" : ""}${enabled ? "" : " disabled"} aria-label="${esc(offset.label)} verrechnen"> ${label}</label>` : label}
          <small class="muted">${esc([offset.date ? `vom ${format.date(offset.date)}` : "", ...notes].filter(Boolean).join(" · "))}</small></td>
        <td class="m-num billing-col-optional">${esc(B.money(offset.original))}</td>
        <td class="m-num billing-col-optional"${offset.documents.length ? ` title="${esc(offset.documents.join(", "))}"` : ""}>${used > 0n ? esc(euroUnits(used)) : "–"}</td>
        <td class="m-num">${esc(B.money(offset.open))}</td>
        <td class="m-num">${editable
          ? `<input name="deduction" inputmode="decimal" value="${esc(value ? moneyText(value) : "")}"${value ? "" : " disabled"} aria-label="Verrechnung ${esc(offset.label)}" placeholder="0,00">`
          : esc(value ? B.money(`-${value}`) : "–")}</td></tr>`;
    }).join("");
    return `<h3 class="billing-final-heading">Abschlagsverrechnung</h3>
      <div class="measurement-table-wrap"><table class="measurement-totals billing-final-table billing-deductions">
        <thead><tr><th>Abschlagsrechnung</th><th class="m-num billing-col-optional">Ursprünglich</th><th class="m-num billing-col-optional">Bereits verrechnet</th><th class="m-num">Verrechenbar</th><th class="m-num">Diese Rechnung</th></tr></thead>
        <tbody>${rows}</tbody></table></div>
      ${editable ? '<small class="muted">Vorgeschlagen sind die verrechenbaren Beträge. Teilbeträge und Ausschluss sind möglich. Calight unterstellt keine Zahlung; verrechnet wird erst mit dem Vorbereiten verbindlich geschützt und mit der erfassten Rechnung wirksam.</small>' : ""}`;
  }

  /**
   * Zusammenfassung (Phase 5.6.1): rechtsbündig unter der Positionstabelle. Gesamtleistung = bereits abgerechnet +
   * anderweitig vorbereitet + diese Rechnung (jede Leistung genau einmal); Vertragswert und Erlösprognose sind
   * andere Größen und werden nur zur Einordnung genannt. Irrelevante Nullzeilen entfallen.
   */
  function finalSummaryHtml(services, deductions) {
    const summary = billing.final.summary;
    // Unveränderlicher Stand: eigene Leistungen sind nicht „bereits abgerechnet“ (Server rechnet sie heraus).
    const previous = units(summary.previousPerformance);
    const prepared = units(summary.preparedPerformance ?? "0");
    const remaining = services - deductions;
    const offsets = (billing.final.offsets ?? []).length > 0;
    const row = (label, value, cls = "") => `<tr${cls ? ` class="${cls}"` : ""}><th scope="row">${esc(label)}</th><td class="m-num">${esc(value)}</td></tr>`;
    const context = previous !== 0n || prepared !== 0n;
    const rows = [
      context ? row("Gesamtleistung des Auftrags", euroUnits(previous + prepared + services), "is-total") : "",
      context ? row("Bereits abgerechnet", euroUnits(previous)) : "",
      prepared !== 0n ? row("Anderweitig vorbereitet", euroUnits(prepared)) : "",
      row("Aktuell abzurechnende Leistungen", euroUnits(services), context ? "is-subtotal" : ""),
      offsets || deductions !== 0n ? row("Verrechnete Abschläge", deductions !== 0n ? `− ${euroUnits(deductions)}` : euroUnits(0n)) : "",
    ].join("");
    const openAfter = (billing.final.offsets ?? []).reduce((sum, offset) => sum + units(offset.open), 0n) - (billing.status === "draft" ? deductions : 0n);
    const notes = [
      remaining < 0n ? `<p class="notice notice-warning"><strong>Überdeckung ${esc(euroUnits(-remaining))}:</strong> Die verrechneten Abschläge übersteigen die abzurechnenden Leistungen. Bitte die Verrechnung kürzen. Der nicht verrechnete Abschlagsrest bleibt offen sichtbar und wird außerhalb von Calight geklärt (z. B. Rechnungskorrektur des Abschlags); Calight erzeugt keine Gutschrift.</p>` : "",
      billing.status === "draft" && openAfter > 0n ? `<small class="muted">Nicht verrechnete Abschläge (${esc(euroUnits(openAfter))}) bleiben offen und werden beim kaufmännischen Abschluss als Hinweis angezeigt.</small>` : "",
      billing.status === "draft" && units(summary.unassigned) > 0n ? `<small class="muted">Erfasste Rechnungen ohne Leistungszuordnung (${esc(B.money(summary.unassigned))}): bitte prüfen, ob sie hier enthaltene Leistungen bereits abrechnen.</small>` : "",
      summary.contract ? `<small class="muted">Vertragswert (vereinbart) ${esc(B.money(summary.contract))} – die Gesamtleistung umfasst die tatsächlich abgerechneten Leistungen.</small>` : "",
    ].join("");
    return `<table class="billing-forecast billing-final-summary"><caption>Zusammenfassung</caption><tbody>${rows}</tbody>
      <tfoot><tr${remaining < 0n ? ' class="is-warning"' : ""}><th scope="row">Verbleibender Rechnungsbetrag</th><td class="m-num">${esc(euroUnits(remaining))}</td></tr></tfoot></table>${notes ? `<div class="billing-final-notes">${notes}</div>` : ""}`;
  }

  /** Andere vorbereitete Abrechnungen (Phase 5.6.1): deutlich sichtbar, mit Direktlink; Vorbereiten erst danach. */
  function preparedNotice() {
    const prepared = billing.final?.prepared ?? [];
    if (!prepared.length) return "";
    return `<div class="notice notice-warning billing-final-prepared" role="status">
      <p><strong>${prepared.length === 1 ? "Eine weitere Abrechnung dieses Auftrags ist vorbereitet." : `${prepared.length} weitere Abrechnungen dieses Auftrags sind vorbereitet.`}</strong>
        Die Schlussrechnung kann erst vorbereitet werden, wenn ${prepared.length === 1 ? "sie" : "diese"} als Rechnung erfasst oder verworfen ${prepared.length === 1 ? "ist" : "sind"}. Danach den Entwurf erneut prüfen.</p>
      <ul>${prepared.map((other) => `<li><a href="/billings/${encodeURIComponent(other.id)}">${esc(other.kindLabel)} ${esc(other.number)}</a> · ${esc(other.title)} · <strong>${esc(B.money(other.netTotal))}</strong> netto</li>`).join("")}</ul>
    </div>`;
  }

  /** Aktualität (Phase 5.6.1): verfügbare Leistungen, die nicht enthalten sind (z. B. nach Verwerfen einer anderen Abrechnung). */
  function missingNotice() {
    const missing = billing.final?.missing;
    if (!missing?.count) return "";
    const p = billing.permissions;
    return `<div class="notice billing-final-missing"><p>Weitere verfügbare Leistungen sind nicht in dieser Schlussrechnung enthalten: ${esc(missing.numbers.join(", "))}.</p>
      ${p.addPositions || p.addWorkReports ? `<button class="button button-light button-small" type="button" data-services-open data-services-order="${esc(billing.order.id)}" data-services-billing="${esc(id)}" data-services-version="${esc(billing.version)}" data-icon="badge-euro">Leistungen übernehmen</button>` : ""}</div>`;
  }

  /** Abschnitt unter den Positionen einer Schlussrechnung (Entwurf: änderbar; danach unveränderlicher Stand). */
  function finalSection(editable) {
    const summary = billing.final.summary;
    return `<section class="billing-final" data-final>
      <div class="billing-final-summary-box" data-final-summary>${finalSummaryHtml(units(summary.currentServices), units(summary.deductions))}</div>
      ${editable ? preparedNotice() + missingNotice() + remainderNotice() : ""}
      ${deductionTable(editable)}
    </section>`;
  }

  /** Live-Vorschau im Entwurf (exakt in Cent); maßgeblich bleibt die Serverprüfung. */
  function updateFinal(editor, services) {
    const box = editor.querySelector("[data-final-summary]");
    if (!box || !billing.final) return;
    let deductions = 0n;
    editor.querySelectorAll("[data-deduction]").forEach((row) => {
      const input = row.querySelector("[name=deduction]");
      const value = input && !input.disabled ? B.amountInput(input.value) : "";
      if (validDecimal(value)) deductions += exact.toUnits(value, 2);
    });
    box.innerHTML = finalSummaryHtml(services, deductions);
  }

  /** Verrechnungszeilen für das Speichern (nur ausgewählte Abschläge mit Betrag). */
  const deductionLines = (editor) => [...editor.querySelectorAll("[data-deduction]")]
    .filter((row) => row.querySelector("[data-deduction-include]")?.checked)
    .map((row) => ({ kind: "progress_deduction", relatedLineId: row.dataset.deduction, lineTotal: B.amountInput(row.querySelector("[name=deduction]").value) }))
    .filter((line) => line.relatedLineId && line.lineTotal !== "");

  /** Sammelbestätigung „entfallen“ über die bestehende Mindermengenentscheidung (Begründung Pflicht, sofort wirksam). */
  function omitRemainingDialog() {
    const remainders = billing.final.remainders;
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `<p>${esc(format.count(remainders.count, "Position", "Positionen"))} mit nicht ausgeführten Vertragsmengen im Wert von ${esc(B.money(remainders.value))} netto als entfallen bestätigen?</p>
      <p class="muted">Teilweise ausgeführte Positionen erhalten „Rest entfällt“, nicht ausgeführte „Position entfällt“. Die Prognose sinkt entsprechend. Die Entscheidung gilt sofort und unabhängig von diesem Entwurf; sie kann je Position über „Wird noch ausgeführt“ wieder aufgehoben werden.</p>
      ${B.field("Begründung", '<textarea name="reasonText" rows="2" maxlength="500" required placeholder="z. B. Restmengen laut Abnahme nicht erforderlich"></textarea>', { required: true })}
      <p class="field-error" data-dialog-error hidden></p>`;
    Calight.createDialog({
      title: "Restmengen als entfallen bestätigen",
      form,
      size: "md",
      submitLabel: "Als entfallen bestätigen",
      discardMessage: "Die Bestätigung abbrechen?",
      initialFocus: "[name=reasonText]",
      submit: async () => {
        await api(`/api/billings/order/${encodeURIComponent(billing.order.id)}/quantity-decisions/omit-remaining`, { method: "POST",
          body: { items: remainders.positions.map((position) => ({ key: position.key, token: position.token })), reasonText: form.elements.reasonText.value.trim() } });
        await reload("Restmengen als entfallen bestätigt.");
      },
    });
  }

  function renderEditor(container) {
    const kinds = billing.lineKinds;
    const firstKind = Object.keys(kinds).find((key) => key !== "position" && key !== "work_report_item") ?? Object.keys(kinds)[0];
    const lines = billing.lines.some((line) => line.kind !== "progress_deduction") ? billing.lines : [...billing.lines, { kind: firstKind }];
    renderHeadEditor();
    const p = billing.permissions;
    root.querySelector("[data-content-actions]").innerHTML = `<div class="billing-line-tools">
        <input type="search" data-line-search form="billing-line-search" placeholder="Position oder Leistung suchen" aria-label="Positionen durchsuchen">
        <button class="icon-button" type="button" data-groups-expand data-icon="chevrons-down" title="Alle Titel ausklappen" aria-label="Alle Titel ausklappen"></button>
        <button class="icon-button" type="button" data-groups-collapse data-icon="chevrons-up" title="Alle Titel einklappen" aria-label="Alle Titel einklappen"></button>
        <button class="button button-light button-small" type="button" data-add-line data-icon="plus">Position hinzufügen</button>
        ${p.addPositions || p.addWorkReports ? `<button class="button button-light button-small" type="button" data-services-open data-services-order="${esc(billing.order.id)}" data-services-billing="${esc(id)}" data-services-version="${esc(billing.version)}" data-icon="badge-euro">Leistungen übernehmen</button>` : ""}
      </div>`;
    container.innerHTML = `<form class="form-stack billing-editor" id="billing-draft" data-draft novalidate>
      <div class="measurement-table-wrap billing-lines-wrap"><table class="measurement-totals billing-lines-table billing-lines-edit">
        <colgroup><col class="billing-col-pos"><col><col class="billing-col-qty"><col class="billing-col-unit"><col class="billing-col-money"><col class="billing-col-money"><col class="billing-col-remove"></colgroup>
        <thead><tr><th class="m-num">Pos.</th><th>Leistung</th><th class="m-num">Menge</th><th>Einh.</th><th class="m-num">Einzelpreis</th><th class="m-num">Gesamt netto</th><th><span class="visually-hidden">Aktionen</span></th></tr></thead>
        <tbody>${groupedRows(lines, kinds)}</tbody>
        <tfoot><tr class="billing-total-row"><th colspan="5">${billing.final ? "Leistungen netto" : "Summe netto"} <span class="muted" data-line-count></span></th><th class="m-num" data-draft-total></th><th></th></tr></tfoot></table></div>
      ${billing.final ? finalSection(true) : ""}
      ${globalThis.CalightServices?.openProgressNotice?.(billing.openProgress) ?? ""}
      <details class="billing-notes"${billing.notes ? " open" : ""}><summary>Interne Bemerkung${billing.notes ? "" : " (optional)"}</summary>
        <textarea name="notes" rows="2" maxlength="2000" aria-label="Interne Bemerkung">${esc(billing.notes)}</textarea></details>
      <p class="field-error" data-draft-error hidden></p>
    </form>`;
    if ((billing.positionConflicts || []).length) {
      container.querySelector("[data-draft]").insertAdjacentHTML("afterbegin", conflictNotice(billing.positionConflicts));
    }
    const editor = form();
    CalightPartnerPicker.attach(editor.elements.recipientCustomerId, { purpose: "billings" });
    CalightPartnerPicker.details(editor.elements.recipientCustomerId, { purpose: "billings", address: editor.elements.recipientAddressKey });
    previewTotals(editor);
    requestAnimationFrame(() => Calight.autosize(editor));
    checkReports(editor);
  }

  /** Ereignisse des Editors (Kopf, Werkzeugleiste und Tabelle gehören zusammen); einmalig gebunden. */
  function bindEditorEvents() {
    const kinds = () => billing.lineKinds;
    const firstKind = () => Object.keys(kinds()).find((key) => key !== "position" && key !== "work_report_item") ?? Object.keys(kinds())[0];
    const inEditor = (target) => target.closest("[data-head-editor], [data-content-section]") && form();
    root.addEventListener("input", (event) => {
      if (!inEditor(event.target)) return;
      if (event.target.matches("[data-line-search]")) { applyVisibility(form()); return; }
      setDirty(true);
      previewTotals(form());
    });
    root.addEventListener("change", (event) => {
      if (!inEditor(event.target) || event.target.matches("[data-line-search]")) return;
      setDirty(true);
      if (event.target.matches("[data-deduction-include]")) {
        const input = event.target.closest("[data-deduction]").querySelector("[name=deduction]");
        input.disabled = !event.target.checked;
        input.value = event.target.checked ? moneyText(event.target.closest("[data-deduction]").dataset.open) : "";
      }
      if (event.target.name === "kind" && event.target.closest("[data-manual-line]")) {
        const row = event.target.closest("[data-line]");
        row.outerHTML = lineRow({ ...readLine(row), kind: event.target.value }, kinds());
        Calight.autosize(form());
      }
      previewTotals(form());
    });
    root.addEventListener("click", (event) => {
      const editor = inEditor(event.target);
      if (!editor) return;
      const target = event.target;
      if (target.closest("[data-services-open]") && dirty) {
        // Übernahme arbeitet auf dem gespeicherten Stand: zuerst speichern (Eingaben bleiben erhalten).
        event.stopPropagation();
        save({ quiet: true }).then(() => root.querySelector("[data-services-open]")?.click()).catch(showDraftError);
        return;
      }
      if (target.closest("[data-line-details]")) {
        const button = target.closest("[data-line-details]");
        const open = button.getAttribute("aria-expanded") !== "true";
        button.setAttribute("aria-expanded", String(open));
        editor.querySelector(`[data-detail-for="${CSS.escape(button.dataset.lineDetails)}"]`).hidden = !open;
        return;
      }
      if (target.closest("[data-group-toggle]")) {
        const button = target.closest("[data-group-toggle]");
        button.setAttribute("aria-expanded", String(button.getAttribute("aria-expanded") !== "true"));
        applyVisibility(editor);
        return;
      }
      if (target.closest("[data-groups-expand], [data-groups-collapse]")) {
        const open = !!target.closest("[data-groups-expand]");
        editor.querySelectorAll("[data-group-toggle]").forEach((button) => button.setAttribute("aria-expanded", String(open)));
        applyVisibility(editor);
        return;
      }
      const conflictRows = (types) => {
        const rows = [];
        for (const conflict of (billing.positionConflicts || []).filter((entry) => types.includes(entry.type))) {
          editor.querySelectorAll("[data-position-line]").forEach((row) => {
            const lineId = row.querySelector("[name=lineId]").value;
            const line = billing.lines.find((entry) => entry.id === lineId);
            if ((conflict.lineId && conflict.lineId === lineId) || (!conflict.lineId && conflict.key && line?.origin?.key === conflict.key)) rows.push(row);
          });
        }
        return [...new Set(rows)];
      };
      const removeRows = (rows) => rows.forEach((row) => { if (row.nextElementSibling?.matches(".billing-line-detail")) row.nextElementSibling.remove(); row.remove(); });
      if (target.closest("[data-remove-conflicts], [data-retake-positions]")) {
        const retake = !!target.closest("[data-retake-positions]");
        removeRows(conflictRows(retake ? ["missing"] : ["unavailable"]));
        setDirty(true);
        previewTotals(editor);
        save().then(() => { if (retake && globalThis.CalightServices) CalightServices.open({ orderId: billing.order.id, billingId: id, version: billing.version }); }).catch(showDraftError);
        return;
      }
      if (target.closest("[data-review-conflicts]")) {
        target.closest("details")?.setAttribute("open", "");
        return;
      }
      if (target.closest("[data-trim-positions]")) {
        for (const conflict of (billing.positionConflicts || []).filter((entry) => entry.type === "shorten" || !entry.type)) {
          editor.querySelectorAll("[data-position-line]").forEach((row) => {
            const line = billing.lines.find((entry) => entry.id === row.querySelector("[name=lineId]").value);
            if (line?.origin?.key !== conflict.key) return;
            if (Number(conflict.available) > 0) row.querySelector("[name=quantity]").value = decimalText(conflict.available);
            else { row.nextElementSibling?.matches(".billing-line-detail") && row.nextElementSibling.remove(); row.remove(); }
          });
        }
        setDirty(true);
        previewTotals(editor);
        save().catch(showDraftError);
        return;
      }
      if (target.closest("[data-omit-remaining]")) {
        (dirty ? save({ quiet: true }) : Promise.resolve()).then(omitRemainingDialog).catch(showDraftError);
        return;
      }
      if (target.closest("[data-add-reports]")) addReports(editor).catch(showDraftError);
      if (target.closest("[data-add-line]")) {
        editor.querySelector("[data-lines]").insertAdjacentHTML("beforeend", lineRow({ kind: firstKind() }, kinds()));
        previewTotals(editor);
        Calight.autosize(editor);
        editor.querySelector("[data-lines] [data-line]:last-child [name=description]").focus();
      }
      const remove = target.closest("[data-remove-line]");
      if (remove) {
        const row = remove.closest("[data-line]");
        if (row.nextElementSibling?.matches(".billing-line-detail")) row.nextElementSibling.remove();
        row.remove();
        setDirty(true);
        previewTotals(editor);
      }
    });
    root.addEventListener("submit", (event) => {
      if (!event.target.matches("[data-draft]")) return;
      event.preventDefault();
      save().catch(showDraftError);
    });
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
    // Blockierende Meldungen zusätzlich als Toast, damit sie auch außerhalb des sichtbaren Bereichs wahrgenommen werden.
    Calight.toast(exception.message, { type: "error" });
  };

  /** Speichert den aktuellen Formularstand; bei Fehlern bleiben alle Eingaben stehen. */
  async function save({ quiet = false } = {}) {
    const editor = form();
    editor.querySelector("[data-draft-error]").hidden = true;
    const body = {
      version: billing.version, kind: billing.kind, title: editor.elements.title.value.trim(),
      periodFrom: editor.elements.periodFrom.value, periodTo: editor.elements.periodTo.value,
      recipientCustomerId: editor.elements.recipientCustomerId.value, recipientAddressKey: editor.elements.recipientAddressKey.value,
      notes: editor.elements.notes.value.trim(), lines: [...[...editor.querySelectorAll("[data-line]")].map(readLine).filter((line) => !blank(line)), ...deductionLines(editor)],
    };
    billing = await api(`/api/billings/${encodeURIComponent(id)}`, { method: "PUT", body });
    setDirty(false);
    render();
    if (!quiet) Calight.toast("Entwurf gespeichert.");
  }

  /** Auswirkungen des Vorbereitens verständlich zusammenfassen. */
  function prepareSummary() {
    const content = document.createElement("div");
    content.className = "form-stack billing-prepare-summary";
    const warnings = (billing.positionConflicts || []).map((conflict) => conflict.message);
    if (!billing.periodFrom && !billing.periodTo) warnings.push("Es ist kein Leistungszeitraum angegeben.");
    content.innerHTML = `${B.facts([
        ["Rechnungsempfänger", B.recipientHtml(billing.recipient)],
        ["Leistungszeitraum", esc(B.period(billing.periodFrom, billing.periodTo) || "nicht angegeben")],
        ["Positionen", esc(String(billing.lines.filter((line) => !line.system && line.kind !== "progress_deduction").length))],
        ...(billing.final && billing.final.summary.deductions !== "0.00" ? [["Verrechnete Abschläge", esc(`− ${B.money(billing.final.summary.deductions)}`)]] : []),
        [billing.final ? "Verbleibender Rechnungsbetrag" : "Summe netto", `<strong>${B.amountHtml(billing)}</strong>`],
      ])}
      ${warnings.length ? `<div class="notice notice-warning"><p>${warnings.map(esc).join("<br>")}</p></div>` : ""}
      <p>Die Abrechnung erhält eine interne Nummer. Positionen, Beträge und Empfängerdaten werden festgeschrieben. Die enthaltenen Leistungen werden reserviert${billing.final ? ", die verrechneten Abschläge gegen eine weitere Verrechnung geschützt" : ""}.</p>
      <details class="billing-more"><summary>Weitere Informationen</summary>
        <p class="muted">Der Betrag gilt als „zur Abrechnung vorbereitet“, bis die Rechnung erfasst oder die Abrechnung begründet verworfen wird. Anschließend die Rechnung in der Buchhaltungssoftware erstellen und hier mit „Rechnung erfassen“ zuordnen. Der Auftrag kann erst danach kaufmännisch abgeschlossen werden.</p></details>`;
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
    if (!await CalightModal.confirm({ title: "Abrechnung vorbereiten", size: "md", context: [billing.order?.number, billing.recipient?.name].filter(Boolean).join(" · "), content: prepareSummary(), confirmLabel: "Vorbereiten" })) return;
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
      root.querySelector("[data-content-heading]").textContent = "Positionen";
      return;
    }
    root.querySelector("[data-head-editor]").hidden = true;
    root.querySelector("[data-head-editor]").innerHTML = "";
    root.querySelector("[data-content-actions]").innerHTML = "";
    hint.textContent = billing.status === "draft"
      ? (billing.order?.billingClosed ? "Nicht bearbeitbar: Auftrag kaufmännisch abgeschlossen." : "Nicht bearbeitbar.")
      : "Unveränderlicher Stand";
    container.innerHTML = `${linesTable(billing.lines)}${billing.final ? finalSection(false) : ""}${billing.notes ? `<p class="muted">Interne Bemerkung: ${esc(billing.notes)}</p>` : ""}`;
  }

  /**
   * Leistungsnachweise je Rapport (Phase 5.3.1): jeder Rapport genau einmal mit seinen Positionen und
   * nachträglichen Zuordnungen, Gegenüberstellung Rechnungsbetrag/zugeordnet und – falls nichts mehr
   * zuordenbar ist – deaktivierte Aktion mit Hinweis statt späterer Fehlermeldung.
   */
  function renderSources() {
    const section = root.querySelector("[data-sources-section]");
    const p = billing.permissions;
    const measurements = billing.measurementEvidence ?? [];
    const completed = billing.assignmentCompleted;
    section.hidden = !billing.evidence.length && !measurements.length && !p.allocate && !completed;
    if (section.hidden) return;
    const allocation = billing.allocation ?? { available: false, hint: "" };
    const assigned = billing.evidence.length > 0 || measurements.length > 0;
    // Phase 5.5.4: Aufmaße, Rapporte und gemischte Auswahl über die gemeinsame Leistungsauswahl zuordnen.
    root.querySelector("[data-sources-actions]").innerHTML = [
      p.allocate ? `<button class="button button-light button-small" type="button" data-allocate data-icon="link"${allocation.available ? "" : ` disabled aria-describedby="billing-allocate-hint"`}>${assigned ? "Weitere Leistungen zuordnen" : "Leistungen zuordnen"}</button>` : "",
      p.completeAssignment ? '<button class="button button-light button-small" type="button" data-complete-assignment data-icon="check">Leistungszuordnung vollständig</button>' : "",
      p.reopenAssignment ? '<button class="button button-light button-small" type="button" data-reopen-assignment data-icon="undo-2">Zuordnung wieder öffnen</button>' : "",
      p.allocate && !allocation.available ? `<small class="muted billing-reports-hint" id="billing-allocate-hint">${esc(allocation.hint)}</small>` : "",
    ].join("");
    const summary = billing.assignmentSummary;
    const status = billing.assignment?.label || "";
    const summaryHtml = summary && (assigned || completed) ? `<dl class="billing-assignment-summary">
        <div><dt>Rechnungsbetrag</dt><dd>${esc(B.money(summary.invoiceNetTotal))}</dd></div>
        <div><dt>Zugeordnete Leistung</dt><dd>${esc(B.money(summary.assignedNetTotal))}</dd></div>
        <div class="${summary.differenceNetTotal !== "0.00" && !completed ? "is-warning" : ""}"><dt>Differenz</dt><dd>${esc(B.money(summary.differenceNetTotal))}${status ? `<small>${esc(status)}</small>` : ""}</dd></div>
        ${completed ? `<div><dt>Bestätigt</dt><dd><small>${esc([completed.userName, format.dateTime(completed.at)].filter(Boolean).join(" · "))}${billing.differenceKindLabel ? ` · ${esc(billing.differenceKindLabel)}` : ""}</small></dd></div>` : ""}
      </dl>` : "";
    const actor = (entry) => (entry.source === "allocation" || entry.allocationId)
      ? `<small class="muted">${esc([entry.userName, entry.at ? format.dateTime(entry.at) : "", entry.reason].filter(Boolean).join(" · "))}</small>
        ${entry.reversal ? `<small class="muted">Aufgehoben: ${esc([entry.reversal.userName, format.dateTime(entry.reversal.at), entry.reversal.reason].filter(Boolean).join(" · "))}</small>` : ""}` : "";
    const reverseButton = (entry) => (entry.canReverse && p.reverseAllocation ? `<button class="table-action" type="button" data-reverse="${esc(entry.allocationId)}" data-icon="x">Aufheben</button>` : "");
    const entryRow = (entry) => `<tr class="${entry.reversed ? "billing-discarded" : ""}">
        <td class="billing-line-text">${esc(entry.description || "")}</td>
        <td class="m-num">${entry.quantity !== null ? `${esc(B.quantityText(entry.quantity))} ${esc(entry.unit || "")}` : ""}</td>
        <td class="m-num">${entry.unitPrice !== null && entry.unitPrice !== undefined ? esc(B.money(entry.unitPrice)) : ""}</td>
        <td class="m-num">${esc(B.money(entry.amount))}</td>
        <td><span>${esc(entry.sourceLabel)}</span>${entry.reversed ? '<small class="billing-hint">Aufgehoben</small>' : ""}${actor(entry)}</td>
        <td>${reverseButton(entry)}</td></tr>`;
    // Kompakt (14.5): je Nachweis eine Zeile, Positionen aufklappbar; regulär und nachträglich unterscheidbar.
    // Phase 5.6.1: Stand der Abrechnungspositionen folgt dem Beleg (Entwurf reserviert nichts); die Herkunft
    // nachträglicher Zuordnungen bleibt erkennbar.
    const lineState = billing.status === "draft" ? "Im Entwurf enthalten" : billing.status === "prepared" ? "Reserviert"
      : billing.status === "booked" ? (billing.correction?.state?.key !== "cancelled" ? "Abgerechnet"
        : (billing.correction?.children ?? []).some((child) => child.kind === "cancellation" && child.releaseMode && child.releaseMode !== "none") ? "Freigegeben" : "Storniert")
      : "Nicht abgerechnet";
    const KIND = { line: lineState, allocation: "Nachträglich zugeordnet", mixed: `${lineState} und nachträglich zugeordnet` };
    const kindTag = (key) => `<span class="billing-evidence-kind is-${esc(key)}">${esc(KIND[key] || "")}</span>`;
    const reportKind = (report) => {
      const sources = new Set(report.entries.filter((entry) => !entry.reversed).map((entry) => (entry.source === "allocation" ? "allocation" : "line")));
      return sources.size > 1 ? "mixed" : [...sources][0] || "allocation";
    };
    const head = (link, meta, total, kind, pdfs) => `<summary class="billing-evidence-head">${link}<span class="muted billing-evidence-meta">${esc(meta)}</span>
        ${kindTag(kind)}<span class="billing-evidence-total">${total}</span><span class="billing-evidence-pdfs">${pdfs}</span></summary>`;
    const reports = billing.evidence.map((report) => `<details class="billing-evidence">
        ${head(`<a href="/work-reports/${encodeURIComponent(report.id)}"><strong>Rapport ${esc(report.number)}</strong></a>`,
          [B.period(report.workDate, report.workDateTo || report.workDate), format.count(report.entries.filter((entry) => !entry.reversed).length, "Position", "Positionen"), report.superseded ? "durch Korrektur ersetzt" : ""].filter(Boolean).join(" · "),
          esc(B.money(report.total)), reportKind(report), `<a class="table-action" data-icon="file-down" href="${esc(report.pdfUrl)}" target="_blank" rel="noopener">PDF</a>`)}
        <div class="measurement-table-wrap"><table class="measurement-totals billing-evidence-table">
          <colgroup><col><col class="billing-col-qty-unit"><col class="billing-col-money"><col class="billing-col-money"><col class="billing-col-source"><col class="billing-col-action"></colgroup>
          <thead><tr><th>Leistung</th><th class="m-num">Menge</th><th class="m-num">Einzelpreis</th><th class="m-num">Netto</th><th>Zuordnung</th><th><span class="visually-hidden">Aktionen</span></th></tr></thead>
          <tbody>${report.entries.map(entryRow).join("")}</tbody></table></div>
      </details>`).join("");
    const hasAllocations = billing.evidence.some((report) => report.entries.some((entry) => entry.source === "allocation" && !entry.reversed))
      || measurements.some((entry) => (entry.positions ?? []).some((position) => position.source === "allocation" && !position.reversed));
    const closedHint = hasAllocations && p.allocate && !p.reverseAllocation
      ? '<p class="muted">Zuordnungen können nicht aufgehoben werden, solange der Auftrag kaufmännisch abgeschlossen ist; dafür die Abrechnung des Auftrags wieder öffnen.</p>' : "";
    const measured = measurements.map((entry) => `<details class="billing-evidence billing-evidence-measurement">
        ${head(entry.id ? `<a href="/measurements/${encodeURIComponent(entry.id)}"><strong>Aufmaß ${esc(entry.number)}</strong></a>` : `<strong>${esc(entry.number)}</strong>`,
          [entry.date ? format.date(entry.date) : "", B.period(entry.serviceFrom, entry.serviceTo) ? `Leistung ${B.period(entry.serviceFrom, entry.serviceTo)}` : "", format.count(entry.positionCount, "Position", "Positionen")].filter(Boolean).join(" · "),
          `${esc(B.money(entry.amount))}${entry.partial ? `<small class="muted">Teil von ${esc(B.money(entry.fullNetTotal))}</small>` : ""}`, entry.assignment || "line",
          entry.id ? `<a class="table-action" data-icon="file-down" href="/api/measurements/${encodeURIComponent(entry.id)}/proof-pdf" target="_blank" rel="noopener" title="Aufmaßnachweis">Nachweis</a>
            <a class="table-action" data-icon="file-down" href="/api/measurements/${encodeURIComponent(entry.id)}/pdf" target="_blank" rel="noopener" title="Bewertetes Aufmaß">Bewertet</a>` : "")}
        <div class="measurement-table-wrap"><table class="measurement-totals billing-evidence-table">
          <colgroup><col class="billing-col-pos"><col><col class="billing-col-qty-unit"><col class="billing-col-money"><col class="billing-col-source"><col class="billing-col-action"></colgroup>
          <thead><tr><th>Pos.</th><th>Leistung</th><th class="m-num">Menge</th><th class="m-num">Netto</th><th>Zuordnung</th><th><span class="visually-hidden">Aktionen</span></th></tr></thead>
          <tbody>${(entry.positions ?? []).map((position) => `<tr class="${position.reversed ? "billing-discarded" : ""}"><td>${esc(position.number ?? "")}</td><td class="billing-line-text">${esc(position.shortText ?? position.description ?? "")}</td>
            <td class="m-num">${esc(format.quantity(position.quantity, position.unit))}</td><td class="m-num">${esc(B.money(position.amount))}</td>
            <td><span>${position.source === "allocation" ? "Nachträglich zugeordnet" : esc(lineState)}</span>${position.reversed ? '<small class="billing-hint">Aufgehoben</small>' : ""}${actor(position)}</td>
            <td>${reverseButton(position)}</td></tr>`).join("")}</tbody></table></div>
      </details>`).join("");
    root.querySelector("[data-sources]").innerHTML = summaryHtml + (measured || reports ? `<div class="billing-evidence-list">${measured}${reports}</div>` : '<p class="empty-state">Noch keine Leistungsnachweise zugeordnet.</p>') + closedHint;
  }

  function renderFiles() {
    const section = root.querySelector("[data-files-section]");
    section.hidden = billing.status === "draft" && !billing.files.length;
    root.querySelector("[data-files-actions]").innerHTML = billing.permissions.upload
      ? `<label class="button button-light button-small" data-icon="file-up">${billing.files.some((file) => file.current) ? "PDF ersetzen" : "PDF hochladen"}<input type="file" data-upload accept="application/pdf,image/jpeg,image/png,image/webp" hidden></label>` : "";
    root.querySelector("[data-files]").innerHTML = billing.files.length
      ? `<div class="offer-detail-list">${billing.files.map((file) => `<div class="offer-detail-row billing-file-row">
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

  bindEditorEvents();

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
      } else if (target.matches("[data-invoice-text]")) {
        await B.invoiceTextDialog(billing);
      } else if (target.matches("[data-issue-invoice]")) {
        await B.invoiceDialog(billing, { onDone: () => reload("Rechnung erstellt und archiviert.").catch(fail) });
      } else if (target.matches("[data-book]")) {
        B.bookDialog(billing, { onDone: () => reload("Rechnung erfasst.").catch(fail) });
      } else if (target.matches("[data-discard]")) {
        B.discardDialog(billing, { onDone: () => reload("Abrechnung verworfen.").catch(fail) });
      } else if (target.matches("[data-correction]")) {
        CalightBillingCorrections.correctionDialog(billing, target.dataset.correction, { onDone: (result) => afterCorrection(result).catch(fail) });
      } else if (target.matches("[data-rebill-draft]")) {
        await rebillDraft(billing.id);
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
      } else if (target.matches("[data-complete-assignment]")) {
        await completeAssignment();
      } else if (target.matches("[data-reopen-assignment]")) {
        const reasonForm = document.createElement("form");
        reasonForm.className = "form-stack";
        reasonForm.innerHTML = `<p>Die Bestätigung wird aufgehoben; danach können weitere Leistungen zugeordnet oder Zuordnungen aufgehoben werden. Die Einordnung der Abweichung wird entfernt.</p>${B.field("Begründung (optional)", '<textarea name="reason" rows="2" maxlength="500"></textarea>')}`;
        const confirmed = await CalightModal.open({ title: "Leistungszuordnung wieder öffnen", content: reasonForm, initialFocus: "[name=reason]",
          actions: [{ label: "Abbrechen", value: false }, { label: "Wieder öffnen", value: true, primary: true }] });
        if (!confirmed) return;
        await api(`/api/billings/${encodeURIComponent(id)}/assignment`, { method: "POST", body: { complete: false, reason: reasonForm.elements.reason.value.trim(), version: billing.version } });
        await reload("Leistungszuordnung wieder geöffnet.");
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

  /**
   * „Leistungszuordnung vollständig“ (Phase 5.5.4): bewusster Abschluss statt Betragsgleichheit. Übersteigt die
   * zugeordnete Leistung den Rechnungsbetrag, wird die Abweichung wie eine Rechnungsdifferenz eingeordnet.
   */
  const absUnits = (units) => (units < 0n ? -units : units);
  async function completeAssignment() {
    const summary = billing.assignmentSummary ?? { invoiceNetTotal: "0.00", assignedNetTotal: "0.00", differenceNetTotal: "0.00" };
    const difference = Number(summary.differenceNetTotal);
    const over = difference < 0;
    const kinds = [
      // Exakt in Cent wie die Serverprüfung (BillingService::ROUNDING_TOLERANCE), nicht über Gleitkommazahlen.
      ...(absUnits(exact.toUnits(summary.differenceNetTotal, 2)) <= exact.toUnits(billing.roundingTolerance ?? "0.05", 2) ? [["rounding", "Rundungsdifferenz", "Gilt nicht als offen."]] : []),
      ["discount", "Preisnachlass", `Erlös ${format.money(Number(summary.invoiceNetTotal))}, Nachlass ${format.money(difference)}, kein offener Rest.`],
      ["goodwill", "Kulanz", "Kulanznachlass, kein offener Rest."],
      ["partial", "Restbetrag bleibt offen", `${format.money(-difference)} bleiben offen und können noch berechnet werden.`],
      ["other", "Sonstiges", "Begründung erforderlich. Gilt nicht als offen."],
    ];
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `<dl class="billing-assignment-summary">
        <div><dt>Rechnungsbetrag</dt><dd>${esc(B.money(summary.invoiceNetTotal))}</dd></div>
        <div><dt>Zugeordnete Leistung</dt><dd>${esc(B.money(summary.assignedNetTotal))}</dd></div>
        <div class="${difference !== 0 ? "is-warning" : ""}"><dt>Differenz</dt><dd>${esc(B.money(summary.differenceNetTotal))}</dd></div></dl>
      <p class="muted">${Number(summary.assignedNetTotal) === 0 ? "Es ist keine Leistung zugeordnet. Die Rechnung wird als „keine Leistungszuordnung erforderlich“ geführt."
        : difference > 0 ? "Der Rechnungsbetrag übersteigt die zugeordnete Leistung. Der Mehrbetrag wird als zusätzlicher Erlös geführt."
        : difference < 0 ? "Die zugeordnete Leistung übersteigt den Rechnungsbetrag. Bitte die Abweichung einordnen; die Prognose berücksichtigt sie danach dauerhaft."
        : "Rechnungsbetrag und zugeordnete Leistung stimmen überein."}</p>
      ${over ? `<fieldset class="billing-choice"><legend>Art der Abweichung</legend>${kinds.map(([key, label, effect], index) =>
        `<label class="check-inline billing-choice-option"><input type="radio" name="differenceKind" value="${key}"${index === 0 ? " checked" : ""}><span><strong>${esc(label)}</strong><small class="muted">${esc(effect)}</small></span></label>`).join("")}</fieldset>` : ""}
      ${B.field(over ? "Begründung der Abweichung" : "Hinweis (optional)", '<input name="differenceReason" maxlength="500" autocomplete="off">', { hint: over ? "Bei „Sonstiges“ Pflicht" : "" })}
      <p class="field-error" data-dialog-error hidden></p>`;
    const done = await CalightModal.open({ title: "Leistungszuordnung vollständig", content: form, actions: [{ label: "Abbrechen", value: false }, {
      label: "Als vollständig bestätigen", value: true, primary: true,
      onClick: async () => {
        const error = form.querySelector("[data-dialog-error]");
        try {
          const kind = form.querySelector("[name=differenceKind]:checked")?.value;
          await api(`/api/billings/${encodeURIComponent(id)}/assignment`, { method: "POST", body: { complete: true, ...(kind ? { differenceKind: kind } : {}),
            differenceReason: form.elements.differenceReason.value.trim(), version: billing.version } });
          return true;
        } catch (exception) {
          error.textContent = exception.message;
          error.hidden = false;
          return false;
        }
      } }] });
    if (done) await reload("Leistungszuordnung als vollständig bestätigt.");
  }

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
  // Interne Navigation (Links der Anwendung) bei ungespeicherten Änderungen mit eigenem Dialog absichern;
  // externe Fenster und Downloads bleiben unberührt, Schließen/Neuladen deckt „beforeunload“ ab.
  document.addEventListener("click", async (event) => {
    const link = event.target.closest?.("a[href]");
    if (!dirty || !link || link.target === "_blank" || link.hasAttribute("download") || event.defaultPrevented
      || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const url = new URL(link.href, location.href);
    if (url.origin !== location.origin || (url.pathname === location.pathname && url.hash)) return;
    event.preventDefault();
    const choice = await CalightModal.open({
      title: "Ungespeicherte Änderungen",
      content: "Der Abrechnungsentwurf enthält ungespeicherte Änderungen.",
      actions: [{ label: "Abbrechen", value: null }, { label: "Verwerfen", value: "discard" }, { label: "Speichern und weiter", value: "save", primary: true }],
    });
    if (!choice) return;
    if (choice === "save") {
      try { await save({ quiet: true }); } catch (exception) { showDraftError(exception); return; }
    }
    setDirty(false);
    location.href = url.href;
  }, true);
  document.addEventListener("calight:billing-reload", () => reload().catch(fail));
  reload().catch(fail);
})();
