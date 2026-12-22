// Aufmaß bearbeiten: Mengen je verbindlicher Position erfassen, Fortschritt sehen,
// verbindlich abschließen oder ein Korrekturaufmaß anlegen.
(() => {
  "use strict";

  const root = document.querySelector("#measurement-detail");
  if (!root) return;

  const { esc, api, format, notify } = Calight;
  const message = root.querySelector("[data-message]");
  const headForm = root.querySelector("[data-head-form]");
  const sourcesBox = root.querySelector("[data-sources]");
  const search = root.querySelector("[data-position-search]");
  const filter = root.querySelector("[data-position-filter]");
  let filterInitialized = false;
  const TYPE_LABELS = { bedarf: "Bedarf", alternative: "Alternative" };
  const STATUS_LABELS = { draft: "Entwurf", completed: "Abgeschlossen" };

  let measurement = null;
  let quantities = {};
  let dirty = false;
  let busy = false;

  // ---------------------------------------------------------------------------
  // Exakte Dezimalvorschau (keine Gleitkommazahlen). Maßgeblich bleibt die
  // serverseitige Berechnung beim Speichern; die Vorschau nutzt dieselbe Rundung.
  // ---------------------------------------------------------------------------
  const QUANTITY_PATTERN = /^-?\d+(?:[.,]\d{1,3})?$/;
  const { toUnits, fromUnits, lineCents } = Calight.exact;
  // Mengen ohne überflüssige Nachkommastellen (50 statt 50,000), höchstens drei Stellen.
  const quantityFormat = new Intl.NumberFormat("de-DE", { minimumFractionDigits: 0, maximumFractionDigits: 3 });
  const quantityText = (units) => quantityFormat.format(Number(fromUnits(units, 3)));
  const unitText = (units, unit) => `${quantityText(units)}${unit ? ` ${unit}` : ""}`;
  /** Ganzzahlige Division mit kaufmännischer Rundung (HalfUp, vorzeichenrichtig). */
  const roundDiv = (numerator, denominator) => {
    const negative = (numerator < 0n) !== (denominator < 0n);
    const n = numerator < 0n ? -numerator : numerator;
    const d = denominator < 0n ? -denominator : denominator;
    const result = (n * 2n + d) / (2n * d);
    return negative ? -result : result;
  };
  const moneyText = (cents) => format.money(fromUnits(cents, 2));

  // ---------------------------------------------------------------------------
  // Darstellung
  // ---------------------------------------------------------------------------
  const editable = () => measurement?.status === "draft" && measurement.canEdit;
  // Ohne commercial.read liefert der Server keine Beträge (Monteure erfassen nur Mengen).
  const commercial = () => measurement?.commercial !== false;

  function positionState(position) {
    const entered = quantities[position.key] ?? "";
    const valid = entered === "" || QUANTITY_PATTERN.test(entered.trim());
    const current = valid && entered !== "" ? toUnits(entered, 3) : 0n;
    const agreed = toUnits(position.agreedQuantity, 3);
    const total = toUnits(position.previousQuantity, 3) + current;
    const previous = toUnits(position.previousQuantity, 3);
    const previousExcess = toUnits(position.previousExcess || "0", 3);
    const remaining = agreed - previous > 0n ? agreed - previous : 0n;
    // Nur neue bzw. erhöhte Mehrmengen sind zu bestätigen; frühere bleiben als bestätigt sichtbar.
    return { entered, valid, current, agreed, previous, previousExcess, remaining, total, open: agreed - total, overrun: total > agreed && current > 0n };
  }

  // Restmenge übernehmen: nur leere Felder, nie negative Reste, keine automatischen Mehrmengen.
  const canTakeRemainder = () => editable() && !measurement.correctionOfId;
  function takeRemainder(positions) {
    let taken = 0;
    let kept = 0;
    for (const position of positions) {
      const state = positionState(position);
      if (state.remaining <= 0n) continue;
      if (state.entered !== "") {
        kept++;
        continue;
      }
      quantities[position.key] = fromUnits(state.remaining, 3).replace(/\.?0+$/, "");
      taken++;
    }
    if (taken) setDirty(true);
    renderSources();
    renderTotals();
    const text = taken
      ? `${Calight.format.count(taken, "Restmenge", "Restmengen")} übernommen${kept ? `; ${kept} manuell erfasste Menge${kept === 1 ? "" : "n"} unverändert` : ""}.`
      : kept ? "Alle betroffenen Positionen enthalten bereits manuell erfasste Mengen; nichts geändert." : "Keine offenen Restmengen vorhanden.";
    notify(message, text, taken ? "success" : "info");
  }

  function matches(position) {
    const query = search.value.trim().toLocaleLowerCase("de-DE");
    if (query && !`${position.number} ${position.shortText}`.toLocaleLowerCase("de-DE").includes(query)) return false;
    const state = positionState(position);
    if (filter.value === "entered") return state.current !== 0n;
    if (filter.value === "open") return state.open > 0n;
    if (filter.value === "overrun") return state.open < 0n;
    return true;
  }

  function positionRow(position) {
    const state = positionState(position);
    const remainderButton = canTakeRemainder() && state.remaining > 0n && state.entered === ""
      ? `<button class="link-button measurement-remainder" type="button" data-take-remainder="${esc(position.key)}" title="Offene Restmenge ${esc(unitText(state.remaining, position.unit))} übernehmen">Rest</button>` : "";
    const typeBadge = TYPE_LABELS[position.effectiveType] ? `<span class="status-badge measurement-type-badge">${TYPE_LABELS[position.effectiveType]}</span>` : "";
    const input = editable()
      ? `<input class="measurement-quantity" inputmode="decimal" autocomplete="off" data-quantity="${esc(position.key)}" value="${esc(state.entered.replace(".", ","))}" aria-label="Menge dieses Aufmaßes für Position ${esc(position.number)}">`
      : `<span>${state.current !== 0n ? quantityText(state.current) : "–"}</span>`;
    const inputCell = editable() ? `<span class="measurement-input-wrap">${input}${remainderButton}</span>` : input;
    return `
      <tr class="measurement-row${state.overrun ? " is-overrun" : ""}${state.current !== 0n ? " has-quantity" : ""}" data-row="${esc(position.key)}">
        <td class="m-number" data-label="Pos.">${esc(position.number)}</td>
        <td class="m-text" data-label="Leistung"><span class="m-short" title="${esc(position.shortText)}">${esc(position.shortText)}</span>${typeBadge}</td>
        ${commercial() ? `<td class="m-num" data-label="EP">${format.money(position.unitPrice)}</td>` : ""}
        <td class="m-num" data-label="Vereinbart">${quantityText(toUnits(position.agreedQuantity, 3))} ${esc(position.unit)}</td>
        <td class="m-num" data-label="Bisher">${quantityText(toUnits(position.previousQuantity, 3))}</td>
        <td class="m-input" data-label="Dieses Aufmaß">${inputCell}</td>
        <td class="m-num" data-label="Gesamt" data-cell="total">${quantityText(state.total)}</td>
        <td class="m-num" data-label="Offen" data-cell="open">${openText(state, position)}</td>
        ${commercial() ? `<td class="m-num" data-label="Betrag" data-cell="value">${moneyText(lineCents(state.current, position.unitPrice))}</td>` : ""}
      </tr>`;
  }

  function openText(state, position) {
    if (state.open < 0n) {
      const excess = -state.open;
      // Mehrmenge aus früheren Aufmaßen: bereits bestätigt, keine erneute Bestätigung nötig.
      if (state.current <= 0n || (position.overrunConfirmed && measurement.status === "completed")) {
        const confirmed = state.previousExcess > 0n || position.overrunConfirmed;
        return `<span class="measurement-overrun is-confirmed" title="Mehrmenge über der vereinbarten Menge">+${esc(unitText(excess, position.unit))}${confirmed ? " bestätigt" : ""}</span>`;
      }
      const added = excess - state.previousExcess;
      return `<span class="measurement-overrun" title="Mehrmenge über der vereinbarten Menge">+${esc(unitText(excess, position.unit))}</span>${state.previousExcess > 0n ? `<small class="measurement-overrun-note">davon +${esc(unitText(added, position.unit))} neu</small>` : ""}`;
    }
    return quantityText(state.open);
  }

  // Titel erscheinen nur, wenn darunter passende Positionen stehen.
  function renderNodes(nodes, depth) {
    let html = "";
    for (const node of nodes) {
      if (node.kind === "title") {
        const children = renderNodes(node.children, depth + 1);
        if (!children) continue;
        const typeBadge = TYPE_LABELS[node.effectiveType] ? ` <span class="status-badge measurement-type-badge">${TYPE_LABELS[node.effectiveType]}</span>` : "";
        const titleRemainder = canTakeRemainder() && allPositions(node.children).some((position) => positionState(position).remaining > 0n && positionState(position).entered === "")
          ? ` <button class="link-button measurement-remainder" type="button" data-take-title-remainder="${esc(titleKey(node))}">Restmengen dieses Titels übernehmen</button>` : "";
        html += `<tr class="measurement-title-row depth-${Math.min(depth, 4)}"><th colspan="${commercial() ? 9 : 7}" scope="rowgroup">${esc(node.number)} ${esc(node.name)}${typeBadge}${titleRemainder}</th></tr>${children}`;
      } else if (matches(node)) {
        html += positionRow(node);
      }
    }
    return html;
  }

  function renderSources() {
    const blocks = measurement.sources.map((source) => {
      const rows = renderNodes(source.nodes, 0);
      return `
        <section class="measurement-source">
          <h3>${esc(source.label)}</h3>
          ${rows ? `<div class="measurement-table-wrap"><table class="measurement-table">
            <thead><tr><th>Pos.</th><th>Leistung</th>${commercial() ? '<th class="m-num">EP</th>' : ""}<th class="m-num">Vereinbart</th><th class="m-num">Bisher</th>
              <th class="m-input">Dieses Aufmaß</th><th class="m-num">Gesamt</th><th class="m-num">Offen</th>${commercial() ? '<th class="m-num">Betrag</th>' : ""}</tr></thead>
            <tbody>${rows}</tbody></table></div>` : '<p class="empty-state">Keine Positionen entsprechen dem Filter.</p>'}
        </section>`;
    });
    if (measurement.orphanItems.length) {
      blocks.push(`<section class="measurement-source"><h3>Nicht mehr in der Auftragsgrundlage</h3><ul>${measurement.orphanItems
        .map((item) => `<li>${esc(item.number)} ${esc(item.shortText)}: ${quantityText(toUnits(item.quantity, 3))} ${esc(item.unit)}${commercial() ? ` · ${format.money(item.lineTotal)}` : ""}</li>`).join("")}</ul></section>`);
    }
    sourcesBox.innerHTML = blocks.join("") || '<p class="empty-state">Keine verbindlichen Positionen vorhanden.</p>';
    updateSummary();
  }

  function updateSummary() {
    const positions = allPositions();
    const entered = positions.filter((position) => positionState(position).current !== 0n).length;
    const overruns = positions.filter((position) => positionState(position).overrun).length;
    root.querySelector("[data-position-summary]").textContent = `${Calight.format.count(positions.length, "Position", "Positionen")} · ${entered} mit Menge in diesem Aufmaß${overruns ? ` · ${overruns} über der vereinbarten Menge` : ""}`;
  }

  function allPositions(nodes = measurement.sources.flatMap((source) => source.nodes)) {
    return nodes.flatMap((node) => (node.kind === "title" ? allPositions(node.children) : [node]));
  }

  const titleKey = (node) => `${node.number}|${node.name}`;
  function findTitle(key, nodes = measurement.sources.flatMap((source) => source.nodes)) {
    for (const node of nodes) {
      if (node.kind !== "title") continue;
      if (titleKey(node) === key) return node;
      const found = findTitle(key, node.children);
      if (found) return found;
    }
    return null;
  }

  /**
   * Live-Summen je Quelle während der Erfassung (Entwurf): gleiche Regeln wie der Server –
   * Betrag je Position kaufmännisch auf Cent, Nachlass/Aufschlag anteilig auf Normalpositionen.
   * Abgeschlossene Aufmaße zeigen die festgeschriebenen Summen.
   */
  function liveTotals() {
    if (measurement.status === "completed") return measurement.totals;
    const result = [];
    for (const source of measurement.sources) {
      let items = 0n;
      let adjustable = 0n;
      for (const position of allPositions(source.nodes)) {
        const state = positionState(position);
        if (!state.valid || state.current === 0n) continue;
        const cents = lineCents(state.current, position.unitPrice);
        items += cents;
        if (position.effectiveType === "normal") adjustable += cents;
      }
      if (items === 0n && adjustable === 0n && !allPositions(source.nodes).some((position) => positionState(position).current !== 0n)) continue;
      const subtotal = toUnits(source.adjustment?.subtotal || "0", 2);
      const signed = toUnits(source.adjustment?.signed || "0", 2);
      const adjustment = subtotal !== 0n && signed !== 0n ? roundDiv(adjustable * signed, subtotal) : 0n;
      result.push({ label: source.label, itemsTotal: fromUnits(items, 2), adjustmentAmount: fromUnits(adjustment, 2), netTotal: fromUnits(items + adjustment, 2) });
    }
    for (const item of measurement.orphanItems || []) {
      result.push({ label: `${item.number} (nicht mehr in der Grundlage)`, itemsTotal: item.lineTotal, adjustmentAmount: "0.00", netTotal: item.lineTotal });
    }
    return result;
  }

  /**
   * Kumulierter Stand zum Zeitpunkt dieses Aufmaßes (Server: nur vorher abgeschlossene Aufmaße zählen als „bisher“;
   * spätere Aufmaße ändern die Ansicht nicht). Nur für abgeschlossene Aufmaße mit kaufmännischer Berechtigung.
   */
  function cumulativeTable() {
    const c = measurement.cumulative;
    if (!c || measurement.status !== "completed") return "";
    return `<table class="measurement-totals measurement-cumulative"><caption>Kumulierter Stand des Auftrags</caption><tbody>
        <tr><th scope="row">Bisher abgeschlossene Aufmaße</th><td class="m-num">${format.money(c.previousNetTotal)}</td></tr>
        <tr><th scope="row">Dieses Aufmaß</th><td class="m-num">${format.money(c.currentNetTotal)}</td></tr>
        <tr class="is-total"><th scope="row">Kumuliert</th><td class="m-num"><strong>${format.money(c.cumulativeNetTotal)}</strong></td></tr>
        ${c.overrunValue !== null && Number(c.overrunValue) > 0 ? `<tr><th scope="row">davon Mehrmengen</th><td class="m-num measurement-overrun">${format.money(c.overrunValue)}</td></tr>` : ""}
      </tbody></table>`;
  }

  function renderTotals() {
    const card = root.querySelector("[data-totals-card]");
    const netField = root.querySelector("[data-net-total]")?.closest("div");
    if (card) card.hidden = !commercial();
    if (netField) netField.hidden = !commercial();
    if (!commercial()) return;
    const totals = liveTotals();
    const rows = totals.map((total) => `
      <tr><th scope="row">${esc(total.label)}</th><td class="m-num">${format.money(total.itemsTotal)}</td>
        <td class="m-num">${Number(total.adjustmentAmount) !== 0 ? format.money(total.adjustmentAmount) : "–"}</td><td class="m-num"><strong>${format.money(total.netTotal)}</strong></td></tr>`).join("");
    const sum = totals.reduce((cents, total) => cents + toUnits(total.netTotal, 2), 0n);
    root.querySelector("[data-totals]").innerHTML = totals.length
      ? `<div class="measurement-table-wrap"><table class="measurement-totals"><thead><tr><th>Grundlage</th><th class="m-num">Positionen</th><th class="m-num">Nachlass/Aufschlag</th><th class="m-num">Netto</th></tr></thead>
          <tbody>${rows}</tbody><tfoot><tr><th scope="row">Gesamt netto</th><td></td><td></td><td class="m-num"><strong>${moneyText(sum)}</strong></td></tr></tfoot></table></div>
          ${cumulativeTable()}
          ${dirty ? '<p class="muted">Vorschau der Summen; verbindlich berechnet beim Speichern bzw. Abschluss.</p>' : ""}`
      : '<p class="empty-state">Noch keine Mengen erfasst.</p>';
    root.querySelector("[data-net-total]").textContent = totals.length ? moneyText(sum) : "–";
  }

  function renderHeader() {
    const number = measurement.measurementNumber || "Entwurf";
    root.querySelector("[data-number]").textContent = number;
    root.querySelector("[data-title]").textContent = measurement.title;
    root.querySelector("[data-current-crumb]").textContent = number;
    root.querySelector("[data-order-crumb]").innerHTML = `<a href="${Calight.paths.order(measurement.orderId)}">${esc(measurement.orderNumber)}</a>`;
    root.querySelector("[data-order]").innerHTML = `<a href="${Calight.paths.order(measurement.orderId)}">${esc(measurement.orderNumber)} · ${esc(measurement.orderTitle)}</a>`;
    root.querySelector("[data-customer]").innerHTML = Calight.partnerLink("customer", measurement.customerId, measurement.customerName);
    document.title = `Aufmaß ${number} · ${measurement.orderNumber}`;
    const details = [
      measurement.correctedNumber ? `Korrektur zu ${esc(measurement.correctedNumber)}` : "",
      measurement.status === "completed" ? `abgeschlossen von ${esc(measurement.completedByName)} am ${format.dateTime(measurement.completedAt)}` : `erstellt von ${esc(measurement.creatorName)}`,
    ].filter(Boolean).join(" · ");
    root.querySelector("[data-status-line]").innerHTML = `<span class="status-badge status-measurement-${esc(measurement.status)}">${STATUS_LABELS[measurement.status]}</span><span>${details}</span>`;
    // Entfallene Leistung im Entwurf: Übergabe an das Büro (ohne Werte; Entscheidung beim Abschluss).
    const statusLine = root.querySelector("[data-status-line]");
    let resumptionHint = root.querySelector("[data-resumption-hint]");
    const hints = measurement.resumptionHints || [];
    if (hints.length && !resumptionHint) {
      resumptionHint = document.createElement("div");
      resumptionHint.className = "notice notice-warning measurement-resumption-hint";
      resumptionHint.dataset.resumptionHint = "";
      statusLine.after(resumptionHint);
    }
    if (resumptionHint) {
      resumptionHint.hidden = !hints.length;
      resumptionHint.innerHTML = hints.length ? `<strong>Als entfallen gekennzeichnete Leistung erfasst:</strong> ${hints.map((hint) => `${esc(hint.number)} ${esc(hint.shortText)}`).join(", ")}.
        Die Mengen bleiben erfasst; das Büro klärt die Wiederaufnahme beim Abschluss des Aufmaßes. Die Position erscheint dort im Handlungsbedarf des Auftrags.` : "";
    }

    // Alle Aktionen sitzen gemeinsam oben: Speichern sichert den Entwurf (weiter bearbeitbar),
    // Abschließen macht das Aufmaß nach Bestätigung verbindlich und unveränderlich.
    const actions = [];
    const more = [];
    if (editable()) actions.push('<button class="button button-light" type="button" data-save data-shortcut-save data-icon="save" title="Entwurf speichern, weiter bearbeitbar (Strg+S)">Entwurf speichern</button>');
    if (measurement.canComplete) actions.push('<button class="button" type="button" data-complete data-icon="clipboard-check" title="Aufmaß verbindlich abschließen">Abschließen …</button>');
    // PDF: abgeschlossene Aufmaße archiviert, Entwürfe nur als Vorschau mit Wasserzeichen.
    // Aufmaßnachweis ohne Preise für alle; das bewertete Aufmaß nur mit kaufmännischer Berechtigung.
    const preview = measurement.status === "completed" ? "" : " (Vorschau)";
    actions.push(`<a class="button button-light" href="/api/measurements/${encodeURIComponent(measurement.id)}/proof-pdf" target="_blank" rel="noopener" data-icon="file-down">Aufmaßnachweis${preview}</a>`);
    if (commercial()) actions.push(`<a class="button button-light" href="/api/measurements/${encodeURIComponent(measurement.id)}/pdf" target="_blank" rel="noopener" data-icon="file-down">Bewertetes Aufmaß${preview}</a>`);
    // Seltene und destruktive Aktionen wie beim Rapport unter „Weitere Aktionen“.
    if (measurement.canCorrect) more.push('<button type="button" data-correct data-icon="copy">Korrekturaufmaß anlegen</button>');
    if (measurement.canEdit) more.push('<button type="button" data-delete data-icon="trash">Entwurf löschen</button>');
    // Eine einzelne weitere Aktion steht direkt als Schaltfläche da; erst ab zwei Aktionen gibt es das Menü.
    if (more.length === 1) actions.push(more[0].replace("<button ", '<button class="button button-light" '));
    else if (more.length) actions.push(`<details class="context-menu"><summary class="button button-light" data-icon="menu">Weitere Aktionen</summary><div class="context-menu-panel">${more.join("")}</div></details>`);
    root.querySelector("[data-actions]").innerHTML = actions.join("");

    for (const name of ["title", "measurementDate", "serviceFrom", "serviceTo", "notes"]) {
      headForm.elements[name].value = measurement[name] ?? "";
      headForm.elements[name].disabled = !editable();
    }
    // Nicht bearbeitbar (abgeschlossen bzw. ohne Schreibrecht): Dokumentansicht statt gesperrtem Formular.
    // Bezeichnung steht im Kopf; Leistungszeitraum und Bemerkungen nur, wenn vorhanden.
    const meta = root.querySelector("[data-document-meta]");
    headForm.hidden = !editable();
    if (meta) {
      // Aufmaßdatum, Leistungszeitraum und Korrekturbezug stehen im Kopf; die Karte bleibt nur für Bemerkungen.
      const period = measurement.serviceFrom
        ? (measurement.serviceTo && measurement.serviceTo !== measurement.serviceFrom ? `${format.date(measurement.serviceFrom)} – ${format.date(measurement.serviceTo)}` : format.date(measurement.serviceFrom))
        : "";
      const facts = root.querySelector("[data-net-total]")?.closest("dl");
      facts?.querySelectorAll("[data-head-fact]").forEach((node) => node.remove());
      if (facts && !editable()) {
        facts.insertAdjacentHTML("beforeend", `<div data-head-fact><dt>Aufmaßdatum</dt><dd>${esc(format.date(measurement.measurementDate))}</dd></div>
          ${period ? `<div data-head-fact><dt>Leistungszeitraum</dt><dd>${esc(period)}</dd></div>` : ""}
          ${measurement.correctedNumber ? `<div data-head-fact><dt>Korrektur zu</dt><dd>${esc(measurement.correctedNumber)}</dd></div>` : ""}`);
      }
      meta.hidden = editable() || !measurement.notes;
      meta.innerHTML = measurement.notes ? `<div class="measurement-meta-notes"><span class="field-label">Bemerkungen</span><p>${esc(measurement.notes)}</p></div>` : "";
    }
    const takeAll = root.querySelector("[data-take-all-remainders]");
    if (takeAll) takeAll.hidden = !canTakeRemainder();
    root.querySelector("[data-hint]").textContent = editable()
      ? (measurement.correctionOfId
        ? "Korrekturaufmaß: Erfassen Sie nur die Differenz; negative Mengen verringern die bisher aufgemessene Menge."
        : "Erfassen Sie nur die in diesem Aufmaß zusätzlich ausgeführte Menge. Bisherige Mengen aus abgeschlossenen Aufmaßen werden automatisch berücksichtigt.")
      : "Abgeschlossene Aufmaße sind unveränderlich. Korrekturen werden als neues Korrekturaufmaß erfasst.";
  }

  /**
   * Kaufmännischer Stand eines abgeschlossenen Aufmaßes (Phase 5.5.2): nur mit Abrechnungsrecht; ohne
   * Berechtigung bzw. bei Regieaufträgen bleibt der Bereich leer. Korrekturen werden beim Ursprung abgerechnet.
   */
  async function renderBillingState() {
    const meta = root.querySelector("[data-document-meta]");
    if (!meta || measurement.status !== "completed") return;
    let data;
    try {
      data = await api(`/api/billings/order/${encodeURIComponent(measurement.orderId)}/services`);
    } catch {
      return;
    }
    const rootId = measurement.correctionRootId || measurement.correctionOfId || measurement.id;
    const state = data.measurements.find((entry) => entry.id === rootId);
    if (!state) return;
    root.querySelector("[data-measurement-billing]")?.remove();
    const own = rootId === measurement.id;
    // Eigene Box „Abrechnung“ (Phase 5.5.2.3): Stand, Kennzahlen und Einstieg in den Abrechnungsreiter des Auftrags.
    const action = own && data.permissions.create && state.hasAvailable
      ? `<div class="section-actions"><button class="button" type="button" data-services-open data-services-order="${esc(measurement.orderId)}" data-services-measurement="${esc(rootId)}" data-icon="badge-euro">Abrechnen</button></div>` : "";
    const S = globalThis.CalightServicesModel?.billingStage;
    const stage = S ? S({ billable: state.billableValue ?? state.netTotal, billed: state.billedValue, reserved: state.reservedValue, available: state.availableValue, waived: state.waivedValue })
      : { key: "none", label: state.billingStateLabel, detail: "" };
    const kpi = (label, value, total = false) => `<div class="order-kpi${total ? " is-total" : ""}"><span class="order-kpi-label">${esc(label)}</span><strong class="order-kpi-value">${esc(format.money(value))}</strong></div>`;
    const body = own
      ? `<div class="order-ledger kpis-4 billing-kpis">${kpi("Gesamt netto", state.billableValue ?? state.netTotal)}${kpi("Abgerechnet", state.billedValue)}${kpi("Vorbereitet", state.reservedValue)}${kpi("Verfügbar", state.availableValue, true)}</div>`
      : `<p class="muted">Korrekturen werden beim Ursprungsaufmaß ${esc(state.number)} abgerechnet.</p>`;
    meta.closest("section, .card")?.insertAdjacentHTML("afterend", `<section class="card measurement-billing-card" data-measurement-billing>
      <div class="section-heading"><h2><span class="section-icon" data-icon="badge-euro" aria-hidden="true"></span>Abrechnung</h2>
        <span class="status-badge status-stage-${esc(stage.key)}"${stage.detail ? ` title="${esc(stage.detail)}"` : ""}>${esc(stage.label)}</span>${action}</div>
      ${body}
      ${state.hints.length ? `<p class="measurement-billing-hints">${state.hints.map((hint) => `<span class="measurement-billing-hint is-${esc(hint.key)}">${esc(hint.label)}</span>`).join("")}</p>` : ""}
    </section>`);
  }

  function render() {
    renderHeader();
    renderSources();
    renderTotals();
  }

  function setDirty(value) {
    dirty = value;
    root.querySelector("[data-dirty-hint]").hidden = !dirty;
  }

  async function load() {
    measurement = await api(`/api/measurements/${encodeURIComponent(root.dataset.id)}`);
    quantities = {};
    for (const position of allPositions()) if (position.quantity !== "") quantities[position.key] = position.quantity;
    // Abgeschlossene Aufmaße zeigen zunächst nur ihre eigenen Positionen (umschaltbar auf alle Vertragspositionen).
    if (!filterInitialized) { filterInitialized = true; if (measurement.status === "completed") filter.value = "entered"; }
    setDirty(false);
    render();
    renderBillingState();
  }

  // ---------------------------------------------------------------------------
  // Bearbeitung
  // ---------------------------------------------------------------------------
  sourcesBox.addEventListener("input", (event) => {
    const input = event.target.closest("[data-quantity]");
    if (!input) return;
    quantities[input.dataset.quantity] = input.value.trim();
    setDirty(true);
    // Nur die berechneten Zellen der Zeile aktualisieren, damit der Fokus erhalten bleibt.
    const position = allPositions().find((item) => item.key === input.dataset.quantity);
    const row = input.closest("tr");
    const state = positionState(position);
    input.classList.toggle("is-invalid", !state.valid);
    input.setAttribute("aria-invalid", String(!state.valid));
    row.classList.toggle("is-overrun", state.overrun);
    row.classList.toggle("has-quantity", state.current !== 0n);
    row.querySelector('[data-cell="total"]').textContent = quantityText(state.total);
    row.querySelector('[data-cell="open"]').innerHTML = openText(state, position);
    const valueCell = row.querySelector('[data-cell="value"]');
    if (valueCell) valueCell.textContent = moneyText(lineCents(state.current, position.unitPrice));
    updateSummary();
    renderTotals();
  });

  sourcesBox.addEventListener("click", (event) => {
    const single = event.target.closest("[data-take-remainder]");
    if (single) {
      takeRemainder(allPositions().filter((position) => position.key === single.dataset.takeRemainder));
      sourcesBox.querySelector(`[data-quantity="${CSS.escape(single.dataset.takeRemainder)}"]`)?.focus();
      return;
    }
    const title = event.target.closest("[data-take-title-remainder]");
    if (title) {
      const node = findTitle(title.dataset.takeTitleRemainder);
      if (node) takeRemainder(allPositions(node.children));
    }
  });
  root.querySelector("[data-take-all-remainders]")?.addEventListener("click", async () => {
    const confirmed = await CalightModal.confirm({
      title: "Alle Restmengen übernehmen",
      content: "Für alle Positionen ohne eingetragene Menge wird die noch offene vereinbarte Restmenge übernommen. Bereits eingetragene Mengen bleiben unverändert; Mehrmengen entstehen dadurch nicht.",
      confirmLabel: "Restmengen übernehmen",
    });
    if (confirmed) takeRemainder(allPositions());
  });

  // Enter springt zur nächsten Mengeneingabe (schnelle Erfassung, auch mobil).
  sourcesBox.addEventListener("keydown", (event) => {
    if (event.key !== "Enter" || !event.target.matches("[data-quantity]")) return;
    event.preventDefault();
    const inputs = [...sourcesBox.querySelectorAll("[data-quantity]")];
    inputs[inputs.indexOf(event.target) + 1]?.focus();
  });

  headForm.addEventListener("input", () => setDirty(true));
  search.addEventListener("input", renderSources);
  filter.addEventListener("change", renderSources);

  function payload() {
    const items = Object.entries(quantities)
      .filter(([, value]) => value !== "")
      .map(([key, value]) => ({ key, quantity: value.replace(",", ".") }));
    return {
      version: measurement.version,
      title: headForm.elements.title.value.trim(),
      measurementDate: headForm.elements.measurementDate.value,
      serviceFrom: headForm.elements.serviceFrom.value,
      serviceTo: headForm.elements.serviceTo.value,
      notes: headForm.elements.notes.value.trim(),
      items,
    };
  }

  async function save({ silent = false } = {}) {
    if (!headForm.reportValidity()) return false;
    const invalid = allPositions().find((position) => !positionState(position).valid);
    if (invalid) {
      notify(message, `Position ${invalid.number}: Bitte eine Zahl mit höchstens drei Nachkommastellen eingeben.`);
      sourcesBox.querySelector(`[data-quantity="${CSS.escape(invalid.key)}"]`)?.focus();
      return false;
    }
    measurement = await api(`/api/measurements/${encodeURIComponent(measurement.id)}`, { method: "PUT", body: payload() });
    setDirty(false);
    render();
    if (!silent) notify(message, "Aufmaß wurde gespeichert.", "success");
    return true;
  }

  async function run(button, operation) {
    if (busy) return;
    busy = true;
    if (button) button.disabled = true;
    try {
      await operation();
    } catch (exception) {
      notify(message, exception.message);
    } finally {
      busy = false;
      if (button?.isConnected) button.disabled = false;
    }
  }

  async function complete(confirmOverrun = false, confirmResumption = false, confirmOverbilling = false) {
    const response = await fetch(`/api/measurements/${encodeURIComponent(measurement.id)}/complete`, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": root.dataset.csrf },
      body: JSON.stringify({ version: measurement.version, confirmOverrun, confirmResumption, confirmOverbilling }),
    });
    const result = await response.json().catch(() => ({}));
    if (response.status === 409 && (result.data?.overruns || result.data?.resumptions || result.data?.overbilling)) return result.data;
    if (!response.ok) throw new Error((result.details || [result.error || "Abschluss fehlgeschlagen."]).join(" "));
    return result.data;
  }

  /**
   * Abschlussdialog: Zusammenfassung und – falls vorhanden – alle Positionen, deren
   * Gesamtmenge die vereinbarte Menge übersteigt. Überschreitungen müssen ausdrücklich
   * per Häkchen bestätigt werden.
   */
  function confirmCompletion(overruns) {
    const positions = allPositions().filter((position) => positionState(position).current !== 0n).length;
    const sum = liveTotals().reduce((cents, total) => cents + toUnits(total.netTotal, 2), 0n);
    const form = document.createElement("form");
    form.className = "form-stack";
    form.innerHTML = `
      <p>Nach dem Abschluss erhält das Aufmaß eine Nummer und ist <strong>unveränderlich</strong>. Spätere Korrekturen sind nur über ein Korrekturaufmaß möglich.</p>
      <dl class="measurement-complete-summary">
        <div><dt>Positionen mit Menge</dt><dd>${positions}</dd></div>
        <div><dt>Nettosumme</dt><dd>${moneyText(sum)}</dd></div>
      </dl>
      ${overruns.length ? `
        <div class="notice notice-warning">
          <strong>${overruns.length === 1 ? "1 Position erhält" : `${overruns.length} Positionen erhalten`} eine neue bzw. erhöhte Mehrmenge.</strong>
          Bitte prüfen, ob es sich um Mengenabweichungen der vereinbarten Leistung handelt. Zusätzliche Leistungen gehören in einen Nachtrag. Bereits bestätigte Mehrmengen früherer Aufmaße sind hier nicht erneut aufgeführt.
        </div>
        <ul class="measurement-overrun-list">${overruns.map((item) => `<li><strong>${esc(item.number)} ${esc(item.shortText)}</strong><br>
          vereinbart ${esc(unitText(toUnits(item.agreed, 3), item.unit))} · gesamt ${esc(unitText(toUnits(item.total, 3), item.unit))} ·
          <span class="measurement-overrun">+${esc(unitText(toUnits(item.excess, 3), item.unit))}</span>${item.previousExcess && toUnits(item.previousExcess, 3) > 0n ? ` <small>(bisher bestätigt +${esc(unitText(toUnits(item.previousExcess, 3), item.unit))}, neu +${esc(unitText(toUnits(item.newExcess, 3), item.unit))})</small>` : ""}</li>`).join("")}</ul>
        <label class="check-inline"><input type="checkbox" name="confirmOverrun" required> Ich habe die Mengenüberschreitungen geprüft und bestätige sie.</label>` : ""}`;
    return CalightModal.open({
      title: "Aufmaß abschließen",
      content: form,
      actions: [
        { label: "Abbrechen", value: false },
        { label: overruns.length ? "Bestätigen und abschließen" : "Verbindlich abschließen", value: true, primary: true, validate: true },
      ],
      initialFocus: overruns.length ? '[name="confirmOverrun"]' : "[data-modal-primary]",
    });
  }

  /**
   * Wiederaufnahme (Mengenentscheidungen): Das Aufmaß führt Leistung aus, die kaufmännisch als
   * entfallen entschieden wurde. Bestätigung legt eine neue Entscheidung an; ohne Abrechnungsrecht
   * bleibt nur der Hinweis an das Büro.
   */
  async function confirmResumption(resumptions, canDecide) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.innerHTML = `
      <div class="notice notice-warning"><strong>${resumptions.length === 1 ? "1 Position wurde" : `${resumptions.length} Positionen wurden`} als entfallen entschieden und wird mit diesem Aufmaß doch ausgeführt.</strong></div>
      <ul class="measurement-overrun-list">${resumptions.map((item) => `<li><strong>${esc(item.number)} ${esc(item.shortText)}</strong><br>
        bisher „${esc(item.label)}“ (${esc(unitText(toUnits(item.omittedQuantity, 3), item.unit))}) · danach noch offen ${esc(unitText(toUnits(item.remainingQuantity, 3), item.unit))}</li>`).join("")}</ul>
      ${canDecide
        ? '<p>Mit der Bestätigung wird die Entfallsentscheidung auf den noch offenen Rest verringert bzw. aufgehoben (neuer Eintrag im Verlauf).</p><label class="check-inline"><input type="checkbox" name="confirmResumption" required> Ich bestätige die Wiederaufnahme der Leistung.</label>'
        : "<p>Die Wiederaufnahme bestätigt ein Benutzer mit Abrechnungsrechten. Bitte das Büro informieren; das Aufmaß bleibt bis dahin ein Entwurf.</p>"}`;
    return CalightModal.open({
      title: "Wiederaufnahme entfallener Leistung",
      content: form,
      actions: canDecide
        ? [{ label: "Abbrechen", value: false }, { label: "Bestätigen und abschließen", value: true, primary: true, validate: true }]
        : [{ label: "Schließen", value: false, primary: true }],
      initialFocus: canDecide ? '[name="confirmResumption"]' : "[data-modal-primary]",
    });
  }

  /**
   * Korrektur unter bereits abgerechnete Mengen: zulässig nach Bestätigung; es entsteht eine
   * Überabrechnung mit Handlungsbedarf, erfasste Rechnungen bleiben unverändert.
   */
  function confirmOverbilling(items) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.innerHTML = `
      <div class="notice notice-warning"><strong>Das Aufmaß senkt Mengen, die bereits abgerechnet sind.</strong></div>
      <ul class="measurement-overrun-list">${items.map((item) => `<li><strong>${esc(item.number)} ${esc(item.shortText)}</strong><br>
        ausgeführt danach ${esc(unitText(toUnits(item.executedQuantity, 3), item.unit))} · abgerechnet ${esc(unitText(toUnits(item.billedQuantity, 3), item.unit))} ·
        <span class="measurement-overrun">Überabrechnung ${esc(unitText(toUnits(item.overbilledQuantity, 3), item.unit))}</span></li>`).join("")}</ul>
      <p>Erfasste Rechnungen werden nicht automatisch geändert. Die Überabrechnung erscheint im Handlungsbedarf des Auftrags und wird über eine Rechnungskorrektur geklärt.</p>
      <label class="check-inline"><input type="checkbox" name="confirmOverbilling" required> Ich bestätige die Korrektur unter die abgerechnete Menge.</label>`;
    return CalightModal.open({
      title: "Korrektur bereits abgerechneter Mengen",
      content: form,
      actions: [{ label: "Abbrechen", value: false }, { label: "Bestätigen und abschließen", value: true, primary: true, validate: true }],
      initialFocus: '[name="confirmOverbilling"]',
    });
  }

  root.querySelector("[data-actions]").addEventListener("click", (event) => {
    const button = event.target.closest("button");
    if (!button) return;
    if (button.matches("[data-save]")) {
      run(button, () => save());
    } else if (button.matches("[data-complete]")) {
      run(button, async () => {
        // Ungespeicherte Mengen zuerst sichern, damit Dialog und Abschluss denselben Stand zeigen.
        if (dirty && !(await save({ silent: true }))) return;
        let overruns = measurement.overruns;
        for (let attempt = 0; attempt < 2; attempt++) {
          if (!(await confirmCompletion(overruns))) return;
          let result = await complete(overruns.length > 0);
          if (!result.completed && result.resumptions?.length) {
            if (!(await confirmResumption(result.resumptions, result.canDecide === true))) return;
            result = await complete(overruns.length > 0, true);
          }
          if (!result.completed && result.overbilling?.length) {
            if (!(await confirmOverbilling(result.overbilling))) return;
            result = await complete(overruns.length > 0, true, true);
          }
          if (result.completed) {
            measurement = result.measurement;
            render();
            notify(message, `Aufmaß ${measurement.measurementNumber} wurde abgeschlossen.`, "success");
            return;
          }
          // Zwischenzeitlich abgeschlossene Aufmaße haben neue Überschreitungen ergeben.
          await load();
          overruns = result.overruns || [];
          notify(message, "Ein anderes Aufmaß wurde zwischenzeitlich abgeschlossen. Bitte die aktualisierten Überschreitungen prüfen.", "warning");
        }
      });
    } else if (button.matches("[data-delete]")) {
      run(button, async () => {
        const confirmed = await CalightModal.confirm({ title: "Entwurf löschen", content: "Der Aufmaßentwurf und seine Mengen werden endgültig gelöscht.", confirmLabel: "Löschen", danger: true });
        if (!confirmed) return;
        await api(`/api/measurements/${encodeURIComponent(measurement.id)}`, { method: "DELETE", body: { version: measurement.version } });
        setDirty(false);
        location.assign(Calight.paths.order(measurement.orderId));
      });
    } else if (button.matches("[data-correct]")) {
      run(button, async () => {
        const created = await api("/api/measurements", { method: "POST", body: { correctionOf: measurement.id } });
        location.assign(Calight.paths.measurement(created.id));
      });
    }
  });

  window.addEventListener("beforeunload", (event) => {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = "";
  });

  load().catch((exception) => notify(message, exception.message));
})();
