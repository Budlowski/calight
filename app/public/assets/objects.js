// Übersichtsseite der Objekte. Kunden werden seit Phase 4.5 nur in der Kontaktverwaltung geführt.
(() => {
  "use strict";

  const root = document.querySelector("#objects-app");
  if (!root) return;

  const { esc, api, format } = Calight;
  const page = root.dataset.page;
  const canWrite = root.dataset.canWrite === "1";
  const message = root.querySelector("#admin-message");
  const results = root.querySelector("#object-list");
  // Bezeichnungen aus ObjectService (Template), keine zweite Liste im Skript.
  const objectStatuses = JSON.parse(root.dataset.statusLabels || "{}");
  const objectTypes = JSON.parse(root.dataset.objectTypes || "{}");
  const typeLabel = (item) => (item.objectType ? objectTypes[item.objectType] || item.objectType : "");

  const objectHref = (item) => `/objects/${encodeURIComponent(item.id)}`;
  const place = (...parts) => parts.filter(Boolean).join(" ");
  const objectBadge = (item) => `<span class="status-badge status-${esc(item.status)}">${esc(objectStatuses[item.status] || item.status)}</span>`;

  function objectActions(item) {
    if (!canWrite) return "";
    return `<a class="icon-button" data-icon="square-pen" href="${objectHref(item)}/edit" title="Bearbeiten" aria-label="Bearbeiten"></a>`;
  }

  // RC-024: Typ und Ort als Gruppe, Angebote/Aufträge gebündelt, Änderungsdatum nachrangig, Aktion im Fuß.
  const objectCard = (item) => `
    <article class="overview-card${item.status === "archived" ? " archived-row" : ""}" tabindex="0" data-href="${objectHref(item)}">
      <div class="management-card-head"><span class="service-number">${esc(item.objectNumber || "Ohne Nr.")}</span>${objectBadge(item)}</div>
      <div class="overview-card-title" title="${esc(item.name)}">${esc(item.name)}</div>
      <div class="overview-card-parties">
        <span>${esc(typeLabel(item) || "Ohne Objekttyp")}</span>
        <span class="muted">${esc(place(item.sitePostalCode, item.siteCity) || "Kein Ort")}</span>
      </div>
      <div class="overview-card-foot">
        <span class="overview-card-dates"><span>${Calight.format.count(item.offerCount, "Angebot", "Angebote")} · ${Calight.format.count(item.orderCount, "Auftrag", "Aufträge")}</span><span>Geändert ${format.date(item.updatedAt)}</span></span>
        ${canWrite ? `<span class="overview-card-actions">${objectActions(item)}</span>` : ""}
      </div>
    </article>`;

  const objectTable = (items, header) => `
    <thead><tr>
      ${header("number", "Objektnummer", "cell-number")}${header("name", "Objektbezeichnung", "cell-title")}${header("type", "Objekttyp", "cell-kind")}
      ${header("status", "Status", "cell-status is-compact")}${header("city", "Ort", "cell-place")}<th class="cell-count">Angebote</th><th class="cell-count">Aufträge</th>
      ${header("updated", "Geändert", "cell-date")}${canWrite ? '<th class="cell-action"><span class="visually-hidden">Aktionen</span></th>' : ""}
    </tr></thead>
    <tbody>${items.map((item) => `
      <tr tabindex="0" data-href="${objectHref(item)}"${item.status === "archived" ? ' class="archived-row"' : ""}>
        <td class="cell-number">${esc(item.objectNumber || "Ohne Nr.")}</td>
        <td class="cell-title" title="${esc(item.name)}">${esc(item.name)}</td>
        <td class="cell-kind">${esc(typeLabel(item) || "–")}</td>
        <td class="cell-status">${objectBadge(item)}</td>
        <td class="cell-place">${esc(place(item.sitePostalCode, item.siteCity) || "–")}</td>
        <td class="cell-count">${item.offerCount}</td>
        <td class="cell-count">${item.orderCount}</td>
        <td class="cell-date">${format.date(item.updatedAt)}</td>
        ${canWrite ? `<td class="cell-action">${objectActions(item)}</td>` : ""}
      </tr>`).join("")}</tbody>`;

  const list = CalightListView.createListPage({
    root,
    module: page,
    endpoint: "/api/objects",
    results,
    search: root.querySelector("#object-search"),
    filters: { status: root.querySelector("#object-status-filter"), type: root.querySelector("#object-type-filter") },
    sortSelect: root.querySelector("#object-sort"),
    count: root.querySelector("#object-result-count"),
    reset: root.querySelector("#object-reset"),
    message,
    defaultSort: "updated",
    sorts: {
      updated: { label: "Zuletzt geändert", type: "date", dir: "desc" },
      number: { label: "Objektnummer", dir: "asc" },
      name: { label: "Objektbezeichnung", dir: "asc" },
      type: { label: "Objekttyp", dir: "asc" },
      status: { label: "Status", dir: "asc" },
      city: { label: "Ort", dir: "asc" },
    },
    emptyText: "Noch keine Objekte vorhanden.",
    noMatchText: "Keine Objekte entsprechen der aktuellen Auswahl.",
    loadingText: "Objekte werden geladen …",
    renderTable: objectTable,
    renderCard: objectCard,
  });

  const addressFields = (prefix = "") => {
    const name = (key) => (prefix ? `${prefix}${key[0].toUpperCase()}${key.slice(1)}` : key);
    return `<label>Straße<input name="${name("street")}" maxlength="200"></label>
      <label>Hausnummer<input name="${name("houseNumber")}" maxlength="30"></label>
      <label>PLZ<input name="${name("postalCode")}" maxlength="20"></label>
      <label>Ort<input name="${name("city")}" maxlength="120"></label>`;
  };

  // Objekte werden ohne Kundenbezug angelegt; Kunden ergeben sich aus Angeboten und Aufträgen.
  function newObject() {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    const typeOptions = Object.entries(objectTypes)
      .map(([value, label]) => `<option value="${esc(value)}">${esc(label)}</option>`)
      .join("");
    form.innerHTML = `
      <div class="dialog-form-grid">
        <label class="span-all">Objektbezeichnung <span aria-hidden="true">*</span><input name="name" maxlength="200" required></label>
        <label>Objekttyp (optional)<select name="objectType"><option value="">Ohne Objekttyp</option>${typeOptions}</select></label>
        <label>Objektnummer<input name="objectNumber" maxlength="100" placeholder="Automatisch"></label>
        ${addressFields("site")}
      </div>
      <p class="field-error" data-dialog-error hidden></p>`;

    Calight.createDialog({
      title: "Objekt anlegen",
      form,
      submitLabel: "Anlegen",
      discardMessage: "Das begonnene Objekt verwerfen?",
      initialFocus: '[name="name"]',
      submit: async () => {
        const data = Object.fromEntries(new FormData(form));
        const saved = await api("/api/objects", {
          method: "POST",
          body: { ...data, status: "active", autoObjectNumber: !data.objectNumber, siteCountry: "Deutschland" },
        });
        // Direkt im Formular weiter (Ansprechpartner zuordnen); Abbrechen führt zur Detailansicht.
        location.assign(`${objectHref(saved)}/edit`);
      },
    });
  }

  root.querySelector("#new-object")?.addEventListener("click", newObject);
  list.start();
})();
