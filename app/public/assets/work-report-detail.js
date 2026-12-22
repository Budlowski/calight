// Rapport: Leistungsnachweis (Monteur) und davon getrennte kaufmännische Bearbeitung (Büro).
(() => {
  "use strict";

  const root = document.querySelector("#work-report-detail");
  if (!root) return;

  const { esc, api, format, notify, exact } = Calight;
  const message = root.querySelector("[data-message]");
  const proofForm = root.querySelector("[data-proof]");
  const laborBox = root.querySelector("[data-labor]");
  const materialBox = root.querySelector("[data-materials]");
  const billingSection = root.querySelector("[data-billing-section]");
  const billingBox = root.querySelector("[data-billing]");
  // Meldungen zur kaufmännischen Bearbeitung erscheinen im Abschnitt selbst,
  // weil die Kopfmeldung beim Arbeiten an den Positionen außer Sicht ist.
  const billingMessage = root.querySelector("[data-billing-message]");
  const notifyBilling = (text, type) => {
    message.hidden = true;
    notify(billingMessage, text, type);
    billingMessage.scrollIntoView({ block: "nearest", behavior: "smooth" });
  };
  const catalogSearch = root.querySelector("[data-catalog-search]");
  const catalogResults = root.querySelector("[data-catalog-results]");
  const STATUS_LABELS = { draft: "Entwurf", submitted: "Eingereicht", processed: "Bewertet" };
  const METHOD_LABELS = { on_site: "vor Ort", later: "nachträglich" };
  // Nachweisarten der Kundenbestätigung; „manuell“ hat ausdrücklich keinen Unterschriftsnachweis.
  const KIND_LABELS = { signature: "Digital unterschrieben", returned_document: "Unterschriebenes Dokument zurückerhalten", manual: "Manuell dokumentiert (ohne Nachweis)" };
  const OTHER = "__other";

  let report = null;
  let reference = { employees: [], laborGroups: [], orders: [] };
  let labor = [];
  let materials = [];
  let billing = [];
  let proofDirty = false;
  let billingDirty = false;
  let busy = false;

  const editableProof = () => report?.status === "draft" && report.canEdit;
  const editableBilling = () => !Calight.moduleReadOnly && report?.canProcess && report.status === "submitted";
  const decimal = (value) => String(value ?? "").trim().replace(",", ".");
  const display = (value, digits) => format.number(Number(value || 0), digits);
  const lineTotal = (item) => (exact.DECIMAL_PATTERN.test(decimal(item.quantity)) && exact.DECIMAL_PATTERN.test(decimal(item.unitPrice))
    ? exact.lineCents(exact.toUnits(decimal(item.quantity), 3), decimal(item.unitPrice))
    : 0n);
  const money = (cents) => format.money(exact.fromUnits(cents, 2));
  // Phase 5.4: abrechenbarer Anteil je Position (Abrechnungsart „Nach Aufwand“/„Pauschal“, sonst 0).
  const BILLABLE_MODES = ["effort", "flat"];
  const reportMode = () => report?.billingMode || "effort";
  const billableTotal = (item) => {
    if (!BILLABLE_MODES.includes(item.billingMode || reportMode())) return 0n;
    const quantity = decimal(item.billableQuantity) !== "" ? decimal(item.billableQuantity) : decimal(item.quantity);
    return exact.DECIMAL_PATTERN.test(quantity) && exact.DECIMAL_PATTERN.test(decimal(item.unitPrice))
      ? exact.lineCents(exact.toUnits(quantity, 3), decimal(item.unitPrice)) : 0n;
  };
  let billingState = null;
  // Eingabewerte ohne überflüssige Nachkommanullen anzeigen: "3.500" -> "3,5", "10.000" -> "10".
  const inputValue = (value) => String(value ?? "").replace(/(\.\d*?)0+$/, "$1").replace(/\.$/, "").replace(".", ",");

  function setDirty(kind, value) {
    if (kind === "proof") proofDirty = value;
    else billingDirty = value;
    root.querySelector("[data-dirty-hint]").hidden = !proofDirty;
    root.querySelector("[data-billing-dirty-hint]").hidden = !billingDirty;
  }

  // ---------------------------------------------------------------------------
  // Leistungsnachweis
  // ---------------------------------------------------------------------------
  function employeeSelect(row) {
    const known = reference.employees.some((employee) => employee.id === row.employeeId);
    const options = reference.employees.map((employee) => `<option value="${esc(employee.id)}"${employee.id === row.employeeId ? " selected" : ""}>${esc(employee.name)}</option>`);
    // Bereits erfasste, inzwischen inaktive Mitarbeiter bleiben lesbar.
    if (row.employeeId && !known) options.push(`<option value="${esc(row.employeeId)}" selected>${esc(row.workerName)}</option>`);
    const other = !row.employeeId && row.workerName !== undefined && row.workerName !== "";
    return `<select data-field="employeeId"><option value="">Mitarbeiter wählen …</option>${options.join("")}<option value="${OTHER}"${other ? " selected" : ""}>Andere Person …</option></select>`;
  }

  /** Stabil nach Leistungsdatum ordnen (innerhalb eines Tages bleibt die erfasste Reihenfolge). */
  const byDate = (rows) => rows.map((row, index) => ({ row, index }))
    .sort((a, b) => (a.row.workDate || "").localeCompare(b.row.workDate || "") || a.index - b.index).map((item) => item.row);
  const today = () => {
    const now = new Date();
    return new Date(now - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  };

  function renderLabor() {
    if (!editableProof()) {
      laborBox.innerHTML = labor.length
        ? `<ul class="work-report-readonly">${byDate(labor).map((row) => `<li>${row.workDate ? `<span class="work-report-date">${format.date(row.workDate)}</span> ` : ""}<strong>${display(row.hours, 2)} h</strong> ${esc(row.workerName)}${row.laborItemName ? ` · ${esc(row.laborItemName)}` : ""}${row.activity ? `<br><span class="muted">${esc(row.activity)}</span>` : ""}</li>`).join("")}</ul>`
        : '<p class="empty-state">Keine Arbeitsstunden erfasst.</p>';
    } else {
      laborBox.innerHTML = labor.map((row, index) => `
        <div class="work-report-row work-report-labor-row" data-index="${index}">
          <label><span class="field-label">Datum</span><input data-field="workDate" type="date" required value="${esc(row.workDate || "")}"></label>
          <label><span class="field-label">Mitarbeiter</span>${employeeSelect(row)}</label>
          <label${row.employeeId || !row.custom ? " hidden" : ""} data-custom-name><span class="field-label">Name</span><input data-field="workerName" maxlength="150" value="${esc(row.employeeId ? "" : row.workerName)}"></label>
          <label><span class="field-label">Stunden</span><input data-field="hours" inputmode="decimal" autocomplete="off" value="${esc(inputValue(row.hours))}" placeholder="z. B. 3,5"></label>
          <label><span class="field-label">Tätigkeitsart (optional)</span><select data-field="laborItemId"><option value="">–</option>${reference.laborGroups
            .map((group) => `<option value="${esc(group.id)}"${group.id === row.laborItemId ? " selected" : ""}>${esc(group.name)}</option>`).join("")}</select></label>
          <label class="work-report-wide"><span class="field-label">Tätigkeit (optional)</span><input data-field="activity" maxlength="500" value="${esc(row.activity || "")}"></label>
          <button class="icon-button icon-button-danger" type="button" data-remove-row="labor" data-icon="trash" title="Zeile entfernen" aria-label="Stundenzeile entfernen"></button>
        </div>`).join("") || '<p class="empty-state">Noch keine Stunden erfasst.</p>';
    }
    const total = labor.reduce((sum, row) => sum + (exact.DECIMAL_PATTERN.test(decimal(row.hours)) ? exact.toUnits(decimal(row.hours), 3) : 0n), 0n);
    root.querySelector("[data-hours-summary]").textContent = `${display(exact.fromUnits(total, 3), 2)} Stunden`;
  }

  const quantityText = (value) => display(value, 3).replace(/,?0+$/, "");

  function renderMaterials() {
    if (!editableProof()) {
      materialBox.innerHTML = materials.length
        ? `<ul class="work-report-readonly">${materials.map((row) => `<li><strong>${quantityText(row.quantity)} ${esc(row.unit)}</strong> ${esc(row.description)}</li>`).join("")}</ul>`
        : '<p class="empty-state">Kein Material erfasst.</p>';
      return;
    }
    if (!materials.length) {
      materialBox.innerHTML = '<p class="empty-state">Noch kein Material erfasst.</p>';
      return;
    }
    materialBox.innerHTML = materials.map((row, index) => `
      <div class="work-report-row work-report-material-row" data-index="${index}">
        <label><span class="field-label">Menge</span><input data-field="quantity" inputmode="decimal" autocomplete="off" value="${esc(inputValue(row.quantity))}"></label>
        <label><span class="field-label">Einheit</span><input data-field="unit" maxlength="20" list="work-report-units" value="${esc(row.unit || "")}"></label>
        <label class="work-report-wide"><span class="field-label">Bezeichnung</span><input data-field="description" maxlength="500" value="${esc(row.description || "")}"></label>
        <button class="icon-button icon-button-danger" type="button" data-remove-row="material" data-icon="trash" title="Zeile entfernen" aria-label="Materialzeile entfernen"></button>
      </div>`).join("")
      + '<datalist id="work-report-units"><option value="Stk."><option value="m"><option value="psch"><option value="h"><option value="km"><option value="kg"></datalist>';
  }

  function readProofRow(kind, element) {
    const index = Number(element.closest("[data-index]").dataset.index);
    return { rows: kind === "labor" ? labor : materials, index };
  }

  proofForm.addEventListener("input", (event) => {
    setDirty("proof", true);
    const field = event.target.dataset.field;
    const rowElement = event.target.closest("[data-index]");
    if (!field || !rowElement) return;
    const kind = rowElement.classList.contains("work-report-labor-row") ? "labor" : "material";
    const { rows, index } = readProofRow(kind, event.target);
    rows[index][field] = event.target.value;
    if (field === "hours") renderHoursOnly();
  });
  proofForm.addEventListener("change", (event) => {
    if (event.target.dataset.field !== "employeeId") return;
    const { index } = readProofRow("labor", event.target);
    const value = event.target.value;
    labor[index].custom = value === OTHER;
    labor[index].employeeId = value === OTHER ? "" : value;
    if (value !== OTHER) labor[index].workerName = "";
    const nameField = event.target.closest("[data-index]").querySelector("[data-custom-name]");
    nameField.hidden = value !== OTHER;
    if (value === OTHER) nameField.querySelector("input").focus();
    setDirty("proof", true);
  });
  proofForm.addEventListener("click", (event) => {
    const button = event.target.closest("[data-remove-row]");
    if (!button) return;
    const kind = button.dataset.removeRow;
    const { rows, index } = readProofRow(kind, button);
    rows.splice(index, 1);
    setDirty("proof", true);
    kind === "labor" ? renderLabor() : renderMaterials();
  });
  function renderHoursOnly() {
    const total = labor.reduce((sum, row) => sum + (exact.DECIMAL_PATTERN.test(decimal(row.hours)) ? exact.toUnits(decimal(row.hours), 3) : 0n), 0n);
    root.querySelector("[data-hours-summary]").textContent = `${display(exact.fromUnits(total, 3), 2)} Stunden`;
  }
  root.querySelector("[data-add-labor]").addEventListener("click", () => {
    // Ist nur ein Mitarbeiter verfügbar oder der Benutzer selbst als Mitarbeiter erkennbar, vorbelegen.
    // Datum vorbelegen: Datum der vorherigen Position, sonst heute.
    const previous = labor[labor.length - 1];
    labor.push({ workDate: previous?.workDate || today(), employeeId: (reference.ownEmployeeId && !labor.some((row) => row.employeeId === reference.ownEmployeeId) ? reference.ownEmployeeId : "") || (reference.employees.length === 1 ? reference.employees[0].id : ""), workerName: "", hours: "", laborItemId: "", activity: "" });
    setDirty("proof", true);
    renderLabor();
    laborBox.querySelector(".work-report-labor-row:last-child select")?.focus();
  });
  root.querySelector("[data-add-material]").addEventListener("click", () => {
    materials.push({ quantity: "1", unit: "Stk.", description: "" });
    setDirty("proof", true);
    renderMaterials();
    materialBox.querySelector(".work-report-material-row:last-child [data-field='description']")?.focus();
  });

  function proofPayload() {
    return {
      version: report.version,
      contactPerson: proofForm.elements.contactPerson.value.trim(),
      contactPersonId: proofForm.elements.contactPersonId.value,
      workLocation: proofForm.elements.workLocation.value.trim(),
      description: proofForm.elements.description.value.trim(),
      notes: proofForm.elements.notes.value.trim(),
      // Die ID hält die Position stabil – und damit ihre zentrale Zeitbuchung mit ergänzten Uhrzeiten.
      labor: labor.map((row) => ({ id: row.id || "", workDate: row.workDate || "", employeeId: row.employeeId || "", workerName: row.employeeId ? "" : (row.workerName || "").trim(), hours: decimal(row.hours), laborItemId: row.laborItemId || "", activity: (row.activity || "").trim() })),
      materials: materials.map((row) => ({ quantity: decimal(row.quantity), unit: (row.unit || "").trim(), description: (row.description || "").trim() })),
    };
  }

  // ---------------------------------------------------------------------------
  // Leistungsbewertung (früher „Kaufmännische Bearbeitung“)
  // ---------------------------------------------------------------------------
  function renderBilling() {
    // Leistungsbewertung (früher „Kaufmännische Bearbeitung“) nur in der Büroansicht (mobil keine Bürofreigaben).
    billingSection.hidden = Calight.ui === "mobile" || !report.canProcess || report.status === "draft";
    if (billingSection.hidden) return;
    const editable = editableBilling();
    root.querySelector("[data-billing-tools]").hidden = !editable;
    root.querySelector("[data-catalog-box]").hidden = !editable;
    const types = report.billingTypes || {};
    const modes = report.billingModes || {};
    const modeOptions = (selected, inherit) => `${inherit ? `<option value="">wie Rapport (${esc(modes[reportMode()] || "")})</option>` : ""}${Object.entries(modes)
      .map(([value, label]) => `<option value="${value}"${value === selected ? " selected" : ""}>${esc(label)}</option>`).join("")}`;
    root.querySelector("[data-report-mode]").innerHTML = editable
      ? `<label><span class="field-label">Abrechnungsart (Vorgabe für alle Positionen)</span><select data-report-mode-select>${modeOptions(reportMode(), false)}</select></label>`
      : `<span class="muted">Abrechnungsart: ${esc(modes[reportMode()] || "Nach Aufwand")}</span>`;
    if (!billing.length) {
      billingBox.innerHTML = '<p class="empty-state">Noch keine Abrechnungspositionen. Übernehmen Sie den Leistungsnachweis oder fügen Sie Positionen hinzu.</p>';
    } else {
      // Kompakte Tabelle (Phase 5.5.2.2): gleiche Spalten für Bearbeitung und Leseansicht.
      const head = `<colgroup><col class="wr-col-type"><col><col class="wr-col-qty"><col class="wr-col-unit"><col class="wr-col-price"><col class="wr-col-mode"><col class="wr-col-qty"><col class="wr-col-total">${editable ? '<col class="wr-col-actions">' : ""}</colgroup>
        <thead><tr><th>Art</th><th>Bezeichnung</th><th class="m-num">Menge</th><th>Einheit</th><th class="m-num">EP</th><th>Abrechnungsart</th><th class="m-num">Abrechenbare Menge</th><th class="m-num">Gesamt netto</th>${editable ? '<th><span class="visually-hidden">Aktionen</span></th>' : ""}</tr></thead>`;
      const rows = billing.map((item, index) => {
        const mode = item.billingMode || reportMode();
        if (!editable) {
          const billable = BILLABLE_MODES.includes(mode) ? (item.billableQuantity ?? item.quantity) : "0";
          return `<tr><td>${esc(types[item.type] || item.type)}</td><td>${esc(item.description)}</td><td class="m-num">${display(item.quantity, 3)}</td><td>${esc(item.unit)}</td><td class="m-num">${format.money(item.unitPrice)}</td><td>${esc(modes[mode] || mode)}${item.billingMode ? "" : ' <small class="muted">(Vorgabe)</small>'}</td><td class="m-num">${display(billable, 3)}</td><td class="m-num">${money(lineTotal(item))}</td></tr>`;
        }
        return `<tr class="work-report-billing-row" data-billing-index="${index}">
          <td><select data-billing-field="type" aria-label="Art">${Object.entries(types).map(([value, label]) => `<option value="${value}"${value === item.type ? " selected" : ""}>${esc(label)}</option>`).join("")}</select></td>
          <td><input data-billing-field="description" maxlength="500" aria-label="Bezeichnung" value="${esc(item.description)}"></td>
          <td><input class="m-num" data-billing-field="quantity" inputmode="decimal" aria-label="Menge" value="${esc(inputValue(item.quantity))}"></td>
          <td><input data-billing-field="unit" maxlength="20" aria-label="Einheit" value="${esc(item.unit)}"></td>
          <td><input class="m-num" data-billing-field="unitPrice" inputmode="decimal" aria-label="Einzelpreis in Euro" value="${esc(String(item.unitPrice).replace(".", ","))}" placeholder="0,00"></td>
          <td><select data-billing-field="billingMode" aria-label="Abrechnungsart">${modeOptions(item.billingMode || "", true)}</select></td>
          <td><input class="m-num" data-billing-field="billableQuantity" inputmode="decimal" aria-label="Abrechenbare Menge" value="${esc(inputValue(item.billableQuantity ?? ""))}" placeholder="= Menge" title="Leer = volle bewertete Menge; z. B. 4 von 6 h, Rest als Kulanz"></td>
          <td class="m-num"><strong data-line-total>${money(lineTotal(item))}</strong></td>
          <td><div class="work-report-row-actions">
            <button class="icon-button" type="button" data-billing-move="-1" data-icon="arrow-up" title="Nach oben" aria-label="Position nach oben"${index === 0 ? " disabled" : ""}></button>
            <button class="icon-button" type="button" data-billing-move="1" data-icon="arrow-down" title="Nach unten" aria-label="Position nach unten"${index === billing.length - 1 ? " disabled" : ""}></button>
            <button class="icon-button icon-button-danger" type="button" data-billing-remove data-icon="trash" title="Position entfernen" aria-label="Position entfernen"></button>
          </div></td></tr>`;
      }).join("");
      billingBox.innerHTML = `<div class="measurement-table-wrap"><table class="measurement-totals work-report-billing-table${editable ? " is-editable" : ""}">${head}<tbody>${rows}</tbody></table></div>`;
    }
    renderBillingTotal();
  }

  function renderBillingTotal() {
    const total = billing.reduce((sum, item) => sum + lineTotal(item), 0n);
    const billable = billing.reduce((sum, item) => sum + billableTotal(item), 0n);
    root.querySelector("[data-billing-total]").textContent = money(total);
    // Abrechenbarer Anteil getrennt; die tatsächlichen Stunden bleiben für Zeiterfassung und Nachkalkulation erhalten.
    root.querySelector("[data-billable-total]").textContent = billable === total ? "" : `davon abrechenbar ${money(billable)}`;
  }

  billingBox.addEventListener("input", (event) => {
    const field = event.target.dataset.billingField;
    if (!field) return;
    const rowElement = event.target.closest("[data-billing-index]");
    const item = billing[Number(rowElement.dataset.billingIndex)];
    item[field] = event.target.value;
    rowElement.querySelector("[data-line-total]").textContent = money(lineTotal(item));
    renderBillingTotal();
    setDirty("billing", true);
  });
  billingBox.addEventListener("change", (event) => {
    const field = event.target.dataset.billingField;
    if (field !== "type" && field !== "billingMode") return;
    billing[Number(event.target.closest("[data-billing-index]").dataset.billingIndex)][field] = event.target.value;
    renderBillingTotal();
    setDirty("billing", true);
  });
  root.querySelector("[data-report-mode]").addEventListener("change", (event) => {
    if (!event.target.matches("[data-report-mode-select]")) return;
    report = { ...report, billingMode: event.target.value };
    setDirty("billing", true);
    renderBilling();
  });
  billingBox.addEventListener("click", (event) => {
    const rowElement = event.target.closest("[data-billing-index]");
    if (!rowElement) return;
    const index = Number(rowElement.dataset.billingIndex);
    const move = event.target.closest("[data-billing-move]");
    if (move) {
      const target = index + Number(move.dataset.billingMove);
      [billing[index], billing[target]] = [billing[target], billing[index]];
    } else if (event.target.closest("[data-billing-remove]")) {
      billing.splice(index, 1);
    } else {
      return;
    }
    setDirty("billing", true);
    renderBilling();
  });
  root.querySelector("[data-billing-add]").addEventListener("click", () => {
    billing.push({ type: "other", description: "", quantity: "1", unit: "psch", unitPrice: "", costItemId: null });
    setDirty("billing", true);
    renderBilling();
    billingBox.querySelector("tr[data-billing-index]:last-child [data-billing-field='description']")?.focus();
  });

  // Vorschlag aus dem Leistungsnachweis: Stunden je Tätigkeitsart zusammengefasst, Material je Zeile.
  root.querySelector("[data-billing-prefill]").addEventListener("click", async () => {
    const groups = new Map();
    for (const row of report.labor) {
      const key = row.laborItemId || "";
      const group = groups.get(key) || { hours: 0n, name: row.laborItemName || "Arbeitsstunden" };
      group.hours += exact.toUnits(row.hours, 3);
      groups.set(key, group);
    }
    const prices = new Map();
    for (const [id, group] of groups) {
      if (!id) continue;
      const matches = await api(`/api/work-reports/catalog?q=${encodeURIComponent(group.name)}`).catch(() => []);
      const match = matches.find((item) => item.id === id);
      if (match) prices.set(id, match.salesPrice);
    }
    for (const [id, group] of groups) {
      billing.push({ type: "labor", description: group.name, quantity: exact.fromUnits(group.hours, 3), unit: "h", unitPrice: prices.get(id) || "", costItemId: id || null });
    }
    for (const row of report.materials) {
      billing.push({ type: "material", description: row.description, quantity: row.quantity, unit: row.unit, unitPrice: "", costItemId: null });
    }
    setDirty("billing", true);
    renderBilling();
    notify(message, "Leistungsnachweis übernommen. Bitte Verkaufspreise ergänzen oder Positionen aus dem Stamm verwenden.", "success");
  });

  // Stammartikel suchen und als Position übernehmen (nur Verkaufspreise).
  // Gemeinsame Stammdatensuche (Calight.suggest): Pfeiltasten, Enter, Escape, Leeren.
  Calight.suggest({
    input: catalogSearch,
    list: catalogResults,
    clear: root.querySelector("[data-catalog-clear]"),
    load: (query) => api(`/api/work-reports/catalog?q=${encodeURIComponent(query)}`),
    render: (item) => `<span>${esc(item.name)}${item.articleNumber ? ` <small class="muted">${esc(item.articleNumber)}</small>` : ""}</span><span class="work-report-catalog-price">${format.money(item.salesPrice)} / ${esc(item.unit)}</span>`,
    onError: (exception) => notifyBilling(exception.message),
    choose: (item) => {
      billing.push({ type: item.type, description: item.name, quantity: "1", unit: item.unit, unitPrice: item.salesPrice, costItemId: item.id });
      setDirty("billing", true);
      renderBilling();
      billingBox.querySelector(".work-report-billing-row:last-child [data-billing-field='quantity']")?.focus();
    },
  });

  const billingPayload = () => ({
    version: report.version,
    billingMode: reportMode(),
    items: billing.map((item) => ({ type: item.type, description: (item.description || "").trim(), quantity: decimal(item.quantity), unit: (item.unit || "").trim(),
      unitPrice: decimal(item.unitPrice), costItemId: item.costItemId || "", billingMode: item.billingMode || "", billableQuantity: decimal(item.billableQuantity) })),
  });

  // ---------------------------------------------------------------------------
  // Abrechnungsstand (Phase 5.4): nur mit Abrechnungsrecht, getrennt vom Bearbeitungsstatus
  // ---------------------------------------------------------------------------
  async function loadBillingState() {
    billingState = null;
    if (Calight.ui === "mobile" || !report.canProcess || report.status !== "processed" || !globalThis.CalightBilling) return renderBillingState();
    try {
      billingState = await api(`/api/billings/work-report/${encodeURIComponent(report.id)}`);
    } catch {
      billingState = null; // ohne Abrechnungsrecht oder bei deaktiviertem Modul keine Anzeige
    }
    renderBillingState();
    renderHeader();
  }

  function renderBillingState() {
    const box = root.querySelector("[data-billing-state]");
    box.hidden = !billingState;
    if (!billingState) return;
    const B = CalightBilling;
    const s = billingState;
    const row = (label, value) => `<div><dt>${esc(label)}</dt><dd>${value}</dd></div>`;
    box.innerHTML = `<div class="step-section-heading"><div><h3>Abrechnung</h3><small>${B.reportBillingBadge(s)}</small></div>
        <div class="step-section-actions">
          ${s.permissions.allocate ? '<button class="button button-light button-small" type="button" data-action="allocate" data-icon="link">Rechnung zuordnen</button>' : ""}
          ${s.permissions.create ? '<button class="button button-small" type="button" data-action="bill" data-icon="badge-euro">Abrechnen</button>' : ""}</div></div>
      ${!s.orderId ? '<p class="notice">Ohne Auftrag: Für die Abrechnung den Rapport zuerst einem Auftrag zuordnen.</p>' : ""}
      ${s.reviewPending ? '<p class="notice notice-warning">Abrechnungsstand des Auftrags ungeprüft: Bitte zuerst bestehende Rechnungen klären (erfassen bzw. diesem Rapport zuordnen).</p>' : ""}
      ${s.correctionOfBilled ? `<p class="notice notice-warning">Korrektur zu bereits abgerechnetem Rapport ${esc(s.correctionOfBilled.numbers.join(", "))} (${esc(B.money(s.correctionOfBilled.amount))} netto). Nur die Differenz bewusst abrechnen.</p>` : ""}
      <dl class="billing-context">${row("Bewertet netto", esc(B.money(s.evaluatedAmount)))}${row("Abrechenbar", esc(B.money(s.billableAmount)))}
        ${row("Zur Abrechnung vorbereitet", esc(B.money(s.reservedAmount)))}${row("Abgerechnet", esc(B.money(s.billedAmount)))}${row("Noch abrechenbar", `<strong>${esc(B.money(s.availableAmount))}</strong>`)}</dl>
      ${s.billings.length ? `<div class="offer-detail-list">${s.billings.map((entry) => `<div class="offer-detail-row">
          <a class="offer-detail-main" href="/billings/${encodeURIComponent(entry.id)}"><strong>${esc(entry.number || "Entwurf")} · ${esc(entry.title)}</strong>
            <small>${esc(entry.kindLabel)} · ${esc(entry.sourceLabel)}${entry.externalNumber ? ` · Rechnung ${esc(entry.externalNumber)} vom ${esc(format.date(entry.externalDate))}` : ""}</small></a>
          <span class="status-badge status-billing-${esc(entry.status)}">${esc(entry.statusLabel)}</span><strong>${esc(B.money(entry.amount))}</strong></div>`).join("")}</div>` : ""}`;
  }

  root.querySelector("[data-billing-state]").addEventListener("click", (event) => {
    const button = event.target.closest("[data-action]");
    if (button) run(button, handlers[button.dataset.action]);
  });

  // ---------------------------------------------------------------------------
  // Kopf, Aktionen und Laden
  // ---------------------------------------------------------------------------
  function renderHeader() {
    const number = report.reportNumber || "Entwurf";
    root.querySelector("[data-number]").textContent = number;
    // Kopf: Einreichungsdatum (Serverzeit) – Entwürfe haben noch keins. Leistungsdaten stehen je Stundenposition.
    root.querySelector("[data-title]").textContent = report.submittedAt
      ? `Rapport ${report.reportNumber} · ${format.date(report.submittedAt.slice(0, 10))}`
      : "Rapport · Entwurf";
    root.querySelector("[data-current-crumb]").textContent = number;
    // Eigenständige Rapporte haben keinen Auftrag; die Brotkrume führt dann über die Rapportübersicht.
    const orderCrumb = root.querySelector("[data-order-crumb]");
    orderCrumb.hidden = !report.orderId;
    root.querySelector("[data-orders-crumb]").hidden = !report.orderId;
    orderCrumb.innerHTML = report.orderId ? `<a href="${Calight.paths.order(report.orderId)}">${esc(report.orderNumber)}</a>` : "";
    root.querySelector("[data-order]").innerHTML = report.orderId
      ? `<a href="${Calight.paths.order(report.orderId)}">${esc(report.orderNumber)} · ${esc(report.orderTitle)}</a>${report.orderAssignedAt
        ? `<small class="muted">nachträglich zugeordnet von ${esc(report.orderAssignedByName)} am ${format.dateTime(report.orderAssignedAt)}</small>` : ""}`
      : '<span class="muted">Ohne Auftrag (eigenständiger Rapport)</span>';
    root.querySelector("[data-customer]").innerHTML = Calight.partnerLink("customer", report.customerId, report.customerName);
    root.querySelector("[data-confirmation]").innerHTML = confirmationText();
    document.title = `Rapport ${number} · ${report.customerName}`;
    const details = [
      report.correctedNumber ? `Korrektur zu ${esc(report.correctedNumber)}` : "",
      report.supersededById ? `<strong class="time-conflict-text">ersetzt durch <a href="${Calight.paths.workReport(report.supersededById)}">${esc(report.supersededByNumber)}</a> – zählt nicht mehr</strong>` : "",
      report.correctionCount ? `${report.correctionCount} Korrektur${report.correctionCount === 1 ? "" : "en"} vorhanden` : "",
      report.submittedAt ? `eingereicht von ${esc(report.submittedByName)} am ${format.dateTime(report.submittedAt)}` : `erstellt von ${esc(report.creatorName)}`,
      report.processedAt ? `bearbeitet von ${esc(report.processedByName)}` : "",
    ].filter(Boolean).join(" · ");
    root.querySelector("[data-status-line]").innerHTML = `<span class="status-badge status-work-${esc(report.status)}">${STATUS_LABELS[report.status]}</span>${report.confirmationStatus === "confirmed" ? '<span class="status-badge status-work-confirmed">Vom Kunden bestätigt</span>' : ""}<span>${details}</span>`;

    // Kopf: nur Dokument-, Bestätigungs- und seltene Aktionen. Die kaufmännischen
    // Aktionen sitzen direkt am Abschnitt „Leistungsbewertung“.
    const menu = (label, icon, items) => items.length
      ? `<details class="context-menu"><summary class="button button-light" data-icon="${icon}">${label}</summary><div class="context-menu-panel">${items.join("")}</div></details>` : "";
    const actions = [];
    const more = [];
    if (editableProof()) {
      actions.push('<button class="button button-light" type="button" data-action="save-proof" data-shortcut-save data-icon="save" title="Entwurf speichern (Strg+S)">Entwurf speichern</button>');
      actions.push('<button class="button" type="button" data-action="submit" data-icon="clipboard-check">Einreichen</button>');
      more.push('<button type="button" data-action="delete" data-icon="trash">Entwurf löschen</button>');
    }
    actions.push(`<a class="button button-light" href="/api/work-reports/${encodeURIComponent(report.id)}/pdf" data-icon="file-down">${report.status === "draft" ? "PDF-Vorschau" : "PDF"}</a>`);
    if (report.canSign) actions.push(`<a class="button" href="${Calight.paths.workReportSign(report.id)}" data-icon="square-pen">Unterschrift</a>`);
    const confirmation = [];
    // Mobil keine Büroaufgaben (Rücklauf, Versandvermerk, Auftragszuordnung, kaufmännische Bearbeitung).
    const office = Calight.ui !== "mobile";
    if (office && report.canUploadConfirmation) confirmation.push('<button type="button" data-action="upload-confirmation" data-icon="file-up">Rücklauf hochladen …</button>');
    if (office && report.canUploadConfirmation && !report.confirmationRequestedAt) confirmation.push('<button type="button" data-action="request-confirmation" data-icon="clipboard-list">Als versendet markieren</button>');
    if (report.canConfirm) confirmation.push('<button type="button" data-action="confirm" data-icon="square-pen">Manuell dokumentieren …</button>');
    actions.push(menu("Bestätigung", "clipboard-check", confirmation));
    if (report.canCorrect) more.push('<button type="button" data-action="correct" data-icon="copy">Korrekturrapport anlegen</button>');
    if (office && report.canAssignOrder) more.push('<button type="button" data-action="assign-order" data-icon="clipboard-list">Auftrag zuordnen …</button>');
    // Phase 5.4: vollständig bewerteten Rapport direkt abrechnen (Entwurf ohne Zwischendialog).
    if (office && billingState?.permissions.create) actions.unshift('<button class="button" type="button" data-action="bill" data-icon="badge-euro">Abrechnen</button>');
    actions.push(menu("Weitere Aktionen", "menu", more));
    root.querySelector("[data-actions]").innerHTML = actions.join("");

    const billingActions = [];
    if (editableBilling()) {
      billingActions.push('<button class="button button-light" type="button" data-action="save-billing" data-shortcut-save data-icon="save" title="Positionen speichern (Strg+S)">Positionen speichern</button>');
      billingActions.push('<button class="button" type="button" data-action="process" data-icon="clipboard-check">Bearbeitung abschließen …</button>');
    }
    // Reservierte oder abgerechnete Bewertungen bleiben gesperrt (Doppelabrechnungsschutz).
    if (!Calight.moduleReadOnly && report.canProcess && report.status === "processed" && !report.billingLocked) billingActions.push('<button class="button button-light" type="button" data-action="reopen" data-icon="square-pen">Bearbeiten</button>');
    if (report.status === "processed" && report.billingLocked) billingActions.push('<span class="muted" title="Änderungen über Korrekturrapport bzw. Korrektur der Abrechnung">Bewertung abgerechnet – gesperrt</span>');
    root.querySelector("[data-billing-actions]").innerHTML = billingActions.join("");
  }

  // Phase 4.3: Ansprechpartner aus den Kontaktbeziehungen des Kunden übernehmen. Der Name bleibt als
  // Text im Rapport (festgeschrieben mit der Einreichung); freie Eingabe löst die Verknüpfung.
  const personPick = proofForm.elements.contactPersonId;
  let persons = null;
  async function renderPersonPick() {
    personPick.hidden = true;
    if (!editableProof() || !globalThis.CalightPartnerPicker || !report.customerId) return;
    if (persons === null) {
      try {
        persons = (await CalightPartnerPicker.partnerInfo("workreports", report.customerId)).persons;
      } catch {
        persons = [];
      }
    }
    const current = report.contactPersonId || "";
    personPick.innerHTML = '<option value="">Aus den Ansprechpartnern des Kunden wählen …</option>'
      + persons.map((person) => `<option value="${esc(person.id)}">${esc(CalightPartnerPicker.personLabel(person))}</option>`).join("")
      + (current && !persons.some((person) => person.id === current) ? `<option value="${esc(current)}">${esc(report.contactPerson || "Bisheriger Ansprechpartner")}</option>` : "");
    personPick.value = current;
    personPick.hidden = persons.length === 0 && !current;
  }
  personPick.addEventListener("change", () => {
    const person = persons?.find((entry) => entry.id === personPick.value);
    if (person) proofForm.elements.contactPerson.value = person.name;
    proofForm.elements.contactPerson.dispatchEvent(new Event("input", { bubbles: true }));
  });
  proofForm.elements.contactPerson.addEventListener("input", (event) => {
    if (event.isTrusted) personPick.value = "";
  });

  function render() {
    renderHeader();
    for (const name of ["contactPerson", "workLocation", "description", "notes"]) {
      proofForm.elements[name].value = report[name] ?? "";
      proofForm.elements[name].disabled = !editableProof();
    }
    renderPersonPick();
    root.querySelectorAll("[data-add-labor], [data-add-material]").forEach((button) => { button.hidden = !editableProof(); });
    root.querySelector("[data-proof-hint]").textContent = editableProof()
      ? "Ausgeführte Arbeiten, Stunden und Material – ohne Preise. Stunden erscheinen in der Zeiterfassung der Mitarbeiter. Nach dem Einreichen unveränderlich."
      : (report.status === "draft" ? "Entwurf eines anderen Benutzers (nur lesend)." : "Verbindlich eingereichter Leistungsnachweis (unveränderlich).");
    renderLabor();
    renderMaterials();
    renderBilling();
  }

  function adopt(current) {
    report = Calight.readOnly(current, ["canProcess"]);
    labor = current.labor.map((row) => ({ ...row, custom: !row.employeeId }));
    materials = current.materials.map((row) => ({ ...row }));
    billing = (current.billing || []).map((item) => ({ ...item }));
    setDirty("proof", false);
    setDirty("billing", false);
    render();
    loadBillingState();
  }

  // Bestätigungsstand mit Nachweisart; „versendet“ ist nur ein Hinweis, keine Bestätigung.
  function confirmationText() {
    if (report.confirmationStatus === "confirmed") {
      const evidence = report.confirmationEvidence
        ? ` · <a href="/api/work-reports/${encodeURIComponent(report.id)}/confirmation-evidence">Nachweis öffnen</a>` : "";
      return `${esc(KIND_LABELS[report.confirmationKind] || "Bestätigt")}: ${esc(report.confirmedByName)} (${METHOD_LABELS[report.confirmationMethod] || ""}), ${format.dateTime(report.confirmedAt)}${evidence}`;
    }
    if (report.status === "draft") return "–";
    return report.confirmationRequestedAt
      ? `Zur Bestätigung versendet am ${format.dateTime(report.confirmationRequestedAt)}${report.confirmationRequestedByName ? ` von ${esc(report.confirmationRequestedByName)}` : ""}`
      : "Noch nicht bestätigt";
  }

  async function load() {
    const [current, ref] = await Promise.all([
      api(`/api/work-reports/${encodeURIComponent(root.dataset.id)}`),
      api("/api/work-reports/reference-data"),
    ]);
    reference = ref;
    adopt(current);
    if (new URLSearchParams(location.search).get("signed") === "1") {
      history.replaceState(null, "", location.pathname);
      notify(message, "Die Kundenunterschrift wurde gespeichert und dem eingereichten Leistungsnachweis zugeordnet.", "success");
    }
  }

  async function saveProof({ silent = false } = {}) {
    const missingDate = laborBox.querySelector('[data-field="workDate"]:invalid');
    if (missingDate) {
      missingDate.reportValidity();
      return false;
    }
    adopt(await api(`/api/work-reports/${encodeURIComponent(report.id)}`, { method: "PUT", body: proofPayload() }));
    if (!silent) notify(message, "Entwurf wurde gespeichert.", "success");
    return true;
  }

  // Verständliche Prüfung vor dem Speichern; der Server prüft unverändert erneut.
  function checkBilling() {
    const fields = [["quantity", "eine Menge"], ["unitPrice", "einen Einzelpreis (0 für ohne Berechnung)"]];
    billing.forEach((item, index) => {
      for (const [field, label] of fields) {
        if (exact.DECIMAL_PATTERN.test(decimal(item[field]))) continue;
        billingBox.querySelector(`[data-billing-index="${index}"] [data-billing-field="${field}"]`)?.focus();
        const empty = decimal(item[field]) === "";
        throw new Error(`Position ${index + 1}: Bitte ${empty ? label + " eintragen" : "eine gültige Zahl eintragen, z. B. 12,50"}.`);
      }
    });
  }

  async function saveBilling({ silent = false } = {}) {
    checkBilling();
    adopt(await api(`/api/work-reports/${encodeURIComponent(report.id)}/billing`, { method: "PUT", body: billingPayload() }));
    if (!silent) notifyBilling("Abrechnungspositionen wurden gespeichert.", "success");
    return true;
  }

  async function run(button, operation) {
    if (busy) return;
    busy = true;
    if (button) button.disabled = true;
    try {
      await operation();
    } catch (exception) {
      if (button?.closest("[data-billing-section]")) notifyBilling(exception.message);
      else notify(message, exception.message);
    } finally {
      busy = false;
      if (button?.isConnected) button.disabled = false;
    }
  }

  function summaryList(entries) {
    return `<dl class="measurement-complete-summary">${entries.map(([label, value]) => `<div><dt>${esc(label)}</dt><dd>${esc(value)}</dd></div>`).join("")}</dl>`;
  }

  async function confirmDialog(title, html, confirmLabel) {
    const box = document.createElement("div");
    box.className = "form-stack";
    box.innerHTML = html;
    return CalightModal.open({ title, content: box, actions: [{ label: "Abbrechen", value: false }, { label: confirmLabel, value: true, primary: true }], initialFocus: "[data-modal-primary]" });
  }

  /**
   * Auftrag für die Einreichung festlegen (Entwurf ohne Auftrag): bestehenden Auftrag des
   * Rapportkunden wählen oder einen Regieauftrag anlegen lassen. Der Server prüft beides.
   */
  async function chooseOrderForSubmission() {
    const candidates = reference.orders.filter((order) => order.customerId === report.customerId);
    const form = document.createElement("form");
    form.className = "form-stack";
    form.innerHTML = `
      <p>Jeder eingereichte Rapport gehört zu einem Auftrag von ${esc(report.customerName)}.</p>
      <label class="check-inline"><input type="radio" name="mode" value="existing"${candidates.length ? " checked" : " disabled"}> <span>Bestehenden Auftrag auswählen${candidates.length ? "" : " (keiner verfügbar)"}</span></label>
      <label data-existing${candidates.length ? "" : " hidden"}><span class="field-label">Auftrag</span>
        <select name="orderId"><option value="">Auftrag auswählen …</option>${candidates
          .map((order) => `<option value="${esc(order.id)}">${esc(order.orderNumber)} · ${esc(order.title)}</option>`).join("")}</select></label>
      <label class="check-inline"><input type="radio" name="mode" value="create"${candidates.length ? "" : " checked"}> <span>Neuen Regieauftrag anlegen</span></label>
      <small class="muted" data-create-hint>Calight legt einen Regieauftrag „Regiearbeiten – ${esc(report.workLocation || format.date(report.workDate))}“ mit eigener Auftragsnummer an und reicht den Rapport damit ein. Die Bezeichnung kann später im Auftrag geändert werden.</small>`;
    const select = form.elements.orderId;
    if (candidates.length) Calight.searchableSelect(select, { placeholder: "Auftragsnummer oder Bezeichnung …" });
    const sync = () => {
      form.querySelector("[data-existing]").hidden = form.elements.mode.value !== "existing" || !candidates.length;
    };
    form.addEventListener("change", sync);
    sync();
    const ok = await CalightModal.open({ title: "Auftrag für Rapport festlegen", content: form,
      actions: [{ label: "Abbrechen", value: false }, { label: "Einreichen", value: true, primary: true, validate: true }], initialFocus: '[name="mode"]:checked' });
    if (!ok) return null;
    if (form.elements.mode.value !== "existing") return { createOrder: true };
    if (!select.value) {
      notify(message, "Bitte einen Auftrag auswählen oder „Neuen Regieauftrag anlegen“ wählen.", "warning");
      return null;
    }
    return { orderId: select.value };
  }

  const handlers = {
    "save-proof": () => saveProof(),
    "save-billing": () => saveBilling(),
    async submit() {
      if (proofDirty && !(await saveProof({ silent: true }))) return;
      const hours = report.labor.reduce((sum, row) => sum + exact.toUnits(row.hours, 3), 0n);
      const ok = await confirmDialog("Rapport einreichen", `
        <p>Mit dem Einreichen wird der Leistungsnachweis verbindlich gespeichert und erhält eine Rapportnummer. Danach sind keine Änderungen mehr möglich; Korrekturen erfolgen über einen neuen Korrekturrapport.</p>
        ${report.correctionOfEvaluated && !report.evaluatedReplacementConfirmedAt ? `<p><strong>Achtung:</strong> Der korrigierte Rapport ist bereits kaufmännisch bewertet. Die Korrektur ersetzt ihn beim Einreichen vollständig; die Bewertung wird <strong>nicht</strong> übernommen und muss für die neue Fassung bewusst neu erfasst werden.</p>` : ""}
        ${summaryList([["Leistungszeitraum", report.workDateTo ? `${format.date(report.workDate)} – ${format.date(report.workDateTo)}` : format.date(report.workDate)], ["Einreichungsdatum", "beim Einreichen (heute)"], ["Arbeitsstunden", `${display(exact.fromUnits(hours, 3), 2)} h`], ["Materialzeilen", String(report.materials.length)]])}`, "Verbindlich einreichen");
      if (!ok) return;
      const body = { version: report.version };
      if (report.correctionOfEvaluated) body.confirmEvaluated = true;
      if (!report.orderId) {
        const choice = await chooseOrderForSubmission();
        if (!choice) return;
        Object.assign(body, choice);
      }
      const result = await api(`/api/work-reports/${encodeURIComponent(report.id)}/submit`, { method: "POST", body });
      adopt(result);
      notify(message, result.createdOrderNumber
        ? `Rapport ${report.reportNumber} eingereicht. Regieauftrag ${result.createdOrderNumber} wurde angelegt.`
        : `Rapport ${report.reportNumber} wurde eingereicht${report.orderNumber ? ` (Auftrag ${report.orderNumber})` : ""}.`, "success");
    },
    async delete() {
      const ok = await CalightModal.confirm({ title: "Entwurf löschen", content: "Der Rapportentwurf wird endgültig gelöscht.", confirmLabel: "Löschen", danger: true });
      if (!ok) return;
      await api(`/api/work-reports/${encodeURIComponent(report.id)}`, { method: "DELETE", body: { version: report.version } });
      setDirty("proof", false);
      location.assign(report.orderId ? Calight.paths.order(report.orderId) : Calight.paths.workReports());
    },
    async process() {
      if (billingDirty && !(await saveBilling({ silent: true }))) return;
      const ok = await confirmDialog("Leistungsbewertung abschließen", `
        <p>Die Abrechnungspositionen werden festgeschrieben. Bei Bedarf kann die Bearbeitung wieder geöffnet werden; der Leistungsnachweis bleibt davon unberührt.</p>
        ${summaryList([["Positionen", String(report.billing.length)], ["Nettobetrag", format.money(report.billingTotal)]])}`, "Abschließen");
      if (!ok) return;
      adopt(await api(`/api/work-reports/${encodeURIComponent(report.id)}/process`, { method: "POST", body: { version: report.version } }));
      notifyBilling("Leistungsbewertung abgeschlossen.", "success");
    },
    async bill() {
      // Gemeinsame Leistungsauswahl des Auftrags mit diesem Rapport vorausgewählt (Phase 5.5.2.2).
      await CalightServices.open({ orderId: report.orderId, report: report.id });
    },
    async allocate() {
      await CalightBilling.allocationDialog({ orderId: report.orderId, reportId: report.id, onDone: () => { Calight.toast("Leistungen der Rechnung zugeordnet."); loadBillingState(); } });
    },
    async reopen() {
      adopt(await api(`/api/work-reports/${encodeURIComponent(report.id)}/reopen`, { method: "POST", body: { version: report.version } }));
      notifyBilling("Die Leistungsbewertung ist wieder geöffnet.", "success");
    },
    async confirm() {
      const form = document.createElement("form");
      form.className = "form-stack";
      form.innerHTML = `
        <p>Nur verwenden, wenn keine Unterschrift und kein unterschriebenes Dokument vorliegt (z. B. mündliche Bestätigung). Die Bestätigung wird als <strong>manuell dokumentiert</strong> gekennzeichnet und bezieht sich ausschließlich auf den eingereichten Leistungsnachweis ${esc(report.reportNumber)}.</p>
        <label><span class="field-label">Bestätigt von <span aria-hidden="true">*</span></span><input name="confirmedByName" maxlength="200" required autocomplete="off" value="${esc(report.contactPerson || "")}"></label>
        <label><span class="field-label">Art der Bestätigung</span><select name="method"><option value="on_site">Vor Ort</option><option value="later">Nachträglich</option></select></label>`;
      const ok = await CalightModal.open({ title: "Bestätigung manuell dokumentieren", content: form, actions: [{ label: "Abbrechen", value: false }, { label: "Bestätigung speichern", value: true, primary: true, validate: true }], initialFocus: '[name="confirmedByName"]' });
      if (!ok) return;
      adopt(await api(`/api/work-reports/${encodeURIComponent(report.id)}/confirm`, { method: "POST", body: { version: report.version, confirmedByName: form.elements.confirmedByName.value.trim(), method: form.elements.method.value } }));
      notify(message, "Kundenbestätigung wurde als manuell dokumentiert erfasst.", "success");
    },
    // Rücklauf: unterschriebenes PDF oder Foto archivieren (Büro).
    async "upload-confirmation"() {
      const form = document.createElement("form");
      form.className = "form-stack";
      form.innerHTML = `
        <p>Das Originaldokument wird unverändert archiviert und dem eingereichten Leistungsnachweis ${esc(report.reportNumber)} zugeordnet.</p>
        <label><span class="field-label">Unterschrieben von <span aria-hidden="true">*</span></span><input name="signerName" maxlength="200" required autocomplete="off" value="${esc(report.contactPerson || "")}"></label>
        <label><span class="field-label">Unterschriebenes Dokument (PDF, JPG, PNG, bis 15 MB) <span aria-hidden="true">*</span></span><input name="file" type="file" accept="application/pdf,image/jpeg,image/png" required></label>`;
      const ok = await CalightModal.open({ title: "Unterschriebenes Dokument hochladen", content: form, actions: [{ label: "Abbrechen", value: false }, { label: "Hochladen", value: true, primary: true, validate: true }], initialFocus: '[name="signerName"]' });
      if (!ok) return;
      const file = form.elements.file.files[0];
      if (!file || file.size > 15 * 1024 * 1024) {
        notify(message, "Bitte ein Dokument bis 15 MB auswählen.");
        return;
      }
      const body = new FormData();
      body.append("file", file);
      body.append("signerName", form.elements.signerName.value.trim());
      body.append("version", String(report.version));
      const response = await fetch(`/api/work-reports/${encodeURIComponent(report.id)}/confirmation-document`, {
        method: "POST", credentials: "same-origin", headers: { "X-CSRF-Token": root.dataset.csrf, Accept: "application/json" }, body,
      });
      const result = await response.json().catch(() => ({}));
      if (!response.ok) throw new Error((result.details || [result.error || `HTTP ${response.status}`]).join(" "));
      adopt(result.data);
      notify(message, "Das unterschriebene Dokument wurde archiviert.", "success");
    },
    async "request-confirmation"() {
      adopt(await api(`/api/work-reports/${encodeURIComponent(report.id)}/confirmation-request`, { method: "POST", body: { version: report.version } }));
      notify(message, "Als zur Bestätigung versendet vermerkt.", "success");
    },
    // Nachträgliche Zuordnung (Büro): nur Aufträge desselben Kunden; der Leistungsnachweis bleibt unverändert.
    async "assign-order"() {
      const candidates = reference.orders.filter((order) => order.customerId === report.customerId);
      if (!candidates.length) {
        notify(message, "Für diesen Kunden gibt es keinen Auftrag, dem der Rapport zugeordnet werden könnte.", "warning");
        return;
      }
      const form = document.createElement("form");
      form.className = "form-stack";
      form.innerHTML = `
        <p>Der eingereichte Leistungsnachweis, eine Kundenbestätigung und die Abrechnungspositionen bleiben unverändert. Die Zuordnung wird mit Benutzer und Zeitpunkt gespeichert und kann nicht automatisch geändert werden.</p>
        <label><span class="field-label">Auftrag von ${esc(report.customerName)} <span aria-hidden="true">*</span></span>
          <select name="orderId" required><option value="">Auftrag auswählen …</option>${candidates
            .map((order) => `<option value="${esc(order.id)}">${esc(order.orderNumber)} · ${esc(order.title)}</option>`).join("")}</select></label>`;
      const ok = await CalightModal.open({ title: "Auftrag zuordnen", content: form, actions: [{ label: "Abbrechen", value: false }, { label: "Zuordnen", value: true, primary: true, validate: true }], initialFocus: '[name="orderId"]' });
      if (!ok) return;
      adopt(await api(`/api/work-reports/${encodeURIComponent(report.id)}/assign-order`, { method: "POST", body: { version: report.version, orderId: form.elements.orderId.value } }));
      notify(message, `Der Rapport wurde dem Auftrag ${report.orderNumber} zugeordnet.`, "success");
    },
    async correct() {
      const evaluated = report.status === "processed";
      const ok = await confirmDialog("Korrektur anlegen", `<p>Es wird ein neuer Rapportentwurf mit dem eingereichten Stand angelegt. Der ursprüngliche Rapport und eine eventuelle Kundenbestätigung bleiben unverändert erhalten.</p>${evaluated ? '<p><strong>Achtung:</strong> Der korrigierte Rapport ist bereits kaufmännisch bewertet. Die Korrektur ersetzt ihn beim Einreichen der Korrektur vollständig; die Bewertung wird <strong>nicht</strong> übernommen und muss für die neue Fassung bewusst neu erfasst werden.</p>' : ""}`, evaluated ? "Bewerteten Rapport ersetzen" : "Korrektur anlegen");
      if (!ok) return;
      const created = await api("/api/work-reports", { method: "POST", body: evaluated ? { correctionOf: report.id, confirmEvaluated: true } : { correctionOf: report.id } });
      location.assign(Calight.paths.workReport(created.id));
    },
  };

  for (const box of root.querySelectorAll("[data-actions], [data-billing-actions]")) {
    box.addEventListener("click", (event) => {
      const button = event.target.closest("[data-action]");
      if (button) run(button, handlers[button.dataset.action]);
    });
  }

  window.addEventListener("beforeunload", (event) => {
    if (!proofDirty && !billingDirty) return;
    event.preventDefault();
    event.returnValue = "";
  });

  load().catch((exception) => notify(message, exception.message));
})();
