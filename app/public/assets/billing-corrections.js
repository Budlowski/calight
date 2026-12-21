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

  // --- Wirkungsübersicht -----------------------------------------------------
  /** Kompakte Übersicht vor dem Speichern (Ergebnis des serverseitigen Probelaufs). */
  function impactHtml(impact) {
    const rows = [
      ["Erlös (berechnet)", "invoicedNetTotal"],
      ["Abgerechnete Leistung", "billedPerformanceNetTotal"],
      ["Gewährte Nachlässe", "reductionNetTotal"],
      ["Nicht berechnet (ausgebucht)", "waivedNetTotal"],
      ["Wirksame Abschläge", "progressNetTotal"],
      ["Noch nicht berechneter Vertragswert", "remainingContractNetTotal"],
    ].filter(([, key]) => impact.before[key] !== impact.after[key] || key === "invoicedNetTotal");
    const documents = (impact.documents || []).map((doc) => `<li><strong>${esc(doc.kindLabel)}</strong> über ${esc(money(doc.amount))} netto · Wirkung auf den Erlös ${esc(signed(doc.effect))}</li>`).join("");
    const items = impact.releasedItems?.length
      ? `<h3>Leistungen</h3><ul>${impact.releasedItems.map((item) => `<li>${item.direction === "release" ? "Wieder abrechenbar" : "Erneut abgerechnet"}: Rapport ${esc(item.reportNumber)} – ${esc(item.description)}, ${esc(B.quantityText(item.quantity))} ${esc(item.unit)} (${esc(money(item.amount))})</li>`).join("")}</ul>`
      : '<p class="muted">Leistungsmengen bleiben unverändert abgerechnet; es wird nichts wieder abrechenbar.</p>';
    return `<div class="form-stack billing-impact">
      <ul>${documents}</ul>
      <table class="measurement-totals"><thead><tr><th>Auftrag</th><th class="m-num">Vorher</th><th class="m-num">Nachher</th></tr></thead>
        <tbody>${rows.map(([label, key]) => `<tr><td>${esc(label)}</td><td class="m-num">${esc(money(impact.before[key]))}</td><td class="m-num">${esc(money(impact.after[key]))}</td></tr>`).join("")}</tbody></table>
      ${impact.remainingCorrectable !== undefined ? `<p>Danach noch korrigierbar: <strong>${esc(money(impact.remainingCorrectable))}</strong></p>` : ""}
      ${items}
      ${impact.closed ? '<p class="notice notice-warning">Der Auftrag ist kaufmännisch abgeschlossen. Der Abschluss und der Auftragsstatus bleiben unverändert; der Beleg wird als „nach Abschluss erfasst“ gekennzeichnet.</p>' : ""}
    </div>`;
  }

  /** Probelauf (mit Hinweisbestätigung), Wirkung zeigen, danach verbindlich speichern. */
  async function runWithImpact(path, fields, { file = null, title, confirmLabel }) {
    let confirmed = false;
    const preview = await B.withConfirmation((confirm) => {
      confirmed = confirm;
      return B.send(path, { ...fields, dryRun: true, confirm });
    });
    const content = document.createElement("div");
    content.innerHTML = impactHtml(preview.impact);
    if (!await CalightModal.confirm({ title, content, confirmLabel })) throw new Error("Abgebrochen. Es wurde nichts gespeichert.");
    return B.send(path, { ...fields, dryRun: false, confirm: confirmed }, { file });
  }

  // --- Korrigieren, stornieren, ersetzen -------------------------------------
  const MODES = {
    correct: ["Korrigieren (Teilbetrag)", "Rechnungskorrektur bzw. Gutschrift an den Kunden über einen Teilbetrag"],
    cancel: ["Stornieren", "Storno über den gesamten noch wirksamen Betrag"],
    cancel_replace: ["Stornieren und Ersatzrechnung erfassen", "Storno und neue Rechnung in einem Schritt; die Leistungen gehen direkt auf die Ersatzrechnung über"],
  };

  function itemsTable(items) {
    const rows = items.filter((item) => Number(item.releasableQuantity) > 0);
    if (!rows.length) return '<p class="muted">Mit diesem Beleg sind keine Rapportleistungen abgerechnet.</p>';
    return `<div class="measurement-table-wrap"><table class="measurement-totals"><thead><tr><th>Rapport</th><th>Leistung</th><th class="m-num">Abgerechnet</th><th class="m-num">Wieder abrechenbar</th></tr></thead>
      <tbody>${rows.map((item) => `<tr><td>${esc(item.reportNumber)}</td><td>${esc(item.description)}</td>
        <td class="m-num">${esc(B.quantityText(item.releasableQuantity))} ${esc(item.unit)}</td>
        <td class="m-num"><input class="billing-release-input" name="release" data-item="${esc(item.itemId)}" data-max="${esc(item.releasableQuantity)}" inputmode="decimal" placeholder="0" aria-label="Menge wieder abrechenbar"> ${esc(item.unit)}</td></tr>`).join("")}</tbody></table></div>`;
  }

  /**
   * Korrektur-, Storno- bzw. Ersatzdialog zu einem erfassten Beleg.
   * mode: correct | cancel | cancel_replace
   */
  function correctionDialog(billing, mode, { onDone }) {
    const info = billing.correction;
    const remaining = info.state.remainingNetTotal;
    const isCorrection = ["credit", "cancellation"].includes(billing.kind);
    const reasons = Object.entries(info.reasons);
    const consumption = info.items.some((item) => Number(item.releasableQuantity) > 0);
    const releaseAllowed = info.permissions.release || mode === "cancel_replace";
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    const modes = isCorrection ? ["cancel"] : Object.keys(MODES).filter((key) => key !== "cancel_replace" || info.permissions.replace);
    form.innerHTML = `${B.facts([
        ["Ursprungsbeleg", `${esc(billing.kindLabel)} ${esc(billing.externalNumber || billing.number)}<small>vom ${esc(format.date(billing.externalDate))}</small>`],
        ["Betrag", esc(money(billing.externalNetTotal))],
        ["Bereits korrigiert", esc(money(info.state.correctedNetTotal))],
        ["Noch korrigierbar", `<strong>${esc(money(remaining))}</strong>`],
        ["Aussteller", esc(info.issuerLabel)],
      ])}
      <fieldset class="billing-choice"><legend>Vorgang</legend>${modes.map((key) => `<label class="check-inline billing-choice-option"><input type="radio" name="mode" value="${key}"${key === mode ? " checked" : ""}><span><strong>${esc(MODES[key][0])}</strong><small class="muted">${esc(MODES[key][1])}</small></span></label>`).join("")}</fieldset>
      <div class="dialog-form-grid">
        ${B.field("Grund", `<select name="reasonCode" required><option value="">Bitte wählen</option>${reasons.map(([key, reason]) => `<option value="${esc(key)}">${esc(reason.label)}</option>`).join("")}</select>`, { required: true })}
        ${B.field("Begründung", '<input name="reasonText" maxlength="500" autocomplete="off">', { hint: "Bei „Sonstiges“ Pflicht" })}
        ${B.field("Belegnummer (Korrektur/Storno)", '<input name="externalNumber" maxlength="100" autocomplete="off" required>', { required: true })}
        ${B.field("Belegdatum", `<input name="externalDate" type="date" required value="${esc(B.today())}">`, { required: true })}
        ${B.field("Betrag netto (positiv)", `<input name="externalNetTotal" inputmode="decimal" required placeholder="0,00">`, { required: true, hint: "Die Wirkung (Minderung bzw. Erhöhung) ergibt sich aus dem Ursprungsbeleg." })}
        ${B.field("Beleg-PDF (optional)", '<input name="file" type="file" accept="application/pdf,image/jpeg,image/png,image/webp">')}
      </div>
      <fieldset class="billing-choice" data-release-section${isCorrection ? " hidden" : ""}><legend>Leistungsmengen</legend>
        <label class="check-inline billing-choice-option"><input type="radio" name="releaseMode" value="none"><span><strong>Leistung bleibt abgerechnet</strong><small class="muted">z. B. Nachlass, Kulanz, Mängelabzug – nichts wird wieder abrechenbar</small></span></label>
        <label class="check-inline billing-choice-option" data-release-option><input type="radio" name="releaseMode" value="partial"${consumption ? "" : " disabled"}><span><strong>Teilmengen wieder abrechenbar</strong><small class="muted">z. B. Mengenfehler – Mengen unten wählen</small></span></label>
        <label class="check-inline billing-choice-option" data-release-option><input type="radio" name="releaseMode" value="full"${consumption ? "" : " disabled"}><span><strong>Alle Leistungen wieder abrechenbar</strong></span></label>
        ${releaseAllowed ? "" : '<p class="notice notice-warning">Der Auftrag ist kaufmännisch abgeschlossen. Leistungen können nur mit „Stornieren und Ersatzrechnung erfassen“ übertragen werden; sonst bitte die Abrechnung wieder öffnen.</p>'}
        <div data-release-items hidden>${itemsTable(info.items)}</div>
      </fieldset>
      ${isCorrection && info.releases.length ? '<p class="notice">Die mit dieser Korrektur wieder abrechenbar gewordenen Leistungen gelten nach dem Storno wieder als abgerechnet.</p>' : ""}
      <fieldset class="form-stack" data-replacement hidden><legend>Ersatzrechnung</legend><div class="dialog-form-grid">
        ${B.field("Rechnungsnummer", '<input name="replacementNumber" maxlength="100" autocomplete="off">', { required: true })}
        ${B.field("Rechnungsdatum", `<input name="replacementDate" type="date" value="${esc(B.today())}">`, { required: true })}
        ${B.field("Rechnungsbetrag netto", '<input name="replacementNetTotal" inputmode="decimal" placeholder="0,00">', { required: true })}
      </div></fieldset>
      <p class="field-error" data-dialog-error hidden></p>`;
    const el = form.elements;
    const apply = () => {
      const current = form.querySelector("[name=mode]:checked")?.value ?? mode;
      const net = el.externalNetTotal;
      net.readOnly = current !== "correct";
      if (current !== "correct") net.value = String(remaining).replace(".", ",");
      form.querySelector("[data-replacement]").hidden = current !== "cancel_replace";
      // Storno mit Ersatz: alle Leistungen gehen auf die Ersatzrechnung über.
      form.querySelectorAll("[name=releaseMode]").forEach((radio) => {
        radio.disabled = current === "cancel_replace" ? radio.value !== "full" && consumption : (radio.value !== "none" && (!consumption || !releaseAllowed));
      });
      if (current === "cancel_replace" && consumption) form.querySelector("[name=releaseMode][value=full]").checked = true;
      const release = form.querySelector("[name=releaseMode]:checked")?.value;
      form.querySelector("[data-release-items]").hidden = release !== "partial";
    };
    form.addEventListener("change", (event) => {
      if (event.target.name === "reasonCode") {
        const preset = info.reasons[event.target.value]?.releaseMode;
        const radio = preset ? form.querySelector(`[name=releaseMode][value=${preset}]`) : null;
        form.querySelectorAll("[name=releaseMode]").forEach((entry) => (entry.checked = false));
        if (radio && !radio.disabled) radio.checked = true;
        else if (preset) form.querySelector("[name=releaseMode][value=none]").checked = true;
      }
      apply();
    });
    apply();
    const title = isCorrection ? "Korrektur stornieren" : MODES[mode][0];
    Calight.createDialog({
      title,
      form,
      wide: true,
      submitLabel: "Wirkung prüfen",
      discardMessage: "Den Vorgang abbrechen?",
      initialFocus: "[name=reasonCode]",
      submit: async () => {
        const current = form.querySelector("[name=mode]:checked")?.value ?? mode;
        const releaseMode = isCorrection ? "none" : form.querySelector("[name=releaseMode]:checked")?.value;
        if (!el.reasonCode.value) throw new Error("Bitte einen Grund wählen.");
        if (!releaseMode) throw new Error("Bitte wählen, ob Leistungen wieder abrechenbar werden.");
        const releases = [...form.querySelectorAll("[name=release]")].filter((input) => input.value.trim())
          .map((input) => ({ itemId: input.dataset.item, quantity: B.amountInput(input.value) }));
        const fields = {
          mode: current, reasonCode: el.reasonCode.value, reasonText: el.reasonText.value.trim(), releaseMode,
          releases: JSON.stringify(releaseMode === "partial" ? releases : []),
          externalNumber: el.externalNumber.value.trim(), externalDate: el.externalDate.value, externalNetTotal: B.amountInput(el.externalNetTotal.value),
          expectedRemaining: remaining,
        };
        if (current === "cancel_replace") {
          fields.replacement = JSON.stringify({ externalNumber: el.replacementNumber.value.trim(), externalDate: el.replacementDate.value, externalNetTotal: B.amountInput(el.replacementNetTotal.value) });
        }
        const result = await runWithImpact(`/api/billings/${encodeURIComponent(billing.id)}/corrections`, fields,
          { file: el.file.files?.[0] ?? null, title: "Wirkung prüfen", confirmLabel: "Verbindlich erfassen" });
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
      <p class="muted">Die Ersatzrechnung wird als eigener Beleg erfasst. Rapportleistungen ordnen Sie anschließend auf der Ersatzrechnung zu.</p>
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
  /** Abrechnungsverzicht: Rapportleistungen bzw. Vertragsbetrag bewusst nicht berechnen. */
  function writeOffDialog(overview, { onDone }) {
    const items = (overview.workReportBilling?.reports || []).filter((report) => report.selectable)
      .flatMap((report) => report.items.filter((item) => Number(item.availableQuantity) > 0).map((item) => ({ ...item, reportNumber: report.number })));
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `<p class="muted">Ausgebuchte Leistungen und Beträge werden nicht berechnet, erzeugen keinen Erlös und gelten nicht mehr als offen. Die Ausbuchung bleibt sichtbar und kann aufgehoben werden.</p>
      ${items.length ? `<div class="measurement-table-wrap"><table class="measurement-totals"><thead><tr><th>Rapport</th><th>Leistung</th><th class="m-num">Noch abrechenbar</th><th class="m-num">Nicht berechnen</th></tr></thead>
        <tbody>${items.map((item) => `<tr><td>${esc(item.reportNumber)}</td><td>${esc(item.description)}</td><td class="m-num">${esc(B.quantityText(item.availableQuantity))} ${esc(item.unit)}</td>
          <td class="m-num"><input class="billing-release-input" name="waive" data-item="${esc(item.id)}" inputmode="decimal" placeholder="0" aria-label="Menge nicht berechnen"> ${esc(item.unit)}</td></tr>`).join("")}</tbody></table></div>` : ""}
      <div class="dialog-form-grid">
        ${B.field("Nicht berechneter Vertragsbetrag netto (optional)", '<input name="amount" inputmode="decimal" placeholder="0,00">', { hint: "z. B. vereinbarter Verzicht auf einen Restbetrag" })}
        ${B.field("Begründung", '<input name="reasonText" maxlength="500" required autocomplete="off">', { required: true })}
      </div>
      <p class="field-error" data-dialog-error hidden></p>`;
    const el = form.elements;
    Calight.createDialog({
      title: "Nicht berechnen (Ausbuchung)", form, wide: true, submitLabel: "Wirkung prüfen", discardMessage: "Den Vorgang abbrechen?", initialFocus: "[name=reasonText]",
      submit: async () => {
        const entries = [...form.querySelectorAll("[name=waive]")].filter((input) => input.value.trim()).map((input) => ({ itemId: input.dataset.item, quantity: B.amountInput(input.value) }));
        const result = await runWithImpact("/api/billings/write-off", { orderId: overview.orderId, items: entries, amount: B.amountInput(el.amount.value), reasonText: el.reasonText.value.trim() },
          { title: "Wirkung prüfen", confirmLabel: "Verbindlich ausbuchen" });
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
      title: "Ausbuchung aufheben", form, submitLabel: "Wirkung prüfen", discardMessage: "Den Vorgang abbrechen?", initialFocus: "[name=reasonText]",
      submit: async () => {
        const result = await runWithImpact(`/api/billings/${encodeURIComponent(billing.id)}/reverse-write-off`, { reasonText: form.elements.reasonText.value.trim() },
          { title: "Wirkung prüfen", confirmLabel: "Ausbuchung aufheben" });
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
      parts.push(`<h3>Leistungsmengen</h3><div class="measurement-table-wrap"><table class="measurement-totals"><thead><tr><th>Wirkung</th><th>Rapport</th><th>Leistung</th><th class="m-num">Menge</th><th class="m-num">Betrag</th></tr></thead>
        <tbody>${info.releases.map((release) => `<tr><td>${esc(release.directionLabel)}</td><td><a href="/work-reports/${encodeURIComponent(release.workReportId)}">${esc(release.workReportNumber)}</a></td>
          <td>${esc(release.description || "")}</td><td class="m-num">${esc(B.quantityText(release.quantity))} ${esc(release.unit || "")}</td><td class="m-num">${esc(money(release.amount))}</td></tr>`).join("")}</tbody></table></div>`);
    } else if (["credit", "cancellation"].includes(billing.kind)) {
      parts.push('<p class="muted">Keine Leistungsmengen freigegeben – die Leistungen bleiben abgerechnet.</p>');
    }
    return parts.join("");
  }

  globalThis.CalightBillingCorrections = Object.freeze({ impactHtml, correctionDialog, replacementDialog, writeOffDialog, reverseWriteOffDialog, relationsHtml });
})();
