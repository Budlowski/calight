// Leistungen abrechnen (Phase 5.5.2): ein gemeinsamer Auswahldialog für Auftragsseite, Aufmaße, LV,
// Aufmaßseite und Abrechnungseditor. Verfügbarkeiten, Preisgrundlagen und Rundung stammen vom Server
// (PositionBillingService); der Dialog rechnet die Vorschau exakt nach derselben Regel (D10) nach und
// übergibt nur Segment- bzw. Vertragsmengen. Entwürfe entstehen erst beim Bestätigen, nie leer.
(() => {
  "use strict";

  const { esc, api, format, toast } = Calight;
  const modal = () => globalThis.CalightModal;

  // Exakte Dezimalrechnung: Mengen mit 3, Preise mit 4 Nachkommastellen, Beträge in Cent.
  const scaled = (value, digits) => {
    const text = String(value ?? "0").trim().replace(",", ".");
    if (!/^-?\d+(\.\d+)?$/.test(text)) return 0n;
    const negative = text.startsWith("-");
    const [whole, fraction = ""] = text.replace("-", "").split(".");
    const result = BigInt(whole + fraction.padEnd(digits, "0").slice(0, digits));
    return negative ? -result : result;
  };
  const qty = (value) => scaled(value, 3);
  const qtyText = (units) => {
    const negative = units < 0n;
    const abs = negative ? -units : units;
    return `${negative ? "-" : ""}${abs / 1000n}.${String(abs % 1000n).padStart(3, "0")}`;
  };
  const cents = (value) => scaled(value, 2);
  /** round((q × Preis)) in Cent, kaufmännisch. q in 1/1000, Preis in 1/10000 → 1/10^7. */
  const lineCents = (quantityUnits, price) => {
    const product = quantityUnits * scaled(price, 4);
    const sign = product < 0n ? -1n : 1n;
    const abs = product * sign;
    return sign * ((abs + 50000n) / 100000n);
  };
  const euro = (centValue) => format.money(Number(centValue) / 100);
  const number = (units) => format.number(Number(units) / 1000, 3);
  const min = (a, b) => (a < b ? a : b);

  const SCOPES = [
    ["all", "Alle verfügbaren Leistungen"],
    ["measurements", "Bestimmte Aufmaße"],
    ["until", "Bis einschließlich Aufmaß"],
    ["date", "Bis Stichtag"],
    ["contract", "Nach Vertrag"],
  ];

  function context(trigger) {
    const host = trigger.closest("[data-order-id]") || document.querySelector("[data-services-order]") || document.querySelector("[data-order-id]");
    return {
      orderId: trigger.dataset.servicesOrder || host?.dataset.servicesOrder || host?.dataset.orderId || "",
      billingId: trigger.dataset.servicesBilling || "",
      version: trigger.dataset.servicesVersion || "",
      measurement: trigger.dataset.servicesMeasurement || "",
      position: trigger.dataset.servicesPosition || "",
      mode: trigger.dataset.servicesMode === "lv" || trigger.dataset.servicesPosition ? "lv" : "measurements",
    };
  }

  async function open(options) {
    if (!options.orderId) return;
    let data;
    try {
      const query = options.billingId ? `?billingId=${encodeURIComponent(options.billingId)}` : "";
      data = await api(`/api/billings/order/${encodeURIComponent(options.orderId)}/services${query}`);
    } catch (error) {
      toast(error.message, { type: "error" });
      return;
    }
    const pots = new Map(data.pots.map((pot) => [pot.id, pot]));
    const positions = new Map(data.positions.map((position) => [position.key, position]));
    const measurements = new Map(data.measurements.map((measurement) => [measurement.id, measurement]));
    // Frei verfügbare Menge je Segment bzw. Vertragstopf (abzüglich der bereits im Entwurf enthaltenen Menge).
    const free = new Map();
    for (const segment of data.segments) {
      if (!segment.pot || segment.reason === "clarification" || segment.reason === "unclarified" || segment.reason === "transfer_pending" || segment.reason === "not_charged") continue;
      const value = qty(segment.available) - qty(segment.inDraft);
      if (value > 0n) free.set(segment.id, value);
    }
    const contractFree = new Map();
    for (const pot of data.pots) {
      if (!pot.byContract) continue;
      const value = qty(pot.available) - qty(pot.inDraft);
      if (value > 0n) contractFree.set(pot.id, value);
    }
    const segments = data.segments.filter((segment) => free.has(segment.id));

    const state = {
      scope: options.position ? "all" : options.measurement ? "measurements" : "all",
      view: options.mode,
      picked: new Set(options.measurement ? [options.measurement] : []),
      until: data.measurements.at(-1)?.id || "",
      date: new Date().toISOString().slice(0, 10),
      selection: new Map(), // segmentId → Menge (1/1000)
      contract: new Map(), // potId → Menge (1/1000)
      confirmContract: false,
      target: options.billingId || "",
      position: options.position,
    };

    const inScope = (segment) => {
      const measurement = measurements.get(segment.rootId);
      if (state.position && segment.key !== state.position && !(pots.get(segment.pot)?.key === state.position)) return false;
      switch (state.scope) {
        case "measurements": return state.picked.has(segment.rootId);
        case "until": return !!measurement && measurement.sequence <= (measurements.get(state.until)?.sequence ?? 0);
        case "date": return !!measurement && String(measurement.serviceTo || measurement.date || "").slice(0, 10) <= state.date;
        case "contract": return false;
        default: return true;
      }
    };
    const applyScope = () => {
      state.selection = new Map(segments.filter(inScope).map((segment) => [segment.id, free.get(segment.id)]));
      state.contract = new Map(state.scope === "contract" || state.scope === "all"
        ? [...contractFree].filter(([potId]) => !state.position || pots.get(potId)?.key === state.position) : []);
    };
    applyScope();

    const root = document.createElement("div");
    root.className = "services-dialog";

    const summary = () => {
      // Betrag je Topf nach D10: round((verbraucht + Entwurf + neu) × Preis) − bisheriger Betrag.
      const perPot = new Map();
      const add = (potId, units) => perPot.set(potId, (perPot.get(potId) ?? 0n) + units);
      for (const [segmentId, units] of state.selection) add(segments.find((segment) => segment.id === segmentId)?.pot, units);
      for (const [potId, units] of state.contract) add(potId, units);
      let total = 0n;
      let lines = 0;
      for (const [potId, units] of perPot) {
        const pot = pots.get(potId);
        if (!pot || units <= 0n) continue;
        lines += 1;
        const before = qty(pot.consumedQuantity) + qty(pot.inDraft);
        total += lineCents(before + units, pot.unitPrice) - lineCents(before, pot.unitPrice);
      }
      const discount = data.sources.some((source) => cents(source.discount) !== 0n || Number(source.signed || 0) !== 0);
      const unclarified = data.positions.filter((position) => qty(position.unclarifiedQuantity) > 0n);
      return { total, lines, discount, unclarified, contract: state.contract.size > 0 };
    };

    const measurementTable = () => {
      const rows = data.measurements.map((measurement) => {
        const own = segments.filter((segment) => segment.rootId === measurement.id);
        const chosen = own.reduce((sum, segment) => sum + lineCents(state.selection.get(segment.id) ?? 0n, segment.unitPrice), 0n);
        const disabled = own.length === 0;
        const checked = own.some((segment) => state.selection.has(segment.id));
        return `<tr${disabled ? ' class="is-muted"' : ""}>
          <td><input type="checkbox" data-services-root="${esc(measurement.id)}"${checked ? " checked" : ""}${disabled ? " disabled" : ""} aria-label="Aufmaß ${esc(measurement.number)} auswählen"></td>
          <td><strong>${esc(measurement.number)}</strong> <span class="muted">${esc(measurement.title || "")}</span><br><span class="muted">${esc(format.date(measurement.serviceTo || measurement.date))}</span></td>
          <td><span class="status-badge status-measurement-billing-${esc(measurement.billingState)}">${esc(measurement.billingStateLabel)}</span>${measurement.hints.map((hint) => `<br><span class="muted">${esc(hint.label)}</span>`).join("")}</td>
          <td class="m-num">${esc(format.money(measurement.availableValue))}</td>
          <td class="m-num">${checked ? `<strong>${esc(euro(chosen))}</strong>` : "–"}</td>
        </tr>`;
      }).join("");
      return `<table class="table services-table"><thead><tr><th></th><th>Aufmaß</th><th>Abrechnungsstand</th><th class="m-num">Verfügbar</th><th class="m-num">Ausgewählt</th></tr></thead><tbody>${rows || '<tr><td colspan="5" class="muted">Keine abgeschlossenen Aufmaße.</td></tr>'}</tbody></table>`;
    };

    const lvTable = () => {
      const rows = [];
      for (const position of data.positions) {
        if (state.position && position.key !== state.position) continue;
        const own = segments.filter((segment) => segment.key === position.key || pots.get(segment.pot)?.key === position.key);
        const contractPots = position.pots.filter((potId) => contractFree.has(potId));
        if (own.length === 0 && contractPots.length === 0 && qty(position.unclarifiedQuantity) <= 0n) continue;
        const byPot = new Map();
        for (const segment of own) byPot.set(segment.pot, [...(byPot.get(segment.pot) ?? []), segment]);
        for (const potId of contractPots) byPot.set(potId, byPot.get(potId) ?? []);
        for (const [potId, list] of byPot) {
          const pot = pots.get(potId);
          if (!pot) continue;
          const available = list.reduce((sum, segment) => sum + free.get(segment.id), 0n) + (contractFree.get(potId) ?? 0n);
          const chosen = list.reduce((sum, segment) => sum + (state.selection.get(segment.id) ?? 0n), 0n) + (state.contract.get(potId) ?? 0n);
          rows.push(`<tr>
            <td><strong>${esc(position.number)}</strong> ${esc(position.shortText)}<br><span class="muted">${esc([position.titles.join(" › "), pot.label].filter(Boolean).join(" · "))}</span></td>
            <td class="m-num">${esc(format.money(pot.unitPrice))}</td>
            <td class="m-num">${esc(number(available))} ${esc(position.unit)}</td>
            <td class="m-num"><input class="input services-quantity" inputmode="decimal" data-services-pot="${esc(potId)}" value="${chosen > 0n ? esc(format.number(Number(chosen) / 1000, 3)) : ""}" placeholder="0" aria-label="Menge ${esc(position.number)}"></td>
          </tr>`);
        }
        if (qty(position.unclarifiedQuantity) > 0n) {
          rows.push(`<tr class="is-muted"><td colspan="4"><span class="dash-icon" data-icon="circle-alert" aria-hidden="true"></span> ${esc(position.number)}: ${esc(number(qty(position.unclarifiedQuantity)))} ${esc(position.unit)} Mehrmenge ungeklärt (${esc(format.money(position.unclarifiedValue))}) – erst nach der Mengenentscheidung abrechenbar.</td></tr>`);
        }
      }
      return `<table class="table services-table"><thead><tr><th>Position</th><th class="m-num">EP</th><th class="m-num">Verfügbar</th><th class="m-num">Abrechnen</th></tr></thead><tbody>${rows.join("") || '<tr><td colspan="4" class="muted">Keine abrechenbaren Leistungen in dieser Auswahl.</td></tr>'}</tbody></table>`;
    };

    const render = () => {
      const result = summary();
      const scopeExtra = state.scope === "until"
        ? `<label class="field"><span>Bis Aufmaß</span><select class="input" data-services-until>${data.measurements.map((measurement) => `<option value="${esc(measurement.id)}"${measurement.id === state.until ? " selected" : ""}>${esc(measurement.number)} · ${esc(format.date(measurement.serviceTo || measurement.date))}</option>`).join("")}</select></label>`
        : state.scope === "date" ? `<label class="field"><span>Leistungen bis</span><input class="input" type="date" data-services-date value="${esc(state.date)}"></label>` : "";
      const drafts = !options.billingId && data.drafts.length
        ? `<label class="field"><span>Übernehmen in</span><select class="input" data-services-target><option value="">Neuer Entwurf</option>${data.drafts.map((draft) => `<option value="${esc(draft.id)}"${draft.id === state.target ? " selected" : ""}>${esc(draft.kindLabel)}: ${esc(draft.title || "Entwurf")} (${esc(format.count(draft.lineCount, "Position", "Positionen"))})</option>`).join("")}</select></label>` : "";
      const notices = [
        data.legacyInvoices?.length ? `<div class="notice notice-warning">Für diesen Auftrag gibt es ${esc(format.count(data.legacyInvoices.length, "erfasste Rechnung", "erfasste Rechnungen"))} ohne Leistungszuordnung (${esc(data.legacyInvoices.map((invoice) => `${invoice.number || invoice.kindLabel}: ${format.money(invoice.amount)}`).join(", "))}). Bitte prüfen, ob die ausgewählten Leistungen darin bereits enthalten sind.</div>` : "",
        result.contract ? `<label class="checkbox-field"><input type="checkbox" data-services-confirm${state.confirmContract ? " checked" : ""}> Leistungen ohne Aufmaß nach vereinbarter Menge abrechnen (bestätigt)</label>` : "",
        result.unclarified.length ? `<p class="muted">${esc(format.count(result.unclarified.length, "Position hat", "Positionen haben"))} ungeklärte Mehrmengen; diese bleiben bis zur Mengenentscheidung außen vor.</p>` : "",
        data.permissions.create ? "" : `<div class="notice notice-warning">${esc(data.order.closed ? "Die Abrechnung des Auftrags ist abgeschlossen." : data.reviewPending ? "Die Abrechnung ist zur Prüfung markiert. Bitte zuerst die Prüfung abschließen." : "Keine Berechtigung zum Anlegen von Abrechnungen.")}</div>`,
      ].join("");
      root.innerHTML = `
        <div class="services-toolbar">
          <div class="segmented" role="group" aria-label="Umfang">${SCOPES.map(([key, label]) => `<button type="button" aria-pressed="${state.scope === key}" data-services-scope="${key}">${esc(label)}</button>`).join("")}</div>
          ${scopeExtra}
          <div class="segmented" role="group" aria-label="Ansicht"><button type="button" aria-pressed="${state.view === "measurements"}" data-services-view="measurements">Aufmaße</button><button type="button" aria-pressed="${state.view === "lv"}" data-services-view="lv">Leistungsverzeichnis</button></div>
        </div>
        ${state.position ? `<p class="muted">Auswahl auf Position ${esc(positions.get(state.position)?.number || "")} beschränkt. <button type="button" class="text-link" data-services-unfilter>Alle Positionen</button></p>` : ""}
        <div class="services-body">${state.view === "lv" ? lvTable() : measurementTable()}</div>
        ${notices}
        ${drafts}
        <div class="services-summary" aria-live="polite"><span>${esc(format.count(result.lines, "Abrechnungsposition", "Abrechnungspositionen"))}</span><strong>${esc(euro(result.total))} netto</strong>${result.discount ? '<span class="muted">Nachlass laut Angebot wird beim Übernehmen exakt berechnet.</span>' : ""}</div>`;
      const primary = document.querySelector(".global-modal [data-modal-primary]");
      if (primary) primary.disabled = !data.permissions.create || result.lines === 0 || (result.contract && !state.confirmContract);
    };

    root.addEventListener("click", (event) => {
      const scope = event.target.closest("[data-services-scope]");
      const view = event.target.closest("[data-services-view]");
      if (scope) {
        state.scope = scope.dataset.servicesScope;
        if (state.scope === "contract") state.view = "lv";
        applyScope();
        render();
      } else if (view) {
        state.view = view.dataset.servicesView;
        render();
      } else if (event.target.closest("[data-services-unfilter]")) {
        state.position = "";
        applyScope();
        render();
      }
    });
    root.addEventListener("change", (event) => {
      const target = event.target;
      if (target.matches("[data-services-root]")) {
        state.scope = "measurements";
        if (target.checked) state.picked.add(target.dataset.servicesRoot);
        else state.picked.delete(target.dataset.servicesRoot);
        applyScope();
      } else if (target.matches("[data-services-until]")) {
        state.until = target.value;
        applyScope();
      } else if (target.matches("[data-services-date]")) {
        state.date = target.value;
        applyScope();
      } else if (target.matches("[data-services-target]")) {
        state.target = target.value;
      } else if (target.matches("[data-services-confirm]")) {
        state.confirmContract = target.checked;
      } else if (target.matches("[data-services-pot]")) {
        // Menge je Preisgrundlage: zuerst ältere Aufmaßanteile, danach Vertragsmenge (gleiche Regel wie der Server).
        const potId = target.dataset.servicesPot;
        let rest = qty(target.value || "0");
        if (rest < 0n) rest = 0n;
        for (const segment of segments.filter((entry) => entry.pot === potId)) {
          const take = min(rest, free.get(segment.id));
          if (take > 0n) state.selection.set(segment.id, take);
          else state.selection.delete(segment.id);
          rest -= take;
        }
        const contract = min(rest, contractFree.get(potId) ?? 0n);
        if (contract > 0n) state.contract.set(potId, contract);
        else state.contract.delete(potId);
        if (rest - contract > 0n) toast("Die Menge wurde auf die verfügbare Menge begrenzt.", { type: "info" });
      } else return;
      render();
    });

    const submit = async () => {
      const items = [
        ...[...state.selection].filter(([, units]) => units > 0n).map(([segment, units]) => ({ segment, quantity: qtyText(units) })),
        ...[...state.contract].filter(([, units]) => units > 0n).map(([pot, units]) => ({ pot, quantity: qtyText(units), basis: "contract" })),
      ];
      if (!items.length) return false;
      const billingId = options.billingId || state.target;
      try {
        const result = await api("/api/billings/from-services", {
          method: "POST",
          body: { orderId: options.orderId, billingId: billingId || undefined, version: options.version || undefined, items, confirmContract: state.confirmContract, kind: "partial" },
        });
        if (result.periodHint) sessionStorage.setItem("calight.billing.periodHint", result.periodHint);
        if (options.billingId) {
          toast("Leistungen übernommen.", { type: "success" });
          document.dispatchEvent(new CustomEvent("calight:billing-reload", { detail: result }));
        } else {
          window.location.assign(`/billings/${encodeURIComponent(result.billing?.id ?? result.id ?? billingId)}`);
        }
        return true;
      } catch (error) {
        toast(error.message, { type: "error" });
        if (error.status === 409) {
          modal().close?.(null);
          open(options);
        }
        return false;
      }
    };

    const promise = modal().open({
      title: options.billingId ? "Aufmaßleistungen übernehmen" : `Leistungen abrechnen · ${data.order.number}`,
      content: root,
      wide: true,
      actions: [
        { label: "Abbrechen", value: null },
        { label: options.billingId || state.target ? "Leistungen übernehmen" : "Entwurf anlegen", primary: true, value: true, onClick: submit },
      ],
    });
    render();
    return promise;
  }

  document.addEventListener("click", (event) => {
    const trigger = event.target.closest("[data-services-open]");
    if (!trigger || trigger.disabled) return;
    event.preventDefault();
    open(context(trigger));
  });

  globalThis.CalightServices = Object.freeze({ open });
})();
