// Gemeinsame Leistungsauswahl (Phase 5.5.2, vereinfacht in 5.5.2.2).
//
// Eine Oberfläche für Aufmaße und Rapporte: eingebettet im Auftragsreiter „Abrechnung“ (mount) und als
// Dialog für Einstiege außerhalb des Reiters (open): Aufmaßseite, Aufmaßliste, Rapport, Abrechnungseditor.
// Aufmaße und Rapporte stehen als zwei aufklappbare Gruppen in derselben Tabelle; Positionen und Teilmengen
// werden je Leistungsnachweis aufgeklappt. Seltene Auswahlhilfen (nach Leistungsverzeichnis, bis Aufmaß,
// bis Stichtag) und „Nach Vertrag“ liegen unter „Weitere Optionen“. Fachliche Logik und Zahlen kommen
// ausschließlich aus CalightServicesModel (services-model.js); der Server prüft jede Übernahme erneut.
(() => {
  "use strict";

  const { esc, api, format, toast } = Calight;
  const M = globalThis.CalightServicesModel;
  const modal = () => globalThis.CalightModal;
  const KINDS = [["invoice", "Rechnung"], ["partial", "Teilrechnung"]];
  const euro = (centsValue) => format.money(M.moneyText(centsValue));
  const moneyOrDash = (value) => (value === null || value === undefined || M.cents(value) === 0n ? "–" : format.money(value));
  /**
   * RC-040: Hinweis auf noch nicht vollständig verrechnete Abschlagsrechnungen (Daten: BillingService::openProgress).
   * Unterscheidet nur den Verrechnungsstand; einen Zahlungsstatus kennt Calight für Ausgangsrechnungen nicht.
   * Keine Sperre und keine Bestätigung; leer, wenn alle Abschläge vollständig verrechnet sind.
   */
  const openProgressNotice = (list, className = "notice") => {
    if (!Array.isArray(list) || !list.length) return "";
    const total = list.reduce((sum, entry) => sum + M.cents(entry.open), 0n);
    const rows = list.map((entry) => {
      const used = M.cents(entry.deducted) + M.cents(entry.reserved);
      const state = entry.state === "partial"
        ? (M.cents(entry.reserved) > 0n ? "Teilweise verrechnet bzw. in vorbereiteter Schlussrechnung vorgesehen" : "Teilweise verrechnet")
        : "Noch nicht verrechnet";
      return `<tr><td>${esc(entry.number || "–")}</td><td>${esc(entry.date ? format.date(entry.date) : "–")}</td><td class="m-num">${esc(format.money(entry.effective))}</td>
        <td class="m-num">${used > 0n ? esc(euro(used)) : "–"}</td><td class="m-num"><strong>${esc(format.money(entry.open))}</strong></td><td>${esc(state)}</td></tr>`;
    }).join("");
    return `<div class="${esc(className)} open-progress-notice" data-open-progress>
      <p>Für diesen Auftrag ${list.length === 1 ? "besteht eine noch nicht vollständig verrechnete Abschlagsrechnung" : "bestehen noch nicht vollständig verrechnete Abschlagsrechnungen"} über insgesamt <strong>${esc(euro(total))}</strong> netto.
        Bitte prüfen Sie, ob diese bei der weiteren Abrechnung berücksichtigt werden ${list.length === 1 ? "muss" : "müssen"}.</p>
      <details><summary>${esc(format.count(list.length, "Abschlagsrechnung", "Abschlagsrechnungen"))} anzeigen</summary>
        <div class="measurement-table-wrap"><table class="measurement-totals"><thead><tr><th>Rechnungs-Nr.</th><th>Datum</th><th class="m-num">Abschlag netto</th><th class="m-num">Verrechnet</th><th class="m-num">Verbleibend</th><th>Stand</th></tr></thead>
        <tbody>${rows}</tbody></table></div>
        <small class="muted">Abschlag einschließlich Korrekturen; verrechnet über Schlussrechnungen. Zahlungseingänge werden in Calight nicht erfasst.</small>
      </details>
    </div>`;
  };
  const amount = (units, unit = "") => format.quantity(M.qtyText(units), unit);
  /**
   * Automatisch erzeugter Titel („Aufmaß vom 20.12.2026“): das Datum steht bereits in der Datumsspalte und entfällt
   * dort (Phase 5.6.1). Benutzerdefinierte Bezeichnungen bleiben unverändert.
   */
  const proofTitle = (title) => {
    const text = String(title || "");
    const match = /^(Aufmaß|Teilaufmaß|Schlussaufmaß|Rapport|Regierapport) vom \d{2}\.\d{2}\.\d{4}$/.exec(text);
    return match ? match[1] : text;
  };
  const period = (from, to) => {
    if (!from && !to) return "";
    if (!to || to === from) return format.date(from || to);
    return `${format.date(from)} – ${format.date(to)}`;
  };

  /** Kontext eines Auslösers: Auftrag, ggf. Entwurf, Vorauswahl. */
  function context(trigger) {
    const host = trigger.closest("[data-order-id]") || document.querySelector("[data-order-id]");
    return {
      orderId: trigger.dataset.servicesOrder ?? host?.dataset.orderId ?? "",
      billingId: trigger.dataset.servicesBilling || "",
      version: trigger.dataset.servicesVersion || "",
      measurement: trigger.dataset.servicesMeasurement || "",
      report: trigger.dataset.servicesReport || "",
      position: trigger.dataset.servicesPosition || "",
      mode: trigger.dataset.servicesMode || "",
    };
  }

  const load = (options) => api(`/api/billings/order/${encodeURIComponent(options.orderId)}/services${options.billingId ? `?billingId=${encodeURIComponent(options.billingId)}` : ""}`);

  // =====================================================================================================
  // Auswahlkomponente
  // =====================================================================================================
  /**
   * @param {HTMLElement} host Container
   * @param {object} options orderId, billingId, version, measurement, report, position, mode ("contract" | "lv"),
   *        inline (Abschlussaktion im Fußbereich), data (bereits geladene Daten), onState(summary, primary), onConflict()
   */
  function mount(host, options) {
    const model = M.create(options.data, options);
    const data = model.data;
    const isOffer = data.order?.type === "offer";
    const ui = {
      open: new Set([options.measurement, options.report].filter(Boolean)),
      closed: new Set(),
      showDone: false,
      lv: options.mode === "lv" || !!options.position,
      contract: options.mode === "contract",
      helper: "",
      until: data.measurements?.at(-1)?.id || "",
      date: new Date().toISOString().slice(0, 10),
      kind: "",
      kindTouched: false,
      busy: false,
      position: options.position || "",
      query: "",
      showOwn: false,
      confirm: null,
    };
    // Phase 5.5.4: dieselbe Auswahl ordnet Leistungen einer erfassten Rechnung nachträglich zu (kein neuer Beleg).
    const allocate = options.allocate || null;
    if (allocate && !allocate.billingId) allocate.billingId = allocate.invoices?.[0]?.id || "";
    // Phase 5.5.5: dieselbe Auswahl bucht Leistungen bewusst als „nicht berechnet“ aus (Ausbuchung, kein Erlös).
    const waive = options.waive || null;
    ui.kind = model.suggestKind();
    host.classList.add("services-dialog");

    // --- Bausteine -----------------------------------------------------------------------------------
    const check = (attrs, tri, label) => `<input type="checkbox" ${attrs}${tri.state === "all" ? " checked" : ""}${tri.state === "some" ? " data-mixed" : ""}${tri.disabled ? " disabled" : ""} aria-label="${esc(label)}">`;
    const leafCheck = (units, free) => ({ state: units > 0n && units >= free ? "all" : units > 0n ? "some" : "none", disabled: free <= 0n });
    const toggle = (id, open, label) => `<button type="button" class="tree-toggle" data-services-toggle="${esc(id)}" aria-expanded="${open}" aria-label="${esc(label)}"></button>`;
    // Eingabe und Einheit stehen in getrennten Elementen nebeneinander und überlagern sich nie.
    const qtyField = (attr, id, units, free, unit, label) => `<span class="services-qty"><input class="input services-quantity" inputmode="decimal" ${attr}="${esc(id)}" value="${units > 0n ? esc(M.inputText(units)) : ""}" placeholder="0"${free <= 0n ? " disabled" : ""} aria-label="${esc(label)}"><span class="services-unit">${esc(unit || "")}</span></span>`;

    // --- Sichtbarkeit --------------------------------------------------------------------------------
    const measurementOpen = (measurement) => measurement.segments.some((segment) => model.segmentFree(segment) > 0n);
    const measurementClarify = (measurement) => M.cents(measurement.unclarifiedValue ?? "0") > 0n;
    // Suche über Nummer, Bezeichnung und Leistungstexte; Entwurfsinhalt zählt nicht als „vollständig abgerechnet“.
    const matches = (...texts) => !ui.query || texts.join(" ").toLocaleLowerCase("de").includes(ui.query.toLocaleLowerCase("de"));
    const measurementFound = (measurement) => matches(measurement.number, measurement.title || "", ...measurement.segments.map((segment) => model.positions.get(segment.key)?.description || ""));
    const reportFound = (report) => matches(report.number, report.title || "", ...report.items.map((item) => item.description || ""));
    const measurementVisible = (measurement) => measurementFound(measurement) && (ownState(measurement) === "full" ? ui.showOwn : ui.showDone || measurementOpen(measurement) || measurementClarify(measurement));
    const reportOpen = (report) => report.items.some((item) => model.itemFree(item) > 0n);
    const reportVisible = (report) => reportFound(report) && (ownState(report) === "full" ? ui.showOwn : ui.showDone || reportOpen(report) || report.status !== "processed");
    const hiddenCount = () => model.measurements.filter((entry) => measurementFound(entry) && ownState(entry) !== "full" && !measurementVisible(entry)).length
      + model.reports.filter((entry) => reportFound(entry) && ownState(entry) !== "full" && !reportVisible(entry)).length;
    const ownCount = () => [...model.measurements, ...model.reports].filter((entry) => ownState(entry) === "full").length;

    // --- Hinweise je Nachweis ------------------------------------------------------------------------
    const draftLinks = (drafts) => drafts.map((draft) => `<a class="services-in-draft" href="/billings/${encodeURIComponent(draft.id)}" title="${esc(`${draft.title || "Entwurf"} · ${draft.kindLabel} · ${format.dateTime(draft.updatedAt || draft.createdAt)}`)}">In Entwurf enthalten</a>`).join(" ");
    const stageBadge = (stage) => `<span class="status-badge status-stage-${esc(stage.key)}"${stage.detail ? ` title="${esc(stage.detail)}"` : ""}>${esc(stage.label)}</span>`;
    const measurementState = (measurement) => ownState(measurement) === "full" ? ownBadge : `${stageBadge(M.billingStage({ billable: measurement.billableValue ?? measurement.netTotal, billed: measurement.billedValue, reserved: measurement.reservedValue, available: measurement.availableValue, waived: measurement.waivedValue }))}${(measurement.hints ?? [])
      .filter((hint) => hint.key === "clarification" || hint.key === "overbilled").map((hint) => `<small class="measurement-billing-hint is-${esc(hint.key)}">${esc(hint.label)}</small>`).join("")}${draftLinks(model.draftsWithMeasurement(measurement))}${ownMark(ownState(measurement))}`;
    // Inhalt des geöffneten Entwurfs (Editor): eigene Kennzeichnung, nicht „abgerechnet“ oder „reserviert“ (21).
    const ownDraft = () => (model.editor ? model.drafts.find((draft) => draft.id === options.billingId) : null);
    // Phase 5.5.4: Übernahme in genau diesen Entwurf. „Im Entwurf“ und „Noch verfügbar“ werden aus denselben
    // Segment- und Positionswerten berechnet wie die aufgeklappten Zeilen (Hauptzeile = Summe der Positionen).
    // Die globale Verfügbarkeit bleibt unverändert; Entwürfe reservieren nichts.
    const editorCols = model.editor && !allocate;
    // Phase 5.6.1: „Abgerechnet“ und „Reserviert“ nur, wenn die dargestellten Nachweise dort Werte haben (wird je Darstellung bestimmt).
    const cols = { billed: true, reserved: true };
    let span = 7;
    const ownItemUnits = (item) => M.qty(String(ownDraft()?.reportItems?.[item.id] ?? item.availableQuantity ?? "0"));
    const draftValue = (entry) => (entry.items
      ? entry.items.filter((item) => item.id in (ownDraft()?.reportItems ?? {})).reduce((total, item) => total + model.itemValue(item, ownItemUnits(item)), 0n)
      : entry.segments.reduce((total, segment) => total + model.segmentValue(segment, M.qty(segment.inDraft ?? "0")), 0n));
    const freeValue = (entry) => (entry.items ? model.reportAvailableValue(entry) : model.segmentAvailableValue(entry));
    const ownState = (entry) => {
      const inDraft = editorCols ? draftValue(entry) : 0n;
      return inDraft <= 0n ? "" : freeValue(entry) > 0n ? "partial" : "full";
    };
    const ownMark = (state) => (state === "partial" ? '<small class="services-own-draft">Teilweise im Entwurf</small>' : "");
    const ownBadge = '<span class="status-badge status-stage-in-draft">Im Entwurf</span>';
    const reportState = (report) => ownState(report) === "full" ? ownBadge : `${stageBadge(M.billingStage({ ready: report.status === "processed", billable: report.billableAmount ?? report.evaluatedAmount, billed: report.billedAmount, reserved: report.reservedAmount, available: report.availableAmount, waived: report.waivedAmount }))}${report.status === "processed" ? "" : '<small class="muted">Bewertung ausstehend</small>'}${draftLinks(model.draftsWithReport(report))}${ownMark(ownState(report))}`;
    const selectedNote = (selectedCents, tri) => (tri.state === "some" ? `<small class="services-selected">ausgewählt ${esc(euro(selectedCents))}</small>` : "");

    // --- Untertabellen (Positionen eines Nachweises) -------------------------------------------------
    const subtable = (head, rows) => `<table class="services-sub"><colgroup><col class="col-check"><col class="col-pos"><col><col class="col-qty"><col class="col-input"><col class="col-price"><col class="col-money"></colgroup>
      <thead><tr><th></th><th>${head}</th><th>Leistung</th><th class="m-num">Verfügbar</th><th class="m-num">${allocate ? "Zuordnen" : "Menge"}</th><th class="m-num">EP</th><th class="m-num">Netto</th></tr></thead><tbody>${rows}</tbody></table>`;
    const segmentRow = (segment) => {
      const pot = model.pots.get(segment.pot);
      const position = model.positions.get(pot?.key ?? segment.key) ?? model.positions.get(segment.key);
      const units = model.state.selection.get(segment.id) ?? 0n;
      const free = model.segmentFree(segment);
      const over = M.qty(segment.quantity) - M.qty(segment.withinQuantity ?? segment.quantity);
      const badge = pot?.decisionId ? ` <span class="status-badge status-billing-flag">${esc(pot.label)}</span>`
        : over > 0n ? ` <span class="status-badge status-billing-muted" title="Zum Vertragspreis anerkannte Mehrmenge">inkl. Mehrmenge ${esc(amount(over, position?.unit))}</span>` : "";
      const locked = free <= 0n && M.qty(segment.reserved ?? "0") + M.qty(segment.billed ?? "0") > 0n;
      return `<tr class="${free <= 0n ? "is-muted" : ""}">
        <td>${check(`data-services-segment="${esc(segment.id)}"`, leafCheck(units, free), `Position ${position?.number ?? ""} auswählen`)}</td>
        <td>${esc(position?.number ?? "")}</td>
        <td class="services-text">${esc(position?.shortText ?? "")}${badge}${locked ? ' <small class="muted">abgerechnet bzw. reserviert</small>' : ""}</td>
        <td class="m-num">${esc(amount(free, position?.unit))}</td>
        <td class="m-num">${qtyField("data-services-segment-qty", segment.id, units, free, position?.unit, `Menge ${position?.number ?? ""}`)}</td>
        <td class="m-num">${esc(format.money(segment.unitPrice))}</td>
        <td class="m-num">${units > 0n ? esc(euro(model.segmentValue(segment, units))) : ""}</td>
      </tr>`;
    };
    const noteRow = (segment) => {
      const position = model.positions.get(segment.key);
      return `<tr class="is-muted"><td></td><td>${esc(position?.number ?? "")}</td>
        <td class="services-text">${esc(position?.shortText ?? "")} <span class="status-badge status-billing-flag">${esc(segment.reasonLabel || "Nicht abrechenbar")}</span></td>
        <td class="m-num">${esc(amount(M.qty(segment.quantity), position?.unit))}</td><td></td><td class="m-num">${esc(format.money(segment.unitPrice))}</td><td></td></tr>`;
    };
    const itemRow = (item) => {
      const units = model.state.items.get(item.id) ?? 0n;
      const free = model.itemFree(item);
      const fixed = item.unitPrice === null || item.unitPrice === undefined || item.unitPrice === "";
      return `<tr class="${free <= 0n ? "is-muted" : ""}">
        <td>${check(`data-services-item="${esc(item.id)}"`, leafCheck(units, free), `${item.description} auswählen`)}</td>
        <td>${esc(item.modeLabel || "")}</td>
        <td class="services-text">${esc(item.description)}</td>
        <td class="m-num">${esc(amount(free, item.unit))}</td>
        <td class="m-num">${fixed ? `<span class="services-qty services-qty-fixed" title="Ohne Einzelpreis nur vollständig abrechenbar">${units > 0n ? esc(M.inputText(units)) : "–"}<span class="services-unit">${esc(item.unit || "")}</span></span>`
          : qtyField("data-services-item-qty", item.id, units, free, item.unit, `Menge ${item.description}`)}</td>
        <td class="m-num">${fixed ? "" : esc(format.money(item.unitPrice))}</td>
        <td class="m-num">${units > 0n ? esc(euro(model.itemValue(item, units))) : ""}</td>
      </tr>`;
    };

    // --- Zeilen der Haupttabelle ---------------------------------------------------------------------
    const proofRow = ({ id, kind, number, title, href, dates, state, totals, tri, selected, hasRows }) => {
      const open = ui.open.has(id);
      return `<tr class="services-proof${tri.state !== "none" ? " is-selected" : ""}">
        <td>${check(`data-services-${kind}="${esc(id)}"`, tri, `${number} auswählen`)}</td>
        <td class="services-proof-name"><span class="services-proof-line">${hasRows ? toggle(id, open, `Positionen von ${number} anzeigen`) : '<span class="tree-toggle-space"></span>'}<a href="${href}"><strong>${esc(number)}</strong></a><span class="services-proof-title">${esc(proofTitle(title))}</span></span></td>
        <td class="col-opt services-date">${esc(dates)}</td>
        <td class="services-state">${state}</td>
        <td class="m-num col-opt">${esc(format.money(totals[0]))}</td>
        ${cols.billed ? `<td class="m-num col-opt">${esc(moneyOrDash(totals[1]))}</td>` : ""}
        ${cols.reserved ? `<td class="m-num col-opt">${esc(moneyOrDash(totals[2]))}</td>` : ""}
        ${editorCols ? `<td class="m-num col-opt">${esc(moneyOrDash(totals[4]))}</td>` : ""}
        <td class="m-num"><strong>${esc(format.money(totals[3]))}</strong>${selectedNote(selected, tri)}</td>
      </tr>`;
    };
    const measurementRows = (measurement) => {
      const hasRows = measurement.segments.length > 0 || measurement.notes.length > 0;
      const rows = [proofRow({ id: measurement.id, kind: "measurement", number: measurement.number, title: measurement.title, href: `/measurements/${encodeURIComponent(measurement.id)}`,
        dates: period(measurement.serviceFrom, measurement.serviceTo) || format.date(measurement.date), state: measurementState(measurement),
        totals: rowTotals(measurement), tri: model.measurementCheck(measurement),
        selected: model.measurementSelected(measurement), hasRows })];
      if (hasRows && ui.open.has(measurement.id)) rows.push(`<tr class="services-detail"><td></td><td colspan="${span}">${subtable("Pos.", measurement.segments.map(segmentRow).join("") + measurement.notes.map(noteRow).join(""))}</td></tr>`);
      return rows.join("");
    };
    const reportRows = (report) => {
      const rows = [proofRow({ id: report.id, kind: "report", number: report.number, title: report.title, href: `/work-reports/${encodeURIComponent(report.id)}`,
        dates: period(report.workDate, report.workDateTo), state: reportState(report),
        totals: rowTotals(report), tri: model.reportCheck(report),
        selected: model.reportSelected(report), hasRows: report.items.length > 0 })];
      if (report.items.length && ui.open.has(report.id)) rows.push(`<tr class="services-detail"><td></td><td colspan="${span}">${subtable("Abrechnung", report.items.map(itemRow).join(""))}</td></tr>`);
      return rows.join("");
    };
    /** [Gesamt, Abgerechnet, Reserviert, Verfügbar, Im Entwurf] – im Entwurfseditor „Verfügbar“ = noch in diesen Entwurf übernehmbar. */
    const rowTotals = (entry) => {
      const base = entry.items ? [entry.evaluatedAmount, entry.billedAmount, entry.reservedAmount, entry.availableAmount] : [entry.netTotal, entry.billedValue, entry.reservedValue, entry.availableValue];
      if (!editorCols) return [...base, "0.00"];
      return [base[0], base[1], base[2], M.moneyText(freeValue(entry)), M.moneyText(draftValue(entry))];
    };
    const totalsOf = (list) => [0, 1, 2, 3, 4].map((index) => M.moneyText(list.reduce((total, entry) => total + M.cents(rowTotals(entry)[index] ?? "0"), 0n)));
    const groupRow = (id, label, list, totals) => `<tr class="services-group">
        <td>${check(`data-services-group="${id}"`, model.groupCheck(id), `Alle verfügbaren ${label} auswählen`)}</td>
        <td>${toggle(`group:${id}`, !ui.closed.has(id), `${label} ein- oder ausklappen`)}<strong>${esc(label)} (${list.length})</strong></td><td class="col-opt"></td><td></td>
        <td class="m-num col-opt">${esc(format.money(totals[0]))}</td>${cols.billed ? `<td class="m-num col-opt">${esc(moneyOrDash(totals[1]))}</td>` : ""}${cols.reserved ? `<td class="m-num col-opt">${esc(moneyOrDash(totals[2]))}</td>` : ""}
        ${editorCols ? `<td class="m-num col-opt">${esc(moneyOrDash(totals[4]))}</td>` : ""}<td class="m-num"><strong>${esc(format.money(totals[3]))}</strong></td></tr>`;

    /** Auswahlhilfe „nach Leistungsverzeichnis“: Positionen je Preisgrundlage, ältere Aufmaßanteile zuerst. */
    const allSegments = () => model.measurements.flatMap((measurement) => measurement.segments);
    const potFree = (potId) => allSegments().filter((segment) => segment.pot === potId).reduce((total, segment) => total + model.segmentFree(segment), 0n);
    function lvRows() {
      const rows = [];
      let last = "";
      for (const position of data.positions ?? []) {
        if (ui.position && position.key !== ui.position) continue;
        for (const potId of position.pots ?? []) {
          const pot = model.pots.get(potId);
          const segments = allSegments().filter((segment) => segment.pot === potId);
          const free = potFree(potId);
          if (!pot || !segments.length || (free <= 0n && !ui.showDone)) continue;
          const title = [position.sourceLabel, ...(position.titles ?? [])].filter(Boolean).join(" · ");
          if (title !== last) { rows.push(`<tr class="services-subhead"><td></td><td colspan="6">${esc(title)}</td></tr>`); last = title; }
          const units = segments.reduce((total, segment) => total + (model.state.selection.get(segment.id) ?? 0n), 0n);
          rows.push(`<tr class="${free <= 0n ? "is-muted" : ""}">
            <td>${check(`data-services-pot-check="${esc(potId)}"`, leafCheck(units, free), `Position ${position.number} auswählen`)}</td>
            <td>${esc(position.number)}</td>
            <td class="services-text">${esc(position.shortText)}${pot.decisionId ? ` <span class="status-badge status-billing-flag">${esc(pot.label)}</span>` : ""}</td>
            <td class="m-num">${esc(amount(free, position.unit))}</td>
            <td class="m-num">${qtyField("data-services-pot", potId, units, free, position.unit, `Menge ${position.number}`)}</td>
            <td class="m-num">${esc(format.money(pot.unitPrice))}</td>
            <td class="m-num">${units > 0n ? esc(euro(model.potValue(potId, units))) : ""}</td></tr>`);
        }
      }
      return rows.join("") || '<tr><td></td><td colspan="6" class="muted">Keine abrechenbaren Positionen.</td></tr>';
    }

    /** Nach Vertrag (D6): nur Positionen ohne Aufmaßbeitrag; ausdrückliche Bestätigung. */
    function contractBody() {
      if (!model.contractPots.length) return '<p class="services-empty">Alle Vertragspositionen wurden bereits aufgemessen. Die Abrechnung erfolgt über die vorhandenen Aufmaße.</p>';
      const rows = model.contractPots.map((pot) => {
        const position = model.positions.get(pot.key);
        const units = model.state.contract.get(pot.id) ?? 0n;
        const free = model.contractFree(pot);
        return `<tr class="${free <= 0n ? "is-muted" : ""}">
          <td>${check(`data-services-contract-check="${esc(pot.id)}"`, leafCheck(units, free), `Position ${position?.number ?? ""} auswählen`)}</td>
          <td>${esc(position?.number ?? "")}</td><td class="services-text">${esc(position?.shortText ?? "")}</td>
          <td class="m-num">${esc(amount(free, position?.unit))}</td>
          <td class="m-num">${qtyField("data-services-contract", pot.id, units, free, position?.unit, `Menge ${position?.number ?? ""}`)}</td>
          <td class="m-num">${esc(format.money(pot.unitPrice))}</td><td class="m-num">${units > 0n ? esc(euro(model.potValue(pot.id, units))) : ""}</td></tr>`;
      }).join("");
      return `<div class="services-scroll">${subtable("Pos.", rows)}</div>
        <label class="checkbox-field services-confirm"><input type="checkbox" data-services-confirm${model.state.confirmContract ? " checked" : ""}> Die ausgewählten Vertragsleistungen sind ohne Aufmaß in dieser Menge erbracht.</label>`;
    }

    function mainTable() {
      const measurements = model.measurements.filter(measurementVisible);
      const reports = model.reports.filter(reportVisible);
      if (!model.measurements.length && !model.reports.length) {
        return `<p class="services-empty">${isOffer ? "Noch keine abgeschlossenen Aufmaße oder bewerteten Rapporte." : "Noch keine bewerteten Rapporte."}</p>`;
      }
      // Phase 5.6.1: leere Gruppen entfallen; ohne sichtbare Nachweise eine kompakte Leermeldung.
      const lvMode = ui.lv && model.measurements.length > 0;
      const shown = [...(lvMode ? [] : measurements), ...reports];
      const relevant = (index) => shown.some((entry) => M.cents(rowTotals(entry)[index] ?? "0") !== 0n);
      cols.billed = relevant(1);
      cols.reserved = relevant(2);
      span = 4 + (cols.billed ? 1 : 0) + (cols.reserved ? 1 : 0) + (editorCols ? 1 : 0) + 1;
      const rows = [];
      if (lvMode || measurements.length) {
        rows.push(groupRow("measurements", "Aufmaße", measurements, totalsOf(measurements)));
        if (!ui.closed.has("measurements")) {
          if (lvMode) rows.push(`<tr class="services-detail"><td></td><td colspan="${span}">${subtable("Pos.", lvRows())}</td></tr>`);
          else rows.push(...measurements.map(measurementRows));
        }
      }
      if (reports.length) {
        rows.push(groupRow("reports", "Rapporte", reports, totalsOf(reports)));
        if (!ui.closed.has("reports")) rows.push(...reports.map(reportRows));
      }
      if (!rows.length) {
        const more = hiddenCount() + (editorCols ? ownCount() : 0);
        return `<p class="services-empty">${esc(ui.query ? "Keine passenden Leistungsnachweise gefunden."
          : model.editor ? "Alle verfügbaren Leistungen sind bereits im Entwurf enthalten oder anderweitig berücksichtigt." : "Keine weiteren abrechenbaren Leistungen.")}${more && !ui.query ? ` <small>Einsehbar über „Auswahloptionen“.</small>` : ""}</p>`;
      }
      return `<div class="services-scroll"><table class="services-table services-select">
        <colgroup><col class="col-check"><col class="col-name"><col class="col-date col-opt"><col class="col-state"><col class="col-money col-opt">${cols.billed ? '<col class="col-money col-opt">' : ""}${cols.reserved ? '<col class="col-money col-opt">' : ""}${editorCols ? '<col class="col-money col-opt">' : ""}<col class="col-money col-available"></colgroup>
        <thead><tr><th>${check("data-services-all", model.tableCheck(), "Alle verfügbaren Leistungen auswählen")}</th><th>Leistungs&shy;nachweis</th><th class="col-opt">Datum</th><th>Abrechnungs&shy;stand</th>
          <th class="m-num col-opt">Gesamt netto</th>${cols.billed ? '<th class="m-num col-opt">Abgerechnet</th>' : ""}${cols.reserved ? '<th class="m-num col-opt">Reserviert</th>' : ""}${editorCols ? '<th class="m-num col-opt">Im Entwurf</th><th class="m-num">Noch verfügbar</th>' : '<th class="m-num">Verfügbar</th>'}</tr></thead>
        <tbody>${rows.join("")}</tbody></table></div>`;
    }

    const menu = (helpers) => `<details class="context-menu services-more"><summary class="button button-light" data-icon="sliders-horizontal">Auswahloptionen</summary><div class="context-menu-panel">${helpers.join("")}</div></details>`;
    // --- Werkzeugzeile: Suche; Anzeige- und Auswahloptionen gesammelt im Menü „Auswahloptionen“ (Phase 5.6.1) --
    function tools() {
      if (ui.contract) return options.inline ? "" : '<div class="services-tools"><button type="button" class="text-link" data-services-mode="select">Zurück zur Leistungsauswahl</button></div>';
      const hidden = hiddenCount();
      const helpers = [];
      // Anzeige: bereits enthaltene (Editor) und nicht verfügbare Leistungen (abgerechnet, reserviert, nicht berechnet).
      if (ownCount() || ui.showOwn) helpers.push(`<label class="check-inline services-menu-check"><input type="checkbox" data-services-own${ui.showOwn ? " checked" : ""}> Bereits im Entwurf enthaltene anzeigen (${ownCount()})</label>`);
      if (hidden || ui.showDone) helpers.push(`<label class="check-inline services-menu-check"><input type="checkbox" data-services-done${ui.showDone ? " checked" : ""}> Nicht verfügbare Leistungen anzeigen${hidden ? ` (${hidden})` : ""}</label>`);
      if (helpers.length) helpers.push("<hr>");
      if (model.measurements.length && isOffer) {
        helpers.push(`<button type="button" data-services-lv>${ui.lv ? "Nach Aufmaßen auswählen" : "Nach Positionen im Leistungsverzeichnis auswählen"}</button>`);
        helpers.push('<button type="button" data-services-helper="until">Bis einschließlich Aufmaß auswählen …</button>');
        helpers.push('<button type="button" data-services-helper="date">Bis Stichtag auswählen …</button>');
      }
      if (!options.inline && isOffer && !model.editor && !allocate && !waive) helpers.push('<button type="button" data-services-mode="contract">Nach Vertrag abrechnen …</button>');
      const close = '<button type="button" class="icon-button" data-services-helper="" data-icon="x" aria-label="Auswahlhilfe schließen" title="Schließen"></button>';
      const helper = ui.helper === "until"
        ? `<span class="services-helper"><select class="input" data-services-until aria-label="Bis einschließlich Aufmaß">${model.measurements.map((measurement) => `<option value="${esc(measurement.id)}"${measurement.id === ui.until ? " selected" : ""}>${esc(measurement.number)} · ${esc(format.date(measurement.serviceTo || measurement.date))}</option>`).join("")}</select>
            <button type="button" class="button button-light button-small" data-services-apply="until">Auswählen</button>${close}</span>`
        : ui.helper === "date" ? `<span class="services-helper"><input class="input" type="date" data-services-date value="${esc(ui.date)}" aria-label="Leistungen bis">
            <button type="button" class="button button-light button-small" data-services-apply="date">Auswählen</button>${close}</span>` : "";
      const search = options.inline ? "" : `<input type="search" class="input services-search" data-services-search value="${esc(ui.query)}" placeholder="Nachweis oder Leistung suchen" aria-label="Leistungsnachweise durchsuchen">`;
      if (helpers.at(-1) === "<hr>") helpers.pop();
      if (options.menuHost) options.menuHost.innerHTML = helpers.length ? menu(helpers) : "";
      if (!search && !ui.position && !helper && (!helpers.length || options.menuHost)) return "";
      return `<div class="services-tools">
        ${search}
        ${ui.position ? `<span class="services-filter-hint">Position ${esc(model.positions.get(ui.position)?.number || "")} · <button type="button" class="text-link" data-services-unfilter>Alle Positionen</button></span>` : ""}
        ${helper}
        ${helpers.length && !options.menuHost ? `<span class="services-tools-actions">${menu(helpers)}</span>` : ""}
      </div>`;
    }

    // --- Abschlussbereich ----------------------------------------------------------------------------
    const draftLabel = (draft) => [draft.title || "Entwurf", draft.kindLabel, format.count(draft.lineCount, "Position", "Positionen"), format.money(draft.netTotal), format.dateTime(draft.updatedAt || draft.createdAt)].join(" · ");
    const primaryLabel = () => (waive ? "Nicht berechnen" : allocate ? (ui.confirm ? "Trotzdem zuordnen" : "Zuordnen") : model.editor ? "Leistungen übernehmen" : model.state.target ? "In Entwurf übernehmen" : "Entwurf anlegen");
    const waiveAmount = () => (globalThis.CalightBilling?.amountInput(ui.amount || "") || "");
    const disabled = (result) => ui.busy || !data.permissions?.create || (waive ? result.lines === 0 && !(Number(waiveAmount()) > 0) : result.lines === 0)
      || (model.state.contract.size > 0 && !model.state.confirmContract) || (allocate && !allocate.billingId);
    const invoice = () => allocate?.invoices?.find((entry) => entry.id === allocate.billingId) ?? null;
    /** Zuordnungsmodus: Rechnungsbetrag, bereits zugeordnet, ausgewählt und offener Rest – der Rechnungsbetrag bleibt unverändert. */
    function allocationFooter(result) {
      const current = invoice();
      const choice = (allocate.invoices ?? []).length > 1
        ? `<label class="services-field"><span>Rechnung</span><select class="input" data-services-invoice>${allocate.invoices.map((entry) => `<option value="${esc(entry.id)}"${entry.id === allocate.billingId ? " selected" : ""}>${esc([entry.externalNumber, format.date(entry.externalDate), euro(M.cents(entry.externalNetTotal ?? "0"))].filter(Boolean).join(" · "))}</option>`).join("")}</select></label>` : "";
      const external = M.cents(current?.externalNetTotal ?? "0");
      const assigned = M.cents(current?.assignment?.assignedNetTotal ?? "0");
      const rest = external - assigned - result.total;
      const counts = [result.measurements ? format.count(result.measurements, "Aufmaß", "Aufmaße") : "", result.reports ? format.count(result.reports, "Rapport", "Rapporte") : "",
        result.contract ? format.count(result.contract, "Vertragsposition", "Vertragspositionen") : "", format.count(result.lines, "Position", "Positionen")].filter(Boolean).join(" · ");
      const confirm = ui.confirm ? `<div class="services-footer-notes"><div class="services-note is-warning"><ul>${ui.confirm.map((text) => `<li>${esc(text)}</li>`).join("")}</ul></div></div>` : "";
      return `<div class="services-footer">
        <div class="services-footer-fields">${choice}<label class="services-field services-field-wide"><span>Hinweis (optional)</span><input class="input" data-services-reason maxlength="500" value="${esc(ui.reason || "")}" placeholder="z. B. Rechnung vor Einführung der Abrechnungsverwaltung erstellt"></label></div>
        <div class="services-summary" aria-live="polite">
          <span class="services-summary-counts">${result.lines ? esc(counts) : "Keine Leistungen ausgewählt"}</span>
          <dl class="services-totals">
            <div><dt>Rechnung netto</dt><dd>${esc(euro(external))}</dd></div>
            <div><dt>Bereits zugeordnet</dt><dd>${esc(euro(assigned))}</dd></div>
            <div><dt>Ausgewählt</dt><dd><strong>${esc(euro(result.total))}</strong></dd></div>
            <div><dt>${rest < 0n ? "Abweichung" : "Danach offen"}</dt><dd>${esc(euro(rest))}</dd></div>
          </dl>
        </div>
        ${confirm}
        <div class="services-footer-notes"><p class="services-note">Es entsteht kein neuer Beleg; Rechnungsbetrag und Belegdaten bleiben unverändert. Die Mengen gelten sofort als abgerechnet.</p></div>
      </div>`;
    }
    /** Ergänzen eines Entwurfs: bisheriger Betrag, Auswahl und neuer Gesamtbetrag (inkl. Nachlässe der Auswahl). */
    const draftTotals = (result) => {
      const draft = ownDraft();
      if (!draft) return "";
      // Schlussrechnung (Phase 5.6.1): Leistungswert ohne Abschlagsverrechnung – nicht mit dem Rechnungsbetrag verwechseln.
      const final = draft.kind === "final";
      const before = M.cents((final ? draft.servicesTotal : draft.netTotal) ?? draft.netTotal ?? "0");
      return `<dl class="services-totals is-draft"><div><dt>Bisheriger Entwurf</dt><dd>${esc(euro(before))}</dd></div><div><dt>Ausgewählt</dt><dd>${esc(euro(result.total))}</dd></div>
        <div class="is-new"><dt>Neuer Gesamtbetrag</dt><dd><strong>${esc(euro(before + result.total))}</strong></dd></div></dl>${final ? '<small class="services-note">Beträge als Leistungswert vor Abschlagsverrechnung; den verbleibenden Rechnungsbetrag zeigt die Zusammenfassung der Schlussrechnung.</small>' : ""}`;
    };
    /** Ausbuchung: Begründung (Pflicht), optional ein zusätzlicher Betrag ohne Leistungsbezug. */
    function waiveFooter(result) {
      const counts = [result.measurements ? format.count(result.measurements, "Aufmaß", "Aufmaße") : "", result.reports ? format.count(result.reports, "Rapport", "Rapporte") : "",
        format.count(result.lines, "Position", "Positionen")].filter(Boolean).join(" · ");
      return `<div class="services-footer">
        <div class="services-footer-fields"><label class="services-field services-field-wide"><span>Begründung <span aria-hidden="true">*</span></span><input class="input" data-services-reason maxlength="500" required value="${esc(ui.reason || "")}" placeholder="z. B. Kulanz nach Abstimmung mit dem Kunden"></label>
          <label class="services-field"><span>Zusätzlicher Betrag netto</span><input class="input" data-services-amount inputmode="decimal" value="${esc(ui.amount || "")}" placeholder="0,00"></label></div>
        <div class="services-summary" aria-live="polite">
          <span class="services-summary-counts">${result.lines ? esc(counts) : "Keine Leistungen ausgewählt"}</span>
          <dl class="services-totals"><div><dt>Nicht berechnet</dt><dd><strong>${esc(euro(result.total))}</strong></dd></div></dl>
        </div>
        <div class="services-footer-notes"><p class="services-note">Nicht berechnete Leistungen erzeugen keinen Erlös und gelten nicht mehr als abrechenbar. Die Ausbuchung bleibt sichtbar und kann aufgehoben werden. Anerkannte Mehrmengen werden im Leistungsverzeichnis entschieden.</p></div>
      </div>`;
    }
    function footer(result) {
      if (waive) return waiveFooter(result);
      if (allocate) return allocationFooter(result);
      const target = !model.editor && model.drafts.length
        ? `<label class="services-field"><span>Übernehmen in</span><select class="input" data-services-target><option value="">Neuer Entwurf</option>${model.drafts.map((draft) => `<option value="${esc(draft.id)}"${draft.id === model.state.target ? " selected" : ""}>${esc(draftLabel(draft))}</option>`).join("")}</select></label>` : "";
      const kind = !model.editor && !model.state.target
        ? `<label class="services-field"><span>Belegart</span><select class="input" data-services-kind>${KINDS.map(([key, label]) => `<option value="${key}"${key === ui.kind ? " selected" : ""}>${label}</option>`).join("")}</select></label>` : "";
      const overlap = model.overlaps().map(({ draft, full }) => `<p class="services-overlap">${full ? "Bereits vollständig" : "Teilweise bereits"} im Entwurf <a href="/billings/${encodeURIComponent(draft.id)}">${esc(draft.title || "Entwurf")}</a> (${esc(format.dateTime(draft.updatedAt || draft.createdAt))})${!full ? ` · <button type="button" class="text-link" data-services-into="${esc(draft.id)}">In diesen Entwurf übernehmen</button>` : ""}</p>`).join("");
      const unclarified = (data.positions ?? []).reduce((total, position) => total + M.cents(position.unclarifiedValue ?? "0"), 0n);
      const notes = [
        !data.permissions?.create ? `<p class="services-note is-warning">${esc(data.order?.closed ? "Die Abrechnung des Auftrags ist kaufmännisch abgeschlossen." : data.reviewPending ? "Der Abrechnungsstand ist noch ungeprüft. Bitte zuerst im Auftrag prüfen." : "Keine Berechtigung zum Anlegen von Abrechnungen.")}</p>` : "",
        unclarified > 0n && isOffer && !ui.contract ? `<p class="services-note">${esc(euro(unclarified))} Mehrmengen sind ungeklärt und noch nicht abrechenbar.${data.permissions?.decide ? ` <a href="/orders/${encodeURIComponent(data.order.id)}#lv">Mengen klären</a>` : ""}</p>` : "",
        // RC-040: nur beim Anlegen (Rechnung bzw. Teilrechnung); im Entwurf zeigt die Belegansicht den Hinweis bzw. die
        // Schlussrechnung die Abschlagsverrechnung – kein doppelter Hinweis.
        !model.editor ? openProgressNotice(data.openProgress, "services-note is-warning") : "",
        data.legacyInvoices?.length ? `<p class="services-note is-warning">${esc(format.count(data.legacyInvoices.length, "erfasste Rechnung", "erfasste Rechnungen"))} ohne Leistungszuordnung – Verfügbarkeit vorher klären.</p>` : "",
        overlap,
      ].join("");
      const counts = [result.measurements ? format.count(result.measurements, "Aufmaß", "Aufmaße") : "", result.reports ? format.count(result.reports, "Rapport", "Rapporte") : "",
        result.contract ? format.count(result.contract, "Vertragsposition", "Vertragspositionen") : "", format.count(result.lines, "Abrechnungsposition", "Abrechnungspositionen")].filter(Boolean).join(" · ");
      const discount = result.groups.discount !== 0n ? `<small>${result.groups.discount < 0n ? "inkl. Nachlass" : "inkl. Aufschlag"} ${esc(euro(result.groups.discount))}</small>` : "";
      return `<div class="services-footer">
        <div class="services-footer-fields">${kind}${target}</div>
        <div class="services-summary" aria-live="polite">
          <span class="services-summary-counts">${result.lines ? esc(counts) : "Keine Leistungen ausgewählt"}</span>
          ${model.editor && ownDraft() ? `${draftTotals(result)}${discount}` : `<span class="services-summary-total"><span>Gesamt netto</span><strong>${esc(euro(result.total))}</strong>${discount}</span>`}
          ${options.inline ? `<button type="button" class="button" data-services-submit data-icon="${model.state.target ? "plus" : "file-plus"}"${disabled(result) ? " disabled" : ""}>${esc(primaryLabel())}</button>` : ""}
        </div>
        ${notes ? `<div class="services-footer-notes">${notes}</div>` : ""}
      </div>`;
    }

    // --- Darstellung ---------------------------------------------------------------------------------
    function render() {
      const focus = host.contains(document.activeElement) ? document.activeElement : null;
      const focusKey = focus ? [...focus.attributes].filter((attr) => attr.name.startsWith("data-services")).map((attr) => `[${attr.name}="${CSS.escape(attr.value)}"]`).join("") : "";
      const scroll = host.querySelector(".services-scroll")?.scrollTop ?? 0;
      const result = model.summary();
      host.innerHTML = `${tools()}${ui.contract ? contractBody() : mainTable()}${footer(result)}`;
      host.querySelectorAll("[data-mixed]").forEach((input) => { input.indeterminate = true; });
      const scroller = host.querySelector(".services-scroll");
      if (scroller) scroller.scrollTop = scroll;
      if (focusKey) host.querySelector(focusKey)?.focus();
      options.onState?.(result, { label: primaryLabel(), disabled: disabled(result) });
    }

    // --- Ereignisse ----------------------------------------------------------------------------------
    const findSegment = (id) => allSegments().find((segment) => segment.id === id);
    const findItem = (id) => model.reports.flatMap((report) => report.items).find((item) => item.id === id);
    /** Deutsche Eingabe lesen; ungültige Werte werden gemeldet und nicht übernommen. */
    const parse = (input) => {
      const units = M.inputUnits(input.value);
      if (units === null) toast("Bitte eine gültige Menge mit höchstens drei Nachkommastellen eingeben (z. B. 7,5).", { type: "error" });
      return units;
    };
    const limited = (rest) => { if (rest > 0n) toast("Die Menge wurde auf die verfügbare Menge begrenzt.", { type: "info" }); };

    const onClick = (event) => {
      const target = event.target;
      const toggleButton = target.closest("[data-services-toggle]");
      if (toggleButton) {
        const id = toggleButton.dataset.servicesToggle;
        const set = id.startsWith("group:") ? ui.closed : ui.open;
        const key = id.startsWith("group:") ? id.slice(6) : id;
        set.has(key) ? set.delete(key) : set.add(key);
      } else if (target.closest("[data-services-lv]")) {
        ui.lv = !ui.lv;
        if (!ui.lv) ui.position = "";
      } else if (target.closest("[data-services-helper]")) {
        ui.helper = target.closest("[data-services-helper]").dataset.servicesHelper;
      } else if (target.closest("[data-services-apply]")) {
        if (target.closest("[data-services-apply]").dataset.servicesApply === "until") model.untilMeasurement(ui.until);
        else model.untilDate(ui.date);
        ui.helper = "";
      } else if (target.closest("[data-services-mode]")) {
        ui.contract = target.closest("[data-services-mode]").dataset.servicesMode === "contract";
        model.state.contract.clear();
        model.state.confirmContract = false;
      } else if (target.closest("[data-services-unfilter]")) {
        ui.position = "";
      } else if (target.closest("[data-services-into]")) {
        model.setTarget(target.closest("[data-services-into]").dataset.servicesInto);
      } else if (target.closest("[data-services-submit]")) {
        submit();
        return;
      } else return;
      target.closest("details.context-menu")?.removeAttribute("open");
      render();
    };
    host.addEventListener("click", onClick);
    // „Auswahloptionen“ im Abschnittskopf (Phase 5.5.2.3): eigener Ort außerhalb der Komponente, gleiche Ereignisse.
    options.menuHost?.addEventListener("click", onClick);
    host.addEventListener("input", (event) => {
      if (!event.target.matches("[data-services-search]")) return;
      ui.query = event.target.value.trim();
      render();
    });
    const onChange = (event) => {
      const target = event.target;
      const set = target.dataset;
      if (target.matches("[data-services-all]")) model.selectAll(target.checked);
      else if (target.matches("[data-services-group]")) model.selectAll(target.checked, set.servicesGroup);
      else if (target.matches("[data-services-measurement]")) model.setMeasurement(model.measurements.find((entry) => entry.id === set.servicesMeasurement), target.checked);
      else if (target.matches("[data-services-report]")) model.setReport(model.reports.find((entry) => entry.id === set.servicesReport), target.checked);
      else if (target.matches("[data-services-segment]")) { const segment = findSegment(set.servicesSegment); model.setSegment(segment, target.checked ? model.segmentFree(segment) : 0n); }
      else if (target.matches("[data-services-item]")) { const item = findItem(set.servicesItem); model.setItem(item, target.checked ? model.itemFree(item) : 0n); }
      else if (target.matches("[data-services-segment-qty]")) { const units = parse(target); if (units !== null) limited(model.setSegment(findSegment(set.servicesSegmentQty), units)); }
      else if (target.matches("[data-services-item-qty]")) { const units = parse(target); if (units !== null) limited(model.setItem(findItem(set.servicesItemQty), units)); }
      else if (target.matches("[data-services-pot-check]")) model.setPot(set.servicesPotCheck, target.checked ? potFree(set.servicesPotCheck) : 0n);
      else if (target.matches("[data-services-pot]")) { const units = parse(target); if (units !== null) limited(model.setPot(set.servicesPot, units)); }
      else if (target.matches("[data-services-contract-check]")) { const pot = model.pots.get(set.servicesContractCheck); model.setContract(pot, target.checked ? model.contractFree(pot) : 0n); }
      else if (target.matches("[data-services-contract]")) { const units = parse(target); if (units !== null) limited(model.setContract(model.pots.get(set.servicesContract), units)); }
      else if (target.matches("[data-services-confirm]")) model.state.confirmContract = target.checked;
      else if (target.matches("[data-services-done]")) ui.showDone = target.checked;
      else if (target.matches("[data-services-own]")) ui.showOwn = target.checked;
      else if (target.matches("[data-services-until]")) { ui.until = target.value; return; }
      else if (target.matches("[data-services-date]")) { ui.date = target.value; return; }
      else if (target.matches("[data-services-target]")) model.setTarget(target.value);
      else if (target.matches("[data-services-kind]")) { ui.kind = target.value; ui.kindTouched = true; }
      else if (target.matches("[data-services-invoice]")) { allocate.billingId = target.value; ui.confirm = null; }
      else if (target.matches("[data-services-reason]")) { ui.reason = target.value; return; }
      else if (target.matches("[data-services-amount]")) { ui.amount = target.value; options.onState?.(null, { label: primaryLabel(), disabled: disabled(model.summary()) }); return; }
      else return;
      if (!ui.kindTouched) ui.kind = model.suggestKind();
      const menuOpen = !!target.closest("details.context-menu");
      render();
      // Anzeigeoptionen im Menü: Menü bleibt nach dem Umschalten geöffnet.
      if (menuOpen) (options.menuHost || host).querySelector("details.services-more")?.setAttribute("open", "");
    };
    host.addEventListener("change", onChange);
    options.menuHost?.addEventListener("change", onChange);

    // --- Übernehmen (gegen Mehrfachausführung geschützt) ---------------------------------------------
    async function submit() {
      const result = model.summary();
      if (disabled(result)) return false;
      ui.busy = true;
      render();
      const body = model.payload(ui.kind || "partial");
      if (allocate) return submitAllocation(body);
      if (waive) return submitWaive(body);
      if (!body.items.length) delete body.items;
      if (!body.reportIds.length) { delete body.reportIds; delete body.reportItems; }
      if (model.editor && options.version) body.version = Number(options.version);
      try {
        const billing = await api("/api/billings/from-selection", { method: "POST", body });
        if (billing.periodHint) sessionStorage.setItem("calight.billing.periodHint", billing.periodHint);
        if (model.editor) {
          toast("Leistungen übernommen.", { type: "success" });
          document.dispatchEvent(new CustomEvent("calight:billing-reload", { detail: billing }));
        } else {
          window.location.assign(`/billings/${encodeURIComponent(billing.id)}`);
        }
        return true;
      } catch (error) {
        ui.busy = false;
        toast(error.message, { type: "error" });
        if (error.status === 409 && options.onConflict) options.onConflict();
        else render();
        return false;
      }
    }

    async function submitWaive(body) {
      const reasonText = (ui.reason || "").trim();
      if (!reasonText) {
        ui.busy = false;
        toast("Bitte begründen, warum nicht berechnet wird.", { type: "error" });
        render();
        host.querySelector("[data-services-reason]")?.focus();
        return false;
      }
      const payload = { orderId: data.order.id, positions: body.items, reportIds: body.reportIds, reportItems: body.reportItems, reasonText };
      if (Number(waiveAmount()) > 0) payload.amount = waiveAmount();
      try {
        const result = await api("/api/billings/write-off", { method: "POST", body: payload });
        waive.onDone?.(result);
        return true;
      } catch (error) {
        ui.busy = false;
        toast(error.message, { type: "error" });
        render();
        return false;
      }
    }

    async function submitAllocation(body) {
      const payload = { positions: body.items, reportIds: body.reportIds, reportItems: body.reportItems, confirmContract: body.confirmContract,
        reason: (ui.reason || "").trim(), confirm: !!ui.confirm };
      try {
        const result = await api(`/api/billings/${encodeURIComponent(allocate.billingId)}/allocations`, { method: "POST", body: payload });
        toast("Leistungen zugeordnet.", { type: "success" });
        allocate.onDone?.(result);
        return true;
      } catch (error) {
        ui.busy = false;
        // Hinweise mit Bestätigung (z. B. Zuordnung über dem Rechnungsbetrag) erscheinen im Fuß; zweiter Klick bestätigt.
        if (error.status === 409 && error.result?.requiresConfirmation) ui.confirm = error.result.details || [error.message];
        else toast(error.message, { type: "error" });
        render();
        return false;
      }
    }

    render();
    return { render, submit, model, label: primaryLabel, disabled: () => disabled(model.summary()) };
  }

  // =====================================================================================================
  // Dialog für Einstiege außerhalb des Abrechnungsreiters
  // =====================================================================================================
  async function open(options) {
    if (!options.orderId) return chooseOrder();
    // Phase 5.5.2.3: Einstiege aus Aufmaß, Rapport und Leistungsverzeichnis führen in den Abrechnungsreiter des
    // Auftrags (gleiche Auswahl, Nachweis vorausgewählt und aufgeklappt). Der Dialog bleibt nur für das Ergänzen
    // eines geöffneten Entwurfs und „Nach Vertrag“.
    if (!options.billingId && options.mode !== "contract" && !options.allocate && !options.waive) {
      const preset = options.measurement ? `m:${options.measurement}` : options.report ? `r:${options.report}` : options.position ? `p:${options.position}` : "";
      location.assign(`/orders/${encodeURIComponent(options.orderId)}${preset ? `?bill=${encodeURIComponent(preset)}` : ""}#billing`);
      return null;
    }
    let data;
    try {
      data = await load(options);
    } catch (error) {
      toast(error.message, { type: "error" });
      return null;
    }
    const root = document.createElement("div");
    const syncPrimary = (state) => {
      const primary = document.querySelector(".global-modal [data-modal-primary]");
      if (!primary) return;
      primary.textContent = state.label;
      primary.disabled = state.disabled;
    };
    let controller = null;
    const reopen = () => { modal().close?.(null); open(options); };
    const promise = modal().open({
      title: options.waive ? "Leistungen nicht berechnen" : options.allocate ? "Leistungen zuordnen" : options.billingId ? "Leistungen übernehmen" : options.mode === "contract" ? "Nach Vertrag abrechnen" : "Leistungen abrechnen",
      context: [data.order.number, data.order.customerName].filter(Boolean).join(" · "),
      content: root,
      size: "select",
      actions: [
        ...(!options.billingId && !options.allocate && !options.waive && options.mode !== "contract" && globalThis.CalightBilling ? [{ label: "Abschlag oder freie Abrechnung …", value: "manual" }] : []),
        { label: "Abbrechen", value: null },
        // onClick liefert false, solange der Dialog offen bleiben soll (Fehler, Bestätigung, Zuordnung schließt selbst).
        { label: options.waive ? "Nicht berechnen" : options.allocate ? "Zuordnen" : "Entwurf anlegen", primary: true, value: true, onClick: () => controller.submit() },
      ],
    });
    controller = mount(root, { ...options, data, inline: false, onState: (_, state) => syncPrimary(state), onConflict: reopen });
    syncPrimary({ label: controller.label(), disabled: controller.disabled() });
    const result = await promise;
    if (result === "manual") manualDraft(data.order);
    return result;
  }

  /** Abschlagsrechnung oder freie Abrechnung ohne Leistungsquelle: bisheriger Dialog mit vorgewähltem Auftrag. */
  async function manualDraft(order, kind = "") {
    try {
      const reference = await api("/api/billings/reference-data");
      CalightBilling.newDraftDialog({ order: { id: order.id, number: order.number, title: order.title }, kinds: reference.kinds, manual: true, kind,
        onDone: (billing) => window.location.assign(`/billings/${encodeURIComponent(billing.id)}`) });
    } catch (error) {
      toast(error.message, { type: "error" });
    }
  }

  // --- Globaler Einstieg: Auftrag wählen, dann im Abrechnungsreiter abrechnen ----------------------------
  async function chooseOrder() {
    const content = document.createElement("div");
    content.className = "services-order-choice";
    content.innerHTML = `<input type="search" class="input" data-order-search placeholder="Auftragsnummer, Bezeichnung, Kunde oder Objekt" aria-label="Auftrag suchen">
      <ul class="choice-list" data-order-results aria-live="polite"><li class="muted">Aufträge werden geladen …</li></ul>`;
    let selected = null;
    let timer = null;
    const results = content.querySelector("[data-order-results]");
    const search = async (query) => {
      try {
        const page = await api(`/api/billings/orders?q=${encodeURIComponent(query)}`);
        results.innerHTML = page.length ? page.map((order) => `<li><button type="button" class="choice-item" data-order-choice="${esc(order.id)}">
            <span><strong>${esc(order.number)}</strong> ${esc(order.title)}</span><small class="muted">${esc([order.typeLabel, order.customerName, order.objectName].filter(Boolean).join(" · "))}</small></button></li>`).join("")
          : '<li class="muted">Kein passender Auftrag gefunden.</li>';
      } catch (error) {
        results.innerHTML = `<li class="field-error">${esc(error.message)}</li>`;
      }
    };
    content.addEventListener("input", (event) => {
      if (!event.target.matches("[data-order-search]")) return;
      clearTimeout(timer);
      timer = setTimeout(() => search(event.target.value.trim()), 200);
    });
    content.addEventListener("click", (event) => {
      const choice = event.target.closest("[data-order-choice]");
      if (!choice) return;
      selected = choice.dataset.orderChoice;
      modal().close?.(true);
    });
    search("");
    const result = await modal().open({ title: "Auftrag wählen", content, size: "md", initialFocus: "[data-order-search]", actions: [{ label: "Abbrechen", value: null }] });
    if (result && selected) window.location.assign(`/orders/${encodeURIComponent(selected)}#billing`);
    return null;
  }

  if (typeof document !== "undefined" && typeof document.addEventListener === "function") {
    document.addEventListener("click", (event) => {
      const trigger = event.target.closest?.("[data-services-open]");
      if (!trigger || trigger.disabled) return;
      event.preventDefault();
      open(context(trigger));
    });
  }

  globalThis.CalightServices = Object.freeze({ open, mount, load, chooseOrder, manualDraft, openProgressNotice });
})();
