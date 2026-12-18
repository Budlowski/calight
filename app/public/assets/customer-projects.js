// Übersichtsseite der Objekte (technisch „projects“). Kunden werden seit Phase 4.5 nur in der Kontaktverwaltung geführt.
(() => {
  "use strict";

  const root = document.querySelector("#customer-project-app");
  if (!root) return;

  const { esc, api, format } = Calight;
  const page = root.dataset.page;
  const canWrite = root.dataset.canWrite === "1";
  const message = root.querySelector("#admin-message");
  const results = root.querySelector("#project-list");
  // Bezeichnungen aus CustomerProjectService (Template), keine zweite Liste im Skript.
  const projectStatuses = JSON.parse(root.dataset.statusLabels || "{}");
  const objectTypes = JSON.parse(root.dataset.objectTypes || "{}");
  const typeLabel = (item) => (item.objectType ? objectTypes[item.objectType] || item.objectType : "");

  const projectHref = (item) => `/projects/${encodeURIComponent(item.id)}`;
  const place = (...parts) => parts.filter(Boolean).join(" ");
  const projectBadge = (item) => `<span class="status-badge status-${esc(item.status)}">${esc(projectStatuses[item.status] || item.status)}</span>`;

  function projectActions(item) {
    if (!canWrite) return "";
    return `<a class="icon-button" data-icon="square-pen" href="${projectHref(item)}/edit" title="Bearbeiten" aria-label="Bearbeiten"></a>`;
  }

  const projectCard = (item) => `
    <article class="overview-card${item.status === "archived" ? " archived-row" : ""}" tabindex="0" data-href="${projectHref(item)}">
      <div class="management-card-head"><span class="service-number">${esc(item.projectNumber || "Ohne Nr.")}</span>${projectBadge(item)}</div>
      <div class="overview-card-title" title="${esc(item.name)}">${esc(item.name)}</div>
      <div class="overview-card-meta">
        <span>${esc(typeLabel(item) || "Ohne Objekttyp")}</span>
        <span>${esc(place(item.sitePostalCode, item.siteCity) || "Kein Ort")}</span>
        <span>${Calight.format.count(item.offerCount, "Angebot", "Angebote")} · ${Calight.format.count(item.orderCount, "Auftrag", "Aufträge")}</span>
        <span>Geändert ${format.date(item.updatedAt)}</span>
      </div>
      ${canWrite ? `<div class="overview-card-actions">${projectActions(item)}</div>` : ""}
    </article>`;

  const projectTable = (items, header) => `
    <thead><tr>
      ${header("number", "Objektnummer", "cell-number")}${header("name", "Objektbezeichnung", "cell-title")}${header("type", "Objekttyp", "cell-text")}
      ${header("status", "Status", "cell-status")}${header("city", "Ort", "cell-text")}<th class="cell-count">Angebote</th><th class="cell-count">Aufträge</th>
      ${header("updated", "Geändert", "cell-date")}${canWrite ? '<th class="cell-actions">Aktionen</th>' : ""}
    </tr></thead>
    <tbody>${items.map((item) => `
      <tr tabindex="0" data-href="${projectHref(item)}"${item.status === "archived" ? ' class="archived-row"' : ""}>
        <td class="cell-number">${esc(item.projectNumber || "Ohne Nr.")}</td>
        <td class="cell-title" title="${esc(item.name)}">${esc(item.name)}</td>
        <td class="cell-text">${esc(typeLabel(item) || "–")}</td>
        <td class="cell-status">${projectBadge(item)}</td>
        <td class="cell-text">${esc(place(item.sitePostalCode, item.siteCity) || "–")}</td>
        <td class="cell-count">${item.offerCount}</td>
        <td class="cell-count">${item.orderCount}</td>
        <td class="cell-date">${format.date(item.updatedAt)}</td>
        ${canWrite ? `<td class="cell-actions">${projectActions(item)}</td>` : ""}
      </tr>`).join("")}</tbody>`;

  const list = CalightListView.createListPage({
    root,
    module: page,
    endpoint: "/api/projects",
    results,
    search: root.querySelector("#project-search"),
    filters: { status: root.querySelector("#project-status-filter"), type: root.querySelector("#project-type-filter") },
    sortSelect: root.querySelector("#project-sort"),
    count: root.querySelector("#project-result-count"),
    reset: root.querySelector("#project-reset"),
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
    renderTable: projectTable,
    renderCard: projectCard,
  });

  const addressFields = (prefix = "") => {
    const name = (key) => (prefix ? `${prefix}${key[0].toUpperCase()}${key.slice(1)}` : key);
    return `<label>Straße<input name="${name("street")}" maxlength="200"></label>
      <label>Hausnummer<input name="${name("houseNumber")}" maxlength="30"></label>
      <label>PLZ<input name="${name("postalCode")}" maxlength="20"></label>
      <label>Ort<input name="${name("city")}" maxlength="120"></label>`;
  };

  // Objekte werden ohne Kundenbezug angelegt; Kunden ergeben sich aus Angeboten und Aufträgen.
  function newProject() {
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
        <label>Objektnummer<input name="projectNumber" maxlength="100" placeholder="Automatisch"></label>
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
        const saved = await api("/api/projects", {
          method: "POST",
          body: { ...data, status: "active", autoProjectNumber: !data.projectNumber, siteCountry: "Deutschland" },
        });
        // Direkt im Formular weiter (Ansprechpartner zuordnen); Abbrechen führt zur Detailansicht.
        location.assign(`${projectHref(saved)}/edit`);
      },
    });
  }

  root.querySelector("#new-project")?.addEventListener("click", newProject);
  list.start();
})();
