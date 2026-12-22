// Leistungen abrechnen (Phase 5.5.2, vervollständigt in 5.5.2.1): eine gemeinsame Leistungsauswahl für
// Aufmaße, Leistungsverzeichnis und Rapporte. Einstiege: Auftrag, Aufmaßseite, Aufmaßliste, globaler
// Abrechnungsbereich und Abrechnungseditor. Verfügbarkeiten, Preisgrundlagen und Rundung stammen vom Server
// (PositionBillingService); die Vorschau rechnet exakt nach derselben Regel (D10). Entwürfe entstehen erst
// beim Bestätigen, nie leer; die verbindliche Reservierung erfolgt erst beim Vorbereiten.
(() => {
  "use strict";

  const { esc, api, format, toast } = Calight;
  const modal = () => globalThis.CalightModal;

  // --- Exakte Dezimalrechnung (Mengen 1/1000, Preise 1/10000, Beträge in Cent) ----------------------
  const scaled = (value, digits) => {
    const text = String(value ?? "0").trim().replace(/\s/g, "").replace(/\.(?=\d{3}(\D|$))/g, "").replace(",", ".");
    if (!/^-?\d*(\.\d+)?$/.test(text) || text === "" || text === "-") return 0n;
    const negative = text.startsWith("-");
    const [whole, fraction = ""] = text.replace("-", "").split(".");
    const result = BigInt((whole || "0") + fraction.padEnd(digits, "0").slice(0, digits));
    return negative ? -result : result;
  };
  const qty = (value) => scaled(value, 3);
  const qtyText = (units) => {
    const abs = units < 0n ? -units : units;
    return `${units < 0n ? "-" : ""}${abs / 1000n}.${String(abs % 1000n).padStart(3, "0")}`;
  };
  const cents = (value) => scaled(value, 2);
  const lineCents = (units, price) => {
    const product = units * scaled(price, 4);
    const sign = product < 0n ? -1n : 1n;
    return sign * ((product * sign + 50000n) / 100000n);
  };
  const euro = (value) => format.money(Number(value) / 100);
  const amount = (units, unit = "") => format.quantity(qtyText(units), unit);
  const min = (a, b) => (a < b ? a : b);
  const sum = (list, pick) => list.reduce((total, entry) => total + pick(entry), 0n);

  const SCOPES = [
    ["all", "Alle verfügbaren"],
    ["measurements", "Bestimmte Aufmaße"],
    ["until", "Bis Aufmaß"],
    ["date", "Bis Stichtag"],
    ["contract", "Nach Vertrag"],
  ];
  const FILTERS = [["all", "Alle Leistungen"], ["available", "Nur verfügbare"], ["selected", "Nur ausgewählte"], ["clarification", "Klärungsbedarf"]];
  const KINDS = [["invoice", "Rechnung"], ["partial", "Teilrechnung"]];

  /** Kontext eines Auslösers: Auftrag, ggf. Entwurf, Vorauswahl. */
  function context(trigger) {
    const host = trigger.closest("[data-order-id]") || document.querySelector("[data-order-id]");
    return {
      orderId: trigger.dataset.servicesOrder ?? host?.dataset.orderId ?? "",
      billingId: trigger.dataset.servicesBilling || "",
      version: trigger.dataset.servicesVersion || "",
      measurement: trigger.dataset.servicesMeasurement || "",
      position: trigger.dataset.servicesPosition || "",
      mode: trigger.dataset.servicesMode || "",
    };
  }

  // =====================================================================================================
  async function open(options) {
    if (!options.orderId) return chooseOrder();
    let data;
    try {
      const query = options.billingId ? `?billingId=${encodeURIComponent(options.billingId)}` : "";
      data = await api(`/api/billings/order/${encodeURIComponent(options.orderId)}/services${query}`);
    } catch (error) {
      toast(error.message, { type: "error" });
      return null;
    }
    const isOffer = data.order.type === "offer";
    const pots = new Map(data.pots.map((pot) => [pot.id, pot]));
    const positions = new Map(data.positions.map((position) => [position.key, position]));
    const measurements = new Map(data.measurements.map((measurement) => [measurement.id, measurement]));
    const reports = (data.workReports?.reports ?? []).filter((report) => !report.superseded);
    const drafts = data.drafts ?? [];

    // Abrechenbare Aufmaßanteile (Segmente) und nach Vertrag abrechenbare Preisgrundlagen (D6).
    const billable = data.segments.filter((segment) => segment.pot && segment.reason === null);
    const info = data.segments.filter((segment) => !segment.pot || segment.reason !== null);
    const baseFree = new Map(billable.map((segment) => [segment.id, qty(segment.available) - qty(segment.inDraft)]));
    const contractPots = data.pots.filter((pot) => pot.byContract);
    const baseContract = new Map(contractPots.map((pot) => [pot.id, qty(pot.available) - qty(pot.inDraft)]));
    const potOf = (segment) => pots.get(segment.pot);
    const positionOf = (segment) => positions.get(potOf(segment)?.key ?? segment.key) ?? positions.get(segment.key);

    const state = {
      scope: options.measurement ? "measurements" : "all",
      view: !isOffer ? "reports" : options.mode === "lv" || options.position ? "lv" : options.mode === "reports" ? "reports" : "measurements",
      picked: new Set(options.measurement ? [options.measurement] : []),
      until: data.measurements.at(-1)?.id || "",
      date: new Date().toISOString().slice(0, 10),
      selection: new Map(),
      contract: new Map(),
      reports: new Set(),
      confirmContract: false,
      target: options.billingId || "",
      kind: data.draftKind || "",
      kindTouched: !!data.draftKind,
      search: "",
      filter: "all",
      position: options.position,
      open: new Set(options.measurement ? [options.measurement] : []),
      closedTitles: new Set(),
      details: new Set(),
      busy: false,
    };

    // Bereits im Zielentwurf enthaltene Mengen werden nicht erneut angeboten (9.3).
    const targetDraft = () => drafts.find((draft) => draft.id === state.target && !options.billingId);
    const free = (segment) => {
      const base = baseFree.get(segment.id) ?? 0n;
      const inTarget = qty(targetDraft()?.segments?.[segment.id] ?? "0");
      return base - inTarget > 0n ? base - inTarget : 0n;
    };
    const contractFree = (potId) => ((baseContract.get(potId) ?? 0n) > 0n ? baseContract.get(potId) : 0n);
    const reportFree = (report) => !!report.selectable && !Object.keys(targetDraft()?.reportItems ?? {}).some((item) => (report.items ?? []).some((entry) => entry.id === item));
    const clip = () => {
      for (const [id, units] of state.selection) {
        const segment = billable.find((entry) => entry.id === id);
        const limit = segment ? free(segment) : 0n;
        if (limit <= 0n) state.selection.delete(id);
        else if (units > limit) state.selection.set(id, limit);
      }
      for (const id of state.reports) if (!reportFree(reports.find((report) => report.id === id) ?? {})) state.reports.delete(id);
    };

    const inScope = (segment) => {
      const measurement = measurements.get(segment.rootId);
      if (state.position && segment.key !== state.position && potOf(segment)?.key !== state.position) return false;
      switch (state.scope) {
        case "measurements": return state.picked.has(segment.rootId);
        case "until": return !!measurement && measurement.sequence <= (measurements.get(state.until)?.sequence ?? 0);
        case "date": return !!measurement && String(measurement.serviceTo || measurement.date || "").slice(0, 10) <= state.date;
        case "contract": return false;
        default: return true;
      }
    };
    /** Umfang anwenden: ersetzt die Aufmaßauswahl; „Nach Vertrag“ wählt ausschließlich unaufgemessene Positionen (D6). */
    const applyScope = () => {
      state.selection = new Map(billable.filter(inScope).map((segment) => [segment.id, free(segment)]).filter(([, units]) => units > 0n));
      state.contract = new Map(state.scope === "contract"
        ? contractPots.filter((pot) => !state.position || pot.key === state.position).map((pot) => [pot.id, contractFree(pot.id)]).filter(([, units]) => units > 0n) : []);
      if (state.scope === "all" && !isOffer && !options.measurement) state.reports = new Set(reports.filter(reportFree).map((report) => report.id));
      if (!state.kindTouched) state.kind = suggestKind();
    };

    // --- Belegart vorbelegen (8) -------------------------------------------------------------------
    const noInvoices = () => cents(data.summary?.invoicedNetTotal ?? "0") === 0n && cents(data.summary?.preparedNetTotal ?? "0") === 0n;
    function suggestKind() {
      if (data.draftKind) return data.draftKind;
      if (!noInvoices()) return "partial";
      if (!isOffer) return state.reports.size > 0 && reports.filter(reportFree).every((report) => state.reports.has(report.id)) ? "invoice" : "partial";
      const complete = data.positions.every((position) => qty(position.remainingQuantity) <= 0n && qty(position.unclarifiedQuantity) <= 0n);
      const everything = billable.every((segment) => (state.selection.get(segment.id) ?? 0n) >= free(segment));
      return complete && everything && state.selection.size > 0 ? "invoice" : "partial";
    }

    // --- Zusammenfassung (6.5) --------------------------------------------------------------------
    function summary() {
      const perPot = new Map();
      const add = (potId, units) => perPot.set(potId, (perPot.get(potId) ?? 0n) + units);
      const overrunUnits = new Map();
      for (const [id, units] of state.selection) {
        const segment = billable.find((entry) => entry.id === id);
        if (!segment || units <= 0n) continue;
        add(segment.pot, units);
        const over = units - min(units, qty(segment.withinAvailable));
        if (over > 0n && !potOf(segment)?.decisionId) overrunUnits.set(segment.pot, (overrunUnits.get(segment.pot) ?? 0n) + over);
      }
      for (const [potId, units] of state.contract) if (units > 0n) add(potId, units);
      const groups = { contract: 0n, overrun: 0n, deviating: 0n, addendum: 0n, reports: 0n, discount: 0n };
      const bySource = new Map();
      let lines = 0;
      let total = 0n;
      for (const [potId, units] of perPot) {
        const pot = pots.get(potId);
        if (!pot || units <= 0n) continue;
        lines += 1;
        const before = qty(pot.consumedQuantity);
        const value = lineCents(before + units, pot.unitPrice) - lineCents(before, pot.unitPrice);
        total += value;
        const position = positions.get(pot.key);
        if (pot.decisionId) groups.deviating += value;
        else if (position && !String(position.sourceKey).startsWith("order:")) groups.addendum += value;
        else {
          const over = min(lineCents(overrunUnits.get(potId) ?? 0n, pot.unitPrice), value);
          groups.overrun += over;
          groups.contract += value - over;
        }
        if (pot.discountable) bySource.set(pot.sourceKey, (bySource.get(pot.sourceKey) ?? 0n) + value);
      }
      for (const [sourceKey, value] of bySource) {
        const source = data.sources.find((entry) => entry.key === sourceKey);
        const subtotal = Number(source?.subtotal || 0);
        if (!source || !subtotal || !Number(source.signed)) continue;
        const factor = Number(source.signed) / subtotal;
        const effective = cents(source.effective) + value;
        groups.discount += BigInt(Math.round(Number(effective) * factor)) - cents(source.discount);
      }
      for (const id of state.reports) {
        const report = reports.find((entry) => entry.id === id);
        if (report) {
          groups.reports += cents(report.availableAmount);
          lines += (report.items ?? []).filter((item) => qty(item.availableQuantity) > 0n).length;
        }
      }
      total += groups.reports + groups.discount;
      const roots = new Set([...state.selection.keys()].map((id) => id.split("|")[0]));
      const unclarified = sum(data.positions, (position) => cents(position.unclarifiedValue));
      return { groups, total, lines, measurements: roots.size, reports: state.reports.size, unclarified };
    }

    // --- Überschneidung mit bestehenden Entwürfen (9.1) -------------------------------------------
    function overlaps() {
      if (options.billingId) return [];
      const selected = [...state.selection].filter(([, units]) => units > 0n);
      const items = reports.filter((report) => state.reports.has(report.id)).flatMap((report) => (report.items ?? []).map((item) => item.id));
      if (!selected.length && !items.length) return [];
      return drafts.map((draft) => {
        const segmentHits = selected.filter(([id]) => qty(draft.segments?.[id] ?? "0") > 0n);
        const itemHits = items.filter((id) => id in (draft.reportItems ?? {}));
        if (!segmentHits.length && !itemHits.length) return null;
        const full = segmentHits.length === selected.length && itemHits.length === items.length
          && selected.every(([id, units]) => qty(draft.segments[id]) >= units);
        return { draft, full };
      }).filter(Boolean);
    }

    // --- Darstellung ---------------------------------------------------------------------------------
    const root = document.createElement("div");
    root.className = "services-dialog";
    const check = (attrs, checked, mixed, disabled, label) => `<input type="checkbox" ${attrs}${checked ? " checked" : ""}${mixed ? " data-mixed" : ""}${disabled ? " disabled" : ""} aria-label="${esc(label)}">`;
    const toggle = (attr, id, openState, label) => `<button type="button" class="tree-toggle" ${attr}="${esc(id)}" aria-expanded="${openState}" aria-label="${esc(label)}"></button>`;
    const matches = (position) => !state.search || Calight.matches(Calight.normalize(state.search), position?.number, position?.shortText);
    const passes = (selectedUnits, freeUnits, clarification) => state.filter === "all" || (state.filter === "available" && freeUnits > 0n)
      || (state.filter === "selected" && selectedUnits > 0n) || (state.filter === "clarification" && clarification);
    const badge = (segment) => {
      const pot = potOf(segment);
      if (pot?.decisionId) return `<span class="status-badge status-billing-flag">${esc(pot.label)}</span>`;
      if (pot && pot.key !== segment.key) return '<span class="status-badge status-billing-muted">Nachtrag</span>';
      return qty(segment.withinQuantity) < qty(segment.quantity) ? `<span class="status-badge status-billing-muted" title="Davon zum Vertragspreis anerkannte Mehrmenge">inkl. Mehrmenge ${esc(amount(qty(segment.quantity) - qty(segment.withinQuantity)))}</span>` : "";
    };

    const segmentRow = (segment) => {
      const position = positionOf(segment);
      const units = state.selection.get(segment.id) ?? 0n;
      const limit = free(segment);
      const reserved = qty(segment.reserved) + qty(segment.billed);
      return `<tr class="tree-leaf">
        <td>${check(`data-services-segment="${esc(segment.id)}"`, units > 0n, false, limit <= 0n, `Position ${position?.number ?? ""} auswählen`)}</td>
        <td class="m-num">${esc(position?.number ?? "")}</td>
        <td class="services-text">${esc(position?.shortText ?? "")} ${badge(segment)}${reserved > 0n ? `<small class="muted">bereits abgerechnet bzw. reserviert ${esc(amount(reserved, position?.unit))}</small>` : ""}</td>
        <td class="m-num">${esc(amount(limit))}</td>
        <td class="m-num"><input class="input services-quantity" inputmode="decimal" data-services-segment-qty="${esc(segment.id)}" value="${units > 0n ? esc(format.quantity(qtyText(units))) : ""}" placeholder="0"${limit <= 0n ? " disabled" : ""} aria-label="Menge ${esc(position?.number ?? "")}"></td>
        <td>${esc(position?.unit ?? "")}</td>
        <td class="m-num">${esc(format.money(segment.unitPrice))}</td>
        <td class="m-num">${units > 0n ? esc(euro(lineCents(units, segment.unitPrice))) : ""}</td>
      </tr>`;
    };
    const infoRow = (segment) => {
      const position = positions.get(segment.key);
      return `<tr class="tree-leaf is-muted"><td></td><td class="m-num">${esc(position?.number ?? "")}</td><td class="services-text">${esc(position?.shortText ?? "")} <span class="status-badge status-billing-flag">${esc(segment.reasonLabel || "Nicht abrechenbar")}</span></td>
        <td></td><td class="m-num">${esc(amount(qty(segment.quantity)))}</td><td>${esc(position?.unit ?? "")}</td><td class="m-num">${esc(format.money(segment.unitPrice))}</td><td></td></tr>`;
    };

    function measurementTable() {
      const rows = [];
      for (const measurement of data.measurements) {
        const own = billable.filter((segment) => segment.rootId === measurement.id && matches(positionOf(segment)));
        const notes = info.filter((segment) => segment.rootId === measurement.id && matches(positions.get(segment.key)));
        const selectedUnits = sum(own, (segment) => state.selection.get(segment.id) ?? 0n);
        const freeUnits = sum(own, free);
        if (!passes(selectedUnits, freeUnits, notes.length > 0) || (!own.length && !notes.length && state.search)) continue;
        const selectable = own.filter((segment) => free(segment) > 0n);
        const all = selectable.length > 0 && selectable.every((segment) => (state.selection.get(segment.id) ?? 0n) >= free(segment));
        const some = selectedUnits > 0n;
        const chosen = sum(own, (segment) => lineCents(state.selection.get(segment.id) ?? 0n, segment.unitPrice));
        const isOpen = state.open.has(measurement.id) || !!state.search;
        rows.push(`<tr class="tree-group">
          <td>${check(`data-services-root="${esc(measurement.id)}"`, all, some && !all, selectable.length === 0, `Aufmaß ${measurement.number} auswählen`)}</td>
          <td colspan="2">${toggle("data-services-open-root", measurement.id, isOpen, `Aufmaß ${measurement.number} aufklappen`)}<a href="/measurements/${encodeURIComponent(measurement.id)}" target="_blank" rel="noopener"><strong>${esc(measurement.number)}</strong></a> ${esc(measurement.title || "")}
            <small class="muted">${esc(format.date(measurement.serviceTo || measurement.date))}</small> <span class="status-badge status-measurement-billing-${esc(measurement.billingState)}">${esc(measurement.billingStateLabel)}</span>${measurement.hints.filter((hint) => hint.key !== "prepared").map((hint) => ` <span class="measurement-billing-hint">${esc(hint.label)}</span>`).join("")}</td>
          <td class="m-num" title="Aufgemessen">${esc(format.money(measurement.netTotal))}</td>
          <td class="m-num" title="Bereits abgerechnet">${esc(format.money(measurement.billedValue))}</td>
          <td class="m-num" title="Reserviert">${esc(format.money(measurement.reservedValue))}</td>
          <td class="m-num" title="Verfügbar">${esc(format.money(measurement.availableValue))}</td>
          <td class="m-num">${some ? `<strong>${esc(euro(chosen))}</strong>` : "–"}</td>
        </tr>`);
        if (isOpen) {
          if (own.length || notes.length) rows.push('<tr class="tree-subhead"><td></td><td class="m-num">Pos.</td><td>Leistung</td><td class="m-num">Verfügbar</td><td class="m-num">Menge</td><td>Einh.</td><td class="m-num">EP</td><td class="m-num">Netto</td></tr>');
          rows.push(...own.map(segmentRow), ...notes.map(infoRow));
        }
      }
      return `<table class="table services-table services-tree"><colgroup><col class="col-check"><col class="col-pos"><col><col class="col-money"><col class="col-money"><col class="col-money"><col class="col-money"><col class="col-money"></colgroup>
        <thead><tr><th></th><th colspan="2">Aufmaß</th><th class="m-num">Aufgemessen</th><th class="m-num">Abgerechnet</th><th class="m-num">Reserviert</th><th class="m-num">Verfügbar</th><th class="m-num">Ausgewählt</th></tr></thead>
        <tbody>${rows.join("") || `<tr><td colspan="8" class="muted">${data.measurements.length ? "Keine Aufmaße entsprechen der Suche bzw. dem Filter." : "Noch keine abgeschlossenen Aufmaße."}</td></tr>`}</tbody></table>`;
    }

    /** Zeile je Position und Preisgrundlage; Normalpositionen ohne wiederholte „Vertragspreis“-Angabe. */
    function lvEntries(position) {
      const entries = [];
      for (const potId of position.pots) {
        const pot = pots.get(potId);
        if (!pot) continue;
        const segments = billable.filter((segment) => segment.pot === potId);
        const contractUnits = state.scope === "contract" ? contractFree(potId) : 0n;
        if (state.scope === "contract" && contractUnits <= 0n) continue;
        if (state.scope !== "contract" && !segments.length) continue;
        entries.push({ pot, segments: state.scope === "contract" ? [] : segments, contractUnits });
      }
      return entries;
    }
    const entryUnits = (entry) => sum(entry.segments, (segment) => state.selection.get(segment.id) ?? 0n) + (state.contract.get(entry.pot.id) ?? 0n);
    const entryFree = (entry) => sum(entry.segments, free) + entry.contractUnits;
    function lvTable() {
      const rows = [];
      const groups = new Map();
      for (const position of data.positions) {
        if (state.position && position.key !== state.position) continue;
        if (!matches(position)) continue;
        const entries = lvEntries(position);
        const clarification = qty(position.unclarifiedQuantity) > 0n && state.scope !== "contract";
        if (!entries.length && !clarification) continue;
        if (!passes(sum(entries, entryUnits), sum(entries, entryFree), clarification)) continue;
        const source = position.sourceLabel || "Auftragsgrundlage";
        if (!groups.has(source)) groups.set(source, []);
        groups.get(source).push({ position, entries, clarification });
      }
      if (state.scope === "contract" && !groups.size) {
        return `<div class="notice notice-info services-empty">${contractPots.length === 0 ? "Alle Vertragspositionen wurden bereits aufgemessen. Die Abrechnung erfolgt über die vorhandenen Aufmaße." : "Keine weiteren Vertragspositionen ohne Aufmaß verfügbar."}</div>`;
      }
      for (const [source, list] of groups) {
        rows.push(`<tr class="tree-source"><td colspan="8">${esc(source)}</td></tr>`);
        let lastPath = [];
        for (const { position, entries, clarification } of list) {
          const path = position.titles ?? [];
          const closedAbove = (depth) => path.slice(0, depth).some((_, index) => state.closedTitles.has(`${source}|${path.slice(0, index + 1).join("|")}`));
          path.forEach((title, depth) => {
            if (lastPath.slice(0, depth + 1).join("|") === path.slice(0, depth + 1).join("|")) return;
            const id = `${source}|${path.slice(0, depth + 1).join("|")}`;
            const inside = list.filter((entry) => (entry.position.titles ?? []).slice(0, depth + 1).join("|") === path.slice(0, depth + 1).join("|"));
            const leafs = inside.flatMap((entry) => entry.entries);
            const selectedUnits = sum(leafs, entryUnits);
            const freeTotal = sum(leafs, entryFree);
            const allSelected = freeTotal > 0n && selectedUnits >= freeTotal;
            const value = sum(leafs, (entry) => lineCents(entryUnits(entry), entry.pot.unitPrice));
            if (!closedAbove(depth) || state.search) rows.push(`<tr class="tree-group depth-${depth}"><td>${check(`data-services-title="${esc(id)}"`, allSelected, selectedUnits > 0n && !allSelected, freeTotal <= 0n, `Titel ${title} auswählen`)}</td>
              <td colspan="6">${toggle("data-services-open-title", id, !state.closedTitles.has(id), `Titel ${title} aufklappen`)}<strong>${esc(title)}</strong></td>
              <td class="m-num">${value > 0n ? `<strong>${esc(euro(value))}</strong>` : ""}</td></tr>`);
          });
          lastPath = path;
          if (closedAbove(path.length) && !state.search) continue;
          for (const entry of entries) {
            const { pot } = entry;
            const selectedUnits = entryUnits(entry);
            const freeUnits = entryFree(entry);
            rows.push(`<tr class="tree-leaf">
              <td>${check(`data-services-pot-check="${esc(pot.id)}"`, freeUnits > 0n && selectedUnits >= freeUnits, selectedUnits > 0n && selectedUnits < freeUnits, freeUnits <= 0n, `Position ${position.number} auswählen`)}</td>
              <td class="m-num">${toggle("data-services-detail", pot.id, state.details.has(pot.id), "Details anzeigen")}${esc(position.number)}</td>
              <td class="services-text">${esc(position.shortText)}${pot.decisionId ? ` <span class="status-badge status-billing-flag">${esc(pot.label)}</span>` : ""}${state.scope === "contract" ? ' <span class="status-badge status-billing-muted">nach Vertrag</span>' : ""}</td>
              <td class="m-num">${esc(amount(freeUnits))}</td>
              <td class="m-num"><input class="input services-quantity" inputmode="decimal" data-services-pot="${esc(pot.id)}" value="${selectedUnits > 0n ? esc(format.quantity(qtyText(selectedUnits))) : ""}" placeholder="0"${freeUnits <= 0n ? " disabled" : ""} aria-label="Menge ${esc(position.number)}"></td>
              <td>${esc(position.unit)}</td>
              <td class="m-num">${esc(format.money(pot.unitPrice))}</td>
              <td class="m-num">${selectedUnits > 0n ? esc(euro(lineCents(qty(pot.consumedQuantity) + selectedUnits, pot.unitPrice) - lineCents(qty(pot.consumedQuantity), pot.unitPrice))) : ""}</td>
            </tr>`);
            if (state.details.has(pot.id)) rows.push(detailRow(position, pot, billable.filter((segment) => segment.pot === pot.id)));
          }
          if (clarification) {
            rows.push(`<tr class="tree-leaf is-muted"><td></td><td class="m-num">${esc(position.number)}</td><td class="services-text" colspan="6"><span class="status-badge status-billing-flag">Klärung erforderlich</span> ${esc(amount(qty(position.unclarifiedQuantity), position.unit))} Mehrmenge (${esc(format.money(position.unclarifiedValue))}) – erst nach der Mengenentscheidung abrechenbar.</td></tr>`);
          }
        }
      }
      return `<table class="table services-table services-tree"><colgroup><col class="col-check"><col class="col-pos"><col><col class="col-qty"><col class="col-qty"><col class="col-unit"><col class="col-money"><col class="col-money"></colgroup>
        <thead><tr><th></th><th class="m-num">Pos.</th><th>Leistung</th><th class="m-num">Verfügbar</th><th class="m-num">Abrechnen</th><th>Einh.</th><th class="m-num">EP</th><th class="m-num">Netto</th></tr></thead>
        <tbody>${rows.join("") || '<tr><td colspan="8" class="muted">Keine Leistungen entsprechen der Suche bzw. dem Filter.</td></tr>'}</tbody></table>`;
    }
    function detailRow(position, pot, segments) {
      const parts = segments.map((segment) => {
        const measurement = measurements.get(segment.rootId);
        const within = qty(segment.withinQuantity);
        const over = qty(segment.quantity) - within;
        return `<li><strong>${esc(measurement?.number ?? "")}</strong>${within > 0n ? ` · Vertragsmenge ${esc(amount(within, position.unit))}` : ""}${over > 0n ? ` · ${pot.decisionId ? "Mehrmenge" : "Mehrmenge anerkannt"} ${esc(amount(over, position.unit))}` : ""} · verfügbar ${esc(amount(free(segment), position.unit))}</li>`;
      }).join("");
      return `<tr class="tree-detail"><td></td><td colspan="7"><dl class="services-facts">
        <div><dt>Vereinbart</dt><dd>${esc(format.quantity(position.agreedQuantity, position.unit))}</dd></div>
        <div><dt>Aufgemessen</dt><dd>${esc(format.quantity(position.measuredQuantity, position.unit))}</dd></div>
        <div><dt>Abgerechnet</dt><dd>${esc(format.quantity(pot.billed, position.unit))}</dd></div>
        <div><dt>Reserviert</dt><dd>${esc(format.quantity(pot.reserved, position.unit))}</dd></div>
        <div><dt>Preisgrundlage</dt><dd>${esc(pot.label)}</dd></div>
      </dl>${parts ? `<ul class="services-contributions">${parts}</ul>` : ""}</td></tr>`;
    }

    function reportTable() {
      const rows = reports.filter((report) => !state.search || Calight.matches(Calight.normalize(state.search), report.number, report.title)).map((report) => {
        const selectable = reportFree(report);
        const selected = state.reports.has(report.id);
        if (!passes(selected ? 1n : 0n, selectable ? 1n : 0n, false)) return "";
        return `<tr class="tree-group"><td>${check(`data-services-report="${esc(report.id)}"`, selected, false, !selectable, `Rapport ${report.number} auswählen`)}</td>
          <td colspan="2"><a href="/work-reports/${encodeURIComponent(report.id)}" target="_blank" rel="noopener"><strong>${esc(report.number)}</strong></a> ${esc(report.title)} <small class="muted">${esc(format.date(report.workDate))}</small>
            <span class="status-badge status-billing-muted">${esc(report.billingStatusLabel)}</span>${report.status !== "processed" ? ' <span class="measurement-billing-hint">Leistungsbewertung noch nicht abgeschlossen</span>' : ""}</td>
          <td class="m-num">${esc(format.money(report.evaluatedAmount))}</td><td class="m-num">${esc(format.money(report.billedAmount))}</td><td class="m-num">${esc(format.money(report.reservedAmount))}</td>
          <td class="m-num">${esc(format.money(report.availableAmount))}</td><td class="m-num">${selected ? `<strong>${esc(format.money(report.availableAmount))}</strong>` : "–"}</td></tr>`;
      }).join("");
      return `<table class="table services-table services-tree"><colgroup><col class="col-check"><col class="col-pos"><col><col class="col-money"><col class="col-money"><col class="col-money"><col class="col-money"><col class="col-money"></colgroup>
        <thead><tr><th></th><th colspan="2">Rapport</th><th class="m-num">Bewertet</th><th class="m-num">Abgerechnet</th><th class="m-num">Reserviert</th><th class="m-num">Verfügbar</th><th class="m-num">Ausgewählt</th></tr></thead>
        <tbody>${rows || '<tr><td colspan="8" class="muted">Keine abrechenbaren Rapporte.</td></tr>'}</tbody></table>`;
    }

    function summaryHtml(result) {
      const parts = [
        ["Vertragsleistungen", result.groups.contract], ["Anerkannte Mehrmengen", result.groups.overrun], ["Mehrmengen zu abweichenden Preisen", result.groups.deviating],
        ["Nachträge", result.groups.addendum], ["Rapportleistungen", result.groups.reports],
        [result.groups.discount < 0n ? "Nachlass laut Angebot" : "Aufschlag laut Angebot", result.groups.discount],
      ].filter(([, value]) => value !== 0n);
      const counts = [result.measurements ? format.count(result.measurements, "Aufmaß", "Aufmaße") : "", result.reports ? format.count(result.reports, "Rapport", "Rapporte") : "",
        format.count(result.lines, "Abrechnungsposition", "Abrechnungspositionen")].filter(Boolean).join(" · ");
      return `<div class="services-summary-counts">${esc(counts)}</div>
        <dl class="services-summary-values">${parts.length > 1 ? parts.map(([label, value]) => `<div><dt>${esc(label)}</dt><dd>${esc(euro(value))}</dd></div>`).join("") : ""}
          <div class="is-total"><dt>Gesamt netto</dt><dd>${esc(euro(result.total))}</dd></div></dl>
        ${result.unclarified > 0n && isOffer ? `<p class="services-summary-note">${esc(euro(result.unclarified))} Mehrmengen sind noch ungeklärt.${data.permissions.decide ? ` <a href="${Calight.paths.order(data.order.id)}#lv">Mengen klären</a>` : ""}</p>` : ""}`;
    }

    function render() {
      clip();
      const focus = root.contains(document.activeElement) ? document.activeElement : null;
      const focusKey = focus ? [...focus.attributes].filter((attr) => attr.name.startsWith("data-services")).map((attr) => `[${attr.name}="${CSS.escape(attr.value)}"]`).join("") : "";
      const caret = focus?.selectionStart;
      const scrollTop = root.querySelector(".services-body")?.scrollTop ?? 0;
      const result = summary();
      const hits = overlaps();
      const views = [isOffer && ["measurements", "Aufmaße"], isOffer && ["lv", "Leistungsverzeichnis"], reports.length && ["reports", `Rapporte (${reports.length})`]].filter(Boolean);
      const scopeExtra = state.scope === "until"
        ? `<select class="input" data-services-until aria-label="Bis einschließlich Aufmaß">${data.measurements.map((measurement) => `<option value="${esc(measurement.id)}"${measurement.id === state.until ? " selected" : ""}>${esc(measurement.number)} · ${esc(format.date(measurement.serviceTo || measurement.date))}</option>`).join("")}</select>`
        : state.scope === "date" ? `<input class="input" type="date" data-services-date value="${esc(state.date)}" aria-label="Leistungen bis">` : "";
      const notices = [
        data.legacyInvoices?.length ? `<div class="notice notice-warning">${esc(format.count(data.legacyInvoices.length, "erfasste Rechnung", "erfasste Rechnungen"))} ohne Leistungszuordnung: ${esc(data.legacyInvoices.map((invoice) => `${invoice.number || invoice.kindLabel} ${format.money(invoice.amount)}`).join(", "))}. Bitte prüfen, ob die Leistungen darin bereits enthalten sind.</div>` : "",
        state.contract.size ? `<label class="checkbox-field services-confirm"><input type="checkbox" data-services-confirm${state.confirmContract ? " checked" : ""}> Ich bestätige, dass die ausgewählten Vertragsleistungen ohne Aufmaß in der angegebenen Menge erbracht wurden.</label>` : "",
        ...hits.map(({ draft, full }) => `<div class="notice ${full ? "notice-warning" : "notice-info"} services-overlap">
          <span>${full ? "Diese Leistungen sind bereits vollständig" : "Ein Teil dieser Leistungen ist bereits"} im Entwurf <strong>${esc(draft.title || "Entwurf")}</strong> enthalten (${esc(draft.kindLabel)}, ${esc(format.count(draft.lineCount, "Position", "Positionen"))}, ${esc(format.money(draft.netTotal))}, geändert ${esc(format.dateTime(draft.updatedAt))}).</span>
          <span class="services-overlap-actions"><a class="button button-light button-small" href="/billings/${encodeURIComponent(draft.id)}">Entwurf öffnen</a>${!full ? `<button type="button" class="button button-light button-small" data-services-into="${esc(draft.id)}">In diesen Entwurf übernehmen</button>` : ""}</span></div>`),
        data.permissions.create ? "" : `<div class="notice notice-warning">${esc(data.order.closed ? "Die Abrechnung des Auftrags ist kaufmännisch abgeschlossen." : data.reviewPending ? "Der Abrechnungsstand ist noch ungeprüft. Bitte zuerst im Auftrag prüfen." : "Keine Berechtigung zum Anlegen von Abrechnungen.")}</div>`,
      ].join("");
      const target = !options.billingId && drafts.length
        ? `<label class="services-field"><span>Übernehmen in</span><select class="input" data-services-target><option value="">Neuer Entwurf</option>${drafts.map((draft) => `<option value="${esc(draft.id)}"${draft.id === state.target ? " selected" : ""}>${esc(draft.title || "Entwurf")} · ${esc(draft.kindLabel)} · ${esc(format.money(draft.netTotal))} · ${esc(format.dateTime(draft.updatedAt))}${draft.creatorName ? ` · ${esc(draft.creatorName)}` : ""}</option>`).join("")}</select></label>` : "";
      const kind = !options.billingId && !state.target
        ? `<label class="services-field"><span>Belegart</span><select class="input" data-services-kind>${KINDS.map(([key, label]) => `<option value="${key}"${key === state.kind ? " selected" : ""}>${label}</option>`).join("")}</select></label>` : "";
      root.innerHTML = `
        <div class="services-controls">
          ${isOffer && state.view !== "reports" ? `<div class="services-control"><span class="services-control-label">Umfang</span><div class="segmented services-scope" role="group" aria-label="Leistungsumfang">${SCOPES.map(([key, label]) => `<button type="button" aria-pressed="${state.scope === key}" data-services-scope="${key}">${esc(label)}</button>`).join("")}</div>${scopeExtra}</div>` : ""}
          ${views.length > 1 ? `<div class="services-control services-views"><span class="services-control-label">Ansicht</span><div class="services-tabs" role="tablist" aria-label="Ansicht">${views.map(([key, label]) => `<button type="button" role="tab" aria-selected="${state.view === key}" data-services-view="${key}">${esc(label)}</button>`).join("")}</div></div>` : ""}
        </div>
        <div class="services-tools">
          <input type="search" class="input" data-services-search value="${esc(state.search)}" placeholder="Position oder Leistung suchen" aria-label="Leistungen durchsuchen">
          <select class="input" data-services-filter aria-label="Anzeige filtern">${FILTERS.map(([key, label]) => `<option value="${key}"${key === state.filter ? " selected" : ""}>${label}</option>`).join("")}</select>
          <span class="services-tools-actions">
            <button type="button" class="button button-light button-small" data-services-select-all data-icon="check">Alle verfügbaren</button>
            <button type="button" class="button button-light button-small" data-services-clear data-icon="x">Auswahl aufheben</button>
            ${state.view !== "reports" ? '<button type="button" class="icon-button" data-services-expand data-icon="chevrons-down" title="Alle aufklappen" aria-label="Alle aufklappen"></button><button type="button" class="icon-button" data-services-collapse data-icon="chevrons-up" title="Alle einklappen" aria-label="Alle einklappen"></button>' : ""}
          </span>
        </div>
        ${state.position ? `<p class="services-filter-hint">Auf Position ${esc(positions.get(state.position)?.number || "")} beschränkt · <button type="button" class="text-link" data-services-unfilter>Alle Positionen</button></p>` : ""}
        <div class="services-body">${state.view === "reports" ? reportTable() : state.view === "lv" || state.scope === "contract" ? lvTable() : measurementTable()}</div>
        <div class="services-footer">
          <div class="services-footer-notes">${notices}${target || kind ? `<div class="services-footer-fields">${target}${kind}</div>` : ""}</div>
          <div class="services-summary" aria-live="polite">${summaryHtml(result)}</div>
        </div>`;
      root.querySelectorAll("[data-mixed]").forEach((input) => { input.indeterminate = true; });
      const body = root.querySelector(".services-body");
      if (body) body.scrollTop = scrollTop;
      if (focusKey) {
        const again = root.querySelector(focusKey);
        if (again) {
          again.focus();
          if (caret !== undefined && caret !== null && again.setSelectionRange) try { again.setSelectionRange(caret, caret); } catch { /* nicht jede Eingabe kennt eine Cursorposition */ }
        }
      }
      const primary = document.querySelector(".global-modal [data-modal-primary]");
      if (primary) {
        primary.textContent = options.billingId || state.target ? "Leistungen übernehmen" : "Entwurf anlegen";
        primary.disabled = state.busy || !data.permissions.create || result.lines === 0 || (state.contract.size > 0 && !state.confirmContract);
      }
    }

    // --- Auswahlhilfen ------------------------------------------------------------------------------
    const setSegment = (segment, units) => {
      const limit = free(segment);
      const value = units > limit ? limit : units;
      if (value > 0n) state.selection.set(segment.id, value);
      else state.selection.delete(segment.id);
    };
    /** Menge je Preisgrundlage: ältere Aufmaßanteile zuerst, Vertragsmenge nur im Modus „Nach Vertrag“. */
    const setPot = (potId, units) => {
      let rest = units < 0n ? 0n : units;
      if (state.scope === "contract") {
        const value = min(rest, contractFree(potId));
        if (value > 0n) state.contract.set(potId, value); else state.contract.delete(potId);
        return rest - value;
      }
      for (const segment of billable.filter((entry) => entry.pot === potId)) {
        const take = min(rest, free(segment));
        setSegment(segment, take);
        rest -= take;
      }
      return rest;
    };
    const titlePots = (titleId) => {
      const [source, ...path] = titleId.split("|");
      return data.positions.filter((position) => (position.sourceLabel || "Auftragsgrundlage") === source
        && (position.titles ?? []).slice(0, path.length).join("|") === path.join("|") && matches(position))
        .flatMap((position) => lvEntries(position).map((entry) => entry.pot.id));
    };
    const potFree = (potId) => (state.scope === "contract" ? contractFree(potId) : sum(billable.filter((segment) => segment.pot === potId), free));

    root.addEventListener("click", (event) => {
      const target = event.target;
      const scope = target.closest("[data-services-scope]");
      const view = target.closest("[data-services-view]");
      if (scope) {
        state.scope = scope.dataset.servicesScope;
        if (state.scope === "contract" && state.view === "measurements") state.view = "lv";
        applyScope();
      } else if (view) {
        state.view = view.dataset.servicesView;
        if (state.view === "measurements" && state.scope === "contract") { state.scope = "all"; applyScope(); }
      } else if (target.closest("[data-services-open-root]")) {
        const id = target.closest("[data-services-open-root]").dataset.servicesOpenRoot;
        state.open.has(id) ? state.open.delete(id) : state.open.add(id);
      } else if (target.closest("[data-services-open-title]")) {
        const id = target.closest("[data-services-open-title]").dataset.servicesOpenTitle;
        state.closedTitles.has(id) ? state.closedTitles.delete(id) : state.closedTitles.add(id);
      } else if (target.closest("[data-services-detail]")) {
        const id = target.closest("[data-services-detail]").dataset.servicesDetail;
        state.details.has(id) ? state.details.delete(id) : state.details.add(id);
      } else if (target.closest("[data-services-expand]")) {
        data.measurements.forEach((measurement) => state.open.add(measurement.id));
        state.closedTitles.clear();
      } else if (target.closest("[data-services-collapse]")) {
        state.open.clear();
        root.querySelectorAll("[data-services-open-title]").forEach((button) => state.closedTitles.add(button.dataset.servicesOpenTitle));
      } else if (target.closest("[data-services-select-all]")) {
        if (state.view === "reports") reports.filter(reportFree).forEach((report) => state.reports.add(report.id));
        else if (state.scope === "contract") contractPots.forEach((pot) => setPot(pot.id, contractFree(pot.id)));
        else billable.forEach((segment) => setSegment(segment, free(segment)));
      } else if (target.closest("[data-services-clear]")) {
        state.selection.clear();
        state.contract.clear();
        state.reports.clear();
      } else if (target.closest("[data-services-unfilter]")) {
        state.position = "";
        applyScope();
      } else if (target.closest("[data-services-into]")) {
        state.target = target.closest("[data-services-into]").dataset.servicesInto;
      } else return;
      if (!state.kindTouched) state.kind = suggestKind();
      render();
    });
    let searchTimer = null;
    root.addEventListener("input", (event) => {
      if (!event.target.matches("[data-services-search]")) return;
      clearTimeout(searchTimer);
      searchTimer = setTimeout(() => { state.search = event.target.value.trim(); render(); }, 150);
    });
    root.addEventListener("change", (event) => {
      const target = event.target;
      if (target.matches("[data-services-root]")) {
        const id = target.dataset.servicesRoot;
        billable.filter((segment) => segment.rootId === id).forEach((segment) => setSegment(segment, target.checked ? free(segment) : 0n));
        target.checked ? state.picked.add(id) : state.picked.delete(id);
      } else if (target.matches("[data-services-segment]")) {
        const segment = billable.find((entry) => entry.id === target.dataset.servicesSegment);
        if (segment) setSegment(segment, target.checked ? free(segment) : 0n);
      } else if (target.matches("[data-services-segment-qty]")) {
        const segment = billable.find((entry) => entry.id === target.dataset.servicesSegmentQty);
        const units = qty(target.value || "0");
        if (segment && units > free(segment)) toast("Die Menge wurde auf die verfügbare Menge begrenzt.", { type: "info" });
        if (segment) setSegment(segment, units);
      } else if (target.matches("[data-services-pot-check]")) {
        const potId = target.dataset.servicesPotCheck;
        setPot(potId, target.checked ? potFree(potId) : 0n);
      } else if (target.matches("[data-services-pot]")) {
        if (setPot(target.dataset.servicesPot, qty(target.value || "0")) > 0n) toast("Die Menge wurde auf die verfügbare Menge begrenzt.", { type: "info" });
      } else if (target.matches("[data-services-title]")) {
        titlePots(target.dataset.servicesTitle).forEach((potId) => setPot(potId, target.checked ? potFree(potId) : 0n));
      } else if (target.matches("[data-services-report]")) {
        target.checked ? state.reports.add(target.dataset.servicesReport) : state.reports.delete(target.dataset.servicesReport);
      } else if (target.matches("[data-services-until]")) {
        state.until = target.value;
        applyScope();
      } else if (target.matches("[data-services-date]")) {
        state.date = target.value;
        applyScope();
      } else if (target.matches("[data-services-filter]")) {
        state.filter = target.value;
      } else if (target.matches("[data-services-target]")) {
        state.target = target.value;
      } else if (target.matches("[data-services-kind]")) {
        state.kind = target.value;
        state.kindTouched = true;
      } else if (target.matches("[data-services-confirm]")) {
        state.confirmContract = target.checked;
      } else return;
      if (!state.kindTouched) state.kind = suggestKind();
      render();
    });

    // --- Übernehmen (gegen Mehrfachausführung geschützt) ---------------------------------------------
    const submit = async () => {
      if (state.busy) return false;
      const items = [
        ...[...state.selection].filter(([, units]) => units > 0n).map(([segment, units]) => ({ segment, quantity: qtyText(units) })),
        ...[...state.contract].filter(([, units]) => units > 0n).map(([pot, units]) => ({ pot, quantity: qtyText(units), basis: "contract" })),
      ];
      const reportIds = [...state.reports];
      if (!items.length && !reportIds.length) return false;
      state.busy = true;
      render();
      let billingId = options.billingId || state.target;
      try {
        let result = null;
        if (items.length) {
          result = await api("/api/billings/from-services", {
            method: "POST",
            body: { orderId: data.order.id, billingId: billingId || undefined, version: options.version || undefined, items, confirmContract: state.confirmContract, kind: state.kind || "partial" },
          });
          billingId = result.id;
          if (result.periodHint) sessionStorage.setItem("calight.billing.periodHint", result.periodHint);
        }
        if (reportIds.length) {
          result = await api("/api/billings/from-work-reports", {
            method: "POST",
            body: { orderId: data.order.id, billingId: billingId || undefined, reportIds, kind: state.kind || "partial", version: !items.length && options.version ? options.version : undefined },
          });
          billingId = result.id ?? billingId;
        }
        if (options.billingId) {
          toast("Leistungen übernommen.", { type: "success" });
          document.dispatchEvent(new CustomEvent("calight:billing-reload", { detail: result }));
        } else {
          window.location.assign(`/billings/${encodeURIComponent(billingId)}`);
        }
        return true;
      } catch (error) {
        state.busy = false;
        toast(error.message, { type: "error" });
        if (error.status === 409) {
          modal().close?.(null);
          open(options);
          return true;
        }
        render();
        return false;
      }
    };

    applyScope();
    const promise = modal().open({
      title: options.billingId ? "Leistungen übernehmen" : "Leistungen abrechnen",
      context: [data.order.number, data.order.customerName].filter(Boolean).join(" · "),
      content: root,
      size: "xl",
      actions: [
        ...(!options.billingId && globalThis.CalightBilling ? [{ label: "Abschlag oder freie Abrechnung …", value: "manual" }] : []),
        { label: "Abbrechen", value: null },
        { label: "Entwurf anlegen", primary: true, value: true, onClick: submit },
      ],
    });
    render();
    const result = await promise;
    if (result === "manual") manualDraft(data.order);
    return result;
  }

  /** Abschlagsrechnung oder freie Abrechnung ohne Leistungsquelle: bisheriger Dialog mit vorgewähltem Auftrag. */
  async function manualDraft(order) {
    try {
      const reference = await api("/api/billings/reference-data");
      CalightBilling.newDraftDialog({ order: { id: order.id, number: order.number, title: order.title }, kinds: reference.kinds, manual: true,
        onDone: (billing) => window.location.assign(`/billings/${encodeURIComponent(billing.id)}`) });
    } catch (error) {
      toast(error.message, { type: "error" });
    }
  }

  // --- Globaler Einstieg: zuerst den Auftrag wählen (12.2) ----------------------------------------------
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
    const result = await modal().open({ title: "Abrechnung vorbereiten", content, size: "md", initialFocus: "[data-order-search]", actions: [{ label: "Abbrechen", value: null }] });
    if (result && selected) return open({ orderId: selected });
    return null;
  }

  document.addEventListener("click", (event) => {
    const trigger = event.target.closest("[data-services-open]");
    if (!trigger || trigger.disabled) return;
    event.preventDefault();
    open(context(trigger));
  });

  globalThis.CalightServices = Object.freeze({ open, chooseOrder });
})();
