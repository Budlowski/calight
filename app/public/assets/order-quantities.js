// Kaufmännische Mengenentscheidungen im Leistungsverzeichnis des Auftrags (Phase 5.5.1):
// Mehrmengen (Vertragspreis, anderer Preis, Nachtrag, nicht berechnen, in Klärung), Mindermengen und
// Entfall, Beauftragung von Alternativpositionen sowie die Sammelanerkennung zum Vertragspreis.
// Mengen und Werte berechnet ausschließlich der Server (QuantityLedger, OrderProgress); die Vorschau
// im Dialog ist ein Probelauf derselben Entscheidung (dryRun) und speichert nichts.
(() => {
  "use strict";

  const root = document.querySelector("#order-detail");
  if (!root || !globalThis.CalightBilling) return;
  const { esc, format, exact } = Calight;
  const { send, field, facts, money } = CalightBilling;
  const orderId = root.dataset.id;
  const base = `/api/billings/order/${encodeURIComponent(orderId)}`;
  const qty = (value) => format.number(value);
  const input = (value) => String(value ?? "").trim().replace(/\s/g, "").replace(",", ".");

  let overview = null;
  async function load(force = false) {
    if (overview && !force) return overview;
    const response = await fetch(`${base}/quantities`, { credentials: "same-origin", headers: { Accept: "application/json" } });
    const result = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(result.error || `Mengenstand konnte nicht geladen werden (HTTP ${response.status}).`);
    overview = result.data;
    return overview;
  }

  const formError = (form, message) => {
    let node = form.querySelector("[data-error]");
    if (!node) {
      node = document.createElement("div");
      node.dataset.error = "";
      node.className = "notice notice-error";
      node.setAttribute("role", "alert");
      form.append(node);
    }
    node.textContent = message;
    node.hidden = false;
  };
  const clearError = (form) => {
    const node = form.querySelector("[data-error]");
    if (node) node.hidden = true;
  };
  /** Menge × Preis in Cent wie der Server (HalfUp); ungültige Eingaben ergeben null. */
  const amount = (quantity, price) => {
    const q = input(quantity);
    const p = input(price);
    if (!exact.DECIMAL_PATTERN.test(q) || !exact.DECIMAL_PATTERN.test(p)) return null;
    return exact.fromUnits(exact.lineCents(exact.toUnits(q, 3), p), 2);
  };
  const stale = (error) => error.status === 409;

  /** Vorher/Nachher der Kennzahlen (Probelauf). */
  function impactHtml(impact) {
    if (!impact) return "";
    const rows = [
      ["Anerkannte Mehrmengen", "recognizedOverrunValue"],
      ["Ungeklärt", "unclarifiedOverrunValue"],
      ["In Klärung", "deferredOverrunValue"],
      ["Übertrag ausstehend", "pendingTransferValue"],
      ["Nicht berechnet", "notChargedOverrunValue"],
      ["Entfallen", "omittedValue"],
      ["Bereinigter Auftragswert", "adjustedContractValue"],
      ["Prognose", "forecastValue"],
    ].filter(([, key]) => impact.before[key] !== impact.after[key] || key === "forecastValue");
    return `<table class="quantity-impact"><thead><tr><th>Auswirkung</th><th class="m-num">vorher</th><th class="m-num">nachher</th></tr></thead><tbody>${rows
      .map(([label, key]) => `<tr${impact.before[key] !== impact.after[key] ? ' class="is-changed"' : ""}><td>${esc(label)}</td><td class="m-num">${esc(money(impact.before[key]))}</td><td class="m-num">${esc(money(impact.after[key]))}</td></tr>`)
      .join("")}</tbody></table>`;
  }

  /** Probelauf mit kurzer Verzögerung; zeigt die Auswirkung oder den Prüfhinweis des Servers. */
  function previewer(form, target, path, fields) {
    let timer = null;
    let sequence = 0;
    return () => {
      clearTimeout(timer);
      timer = setTimeout(async () => {
        const current = ++sequence;
        const values = fields();
        if (!values) {
          target.innerHTML = "";
          return;
        }
        try {
          const result = await send(path, { ...values, dryRun: true });
          if (current === sequence) target.innerHTML = impactHtml(result.impact);
        } catch (error) {
          if (current === sequence) target.innerHTML = `<p class="muted">${esc(error.message)}</p>`;
        }
      }, 300);
    };
  }

  async function save(form, path, values) {
    clearError(form);
    try {
      await send(path, values);
      location.reload();
      return undefined;
    } catch (error) {
      formError(form, stale(error) ? `${error.message}` : error.message);
      if (stale(error)) overview = null;
      return false;
    }
  }

  const positionFacts = (position, extra = []) =>
    facts([
      ["Position", esc(`${position.number} ${position.shortText}`)],
      ["Vereinbart", esc(`${qty(position.agreedQuantity)} ${position.unit}`)],
      ["Ausgeführt", esc(`${qty(position.commercial?.measuredQuantity ?? position.measuredQuantity)} ${position.unit}`)],
      ["Vertrags-EP", esc(money(position.unitPrice))],
      ...extra,
    ]);

  // --- Mehrmenge --------------------------------------------------------------
  const OVERRUN_CHOICES = [
    ["contract_price", "Zum Vertragspreis abrechnen", "Anerkannt; zählt in die Prognose."],
    ["deviating_price", "Zu anderem Einheitspreis", "Abweichender Preis mit Begründung."],
    ["addendum", "Über Nachtrag abrechnen", "Wirksam erst mit verknüpfter Position eines angenommenen Nachtrags."],
    ["not_charged", "Nicht berechnen", "Bucht eine Ausbuchung; rückgängig nur über „Ausbuchung aufheben“."],
    ["pending", "In Klärung", "Zurückgestellt; bleibt Handlungsbedarf und sperrt den Abschluss."],
  ];

  async function overrunDialog(key, changeId = null) {
    const data = await load(true);
    const position = data.positions[key];
    if (!position) throw new Error("Position nicht gefunden. Bitte neu laden.");
    const q = position.commercial || {};
    const current = changeId ? (q.decisions || []).find((d) => d.id === changeId) : null;
    if (changeId && !current) throw new Error("Die Entscheidung ist nicht mehr aktiv. Bitte neu laden.");
    const available = current ? exact.fromUnits(exact.toUnits(q.unclarifiedQuantity, 3) + exact.toUnits(current.effectiveQuantity, 3), 3) : q.unclarifiedQuantity;
    const choices = current ? [...OVERRUN_CHOICES.filter(([value]) => value !== "not_charged"), ["withdrawn", "Entscheidung aufheben", "Die Menge ist danach wieder ungeklärt."]] : OVERRUN_CHOICES;
    const preset = current ? current.decision : "contract_price";
    const changeOrders = data.changeOrders || [];
    const form = document.createElement("form");
    form.className = "dialog-form quantity-form";
    form.innerHTML = `
      ${positionFacts(position, [
        ["Mehrmenge", esc(`${qty(q.overrunQuantity)} ${position.unit}`)],
        ["Ungeklärt", `<strong>${esc(`${qty(q.unclarifiedQuantity)} ${position.unit}`)}</strong>`],
        current ? ["Bisher", esc(`${qty(current.effectiveQuantity)} ${position.unit} · ${current.label}`)] : null,
      ])}
      <fieldset class="quantity-choices"><legend>Entscheidung</legend>${choices
        .map(([value, label, hint]) => `<label class="choice"><input type="radio" name="decision" value="${value}"${value === preset ? " checked" : ""}><span><strong>${esc(label)}</strong><small class="muted">${esc(hint)}</small></span></label>`)
        .join("")}</fieldset>
      <div class="dialog-form-grid">
        ${field("Menge", `<span class="input-with-unit"><input name="quantity" inputmode="decimal" required value="${esc(qty(current ? current.effectiveQuantity : available))}"><span>${esc(position.unit)}</span></span>`, { required: true, hint: `höchstens ${esc(qty(available))} ${esc(position.unit)}; Teilmengen möglich`, attributes: "data-for-quantity" })}
        ${field("Einheitspreis", `<input name="unitPrice" inputmode="decimal" placeholder="0,00" value="${esc(current?.unitPrice ? String(current.unitPrice).replace(".", ",") : "")}">`, { required: true, attributes: 'data-for="deviating_price"' })}
        ${field("Nachtrag", `<select name="changeOrderId"><option value="">Noch keinem Nachtrag zugeordnet</option>${changeOrders
          .map((c) => `<option value="${esc(c.id)}"${current?.changeOrderId === c.id ? " selected" : ""}>${esc(`${c.number || "Entwurf"} ${c.title || ""}`.trim())}${c.addendumId ? " · angenommen" : c.status === "rejected" ? " · abgelehnt" : ""}</option>`)
          .join("")}<option value="__new">Neuen Nachtrag anlegen …</option></select>`, { attributes: 'data-for="addendum"', hint: "Der Nachtrag wird im Angebotseditor bearbeitet." })}
        ${field("Bezeichnung des neuen Nachtrags", '<input name="changeOrderTitle" maxlength="200">', { attributes: "data-for-new hidden" })}
        ${field("Position im angenommenen Nachtrag", `<select name="addendumKey"><option value="">Noch nicht verknüpft</option>${(data.addendumPositions || [])
          .map((p) => `<option value="${esc(p.key)}" data-source="${esc(p.sourceId)}">${esc(`${p.number} ${p.shortText} (${qty(p.agreedQuantity)} ${p.unit} · ${money(p.unitPrice)})`)}</option>`)
          .join("")}</select>`, { attributes: 'data-for="addendum"', hint: "Erst die Verknüpfung macht den Übertrag wirksam; die Menge zählt dann bei der Nachtragsposition." })}
        ${field("Begründung", '<textarea name="reasonText" maxlength="500" rows="2"></textarea>', { span: true, attributes: "data-reason" })}
        ${field("Vereinbarung / Referenz", '<input name="agreementReference" maxlength="200" placeholder="z. B. Bauleiter Meier, 12.11.">', { span: true })}
      </div>
      <p class="quantity-amount" data-amount></p>
      <div data-impact aria-live="polite"></div>`;
    const decision = () => form.elements.decision.value;
    const amountNode = form.querySelector("[data-amount]");
    const impactNode = form.querySelector("[data-impact]");
    const values = () => {
      const chosen = decision();
      if (form.elements.changeOrderId.value === "__new") return null;
      const fields = { key, kind: "overrun", decision: chosen, token: position.token, supersedesId: current?.id ?? null,
        reasonText: form.elements.reasonText.value.trim(), agreementReference: form.elements.agreementReference.value.trim() };
      if (chosen !== "withdrawn") fields.quantity = input(form.elements.quantity.value);
      if (chosen === "deviating_price") fields.unitPrice = input(form.elements.unitPrice.value);
      if (chosen === "addendum") Object.assign(fields, { changeOrderId: form.elements.changeOrderId.value, addendumKey: form.elements.addendumKey.value });
      return fields;
    };
    const preview = previewer(form, impactNode, `${base}/quantity-decisions`, () => {
      const fields = values();
      if (!fields || (fields.quantity !== undefined && !exact.DECIMAL_PATTERN.test(fields.quantity))) return null;
      if (fields.decision === "deviating_price" && !exact.DECIMAL_PATTERN.test(fields.unitPrice || "")) return null;
      return { ...fields, reasonText: fields.reasonText || "Vorschau" };
    });
    const update = () => {
      const chosen = decision();
      form.querySelectorAll("[data-for]").forEach((node) => {
        node.hidden = node.dataset.for !== chosen;
        node.querySelectorAll("input, select").forEach((control) => (control.disabled = node.hidden));
      });
      form.querySelector("[data-for-quantity]").hidden = chosen === "withdrawn";
      form.elements.quantity.disabled = chosen === "withdrawn";
      form.elements.unitPrice.required = chosen === "deviating_price";
      const isNew = chosen === "addendum" && form.elements.changeOrderId.value === "__new";
      form.querySelector("[data-for-new]").hidden = !isNew;
      form.elements.changeOrderTitle.required = isNew;
      form.elements.reasonText.required = chosen !== "contract_price";
      form.querySelector("[data-reason] .field-label").innerHTML = chosen === "contract_price" ? "Begründung (optional)" : 'Begründung <span aria-hidden="true">*</span>';
      const price = chosen === "deviating_price" ? form.elements.unitPrice.value : position.unitPrice;
      const total = chosen === "withdrawn" ? null : amount(form.elements.quantity.value, price);
      amountNode.textContent = total === null ? "" : `${qty(input(form.elements.quantity.value))} ${position.unit} × ${money(input(price))} = ${money(total)} netto${chosen === "not_charged" ? " (wird ausgebucht)" : chosen === "pending" ? " (zurückgestellt)" : ""}`;
      preview();
    };
    form.addEventListener("input", update);
    form.addEventListener("change", update);
    update();
    await CalightModal.open({
      title: current ? `Entscheidung ändern · Pos. ${position.number}` : `Mehrmenge entscheiden · Pos. ${position.number}`,
      content: form,
      wide: true,
      initialFocus: '[name="quantity"]',
      actions: [
        { label: "Abbrechen", value: false },
        {
          label: "Entscheidung speichern",
          value: true,
          primary: true,
          validate: true,
          onClick: async () => {
            const fields = values();
            if (fields === null) {
              // Neuen Nachtrag über die bestehende Nachtragsanlage erstellen, danach als Ziel speichern.
              try {
                const created = await send(`/api/orders/${encodeURIComponent(orderId)}/change-orders`, { title: form.elements.changeOrderTitle.value.trim() });
                form.elements.changeOrderId.insertAdjacentHTML("afterbegin", `<option value="${esc(created.id)}">${esc(form.elements.changeOrderTitle.value.trim())} (neu)</option>`);
                form.elements.changeOrderId.value = created.id;
              } catch (error) {
                formError(form, error.message);
                return false;
              }
              return save(form, `${base}/quantity-decisions`, values());
            }
            return save(form, `${base}/quantity-decisions`, fields);
          },
        },
      ],
    });
  }

  // --- Mindermenge / Entfall -------------------------------------------------
  async function shortfallDialog(key) {
    const data = await load(true);
    const position = data.positions[key];
    if (!position) throw new Error("Position nicht gefunden. Bitte neu laden.");
    const q = position.commercial || {};
    const active = q.shortfall || null;
    const open = q.openQuantity ?? position.openQuantity;
    const measured = Number(q.effectiveQuantity ?? position.measuredQuantity) > 0;
    const choices = [
      active ? ["execute", "Noch auszuführen", "Entscheidung aufheben; der Rest bleibt offen."] : null,
      ["reduced_complete", "Mit Mindermenge abgeschlossen", "Leistung fertig, weniger als vereinbart."],
      ["omitted", "Rest entfällt", "Der offene Rest wird nicht mehr ausgeführt."],
      !measured ? ["position_omitted", "Position entfällt vollständig", "Noch nichts ausgeführt; die ganze Position entfällt."] : null,
      ["pending", "In Klärung", "Zurückgestellt; sperrt den kaufmännischen Abschluss."],
    ].filter(Boolean);
    const form = document.createElement("form");
    form.className = "dialog-form quantity-form";
    form.innerHTML = `
      ${positionFacts(position, [["Offener Rest", `<strong>${esc(`${qty(open)} ${position.unit}`)}</strong>`], active ? ["Bisher", esc(`${active.label} · ${qty(active.quantity)} ${position.unit}`)] : null])}
      <fieldset class="quantity-choices"><legend>Entscheidung</legend>${choices
        .map(([value, label, hint], index) => `<label class="choice"><input type="radio" name="decision" value="${value}"${index === (active ? 1 : 0) ? " checked" : ""}><span><strong>${esc(label)}</strong><small class="muted">${esc(hint)}</small></span></label>`)
        .join("")}</fieldset>
      <div class="dialog-form-grid">
        ${field("Menge", `<span class="input-with-unit"><input name="quantity" inputmode="decimal" required value="${esc(qty(open))}"><span>${esc(position.unit)}</span></span>`, { required: true, hint: `höchstens ${esc(qty(open))} ${esc(position.unit)}`, attributes: "data-for-quantity" })}
        ${field("Begründung", '<textarea name="reasonText" maxlength="500" rows="2"></textarea>', { span: true, attributes: "data-reason" })}
        ${field("Vereinbarung / Referenz", '<input name="agreementReference" maxlength="200">', { span: true })}
      </div>
      <p class="quantity-amount" data-amount></p>
      <div data-impact aria-live="polite"></div>`;
    const decision = () => form.elements.decision.value;
    const values = () => {
      const chosen = decision();
      const fields = { key, kind: "shortfall", decision: chosen, token: position.token, supersedesId: active?.id ?? null,
        reasonText: form.elements.reasonText.value.trim(), agreementReference: form.elements.agreementReference.value.trim() };
      if (!["execute", "position_omitted"].includes(chosen)) fields.quantity = input(form.elements.quantity.value);
      return fields;
    };
    const preview = previewer(form, form.querySelector("[data-impact]"), `${base}/quantity-decisions`, () => {
      const fields = values();
      if (fields.quantity !== undefined && !exact.DECIMAL_PATTERN.test(fields.quantity)) return null;
      return { ...fields, reasonText: fields.reasonText || "Vorschau" };
    });
    const update = () => {
      const chosen = decision();
      const hasQuantity = !["execute", "position_omitted"].includes(chosen);
      form.querySelector("[data-for-quantity]").hidden = !hasQuantity;
      form.elements.quantity.disabled = !hasQuantity;
      form.elements.reasonText.required = chosen !== "execute";
      const total = hasQuantity ? amount(form.elements.quantity.value, position.unitPrice) : chosen === "position_omitted" ? amount(open, position.unitPrice) : null;
      form.querySelector("[data-amount]").textContent = total === null ? "" : `${chosen === "pending" ? "Betroffen" : "Entfällt"}: ${money(total)} netto (vor anteiligem Nachlass)`;
      preview();
    };
    form.addEventListener("input", update);
    form.addEventListener("change", update);
    update();
    await CalightModal.open({
      title: `Mindermenge / Entfall · Pos. ${position.number}`,
      content: form,
      wide: true,
      actions: [
        { label: "Abbrechen", value: false },
        { label: "Entscheidung speichern", value: true, primary: true, validate: true, onClick: () => save(form, `${base}/quantity-decisions`, values()) },
      ],
    });
  }

  // --- Alternativposition -----------------------------------------------------
  async function alternativeDialog(key) {
    const data = await load(true);
    const position = data.positions[key];
    if (!position) throw new Error("Position nicht gefunden. Bitte neu laden.");
    const commissioned = position.commercial?.alternativeCommissioned === true;
    const form = document.createElement("form");
    form.className = "dialog-form quantity-form";
    form.innerHTML = `${positionFacts(position)}
      <p>${commissioned ? "Die Beauftragung wird aufgehoben; die ausgeführte Menge zählt dann nicht mehr in die Prognose." : "Die Ausführung dieser Alternativposition wurde beauftragt. Erst danach zählt sie in Prognose und später in die Abrechnung."}</p>
      <div class="dialog-form-grid">
        ${field(commissioned ? "Begründung" : "Begründung (optional)", `<textarea name="reasonText" maxlength="500" rows="2"${commissioned ? " required" : ""}></textarea>`, { span: true, required: commissioned })}
        ${field("Vereinbarung / Referenz", '<input name="agreementReference" maxlength="200">', { span: true })}
      </div>`;
    await CalightModal.open({
      title: `Alternativposition ${position.number}`,
      content: form,
      actions: [
        { label: "Abbrechen", value: false },
        {
          label: commissioned ? "Beauftragung aufheben" : "Beauftragung bestätigen",
          value: true,
          primary: true,
          validate: true,
          onClick: () => save(form, `${base}/quantity-decisions`, { key, kind: "alternative", decision: commissioned ? "withdrawn" : "commissioned", token: position.token,
            reasonText: form.elements.reasonText.value.trim(), agreementReference: form.elements.agreementReference.value.trim() }),
        },
      ],
    });
  }

  // --- Sammelanerkennung ------------------------------------------------------
  async function bulkDialog() {
    const data = await load(true);
    const rows = Object.values(data.positions).filter((p) => p.commercial && Number(p.commercial.unclarifiedQuantity) > 0 && p.effectiveType === "normal");
    if (!rows.length) throw new Error("Es gibt keine ungeklärten Mehrmengen mehr.");
    const form = document.createElement("form");
    form.className = "dialog-form quantity-form";
    form.innerHTML = `<p>Die ausgewählten Positionen werden mit ihrer ganzen ungeklärten Mehrmenge zum Vertragspreis anerkannt. Abweichende Entscheidungen bitte je Position treffen.</p>
      <div class="measurement-table-wrap"><table class="measurement-table"><thead><tr><th><span class="visually-hidden">Auswahl</span></th><th>Pos.</th><th>Leistung</th><th class="m-num">Ungeklärt</th><th class="m-num">EP</th><th class="m-num">Betrag</th></tr></thead><tbody>${rows
        .map((p) => `<tr><td><input type="checkbox" name="key" value="${esc(p.key)}" checked aria-label="Pos. ${esc(p.number)} auswählen"></td><td>${esc(p.number)}</td><td>${esc(p.shortText)}</td><td class="m-num">${esc(`${qty(p.commercial.unclarifiedQuantity)} ${p.unit}`)}</td><td class="m-num">${esc(money(p.unitPrice))}</td><td class="m-num">${esc(money(amount(p.commercial.unclarifiedQuantity, p.unitPrice)))}</td></tr>`)
        .join("")}</tbody></table></div>
      <p class="quantity-amount" data-amount></p>
      <div data-impact aria-live="polite"></div>`;
    const selected = () => [...form.querySelectorAll('input[name="key"]:checked')].map((box) => ({ key: box.value, token: data.positions[box.value].token }));
    const preview = previewer(form, form.querySelector("[data-impact]"), `${base}/quantity-decisions/recognize`, () => (selected().length ? { items: selected() } : null));
    const update = () => {
      let cents = 0n;
      for (const { key } of selected()) cents += exact.toUnits(amount(data.positions[key].commercial.unclarifiedQuantity, data.positions[key].unitPrice), 2);
      form.querySelector("[data-amount]").textContent = `${selected().length} von ${rows.length} Positionen · ${money(exact.fromUnits(cents, 2))} netto`;
      preview();
    };
    form.addEventListener("change", update);
    update();
    await CalightModal.open({
      title: "Mehrmengen zum Vertragspreis anerkennen",
      content: form,
      wide: true,
      actions: [
        { label: "Abbrechen", value: false },
        {
          label: "Ausgewählte anerkennen",
          value: true,
          primary: true,
          onClick: () => {
            if (!selected().length) {
              formError(form, "Bitte mindestens eine Position auswählen.");
              return false;
            }
            return save(form, `${base}/quantity-decisions/recognize`, { items: selected() });
          },
        },
      ],
    });
  }

  const failed = (error) => CalightModal.open({ title: "Mengenentscheidung", content: error.message, actions: [{ label: "Schließen", primary: true }] });
  root.addEventListener("click", (event) => {
    const decide = event.target.closest("[data-quantity-decide]");
    const change = event.target.closest("[data-quantity-change]");
    const bulk = event.target.closest("[data-quantity-bulk]");
    if (decide) {
      const kind = decide.dataset.quantityDecide;
      const key = decide.dataset.quantityKey;
      (kind === "overrun" ? overrunDialog(key) : kind === "shortfall" ? shortfallDialog(key) : alternativeDialog(key)).catch(failed);
    } else if (change) {
      overrunDialog(change.dataset.quantityKey, change.dataset.quantityChange).catch(failed);
    } else if (bulk) {
      bulkDialog().catch(failed);
    }
  });
})();
