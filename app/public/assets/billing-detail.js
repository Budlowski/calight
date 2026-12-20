// Abrechnungsseite: Entwurf bearbeiten, vorbereiten (Nummer, unveränderlicher Stand), Rechnung
// erfassen, verwerfen, Referenzdaten berichtigen, Rechnungs-PDF und Verlauf.
(() => {
  "use strict";

  const root = document.querySelector("#billing-detail");
  if (!root) return;
  const { esc, api, format, notify, exact } = Calight;
  const B = CalightBilling;
  const id = root.dataset.id;
  const message = root.querySelector("[data-message]");
  let billing = null;
  let dirty = false;

  const reload = async (notice = "") => {
    billing = await api(`/api/billings/${encodeURIComponent(id)}`);
    dirty = false;
    render();
    if (notice) Calight.toast(notice);
  };
  const fail = (exception) => notify(message, exception.message);

  const recipientText = (recipient) => (recipient
    ? `${esc(recipient.number ? `${recipient.number} · ${recipient.name}` : recipient.name)}${recipient.addressLines?.length ? `<small>${recipient.addressLines.map(esc).join("<br>")}</small>` : ""}`
    : '<span class="muted">Nicht festgelegt</span>');
  const period = () => (billing.periodFrom || billing.periodTo ? `${format.date(billing.periodFrom)} – ${format.date(billing.periodTo)}` : "–");

  function renderHeader() {
    root.querySelector("[data-number]").textContent = billing.number || "Entwurf ohne Nummer";
    root.querySelector("[data-title]").textContent = billing.title;
    root.querySelector("[data-current-crumb]").textContent = billing.number || "Entwurf";
    document.title = `${billing.number || "Entwurf"} · Abrechnungen`;
    root.querySelector("[data-status-line]").innerHTML = `${B.statusBadge(billing)}<span>${esc(billing.kindLabel)}</span><span>${esc(billing.originLabel)}</span>${B.flags(billing)}`;
    const p = billing.permissions;
    root.querySelector("[data-actions]").innerHTML = [
      p.prepare ? '<button class="button" type="button" data-prepare data-icon="check">Vorbereiten</button>' : "",
      p.book ? '<button class="button" type="button" data-book data-icon="clipboard-check">Rechnung erfassen</button>' : "",
      p.discard ? '<button class="button button-light" type="button" data-discard data-icon="x">Verwerfen</button>' : "",
      p.correct ? '<button class="button button-light" type="button" data-correct data-icon="square-pen">Referenzdaten berichtigen</button>' : "",
      p.delete ? '<button class="button button-light" type="button" data-delete data-icon="trash">Entwurf löschen</button>' : "",
    ].join("");
    const facts = [
      ["Kunde", esc(billing.customerName)],
      ["Auftrag", billing.order ? `<a href="/orders/${encodeURIComponent(billing.order.id)}#billing">${esc(billing.order.number)} · ${esc(billing.order.title)}</a>` : "–"],
      ["Objekt", esc(billing.projectName || "–")],
      ["Rechnungsempfänger", `${recipientText(billing.recipient)}${billing.recipient?.historical ? "<small>Stand bei Vorbereitung bzw. Erfassung</small>" : ""}`],
      ["Leistungszeitraum", esc(period())],
      ["Vorbereitet netto", billing.preparedNetTotal !== null ? esc(B.money(billing.preparedNetTotal)) : billing.status === "draft" ? `${esc(B.money(billing.draftNetTotal))}<small>Entwurf</small>` : "–"],
    ];
    if (billing.status === "booked") {
      facts.push(["Rechnungsnummer", esc(billing.externalNumber)], ["Belegdatum", esc(format.date(billing.externalDate))],
        ["Rechnungsbetrag netto", `${esc(B.money(billing.externalNetTotal))}${billing.externalGrossTotal !== null ? `<small>brutto ${esc(B.money(billing.externalGrossTotal))}</small>` : ""}`]);
      if (billing.hasDifference) facts.push(["Differenz", `${esc(B.money(billing.difference))}<small>${esc(billing.differenceReason)}</small>`]);
      if (billing.externalReference) facts.push(["Externe Referenz", esc(billing.externalReference)]);
    }
    if (billing.status === "discarded") facts.push(["Verworfen", `${esc(format.dateTime(billing.discardedAt))}<small>${esc(billing.discardReason)}</small>`]);
    root.querySelector("[data-facts]").innerHTML = facts.map(([label, value]) => `<div><dt>${label}</dt><dd>${value}</dd></div>`).join("");
  }

  function linesTable(lines) {
    if (!lines.length) return '<p class="empty-state">Keine Positionen.</p>';
    const total = lines.reduce((sum, line) => sum + exact.toUnits(line.lineTotal, 2), 0n);
    return `<div class="measurement-table-wrap"><table class="measurement-totals billing-lines-table"><thead><tr><th>Pos.</th><th>Art</th><th>Beschreibung</th><th class="m-num">Menge</th><th>Einheit</th><th class="m-num">Einzelpreis</th><th class="m-num">Gesamt netto</th></tr></thead>
      <tbody>${lines.map((line, index) => `<tr><td>${index + 1}</td><td>${esc(line.kindLabel)}</td><td>${esc(line.description)}</td>
        <td class="m-num">${line.quantity !== null ? esc(format.number(line.quantity, 3)) : ""}</td><td>${esc(line.unit)}</td>
        <td class="m-num">${line.unitPrice !== null ? esc(B.money(line.unitPrice)) : ""}</td><td class="m-num">${esc(B.money(line.lineTotal))}</td></tr>`).join("")}</tbody>
      <tfoot><tr><th colspan="6">Summe netto</th><th class="m-num">${esc(B.money(exact.fromUnits(total, 2)))}</th></tr></tfoot></table></div>`;
  }

  // --- Entwurf bearbeiten -------------------------------------------------
  const lineRow = (line, kinds) => {
    const progress = line.kind === "progress_amount";
    return `<tr data-line>
      <td><select name="kind" aria-label="Art">${Object.entries(kinds).map(([key, label]) => `<option value="${esc(key)}"${key === line.kind ? " selected" : ""}>${esc(label)}</option>`).join("")}</select></td>
      <td><input name="description" maxlength="500" value="${esc(line.description ?? "")}" aria-label="Beschreibung"${progress ? ' placeholder="Abschlag"' : ""}></td>
      <td>${progress ? "" : `<input name="quantity" inputmode="decimal" value="${esc(line.quantity !== null && line.quantity !== undefined ? String(line.quantity).replace(/\.?0+$/, "").replace(".", ",") : "")}" aria-label="Menge">`}</td>
      <td>${progress ? "" : `<input name="unit" maxlength="20" value="${esc(line.unit ?? "")}" aria-label="Einheit">`}</td>
      <td>${progress ? "" : `<input name="unitPrice" inputmode="decimal" value="${esc(line.unitPrice !== null && line.unitPrice !== undefined ? String(line.unitPrice).replace(".", ",") : "")}" aria-label="Einzelpreis">`}</td>
      <td class="m-num">${progress ? `<input name="lineTotal" inputmode="decimal" value="${esc(line.lineTotal !== undefined && line.lineTotal !== null ? String(line.lineTotal).replace(".", ",") : "")}" aria-label="Betrag">` : '<span data-line-total></span>'}</td>
      <td><button class="icon-button" type="button" data-remove-line data-icon="trash" title="Position entfernen" aria-label="Position entfernen"></button></td>
    </tr>`;
  };
  const validDecimal = (value) => value !== "" && exact.DECIMAL_PATTERN.test(value);
  function previewTotals(form) {
    let total = 0n;
    form.querySelectorAll("[data-line]").forEach((row) => {
      if (row.querySelector("[name=lineTotal]")) {
        const value = B.amountInput(row.querySelector("[name=lineTotal]").value);
        if (validDecimal(value)) total += exact.toUnits(value, 2);
        return;
      }
      const kind = row.querySelector("[name=kind]").value;
      const quantity = B.amountInput(row.querySelector("[name=quantity]").value) || (kind === "flat" ? "1" : "");
      const price = B.amountInput(row.querySelector("[name=unitPrice]").value);
      const cell = row.querySelector("[data-line-total]");
      if (validDecimal(quantity) && validDecimal(price)) {
        const cents = exact.lineCents(exact.toUnits(quantity, 3), price);
        total += cents;
        cell.textContent = B.money(exact.fromUnits(cents, 2));
      } else {
        cell.textContent = "–";
      }
    });
    form.querySelector("[data-draft-total]").textContent = B.money(exact.fromUnits(total, 2));
  }

  function renderEditor(container) {
    const kinds = billing.lineKinds;
    const lines = billing.lines.length ? billing.lines : [{ kind: Object.keys(kinds)[0], description: "", quantity: null, unit: "", unitPrice: null, lineTotal: null }];
    container.innerHTML = `<form class="form-stack" data-draft novalidate>
      <div class="form-grid">
        ${B.field("Bezeichnung", `<input name="title" maxlength="200" required value="${esc(billing.title)}">`, { required: true })}
        ${B.field("Leistungszeitraum von", `<input name="periodFrom" type="date" value="${esc(billing.periodFrom ?? "")}">`)}
        ${B.field("Leistungszeitraum bis", `<input name="periodTo" type="date" value="${esc(billing.periodTo ?? "")}">`)}
        ${B.field("Rechnungsempfänger", `<select name="recipientCustomerId" required>${billing.recipientCustomerId ? `<option value="${esc(billing.recipientCustomerId)}" selected>${esc(billing.recipient ? (billing.recipient.number ? `${billing.recipient.number} · ${billing.recipient.name}` : billing.recipient.name) : "")}</option>` : ""}</select>`, { required: true, hint: "Standard: Auftragskunde mit Rechnungsanschrift. Objektkontakte werden nie automatisch übernommen." })}
        ${B.field("Anschrift", `<select name="recipientAddressKey"><option value="${esc(billing.recipientAddressKey)}" selected>${esc(billing.recipient?.addressLines?.join(", ") || "Standardanschrift")}</option></select>`)}
      </div>
      <div class="measurement-table-wrap"><table class="measurement-totals billing-lines-table billing-lines-edit"><thead><tr><th>Art</th><th>Beschreibung</th><th class="m-num">Menge</th><th>Einheit</th><th class="m-num">Einzelpreis</th><th class="m-num">Gesamt netto</th><th></th></tr></thead>
        <tbody data-lines>${lines.map((line) => lineRow(line, kinds)).join("")}</tbody>
        <tfoot><tr><th colspan="5">Summe netto (Vorschau)</th><th class="m-num" data-draft-total></th><th></th></tr></tfoot></table></div>
      <div><button class="button button-light button-small" type="button" data-add-line data-icon="plus">Position hinzufügen</button></div>
      ${B.field("Interne Bemerkung (optional)", `<textarea name="notes" rows="2" maxlength="2000">${esc(billing.notes)}</textarea>`)}
      <p class="field-error" data-draft-error hidden></p>
      <div class="form-actions"><button class="button" type="submit" data-icon="save">Entwurf speichern</button></div>
    </form>`;
    const form = container.querySelector("[data-draft]");
    CalightPartnerPicker.attach(form.elements.recipientCustomerId, { purpose: "billings" });
    CalightPartnerPicker.details(form.elements.recipientCustomerId, { purpose: "billings", address: form.elements.recipientAddressKey });
    form.addEventListener("input", () => { dirty = true; previewTotals(form); });
    form.addEventListener("change", (event) => {
      dirty = true;
      if (event.target.name === "kind") {
        const row = event.target.closest("[data-line]");
        row.outerHTML = lineRow({ ...readLine(row), kind: event.target.value }, kinds);
      }
      previewTotals(form);
    });
    form.addEventListener("click", (event) => {
      if (event.target.closest("[data-add-line]")) {
        form.querySelector("[data-lines]").insertAdjacentHTML("beforeend", lineRow({ kind: Object.keys(kinds)[0] }, kinds));
        dirty = true;
        form.querySelector("[data-lines] [data-line]:last-child [name=description]").focus();
      }
      const remove = event.target.closest("[data-remove-line]");
      if (remove) { remove.closest("[data-line]").remove(); dirty = true; previewTotals(form); }
    });
    form.addEventListener("submit", async (event) => {
      event.preventDefault();
      await save(form).catch((exception) => {
        const error = form.querySelector("[data-draft-error]");
        error.textContent = exception.message;
        error.hidden = false;
      });
    });
    previewTotals(form);
  }
  const readLine = (row) => ({
    kind: row.querySelector("[name=kind]").value,
    description: row.querySelector("[name=description]").value.trim(),
    quantity: row.querySelector("[name=quantity]") ? B.amountInput(row.querySelector("[name=quantity]").value) : "",
    unit: row.querySelector("[name=unit]")?.value.trim() ?? "",
    unitPrice: row.querySelector("[name=unitPrice]") ? B.amountInput(row.querySelector("[name=unitPrice]").value) : "",
    lineTotal: row.querySelector("[name=lineTotal]") ? B.amountInput(row.querySelector("[name=lineTotal]").value) : "",
  });
  async function save(form) {
    const body = {
      version: billing.version, kind: billing.kind, title: form.elements.title.value.trim(), periodFrom: form.elements.periodFrom.value, periodTo: form.elements.periodTo.value,
      recipientCustomerId: form.elements.recipientCustomerId.value, recipientAddressKey: form.elements.recipientAddressKey.value,
      notes: form.elements.notes.value.trim(), lines: [...form.querySelectorAll("[data-line]")].map(readLine),
    };
    billing = await api(`/api/billings/${encodeURIComponent(id)}`, { method: "PUT", body });
    dirty = false;
    render();
    Calight.toast("Entwurf gespeichert.");
  }

  function renderContent() {
    const container = root.querySelector("[data-content]");
    const hint = root.querySelector("[data-content-hint]");
    if (billing.permissions.edit) {
      hint.textContent = "Entwurf ohne Nummer – mit „Vorbereiten“ erhält die Abrechnung ihre Nummer und wird unveränderlich.";
      renderEditor(container);
      return;
    }
    hint.textContent = billing.status === "draft" ? "Entwurf (nicht bearbeitbar: Auftrag kaufmännisch abgeschlossen oder Modul deaktiviert)." : "Unveränderlicher Stand.";
    container.innerHTML = `${linesTable(billing.lines)}${billing.notes ? `<p class="muted">Interne Bemerkung: ${esc(billing.notes)}</p>` : ""}`;
  }

  function renderFiles() {
    const section = root.querySelector("[data-files-section]");
    section.hidden = billing.status === "draft" && !billing.files.length;
    root.querySelector("[data-files-actions]").innerHTML = billing.permissions.upload
      ? `<label class="button button-light button-small" data-icon="file-up">${billing.files.some((file) => file.current) ? "PDF ersetzen" : "PDF hochladen"}<input type="file" data-upload accept="application/pdf,image/jpeg,image/png,image/webp" hidden></label>` : "";
    root.querySelector("[data-files]").innerHTML = billing.files.length
      ? `<div class="offer-detail-list">${billing.files.map((file) => `<div class="offer-detail-row">
          <a class="offer-detail-main" href="${esc(file.url)}" target="_blank" rel="noopener"><strong>${esc(file.name)}</strong><small>${esc(format.dateTime(file.uploadedAt))}${file.uploadedByName ? ` · ${esc(file.uploadedByName)}` : ""}${file.current ? "" : ` · ersetzt am ${esc(format.dateTime(file.replacedAt))}`}</small></a>
          <span class="status-badge ${file.current ? "status-billing-booked" : "status-billing-muted"}">${file.current ? "Aktuell" : "Ersetzt"}</span>
          <a class="table-action" data-icon="download" href="${esc(file.url)}?download=1">Herunterladen</a></div>`).join("")}</div>`
      : '<p class="empty-state">Noch kein Rechnungs-PDF hinterlegt.</p>';
  }

  function renderHistory() {
    root.querySelector("[data-history]").innerHTML = billing.events.map((event) => {
      const change = event.before || event.after
        ? `<br><small class="muted">${Object.keys({ ...(event.before || {}), ...(event.after || {}) }).map((key) => event.before
          ? `${esc(key)}: ${esc(event.before?.[key] ?? "–")} → ${esc(event.after?.[key] ?? "–")}`
          : `${esc(key)}: ${esc(event.after?.[key] ?? "–")}`).join(" · ")}</small>` : "";
      return `<div class="order-status-entry"><span class="status-badge status-billing-muted">${esc(event.label)}</span><span>${esc(event.userName || "")}${event.note ? `<br><small class="muted">${esc(event.note)}</small>` : ""}${change}</span><time datetime="${esc(event.at)}">${esc(format.dateTime(event.at))}</time></div>`;
    }).join("");
  }

  function render() {
    renderHeader();
    renderContent();
    renderFiles();
    renderHistory();
  }

  // --- Aktionen ------------------------------------------------------------
  root.addEventListener("click", async (event) => {
    const target = event.target.closest("button");
    if (!target || !root.querySelector("[data-actions]").contains(target)) return;
    try {
      if (target.matches("[data-prepare]")) {
        if (dirty) { await save(root.querySelector("[data-draft]")); }
        if (!await CalightModal.confirm({ title: "Abrechnung vorbereiten", content: `Die Abrechnung erhält eine Nummer und ist danach unveränderlich (Summe ${B.money(billing.draftNetTotal)} netto). Der Empfänger wird mit seinem aktuellen Stand festgehalten.`, confirmLabel: "Vorbereiten" })) return;
        await B.withConfirmation((confirm) => api(`/api/billings/${encodeURIComponent(id)}/prepare`, { method: "POST", body: { version: billing.version, confirm } }));
        await reload("Abrechnung vorbereitet.");
      } else if (target.matches("[data-book]")) {
        B.bookDialog(billing, { onDone: () => reload("Rechnung erfasst.").catch(fail) });
      } else if (target.matches("[data-discard]")) {
        B.discardDialog(billing, { onDone: () => reload("Abrechnung verworfen.").catch(fail) });
      } else if (target.matches("[data-correct]")) {
        B.correctDialog(billing, { onDone: () => reload("Referenzdaten berichtigt.").catch(fail) });
      } else if (target.matches("[data-delete]")) {
        if (!await CalightModal.confirm({ title: "Entwurf löschen", content: "Den Entwurf endgültig löschen? Entwürfe haben noch keine Nummer.", confirmLabel: "Löschen", danger: true })) return;
        await api(`/api/billings/${encodeURIComponent(id)}`, { method: "DELETE", body: { version: billing.version } });
        dirty = false;
        location.assign(billing.order ? `/orders/${encodeURIComponent(billing.order.id)}#billing` : "/billings");
      }
    } catch (exception) {
      fail(exception);
    }
  });

  root.querySelector("[data-files-actions]").addEventListener("change", async (event) => {
    const input = event.target.closest("[data-upload]");
    const file = input?.files?.[0];
    if (!file) return;
    try {
      let reason = "";
      if (billing.files.some((entry) => entry.current)) {
        const form = document.createElement("form");
        form.className = "form-stack";
        form.innerHTML = `<p>Das bisherige PDF bleibt als „ersetzt“ erhalten.</p>${B.field("Begründung", '<textarea name="reason" rows="2" maxlength="500" required></textarea>', { required: true })}`;
        const confirmed = await CalightModal.open({ title: "Rechnungs-PDF ersetzen", content: form, initialFocus: "[name=reason]", actions: [{ label: "Abbrechen", value: false }, { label: "Ersetzen", value: true, primary: true, validate: true }] });
        if (!confirmed) return;
        reason = form.elements.reason.value.trim();
      }
      await B.send(`/api/billings/${encodeURIComponent(id)}/files`, { reason }, { file });
      await reload("Rechnungs-PDF gespeichert.");
    } catch (exception) {
      fail(exception);
    } finally {
      input.value = "";
    }
  });

  window.addEventListener("beforeunload", (event) => { if (dirty) { event.preventDefault(); event.returnValue = ""; } });
  reload().catch(fail);
})();
