(() => {
  "use strict";

  const root = document.querySelector("#offers-overview");
  if (!root) return;

  const { esc, api, format, notify } = Calight;
  const results = root.querySelector("#offer-list");
  const message = root.querySelector("#offers-message");
  const canWrite = root.dataset.canWrite === "1";
  const labels = { draft: "Entwurf", submitted: "Abgegeben", commissioned: "Angenommen", rejected: "Abgelehnt", discarded: "Verworfen" };
  // Gültigkeit (Phase 5.9.1): nur bei abgegebenen, noch nicht entschiedenen Ständen hervorheben; kein automatischer Statuswechsel.
  const today = new Date().toISOString().slice(0, 10);
  const expired = (offer) => offer.status === "submitted" && offer.validUntil && offer.validUntil < today;
  const validity = (offer) => (offer.status === "submitted" && offer.validUntil
    ? `<span class="offer-validity${expired(offer) ? " is-expired" : ""}">${expired(offer) ? "Abgelaufen seit" : "Gültig bis"} ${format.date(offer.validUntil)}</span>`
    : "");

  const href = (offer) => `/offers/${encodeURIComponent(offer.id)}`;
  const isChangeOrder = (offer) => offer.documentType === "change_order";
  // Die Dokumentart steht in eigener Spalte bzw. als Badge; Entwürfe ohne Nummer heißen einheitlich „Entwurf“.
  const number = (offer) => offer.offerNumber || "Entwurf";
  const revision = (offer) => (Number(offer.revision) > 0 ? ` · Revision ${Number(offer.revision)}` : "");
  const badge = (offer) => `<span class="status-badge status-${esc(offer.status)}">${esc(labels[offer.status] || offer.status)}</span>`;

  function actions(offer) {
    if (!canWrite) return "";
    const copy = `<button class="icon-button" type="button" data-icon="copy" data-copy-offer="${esc(offer.id)}" title="Kopieren" aria-label="Kopieren"></button>`;
    if (offer.status !== "draft") return copy;
    const label = isChangeOrder(offer) ? "Nachtragsentwurf" : "Angebotsentwurf";
    return `${copy}<button class="icon-button icon-button-danger" type="button" data-icon="trash" data-delete-offer="${esc(offer.id)}" data-confirm-message="${esc(`${label} ${offer.title} endgültig löschen?`)}" title="Löschen" aria-label="Löschen"></button>`;
  }

  // RC-027: Kopf Nummer/Status, Bezeichnung, Kunde und Objekt als Gruppe, Fuß mit Datumsangaben, Nettosumme und Aktionen.
  const dates = (offer) => (offer.handedOverOn && offer.status !== "draft"
    ? [`<span>Abgegeben ${format.date(offer.handedOverOn)}</span>`, validity(offer)]
    : [`<span>Geändert ${format.dateTime(offer.updatedAt)}</span>`]).filter(Boolean).join("");
  const renderCard = (offer) => `
    <article class="overview-card" tabindex="0" data-href="${href(offer)}">
      <div class="management-card-head">
        ${offer.offerNumber ? `<span class="service-number">${esc(offer.offerNumber)}${revision(offer)}</span>` : '<span class="muted">Noch ohne Nummer</span>'}
        <span class="management-card-badges">${isChangeOrder(offer) ? '<span class="status-badge document-type-badge">Nachtrag</span>' : ""}${badge(offer)}</span>
      </div>
      <div class="overview-card-title" title="${esc(offer.title)}">${esc(offer.title)}</div>
      <div class="overview-card-parties">
        <span title="${esc(offer.customerName)}">${esc(offer.customerName)}</span>
        ${offer.objectName && offer.objectName === offer.customerName ? "" : `<span class="muted" title="${esc(offer.objectName || "")}">${esc(offer.objectName || "Ohne Objekt")}</span>`}
      </div>
      <div class="overview-card-foot">
        <span class="overview-card-dates">${dates(offer)}</span>
        <strong class="overview-card-amount">${format.money(offer.netTotal)} <small>netto</small></strong>
        ${canWrite ? `<span class="overview-card-actions">${actions(offer)}</span>` : ""}
      </div>
    </article>`;

  const renderTable = (offers, header) => `
    <thead><tr>
      ${header("number", "Nummer", "cell-number")}${header("title", "Bezeichnung", "cell-title")}${header("customer", "Kunde", "cell-partner")}${header("object", "Objekt", "cell-object")}
      <th class="cell-type is-optional">Dokumentart</th>${header("status", "Status", "cell-status is-wide")}${header("net", "Nettosumme", "cell-money")}
      ${header("handover", "Abgegeben", "cell-date")}${header("updated", "Geändert", "cell-datetime is-optional")}${canWrite ? '<th class="cell-actions"><span class="visually-hidden">Aktionen</span></th>' : ""}
    </tr></thead>
    <tbody>${offers.map((offer) => `
      <tr tabindex="0" data-href="${href(offer)}">
        <td class="cell-number">${esc(number(offer))}${Number(offer.revision) > 0 ? `<small>Revision ${Number(offer.revision)}</small>` : ""}</td>
        <td class="cell-title" title="${esc(offer.title)}">${esc(offer.title)}</td>
        <td class="cell-partner" title="${esc(offer.customerName)}">${esc(offer.customerName)}</td>
        <td class="cell-object" title="${esc(offer.objectName || "")}">${offer.objectName ? esc(offer.objectName) : '<span class="muted">Ohne Objekt</span>'}</td>
        <td class="cell-type is-optional">${isChangeOrder(offer) ? "Nachtrag" : "Angebot"}</td>
        <td class="cell-status">${badge(offer)}${validity(offer)}</td>
        <td class="cell-money">${format.money(offer.netTotal)}</td>
        <td class="cell-date">${offer.handedOverOn && offer.status !== "draft" ? format.date(offer.handedOverOn) : "–"}</td>
        <td class="cell-datetime is-optional">${format.dateTime(offer.updatedAt)}</td>
        ${canWrite ? `<td class="cell-actions">${actions(offer)}</td>` : ""}
      </tr>`).join("")}</tbody>`;

  const list = CalightListView.createListPage({
    primaryFilters: ["status"],
    root,
    module: "offers",
    endpoint: "/api/offers",
    results,
    search: root.querySelector("#offer-search"),
    filters: { type: root.querySelector("#offer-document-type"), status: root.querySelector("#offer-status") },
    sortSelect: root.querySelector("#offer-sort"),
    count: root.querySelector("#offer-result-count"),
    reset: root.querySelector("#offer-reset"),
    message,
    defaultSort: "updated",
    sorts: {
      updated: { label: "Zuletzt geändert", type: "date", dir: "desc" },
      // Tatsächliches Abgabedatum (korrigierbar); Entwürfe ohne Abgabe stehen am Ende.
      handover: { label: "Abgegeben", type: "date", dir: "desc" },
      number: { label: "Nummer", dir: "asc" },
      title: { label: "Bezeichnung", dir: "asc" },
      customer: { label: "Kunde", dir: "asc" },
      object: { label: "Objekt", dir: "asc" },
      status: { label: "Status", dir: "asc" },
      net: { label: "Nettosumme", type: "number", dir: "desc" },
    },
    emptyText: "Noch keine Angebote vorhanden.",
    noMatchText: "Keine Angebote entsprechen der aktuellen Auswahl.",
    loadingText: "Angebote werden geladen …",
    renderTable,
    renderCard,
  });

  function createOffer(intent = null) {
    const form = root.querySelector("#new-offer-template").content.firstElementChild.cloneNode(true);
    CalightPartnerPicker.preselect(form.elements.customerId, intent, form.elements.contactPersonId);
    const file = form.querySelector("[data-import-file]");
    const basics = () => ({ objectId: form.elements.objectId.value, customerId: form.elements.customerId.value });
    // Phase 4.3: einheitliche Kundenauswahl mit Ansprechpartner und Anschrift (serverseitig geprüft).
    CalightPartnerPicker.attach(form.elements.customerId, { purpose: "offers" });
    CalightPartnerPicker.details(form.elements.customerId, { purpose: "offers", person: form.elements.contactPersonId, address: form.elements.addressKey });
    // Objekte sind kundenunabhängig: jedes aktive Objekt ist wählbar.
    Calight.searchableSelect(form.elements.objectId, { placeholder: "Objektnummer oder Bezeichnung eingeben …" });

    const dialog = Calight.createDialog({
      title: "Angebot anlegen",
      form,
      submitLabel: "Entwurf anlegen",
      discardMessage: "Den begonnenen Angebotsentwurf verwerfen?",
      initialFocus: ".suggest-select input",
      submit: async () => {
        const result = await api("/api/offers", { method: "POST", body: { ...basics(), title: form.elements.title.value,
          contactPersonId: form.elements.contactPersonId.value, addressKey: form.elements.addressKey.value } });
        location.assign(result.url);
      },
      extraActions: [{
        label: "JSON importieren",
        onClick: () => {
          if (!form.elements.customerId.value) {
            dialog.showError("Bitte zuerst einen Kunden auswählen.");
            return false;
          }
          file.value = "";
          file.click();
          return false;
        },
      }],
    });

    // Der Import startet erst nach der Dateiauswahl, nicht beim Klick auf den Button.
    file.addEventListener("change", async () => {
      const selected = file.files[0];
      if (!selected) return;
      try {
        if (selected.size > 5_000_000) throw new Error("Die JSON-Datei darf höchstens 5 MB groß sein.");
        let offer;
        try {
          offer = JSON.parse(await selected.text());
        } catch {
          throw new Error("Die Datei enthält kein gültiges JSON.");
        }
        const result = await api("/api/offers/import", { method: "POST", body: { ...basics(), offer } });
        location.assign(result.url);
      } catch (exception) {
        dialog.showError(exception.message);
      }
    });
  }

  async function copyOffer(button) {
    button.disabled = true;
    try {
      const result = await api(`/api/offers/${encodeURIComponent(button.dataset.copyOffer)}/copy`, { method: "POST" });
      location.assign(result.url);
    } catch (exception) {
      button.disabled = false;
      notify(message, exception.message);
    }
  }

  async function deleteOffer(button) {
    const id = button.dataset.deleteOffer;
    button.disabled = true;
    try {
      await api(`/api/offers/${encodeURIComponent(id)}`, { method: "DELETE" });
      await list.reload();
      notify(message, "Entwurf wurde gelöscht.", "success");
    } catch (exception) {
      button.disabled = false;
      notify(message, exception.message);
    }
  }

  root.querySelector("#new-offer")?.addEventListener("click", () => createOffer());
  // Schnellanlage aus dem Kontakt: Dialog mit vorausgewähltem Kunden öffnen (nur mit Schreibrecht).
  const offerIntent = CalightPartnerPicker.takeNewIntent();
  if (offerIntent && root.querySelector("#new-offer")) createOffer(offerIntent);
  results.addEventListener("click", (event) => {
    const copy = event.target.closest("[data-copy-offer]");
    const remove = event.target.closest("[data-delete-offer]");
    // Die Löschbestätigung übernimmt ui.js zentral über [data-delete-offer].
    if (copy) copyOffer(copy);
    else if (remove) deleteOffer(remove);
  });
  list.start();
})();
