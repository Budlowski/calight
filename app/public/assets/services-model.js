// Gemeinsame Leistungsauswahl – fachliches Modell ohne DOM (Phase 5.5.2.2).
//
// Eine Quelle für Auftragsreiter „Abrechnung“, Dialog „Leistungen abrechnen“ und Abrechnungseditor:
// Aufmaße (Segmente je Preisgrundlage) und Rapporte (bewertete Positionen) werden gemeinsam ausgewählt.
//
// Zahlen: Der Server liefert Mengen und Beträge als kanonische Dezimaltexte („1.000“ = eins, „9.6500“).
// Diese werden ausschließlich mit apiUnits() gelesen. Benutzereingaben sind deutsch formatiert
// („1.000“ = eintausend, „7,5“) und werden ausschließlich mit inputUnits() gelesen. Berechnet wird
// in ganzzahligen Einheiten (Mengen 1/1000, Preise 1/10000, Beträge in Cent), nie aus Anzeigetexten.
// Die Rundung entspricht D10: Betrag einer Preisgrundlage = round((verbraucht + neu) × Preis) − round(verbraucht × Preis).
(() => {
  "use strict";

  const QTY = 3;
  const API_DECIMAL = /^-?\d+(\.\d+)?$/;

  /** Kanonischen API-Dezimalwert (Punkt als Dezimaltrenner, nie Tausendertrenner) in Einheiten von 10^-scale. */
  function apiUnits(value, scale) {
    if (value === null || value === undefined || value === "") return 0n;
    const text = typeof value === "number" ? String(value) : String(value).trim();
    if (!API_DECIMAL.test(text)) throw new Error(`Ungültiger Dezimalwert vom Server: ${text}`);
    const negative = text.startsWith("-");
    const [whole, fraction = ""] = text.replace("-", "").split(".");
    if (fraction.length > scale && /[1-9]/.test(fraction.slice(scale))) throw new Error(`Zu viele Nachkommastellen: ${text}`);
    const units = BigInt(whole) * 10n ** BigInt(scale) + BigInt((fraction + "0".repeat(scale)).slice(0, scale) || "0");
    return negative ? -units : units;
  }

  /**
   * Deutsche Mengeneingabe in Tausendstel: Komma = Dezimaltrenner, Punkt = Tausendertrenner („1.000“ = 1000,
   * „1.000,5“ = 1000,5). Ein einzelner Punkt mit einer bis zwei bzw. mehr als drei Nachkommastellen („1.5“) wird
   * als Dezimalpunkt gelesen, weil er kein gültiger Tausendertrenner sein kann. null = ungültig.
   */
  function inputUnits(value, scale = QTY) {
    let text = String(value ?? "").trim().replace(/[\s\u00a0]/g, "");
    if (text === "") return 0n;
    if (text.includes(",")) {
      if (!/^\d{1,3}(\.\d{3})*(,\d*)?$|^\d+(,\d*)?$/.test(text)) return null;
      text = text.replace(/\./g, "").replace(",", ".");
    } else if (/^\d{1,3}(\.\d{3})+$/.test(text)) {
      text = text.replace(/\./g, "");
    } else if (!/^\d+(\.\d+)?$/.test(text)) {
      return null;
    }
    if (text.endsWith(".")) text = text.slice(0, -1);
    const [whole, fraction = ""] = text.split(".");
    if (fraction.length > scale) return null;
    return BigInt(whole || "0") * 10n ** BigInt(scale) + BigInt((fraction + "0".repeat(scale)).slice(0, scale) || "0");
  }

  /** Kanonischer Mengentext für die API („60.000“). */
  const qtyText = (units) => {
    const abs = units < 0n ? -units : units;
    return `${units < 0n ? "-" : ""}${abs / 1000n}.${String(abs % 1000n).padStart(3, "0")}`;
  };
  /** Eingabetext ohne Tausendertrenner und ohne nachgestellte Nullen („7,5“, „1000“). */
  const inputText = (units) => qtyText(units).replace(/\.?0+$/, "").replace(".", ",");
  /** Cent → kanonischer Geldtext („454.20“). */
  const moneyText = (centsValue) => {
    const abs = centsValue < 0n ? -centsValue : centsValue;
    return `${centsValue < 0n ? "-" : ""}${abs / 100n}.${String(abs % 100n).padStart(2, "0")}`;
  };
  const qty = (value) => apiUnits(value, QTY);
  const cents = (value) => apiUnits(value, 2);
  /** round(Menge × Preis) in Cent, HalfUp wie der Server. */
  const lineCents = (units, price) => {
    const product = units * apiUnits(price, 4);
    return product >= 0n ? (product + 50000n) / 100000n : -((-product + 50000n) / 100000n);
  };
  const min = (a, b) => (a < b ? a : b);
  /** Ganzzahlige Division mit kaufmännischer Rundung (HalfUp, vom Nullpunkt weg) wie BigDecimal::HalfUp. */
  const divRound = (numerator, denominator) => {
    const negative = (numerator < 0n) !== (denominator < 0n);
    const a = numerator < 0n ? -numerator : numerator;
    const b = denominator < 0n ? -denominator : denominator;
    const result = (2n * a + b) / (2n * b);
    return negative ? -result : result;
  };
  const sum = (list, pick) => list.reduce((total, entry) => total + pick(entry), 0n);

  /**
   * Modell einer Auswahl.
   * @param {object} data Antwort von GET /api/billings/order/{id}/services
   * @param {object} options billingId (Abrechnungseditor), measurement, report (Vorauswahl), mode ("contract")
   */
  function create(data, options = {}) {
    const pots = new Map((data.pots ?? []).map((pot) => [pot.id, pot]));
    const positions = new Map((data.positions ?? []).map((position) => [position.key, position]));
    const segments = (data.segments ?? []).filter((segment) => segment.pot && segment.reason === null);
    const notes = (data.segments ?? []).filter((segment) => !segment.pot || segment.reason !== null);
    const measurements = (data.measurements ?? []).map((measurement) => ({
      ...measurement,
      segments: segments.filter((segment) => segment.rootId === measurement.id),
      notes: notes.filter((segment) => segment.rootId === measurement.id),
    }));
    const reports = (data.workReports?.reports ?? []).filter((report) => !report.superseded).map((report) => ({
      ...report,
      items: (report.items ?? []).map((item) => ({ ...item, reportId: report.id })),
    }));
    const drafts = data.drafts ?? [];
    const contractPots = (data.pots ?? []).filter((pot) => pot.byContract);

    const state = {
      selection: new Map(),
      items: new Map(),
      contract: new Map(),
      target: options.billingId || "",
      confirmContract: false,
    };
    const editor = !!options.billingId;
    const targetDraft = () => drafts.find((draft) => draft.id === state.target);

    // --- Verfügbarkeit ----------------------------------------------------------------------------------
    /** Freie Menge eines Segments: verfügbar − bereits im geöffneten Entwurf − bereits im gewählten Zielentwurf. */
    const segmentFree = (segment) => {
      let free = qty(segment.available) - qty(segment.inDraft ?? "0");
      if (!editor) free -= qty(targetDraft()?.segments?.[segment.id] ?? "0");
      return free > 0n ? free : 0n;
    };
    const itemPrice = (item) => (item.unitPrice === null || item.unitPrice === undefined || item.unitPrice === "" ? null : item.unitPrice);
    /** Rapportposition: verfügbare Menge; bereits im Zielentwurf enthaltene Positionen übernimmt der Server nicht erneut. */
    const itemFree = (item) => {
      if (!reportSelectable(reports.find((report) => report.id === item.reportId))) return 0n;
      if (targetDraft() && item.id in (targetDraft().reportItems ?? {})) return 0n;
      const free = qty(item.availableQuantity);
      return free > 0n ? free : 0n;
    };
    const reportSelectable = (report) => !!report && report.status === "processed" && !!report.selectable;
    const contractFree = (pot) => {
      const free = qty(pot.available) - qty(pot.inDraft ?? "0");
      return free > 0n ? free : 0n;
    };

    // --- Auswahl ----------------------------------------------------------------------------------------
    const setSegment = (segment, units) => {
      const value = min(units < 0n ? 0n : units, segmentFree(segment));
      if (value > 0n) state.selection.set(segment.id, value); else state.selection.delete(segment.id);
      return units - value;
    };
    /** Rapportposition; ohne Einzelpreis nur vollständig. */
    const setItem = (item, units) => {
      const free = itemFree(item);
      let value = min(units < 0n ? 0n : units, free);
      if (value > 0n && value < free && itemPrice(item) === null) value = free;
      if (value > 0n) state.items.set(item.id, value); else state.items.delete(item.id);
      return units - value;
    };
    const setMeasurement = (measurement, on) => measurement.segments.forEach((segment) => setSegment(segment, on ? segmentFree(segment) : 0n));
    const setReport = (report, on) => report.items.forEach((item) => setItem(item, on ? itemFree(item) : 0n));
    /** Menge je Preisgrundlage (LV-Auswahlhilfe): ältere Aufmaßanteile zuerst (Abschlussreihenfolge). */
    const setPot = (potId, units) => {
      let rest = units < 0n ? 0n : units;
      for (const segment of segments.filter((entry) => entry.pot === potId)) {
        const take = min(rest, segmentFree(segment));
        setSegment(segment, take);
        rest -= take;
      }
      return rest;
    };
    const setContract = (pot, units) => {
      const value = min(units < 0n ? 0n : units, contractFree(pot));
      if (value > 0n) state.contract.set(pot.id, value); else state.contract.delete(pot.id);
      return units - value;
    };
    const selectAll = (on, which = "all") => {
      if (which !== "reports") measurements.forEach((measurement) => setMeasurement(measurement, on));
      if (which !== "measurements") reports.forEach((report) => setReport(report, on));
    };
    /** Auswahlhilfe „bis einschließlich Aufmaß“ bzw. „bis Stichtag“: ersetzt die Aufmaßauswahl, Rapporte bleiben. */
    const selectMeasurementsWhere = (predicate) => measurements.forEach((measurement) => setMeasurement(measurement, predicate(measurement)));
    const untilMeasurement = (id) => {
      const limit = measurements.find((measurement) => measurement.id === id)?.sequence ?? 0;
      selectMeasurementsWhere((measurement) => measurement.sequence <= limit);
    };
    const untilDate = (date) => selectMeasurementsWhere((measurement) => String(measurement.serviceTo || measurement.date || "").slice(0, 10) <= date);
    /** Gewählte Mengen auf die (nach Zielwechsel) freien Mengen begrenzen. */
    const clip = () => {
      for (const segment of segments) if (state.selection.has(segment.id)) setSegment(segment, state.selection.get(segment.id));
      for (const report of reports) for (const item of report.items) if (state.items.has(item.id)) setItem(item, state.items.get(item.id));
      for (const pot of contractPots) if (state.contract.has(pot.id)) setContract(pot, state.contract.get(pot.id));
    };
    const setTarget = (id) => { state.target = editor ? options.billingId : id || ""; clip(); };

    // --- Zustände für Checkboxen (nicht / teilweise / vollständig) ---------------------------------------
    const tri = (pairs) => {
      const open = pairs.filter(([, free]) => free > 0n);
      const selected = pairs.reduce((total, [units]) => total + units, 0n);
      if (!open.length) return { state: selected > 0n ? "all" : "none", disabled: selected === 0n };
      const all = open.every(([units, free]) => units >= free);
      return { state: all ? "all" : selected > 0n ? "some" : "none", disabled: false };
    };
    const segmentPairs = (list) => list.map((segment) => [state.selection.get(segment.id) ?? 0n, segmentFree(segment)]);
    const itemPairs = (list) => list.map((item) => [state.items.get(item.id) ?? 0n, itemFree(item)]);
    const measurementCheck = (measurement) => tri(segmentPairs(measurement.segments));
    const reportCheck = (report) => tri(itemPairs(report.items));
    const groupCheck = (which) => tri(which === "measurements" ? segmentPairs(segments) : itemPairs(reports.flatMap((report) => report.items)));
    const tableCheck = () => tri([...segmentPairs(segments), ...itemPairs(reports.flatMap((report) => report.items))]);

    // --- Beträge ----------------------------------------------------------------------------------------
    /** D10 je Preisgrundlage: Zuwachs gegenüber dem bisherigen Verbrauch. */
    const potValue = (potId, units) => {
      const pot = pots.get(potId);
      if (!pot || units <= 0n) return 0n;
      const before = qty(pot.consumedQuantity ?? "0");
      return lineCents(before + units, pot.unitPrice) - lineCents(before, pot.unitPrice);
    };
    const itemValue = (item, units) => {
      if (units <= 0n) return 0n;
      if (units >= qty(item.availableQuantity)) return cents(item.availableAmount);
      const price = itemPrice(item);
      return price === null ? cents(item.availableAmount) : lineCents(units, price);
    };
    /** Betrag einzelner Segmente für Zeilenanzeigen (je Segment gerundet, Gesamtsummen kommen aus summary()). */
    const segmentValue = (segment, units = state.selection.get(segment.id) ?? 0n) => lineCents(units, segment.unitPrice);
    const measurementSelected = (measurement) => {
      const perPot = new Map();
      for (const segment of measurement.segments) {
        const units = state.selection.get(segment.id) ?? 0n;
        if (units > 0n) perPot.set(segment.pot, (perPot.get(segment.pot) ?? 0n) + units);
      }
      return sum([...perPot], ([potId, units]) => potValue(potId, units));
    };
    const reportSelected = (report) => sum(report.items, (item) => itemValue(item, state.items.get(item.id) ?? 0n));
    const segmentAvailableValue = (measurement) => sum(measurement.segments, (segment) => segmentValue(segment, segmentFree(segment)));
    const reportAvailableValue = (report) => sum(report.items, (item) => itemValue(item, itemFree(item)));
    const partial = (measurementOrReport) => (measurementOrReport.items
      ? reportCheck(measurementOrReport).state === "some"
      : measurementCheck(measurementOrReport).state === "some");

    /** Ergebnis der Auswahl: Anzahl Nachweise, resultierende Abrechnungspositionen, Summen je Art. */
    function summary() {
      const perPot = new Map();
      const overrun = new Map();
      for (const segment of segments) {
        const units = state.selection.get(segment.id) ?? 0n;
        if (units <= 0n) continue;
        perPot.set(segment.pot, (perPot.get(segment.pot) ?? 0n) + units);
        const over = units - min(units, qty(segment.withinAvailable ?? segment.available));
        if (over > 0n && !pots.get(segment.pot)?.decisionId) overrun.set(segment.pot, (overrun.get(segment.pot) ?? 0n) + over);
      }
      for (const [potId, units] of state.contract) if (units > 0n) perPot.set(potId, (perPot.get(potId) ?? 0n) + units);
      const groups = { contract: 0n, overrun: 0n, deviating: 0n, addendum: 0n, reports: 0n, discount: 0n };
      const bySource = new Map();
      let lines = 0;
      for (const [potId, units] of perPot) {
        const pot = pots.get(potId);
        const value = potValue(potId, units);
        if (!pot || units <= 0n) continue;
        lines += 1;
        const position = positions.get(pot.key);
        if (pot.decisionId) groups.deviating += value;
        else if (position && position.sourceKey && !String(position.sourceKey).startsWith("order:")) groups.addendum += value;
        else {
          const over = min(lineCents(overrun.get(potId) ?? 0n, pot.unitPrice), value);
          groups.overrun += over;
          groups.contract += value - over;
        }
        if (pot.discountable) bySource.set(pot.sourceKey, (bySource.get(pot.sourceKey) ?? 0n) + value);
      }
      // Nachlass bzw. Aufschlag laut Angebot (Vorschau, Server rechnet verbindlich): eine Systemzeile je Quelle.
      for (const [sourceKey, value] of bySource) {
        const source = (data.sources ?? []).find((entry) => entry.key === sourceKey);
        const subtotal = apiUnits(source?.subtotal ?? "0", 8);
        const signed = apiUnits(source?.signed ?? "0", 8);
        if (!source || subtotal === 0n || signed === 0n) continue;
        // Wie der Server: Faktor auf 10 Stellen gerundet, Betrag HalfUp auf Cent.
        const factor = divRound(signed * 10n ** 10n, subtotal);
        const effective = cents(source.effective ?? "0") + value;
        const target = divRound(effective * factor, 10n ** 10n);
        const change = target - cents(source.discount ?? "0");
        if (change !== 0n) { groups.discount += change; lines += 1; }
      }
      let reportCount = 0;
      for (const report of reports) {
        const chosen = report.items.filter((item) => (state.items.get(item.id) ?? 0n) > 0n);
        if (!chosen.length) continue;
        reportCount += 1;
        lines += chosen.length;
        groups.reports += reportSelected(report);
      }
      const measurementCount = measurements.filter((measurement) => measurement.segments.some((segment) => (state.selection.get(segment.id) ?? 0n) > 0n)).length;
      const total = groups.contract + groups.overrun + groups.deviating + groups.addendum + groups.reports + groups.discount;
      return { groups, total, lines, measurements: measurementCount, reports: reportCount, contract: state.contract.size };
    }

    /** Request für POST /api/billings/from-selection. */
    function payload(kind) {
      const items = [
        ...[...state.selection].filter(([, units]) => units > 0n).map(([segment, units]) => ({ segment, quantity: qtyText(units) })),
        ...[...state.contract].filter(([, units]) => units > 0n).map(([pot, units]) => ({ pot, quantity: qtyText(units), basis: "contract" })),
      ];
      const chosenReports = reports.filter((report) => report.items.some((item) => (state.items.get(item.id) ?? 0n) > 0n));
      return {
        orderId: data.order?.id,
        billingId: state.target || undefined,
        items,
        confirmContract: state.confirmContract,
        reportIds: chosenReports.map((report) => report.id),
        reportItems: chosenReports.flatMap((report) => report.items).filter((item) => (state.items.get(item.id) ?? 0n) > 0n)
          .map((item) => ({ itemId: item.id, quantity: qtyText(state.items.get(item.id)) })),
        kind,
      };
    }

    /** Bestehende Entwürfe (nicht das Ziel), die gewählte Leistungen bereits enthalten. */
    function overlaps() {
      const selected = [...state.selection].filter(([, units]) => units > 0n);
      const items = [...state.items].filter(([, units]) => units > 0n).map(([id]) => id);
      if (editor || (!selected.length && !items.length)) return [];
      return drafts.filter((draft) => draft.id !== state.target).map((draft) => {
        const segmentHits = selected.filter(([id]) => qty(draft.segments?.[id] ?? "0") > 0n);
        const itemHits = items.filter((id) => id in (draft.reportItems ?? {}));
        if (!segmentHits.length && !itemHits.length) return null;
        const full = segmentHits.length === selected.length && itemHits.length === items.length
          && selected.every(([id, units]) => qty(draft.segments[id]) >= units);
        return { draft, full };
      }).filter(Boolean);
    }
    /** Entwürfe, die einen Leistungsnachweis bereits enthalten (Hinweis „In Entwurf enthalten“). */
    const draftsWithMeasurement = (measurement) => drafts.filter((draft) => draft.id !== (editor ? options.billingId : "")
      && (draft.measurementIds ?? []).includes(measurement.id));
    const draftsWithReport = (report) => drafts.filter((draft) => draft.id !== (editor ? options.billingId : "")
      && report.items.some((item) => item.id in (draft.reportItems ?? {})));

    /** Belegart-Vorschlag (8): Teilrechnung, außer alles Verfügbare eines vollständig ausgeführten Auftrags ohne frühere Rechnungen. */
    function suggestKind() {
      if (data.draftKind) return data.draftKind;
      if (cents(data.summary?.invoicedNetTotal ?? "0") !== 0n || cents(data.summary?.preparedNetTotal ?? "0") !== 0n) return "partial";
      const everything = tableCheck().state === "all" && state.contract.size === 0;
      if (!everything) return "partial";
      const complete = (data.positions ?? []).every((position) => qty(position.remainingQuantity ?? "0") <= 0n && qty(position.unclarifiedQuantity ?? "0") <= 0n);
      return complete ? "invoice" : "partial";
    }

    // Kontextabhängige Vorauswahl (5.3): nur der Einstiegsnachweis.
    if (options.measurement) measurements.filter((measurement) => measurement.id === options.measurement).forEach((measurement) => setMeasurement(measurement, true));
    if (options.report) reports.filter((report) => report.id === options.report).forEach((report) => setReport(report, true));

    return {
      data, state, pots, positions, measurements, reports, drafts, contractPots, editor,
      segmentFree, itemFree, contractFree, reportSelectable,
      setSegment, setItem, setMeasurement, setReport, setPot, setContract, selectAll, untilMeasurement, untilDate, setTarget,
      measurementCheck, reportCheck, groupCheck, tableCheck, partial,
      potValue, itemValue, segmentValue, measurementSelected, reportSelected, segmentAvailableValue, reportAvailableValue,
      summary, payload, overlaps, draftsWithMeasurement, draftsWithReport, suggestKind, targetDraft,
    };
  }

  /**
   * Gemeinsamer Abrechnungsstand für Aufmaße und Rapporte (Phase 5.5.2.3) – reine Darstellung aus den
   * maßgeblichen Beträgen; die interne Zustandslogik bleibt unverändert. Entwürfe reservieren nichts und
   * verändern den Stand daher nicht. Farben: grau / blau / violett / orange / grün.
   *
   * @param {{ready:boolean, billable:string, billed:string, reserved:string, available:string}} amounts API-Beträge
   * @returns {{key:string, label:string, detail:string}}
   */
  // Bewusst nicht berechnete Leistungen (waived) sind erledigt, aber kein Umsatz (gleiche Regeln wie BillingStage.php).
  function billingStage({ ready = true, billable = "0", billed = "0", reserved = "0", available = "0", waived = "0" } = {}) {
    const [b, r, a, total, w] = [cents(billed), cents(reserved), cents(available), cents(billable), cents(waived)];
    // Nur Anzeige: deutsches Format, geschütztes Leerzeichen vor dem Eurozeichen.
    const euro = (value) => `${Number(moneyText(value)).toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}\u00a0€`;
    const parts = [b > 0n ? `abgerechnet ${euro(b)}` : "", w > 0n ? `nicht berechnet ${euro(w)}` : "", r > 0n ? `vorbereitet ${euro(r)}` : "", a > 0n ? `verfügbar ${euro(a)}` : ""].filter(Boolean);
    const detail = parts.join(" · ");
    if (!ready) return { key: "pending", label: "Noch nicht abrechenbar", detail };
    const done = b + w;
    if (done > 0n && done >= total && r === 0n && a === 0n) {
      if (w === 0n) return { key: "billed", label: "Abgerechnet", detail };
      return b === 0n ? { key: "waived", label: "Nicht berechnet", detail } : { key: "settled", label: "Erledigt", detail };
    }
    if (b > 0n) return { key: "partly-billed", label: "Teilweise abgerechnet", detail };
    if (r > 0n) return a === 0n ? { key: "prepared", label: "Vorbereitet", detail } : { key: "partly-prepared", label: "Teilweise vorbereitet", detail };
    if (a > 0n) return { key: "billable", label: "Abrechenbar", detail };
    return { key: total > 0n ? "pending" : "none", label: total > 0n ? "Noch nicht abrechenbar" : "Nicht abrechenbar", detail };
  }

  globalThis.CalightServicesModel = Object.freeze({ create, apiUnits, inputUnits, qtyText, inputText, moneyText, qty, cents, lineCents, billingStage });
})();
