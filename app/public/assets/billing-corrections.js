// Rechnungskorrekturen, Stornos, Ersatzrechnungen und Ausbuchungen: Dialoge mit Vorbelegung aus dem
// Ursprungsbeleg, Wahl der Leistungswirkung und Wirkungsübersicht vor dem verbindlichen Speichern.
// Die Berechnung erfolgt ausschließlich serverseitig (Probelauf ohne Speichern).
(() => {
  "use strict";

  const { esc, format } = Calight;
  const B = CalightBilling;
  const money = B.money;
  const signed = (value) => {
    const number = Number(value || 0);
    return `${number > 0 ? "+" : ""}${money(value)}`;
  };

  // --- Vorschau ---------------------------------------------------------------
  /**
   * Vorschau vor dem Speichern (Ergebnis des serverseitigen Probelaufs): Erlös, Leistungen, offener Betrag
   * und ggf. Nachlass vorher/nachher; Leistungsmengen mit ihrer tatsächlichen Wirkung.
   */
  function impactHtml(impact) {
    const rows = [
      ["Erlös (berechnet)", "invoicedNetTotal"],
      ["Abgerechnete Leistung", "billedPerformanceNetTotal"],
      ["Gewährte Nachlässe", "reductionNetTotal"],
      ["Erledigte Differenzen (Rundung, Sonstiges)", "settledDifferenceNetTotal"],
      ["Nicht berechnet (ausgebucht)", "waivedNetTotal"],
      ["Wirksame Abschläge", "progressNetTotal"],
      ["Ohne Leistungszuordnung", "unassignedNetTotal"],
      ["Noch nicht berechneter Vertragswert", "remainingContractNetTotal"],
    ].filter(([, key]) => key in impact.before && (impact.before[key] !== impact.after[key] || key === "invoicedNetTotal"));
    const documents = (impact.documents || []).map((doc) => `<li><strong>${esc(doc.kindLabel)}</strong> über ${esc(money(doc.amount))} netto · Wirkung auf den Erlös ${esc(signed(doc.effect))}</li>`).join("");
    const label = (item) => (impact.transfer ? "Auf die Ersatzrechnung übertragen" : item.direction === "release" ? "Wieder abrechenbar" : "Erneut als abgerechnet belastet");
    const origin = (item) => item.source || (item.reportNumber ? `Rapport ${item.reportNumber}` : "");
    const items = impact.releasedItems?.length
      ? `<h3>Leistungen</h3><ul>${impact.releasedItems.map((item) => `<li>${label(item)}: ${esc(item.description)}${origin(item) ? ` <span class="muted">(${esc(origin(item))})</span>` : ""}, ${esc(B.quantityText(item.quantity))} ${esc(item.unit)} · ${esc(money(item.amount))}</li>`).join("")}</ul>
        ${impact.transfer ? '<p class="muted">Die Leistungen sind zu keinem Zeitpunkt doppelt zugeordnet oder zwischenzeitlich wieder abrechenbar.</p>' : ""}`
      : '<p class="muted">Leistungsmengen bleiben unverändert abgerechnet; es wird nichts wieder abrechenbar.</p>';
    return `<div class="form-stack billing-impact">
      <ul>${documents}</ul>
      <table class="measurement-totals"><thead><tr><th>Auftrag</th><th class="m-num">Vorher</th><th class="m-num">Nachher</th></tr></thead>
        <tbody>${rows.map(([text, key]) => `<tr><td>${esc(text)}</td><td class="m-num">${esc(money(impact.before[key]))}</td><td class="m-num">${esc(money(impact.after[key]))}</td></tr>`).join("")}</tbody></table>
      ${impact.remainingCorrectable !== undefined ? `<p>Danach noch korrigierbar: <strong>${esc(money(impact.remainingCorrectable))}</strong></p>` : ""}
      ${items}
      ${impact.reopensBilling ? '<p class="notice notice-warning">Leistungen werden wieder abrechenbar: Der kaufmännische Abschluss des Auftrags wird aufgehoben. Der operative Status bleibt „Abgeschlossen“.</p>' : ""}
      ${impact.closed ? '<p class="notice notice-warning">Der Auftrag ist kaufmännisch abgeschlossen. Der Abschluss und der Auftragsstatus bleiben unverändert; der Beleg wird als „nach Abschluss erfasst“ gekennzeichnet.</p>' : ""}
    </div>`;
  }

  /** Probelauf (mit Hinweisbestätigung), Vorschau zeigen, danach verbindlich speichern. */
  async function runWithImpact(path, fields, { file = null, title = "Vorschau", confirmLabel }) {
    let confirmed = false;
    const preview = await B.withConfirmation((confirm) => {
      confirmed = confirm;
      return B.send(path, { ...fields, dryRun: true, confirm });
    });
    const content = document.createElement("div");
    // Phase 5.7.3: eigener Korrekturbeleg – voraussichtliche Nummer und Beträge mit Umsatzsteuer.
    const own = preview.amounts ? `<div class="notice">${B.facts([
      ["Nummer", `${esc(preview.numberPreview)} <small class="muted">(voraussichtlich; verbindlich erst beim Erstellen)</small>`],
      ["Netto", esc(money(preview.amounts.net))],
      preview.taxMode === "standard" ? ["Umsatzsteuer", esc(money(preview.amounts.tax))] : null,
      ["Brutto", `<strong>${esc(money(preview.amounts.gross))}</strong>`],
    ])}</div>` : "";
    content.innerHTML = own + impactHtml(preview.impact);
    if (!await CalightModal.confirm({ title, content, confirmLabel })) throw new Error("Abgebrochen. Es wurde nichts gespeichert.");
    return B.send(path, { ...fields, dryRun: false, confirm: confirmed }, { file });
  }

  // --- Rechnungskorrektur (korrigieren, stornieren, stornieren und ersetzen) ----
  const MODES = {
    correct: { label: "Teilbetrag korrigieren", hint: "Rechnungskorrektur bzw. Gutschrift an den Kunden über einen Teilbetrag",
      number: "Belegnummer der Rechnungskorrektur", date: "Datum der Rechnungskorrektur", amount: "Korrekturbetrag netto" },
    cancel: { label: "Stornieren", hint: "Storno über den gesamten noch wirksamen Betrag",
      number: "Belegnummer des Stornos", date: "Datum des Stornos", amount: "Stornobetrag netto" },
    cancel_replace: { label: "Stornieren und Ersatzrechnung erfassen", hint: "Storno und neue Rechnung in einem Schritt",
      number: "Belegnummer des Stornos", date: "Datum des Stornos", amount: "Stornobetrag netto" },
  };

  /** Mit dem Beleg abgerechnete Leistungen (Aufmaßpositionen und Rapportleistungen) mit Eingabe der Freigabemenge. */
  function itemsTable(items) {
    const rows = items.filter((item) => Number(item.releasableQuantity) > 0);
    if (!rows.length) return '<p class="muted">Mit diesem Beleg sind keine Leistungen abgerechnet.</p>';
    return `<div class="measurement-table-wrap"><table class="measurement-totals billing-release-table"><thead><tr><th>Leistung</th><th>Herkunft</th><th class="m-num">Abgerechnet</th><th class="m-num">Freigeben</th></tr></thead>
      <tbody>${rows.map((item) => `<tr><td>${esc(item.description)}</td><td class="muted">${esc(item.source || (item.reportNumber ? `Rapport ${item.reportNumber}` : ""))}</td>
        <td class="m-num">${esc(B.quantityText(item.releasableQuantity))} ${esc(item.unit)}<small class="muted">${esc(money(item.releasableAmount))}</small></td>
        <td class="m-num"><input class="billing-release-input" name="release" data-item="${esc(item.itemId)}" data-max="${esc(item.releasableQuantity)}" inputmode="decimal" placeholder="0" aria-label="Menge freigeben"> ${esc(item.unit)}
          ${(item.shares ?? []).length > 1 ? `<select class="billing-release-share" name="releaseShare" data-item="${esc(item.itemId)}" aria-label="Aus welchem Aufmaß freigeben">
            <option value="">Jüngstes Aufmaß zuerst</option>${item.shares.map((share) => `<option value="${esc(share.measurementId)}">aus ${esc(share.number)} (max. ${esc(B.quantityText(share.quantity))})</option>`).join("")}</select>` : ""}</td></tr>`).join("")}</tbody></table></div>`;
  }

  /**
   * Dialog „Rechnungskorrektur“ zu einem erfassten Beleg; der konkrete Vorgang wird im Dialog gewählt.
   * Unzulässige Vorgänge und Leistungsoptionen sind ausgeblendet bzw. begründet deaktiviert; gibt es nur
   * eine zulässige Möglichkeit, ist sie vorausgewählt.
   */
  function correctionDialog(billing, mode, { onDone }) {
    const info = billing.correction;
    const remaining = info.state.remainingNetTotal;
    const isCorrection = ["credit", "cancellation"].includes(billing.kind);
    // Phase 5.7.3: In Calight erstellte Rechnung – Nummer, Datum und PDF des Korrekturbelegs erzeugt Calight.
    const own = Boolean(billing.ownCorrections);
    const reasons = Object.entries(info.reasons);
    const consumption = info.items.some((item) => Number(item.releasableQuantity) > 0);
    const releaseAllowed = info.permissions.release;
    const modes = isCorrection ? ["cancel"] : ["correct", "cancel", "cancel_replace"].filter((key) => info.permissions[key === "cancel_replace" ? "replace" : key]);
    const initial = modes.includes(mode) ? mode : modes[0];
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    const releaseOption = (value, title, text, disabledReason) => `<label class="check-inline billing-choice-option" data-release-option="${value}">
        <input type="radio" name="releaseMode" value="${value}"${disabledReason ? " disabled" : ""}><span><strong>${title}</strong><small class="muted">${disabledReason ? esc(disabledReason) : text}</small></span></label>`;
    const noRelease = !consumption ? "Mit diesem Beleg sind keine Leistungen abgerechnet." : !releaseAllowed ? "Nicht möglich: Auftrag kaufmännisch abgeschlossen (Aufheben nur durch Administratoren)." : "";
    form.innerHTML = `${B.facts([
        ["Ursprungsbeleg", `${esc(billing.kindLabel)} ${esc(billing.externalNumber || billing.number)}<small>vom ${esc(format.date(billing.externalDate))} · ${esc(info.issuerLabel)}</small>`],
        ["Betrag", esc(money(billing.externalNetTotal))],
        info.state.correctedNetTotal !== "0.00" ? ["Bereits korrigiert", esc(money(info.state.correctedNetTotal))] : null,
        ["Noch korrigierbar", `<strong>${esc(money(remaining))}</strong>`],
      ])}
      ${modes.length > 1 ? `<fieldset class="billing-choice billing-choice-row billing-mode-choice"><legend>Vorgang</legend>${modes.map((key) => `<label class="check-inline billing-choice-option"><input type="radio" name="mode" value="${key}"${key === initial ? " checked" : ""}><span>${esc(MODES[key].label)}</span></label>`).join("")}
          <small class="muted billing-mode-hint" data-mode-hint></small></fieldset>`
        : `<input type="hidden" name="mode" value="${initial}">`}
      <div class="dialog-form-grid">
        ${B.field("Grund", `<select name="reasonCode" required><option value="">Bitte wählen</option>${reasons.map(([key, reason]) => `<option value="${esc(key)}">${esc(reason.label)}</option>`).join("")}</select>`, { required: true })}
        ${B.field("Begründung", '<input name="reasonText" maxlength="500" autocomplete="off">', { hint: "Bei „Sonstiges“ Pflicht" })}
        <label${own ? " hidden" : ""}><span class="field-label" data-label-number></span><input name="externalNumber" maxlength="100" autocomplete="off" required></label>
        <label${own ? " hidden" : ""}><span class="field-label" data-label-date></span><input name="externalDate" type="date" required value="${esc(B.today())}"></label>
        <label><span class="field-label" data-label-amount></span><input name="externalNetTotal" inputmode="decimal" required placeholder="0,00"><small class="muted">Positiv erfassen; die Wirkung ergibt sich aus dem Ursprungsbeleg.</small></label>
        ${own ? '<p class="muted">Calight erstellt den Korrekturbeleg mit eigener Nummer, heutigem Datum, Bezug auf die Rechnung und Umsatzsteuer wie in der Rechnung; das PDF wird archiviert.</p>'
          : B.field("Beleg-PDF (optional)", '<input name="file" type="file" accept="application/pdf,image/jpeg,image/png,image/webp">')}
      </div>
      <fieldset class="billing-choice" data-release-section${isCorrection ? " hidden" : ""}><legend>Leistungen erneut abrechnen?</legend>
        ${releaseOption("none", "Nein, nur den Betrag korrigieren", "z. B. Kulanz, Nachlass, Mängelabzug – Leistungen bleiben abgerechnet", "")}
        ${releaseOption("partial", "Bestimmte Leistungen freigeben", "Mengen unten wählen; sie werden wieder abrechenbar", noRelease)}
        ${releaseOption("full", "Alle zugeordneten Leistungen freigeben", "Alle noch mit diesem Beleg abgerechneten Leistungen werden wieder abrechenbar", noRelease)}
        ${consumption && !releaseAllowed ? '<p class="notice notice-warning">Der Auftrag ist kaufmännisch abgeschlossen. Leistungen freigeben kann nur ein Administrator (der Abschluss wird dabei aufgehoben). Ein reiner Betragsabzug ist möglich.</p>' : ""}
        ${consumption && info.permissions.reopensOnRelease ? '<p class="muted" data-reopen-note hidden>Werden Leistungen freigegeben, wird der kaufmännische Abschluss aufgehoben.</p>' : ""}
        <div data-release-items hidden>${itemsTable(info.items)}</div>
      </fieldset>
      <p class="notice" data-transfer-note hidden>${consumption ? "Die bisherigen Leistungszuordnungen werden auf die Ersatzrechnung übertragen." : "Mit diesem Beleg sind keine Leistungen abgerechnet; die Ersatzrechnung wird ohne Leistungszuordnung erfasst."}</p>
      ${isCorrection && info.releases.length ? '<p class="notice">Die mit dieser Korrektur freigegebenen Leistungen gelten nach dem Storno wieder als abgerechnet. Sind sie inzwischen erneut abgerechnet, reserviert oder ausgebucht, ist das Storno nicht möglich.</p>' : ""}
      <fieldset class="form-stack" data-replacement hidden><legend>Ersatzrechnung</legend><div class="dialog-form-grid">
        ${B.field("Rechnungsnummer", '<input name="replacementNumber" maxlength="100" autocomplete="off">', { required: true })}
        ${B.field("Rechnungsdatum", `<input name="replacementDate" type="date" value="${esc(B.today())}">`, { required: true })}
        ${B.field("Rechnungsbetrag netto", '<input name="replacementNetTotal" inputmode="decimal" placeholder="0,00">', { required: true })}
      </div></fieldset>
      <p class="field-error" data-dialog-error hidden></p>`;
    const el = form.elements;
    const currentMode = () => form.querySelector("[name=mode]:checked")?.value ?? form.querySelector("[name=mode]")?.value ?? initial;
    const apply = () => {
      const current = currentMode();
      const texts = MODES[current];
      const mark = ' <span aria-hidden="true">*</span>';
      const hint = form.querySelector("[data-mode-hint]");
      if (hint) hint.textContent = own && current === "correct" ? "Rechnungskorrektur über einen Teilbetrag (mindert den Rechnungsbetrag)" : texts.hint;
      form.querySelector("[data-label-number]").innerHTML = esc(texts.number) + mark;
      form.querySelector("[data-label-date]").innerHTML = esc(texts.date) + mark;
      form.querySelector("[data-label-amount]").innerHTML = esc(isCorrection ? "Stornobetrag netto" : texts.amount) + mark;
      const net = el.externalNetTotal;
      net.readOnly = current !== "correct";
      if (current !== "correct") net.value = String(remaining).replace(".", ",");
      const replace = current === "cancel_replace";
      form.querySelector("[data-replacement]").hidden = !replace;
      // Stornieren und ersetzen: keine Freigabe – die Leistungen gehen unmittelbar auf die Ersatzrechnung über.
      form.querySelector("[data-release-section]").hidden = isCorrection || replace;
      form.querySelector("[data-transfer-note]").hidden = !replace;
      // Nur eine zulässige Möglichkeit: automatisch wählen.
      const enabled = [...form.querySelectorAll("[name=releaseMode]")].filter((radio) => !radio.disabled);
      if (enabled.length === 1) enabled[0].checked = true;
      const release = form.querySelector("[name=releaseMode]:checked")?.value;
      form.querySelector("[data-release-items]").hidden = release !== "partial";
      const reopenNote = form.querySelector("[data-reopen-note]");
      if (reopenNote) reopenNote.hidden = !release || release === "none";
    };
    // Storno: standardmäßig werden alle noch gebundenen Leistungen wieder abrechenbar (bewusst änderbar).
    const presetForMode = () => {
      if (isCorrection || currentMode() !== "cancel") return;
      const full = form.querySelector("[name=releaseMode][value=full]");
      if (full && !full.disabled && !form.querySelector("[name=releaseMode]:checked")) full.checked = true;
    };
    form.addEventListener("change", (event) => {
      if (event.target.name === "mode") presetForMode();
      if (event.target.name === "reasonCode") {
        const preset = info.reasons[event.target.value]?.releaseMode;
        const radio = preset ? form.querySelector(`[name=releaseMode][value=${preset}]`) : null;
        if (radio && !radio.disabled) radio.checked = true;
        else if (preset) form.querySelector("[name=releaseMode][value=none]").checked = true;
      }
      apply();
    });
    presetForMode();
    apply();
    Calight.createDialog({
      title: isCorrection ? "Korrektur stornieren" : "Rechnungskorrektur",
      form,
      wide: true,
      submitLabel: "Vorschau",
      discardMessage: "Den Vorgang abbrechen?",
      initialFocus: modes.length > 1 ? "[name=mode]:checked" : "[name=reasonCode]",
      submit: async () => {
        const current = currentMode();
        const releaseMode = isCorrection || current === "cancel_replace" ? "none" : form.querySelector("[name=releaseMode]:checked")?.value;
        if (!el.reasonCode.value) throw new Error("Bitte einen Grund wählen.");
        if (!releaseMode) throw new Error("Bitte wählen, ob Leistungen abgerechnet bleiben oder freigegeben werden.");
        const releases = [...form.querySelectorAll("[name=release]")].filter((input) => input.value.trim())
          .map((input) => {
            const share = form.querySelector(`[name=releaseShare][data-item="${CSS.escape(input.dataset.item)}"]`)?.value;
            return { itemId: input.dataset.item, quantity: B.amountInput(input.value), ...(share ? { measurementId: share } : {}) };
          });
        if (releaseMode === "partial" && !releases.length) throw new Error("Bitte die freizugebenden Mengen eintragen.");
        const fields = {
          mode: current, reasonCode: el.reasonCode.value, reasonText: el.reasonText.value.trim(), releaseMode,
          releases: JSON.stringify(releaseMode === "partial" ? releases : []),
          externalNumber: el.externalNumber.value.trim(), externalDate: el.externalDate.value, externalNetTotal: B.amountInput(el.externalNetTotal.value),
          expectedRemaining: remaining,
        };
        if (current === "cancel_replace") {
          fields.replacement = JSON.stringify({ externalNumber: el.replacementNumber.value.trim(), externalDate: el.replacementDate.value, externalNetTotal: B.amountInput(el.replacementNetTotal.value) });
        }
        if (own) {
          delete fields.externalNumber;
          delete fields.externalDate;
        }
        const result = await runWithImpact(`/api/billings/${encodeURIComponent(billing.id)}/${own ? "invoice-corrections" : "corrections"}`, fields,
          { file: own ? null : el.file.files?.[0] ?? null, title: "Vorschau", confirmLabel: own ? "Korrekturbeleg verbindlich erstellen" : "Verbindlich erfassen" });
        onDone?.(result);
      },
    });
  }

  /** Ersatzrechnung zu einem bereits stornierten Beleg nachträglich erfassen. */
  function replacementDialog(billing, { onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `${B.facts([["Stornierte Rechnung", `${esc(billing.kindLabel)} ${esc(billing.externalNumber || billing.number)}`], ["Ursprünglicher Betrag", esc(money(billing.externalNetTotal))]])}
      <p class="muted">Die Ersatzrechnung wird als eigener Beleg erfasst. Leistungen ordnen Sie anschließend auf der Ersatzrechnung zu („Leistungen zuordnen“).</p>
      <div class="dialog-form-grid">
        ${B.field("Rechnungsnummer", '<input name="externalNumber" maxlength="100" autocomplete="off" required>', { required: true })}
        ${B.field("Rechnungsdatum", `<input name="externalDate" type="date" required value="${esc(B.today())}">`, { required: true })}
        ${B.field("Rechnungsbetrag netto", '<input name="externalNetTotal" inputmode="decimal" required placeholder="0,00">', { required: true })}
        ${B.field("Rechnungs-PDF (optional)", '<input name="file" type="file" accept="application/pdf,image/jpeg,image/png,image/webp">')}
      </div>
      <p class="field-error" data-dialog-error hidden></p>`;
    const el = form.elements;
    Calight.createDialog({
      title: "Ersatzrechnung erfassen", form, wide: true, submitLabel: "Ersatzrechnung erfassen", discardMessage: "Die Erfassung abbrechen?", initialFocus: "[name=externalNumber]",
      submit: async () => {
        const result = await B.withConfirmation((confirm) => B.send("/api/billings/record", {
          orderId: billing.orderId, kind: "replacement", relatedBillingId: billing.id, externalNumber: el.externalNumber.value.trim(),
          externalDate: el.externalDate.value, externalNetTotal: B.amountInput(el.externalNetTotal.value), confirm,
        }, { file: el.file.files?.[0] ?? null }));
        onDone?.(result);
      },
    });
  }

  // --- Ausbuchung ------------------------------------------------------------
  /**
   * Abrechnungsverzicht: Rapportleistungen bzw. ein Vertragsbetrag werden bewusst nicht berechnet.
   * Verfügbare Leistungen und der noch nicht berechnete Vertragswert werden angezeigt; Begründung
   * Pflicht, Betrag Pflicht ohne ausgewählte Leistung. Die Prüfung erfolgt serverseitig.
   */
  function writeOffDialog(overview, { onDone }) {
    // Phase 5.5.5: gemeinsame Leistungsauswahl – Aufmaß-, Vertrags- und Rapportleistungen sowie ein optionaler Betrag.
    if (globalThis.CalightServices && overview.orderId) {
      CalightServices.open({ orderId: overview.orderId, waive: { onDone } });
      return;
    }
    const items = (overview.workReportBilling?.reports || []).filter((report) => report.selectable)
      .flatMap((report) => report.items.filter((item) => Number(item.availableQuantity) > 0).map((item) => ({ ...item, reportNumber: report.number })));
    const remaining = overview.summary?.remainingContractNetTotal ?? null;
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `<p class="muted">Nicht berechnete Leistungen und Beträge erzeugen keinen Erlös und gelten nicht mehr als offen. Die Ausbuchung bleibt sichtbar und kann aufgehoben werden.</p>
      ${B.facts([
        ["Noch abrechenbare Rapportleistungen", items.length ? esc(format.count(items.length, "Leistung", "Leistungen")) : "Keine"],
        ["Noch nicht berechneter Vertragswert", remaining !== null ? esc(money(remaining)) : "Nicht bestimmbar"],
      ])}
      ${items.length ? `<div class="measurement-table-wrap"><table class="measurement-totals"><thead><tr><th>Rapport</th><th>Leistung</th><th class="m-num">Noch abrechenbar</th><th class="m-num">Nicht berechnen</th></tr></thead>
        <tbody>${items.map((item) => `<tr><td>${esc(item.reportNumber)}</td><td>${esc(item.description)}</td><td class="m-num">${esc(B.quantityText(item.availableQuantity))} ${esc(item.unit)}<small class="muted">${esc(money(item.availableAmount))}</small></td>
          <td class="m-num"><input class="billing-release-input" name="waive" data-item="${esc(item.id)}" inputmode="decimal" placeholder="0" aria-label="Menge nicht berechnen"> ${esc(item.unit)}</td></tr>`).join("")}</tbody></table></div>` : ""}
      <div class="dialog-form-grid">
        <label><span class="field-label" data-amount-label></span><input name="amount" inputmode="decimal" placeholder="0,00"><small class="muted">z. B. vereinbarter Verzicht auf einen Restbetrag</small></label>
        ${B.field("Begründung", '<input name="reasonText" maxlength="500" required autocomplete="off">', { required: true })}
      </div>
      <p class="field-error" data-dialog-error hidden></p>`;
    const el = form.elements;
    const chosen = () => [...form.querySelectorAll("[name=waive]")].filter((input) => input.value.trim() && Number(B.amountInput(input.value)) > 0);
    const sync = () => {
      const required = !chosen().length;
      el.amount.required = required;
      form.querySelector("[data-amount-label]").innerHTML = required ? 'Nicht berechneter Betrag netto <span aria-hidden="true">*</span>' : "Zusätzlich nicht berechneter Betrag netto (optional)";
    };
    form.addEventListener("input", sync);
    sync();
    Calight.createDialog({
      title: "Nicht berechnen", form, wide: true, submitLabel: "Vorschau", discardMessage: "Den Vorgang abbrechen?", initialFocus: "[name=reasonText]",
      submit: async () => {
        const entries = chosen().map((input) => ({ itemId: input.dataset.item, quantity: B.amountInput(input.value) }));
        const amount = B.amountInput(el.amount.value);
        if (!el.reasonText.value.trim()) throw new Error("Bitte begründen, warum nicht berechnet wird.");
        if (!entries.length && !(Number(amount) > 0)) throw new Error("Bitte Leistungen auswählen oder einen Betrag größer als 0 € angeben.");
        const result = await runWithImpact("/api/billings/write-off", { orderId: overview.orderId, items: entries, amount, reasonText: el.reasonText.value.trim() },
          { title: "Vorschau", confirmLabel: "Verbindlich ausbuchen" });
        onDone?.(result);
      },
    });
  }

  function reverseWriteOffDialog(billing, { onDone }) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `<p>Die ausgebuchten Leistungen werden wieder abrechenbar, der Verzicht entfällt. Die Ausbuchung bleibt im Verlauf sichtbar.</p>
      ${B.field("Begründung", '<input name="reasonText" maxlength="500" required autocomplete="off">', { required: true })}
      <p class="field-error" data-dialog-error hidden></p>`;
    Calight.createDialog({
      title: "Ausbuchung aufheben", form, submitLabel: "Vorschau", discardMessage: "Den Vorgang abbrechen?", initialFocus: "[name=reasonText]",
      submit: async () => {
        const result = await runWithImpact(`/api/billings/${encodeURIComponent(billing.id)}/reverse-write-off`, { reasonText: form.elements.reasonText.value.trim() },
          { title: "Vorschau", confirmLabel: "Ausbuchung aufheben" });
        onDone?.(result);
      },
    });
  }

  // --- Belegbeziehungen (Abrechnungsseite) -----------------------------------
  const link = (entry) => `<a class="offer-detail-main" href="/billings/${encodeURIComponent(entry.id)}"><strong>${esc(entry.kindLabel)} ${esc(entry.externalNumber || entry.number || "")}</strong>
    <small>${esc(entry.number || "")}${entry.externalDate ? ` · ${esc(format.date(entry.externalDate))}` : ""}${entry.reasonLabel ? ` · ${esc(entry.reasonLabel)}` : ""}${entry.reasonText ? ` – ${esc(entry.reasonText)}` : ""}</small></a>`;

  /** Ursprung, Folgebelege, Korrekturstand und Leistungsfreigaben eines Belegs. */
  function relationsHtml(billing) {
    const info = billing.correction;
    if (!info) return "";
    const parts = [];
    if (info.state.key !== "none" && info.state.key !== "open" || info.children.length) {
      parts.push(B.facts([
        ["Korrekturstand", info.state.label ? `<span class="status-badge status-billing-flag">${esc(info.state.label)}</span>` : "Nicht korrigiert"],
        ["Bereits korrigiert", esc(money(info.state.correctedNetTotal))],
        ["Noch korrigierbar", esc(money(info.state.remainingNetTotal))],
        info.effect !== null ? ["Wirkung auf den Erlös", esc(signed(info.effect))] : null,
      ]));
    } else if (info.effect !== null && ["credit", "cancellation"].includes(billing.kind)) {
      parts.push(B.facts([["Wirkung auf den Erlös", esc(signed(info.effect))], info.reasonLabel ? ["Grund", `${esc(info.reasonLabel)}${info.reasonText ? `<small>${esc(info.reasonText)}</small>` : ""}`] : null]));
    }
    if (info.origin) parts.push(`<h3>Bezieht sich auf</h3><div class="offer-detail-list"><div class="offer-detail-row">${link(info.origin)}<span class="m-num">${esc(money(info.origin.amount))}</span></div></div>`);
    if (info.children.length) {
      parts.push(`<h3>Folgebelege</h3><div class="offer-detail-list">${info.children.map((child) => `<div class="offer-detail-row">${link(child)}
        ${child.state?.label ? `<span class="status-badge status-billing-muted">${esc(child.state.label)}</span>` : ""}<span class="m-num">${esc(money(child.amount))}</span></div>`).join("")}</div>`);
    }
    if (info.releases.length) {
      parts.push(`<h3>Leistungsmengen</h3><div class="measurement-table-wrap"><table class="measurement-totals"><thead><tr><th>Wirkung</th><th>Herkunft</th><th>Leistung</th><th class="m-num">Menge</th><th class="m-num">Betrag</th></tr></thead>
        <tbody>${info.releases.map((release) => `<tr><td>${esc(release.directionLabel)}</td><td>${release.workReportId ? `<a href="/work-reports/${encodeURIComponent(release.workReportId)}">${esc(release.workReportNumber)}</a>` : esc(release.source || "")}</td>
          <td>${esc(release.description || "")}</td><td class="m-num">${esc(B.quantityText(release.quantity))} ${esc(release.unit || "")}</td><td class="m-num">${esc(money(release.amount))}</td></tr>`).join("")}</tbody></table></div>`);
    } else if (["credit", "cancellation"].includes(billing.kind)) {
      parts.push('<p class="muted">Keine Leistungsmengen freigegeben – die Leistungen bleiben abgerechnet.</p>');
    }
    return parts.join("");
  }

  globalThis.CalightBillingCorrections = Object.freeze({ impactHtml, correctionDialog, replacementDialog, writeOffDialog, reverseWriteOffDialog, relationsHtml });
})();
