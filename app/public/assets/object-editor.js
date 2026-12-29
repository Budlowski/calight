// Bearbeitungsseite der Objekte (/objects/{id}/edit): Objektstammdaten und objektbezogene
// Ansprechpartner (Migration 0063). Beides wird gemeinsam gespeichert; Abbrechen verwirft.
// Die frühere Kundenbearbeitung ist seit Phase 4.5 entfernt (Kontaktverwaltung).
(() => {
  "use strict";

  const root = document.querySelector("#object-editor");
  if (!root) return;

  const { api, esc, notify } = Calight;
  const id = root.dataset.id;
  const form = root.querySelector("form");
  const error = root.querySelector("[data-error]");
  const message = root.querySelector("[data-message]");
  const returnUrl = root.dataset.returnUrl || "";
  const endpoint = `/api/objects/${encodeURIComponent(id)}`;
  const initial = JSON.parse(root.querySelector("[data-object-editor]")?.textContent || "{}");
  const roles = initial.roles || {};
  const section = root.querySelector("[data-object-contacts]");
  const rowsBox = section?.querySelector("[data-object-contact-rows]");
  const searchBox = section?.querySelector("[data-object-contact-search]");

  let item = initial.object || null;
  let contacts = (initial.contacts || []).map((contact) => ({ ...contact }));
  let dirty = false;
  let saving = false;

  // Objekte sind kundenunabhängig: keine Kundenfelder.
  const OBJECT_FIELDS = ["objectNumber", "name", "status", "objectType", "description", "siteStreet", "siteHouseNumber", "sitePostalCode", "siteCity", "siteCountry"];

  function fillObject() {
    for (const name of OBJECT_FIELDS) form.elements[name].value = item[name] ?? "";
  }

  const STATUS_NOTES = { archived: "Kontakt archiviert", source_missing: "Externe Quelle fehlt" };
  const roleOptions = (selected) => Object.entries(roles)
    .map(([value, label]) => `<option value="${esc(value)}"${value === selected ? " selected" : ""}>${esc(label)}</option>`).join("");
  const communication = (contact) => [contact.mobile, contact.phone, contact.email].filter(Boolean).map(esc).join(" · ");

  function renderContacts() {
    if (!rowsBox) return;
    if (!contacts.length) {
      rowsBox.innerHTML = '<p class="empty-state">Noch keine Ansprechpartner zugeordnet.</p>';
      return;
    }
    rowsBox.innerHTML = `<div class="table-wrap"><table class="object-contact-table">
      <colgroup><col class="object-contact-col-star"><col class="object-contact-col-name"><col class="object-contact-col-role"><col class="object-contact-col-note"><col class="object-contact-col-actions"></colgroup>
      <thead><tr><th class="object-contact-star"><span class="visually-hidden">Hauptansprechpartner</span></th><th>Kontakt</th><th>Rolle</th><th>Bemerkung</th><th><span class="visually-hidden">Aktionen</span></th></tr></thead>
      <tbody>${contacts.map((contact, index) => `
        <tr data-index="${index}">
          <td class="object-contact-star"><label class="contact-pref contact-pref-star" title="Als Hauptansprechpartner festlegen"><input type="radio" name="object-contact-primary" data-primary${contact.primary ? " checked" : ""}><span aria-hidden="true">★</span><span class="visually-hidden">${esc(contact.name)} als Hauptansprechpartner festlegen</span></label></td>
          <td data-label="Kontakt"><strong>${esc(contact.name)}</strong>${contact.organization ? ` <span class="muted">· ${esc(contact.organization)}</span>` : ""}
            ${STATUS_NOTES[contact.contactStatus] ? ` <span class="status-badge status-archived">${esc(STATUS_NOTES[contact.contactStatus])}</span>` : ""}
            ${communication(contact) ? `<small class="muted object-contact-communication">${communication(contact)}</small>` : ""}</td>
          <td data-label="Rolle"><select data-role aria-label="Rolle von ${esc(contact.name)}">${roleOptions(contact.role)}</select>
            <input data-role-label maxlength="100" placeholder="Rollenbezeichnung" aria-label="Eigene Rollenbezeichnung" value="${esc(contact.roleLabel || "")}"${contact.role === "custom" ? "" : " hidden"}></td>
          <td data-label="Bemerkung"><input data-note maxlength="1000" aria-label="Bemerkung zu ${esc(contact.name)}" value="${esc(contact.note || "")}"></td>
          <td class="object-contact-actions"><button class="icon-button icon-button-danger" type="button" data-remove-contact data-icon="trash" title="Zuordnung entfernen" aria-label="Zuordnung von ${esc(contact.name)} entfernen"></button></td>
        </tr>`).join("")}</tbody></table></div>`;
  }

  const rowOf = (target) => contacts[Number(target.closest("[data-index]")?.dataset.index)];
  rowsBox?.addEventListener("input", (event) => {
    const contact = rowOf(event.target);
    if (!contact) return;
    if (event.target.matches("[data-role-label]")) contact.roleLabel = event.target.value;
    if (event.target.matches("[data-note]")) contact.note = event.target.value;
    dirty = true;
  });
  rowsBox?.addEventListener("change", (event) => {
    const contact = rowOf(event.target);
    if (!contact) return;
    if (event.target.matches("[data-role]")) {
      contact.role = event.target.value;
      const label = event.target.parentElement.querySelector("[data-role-label]");
      label.hidden = contact.role !== "custom";
      if (!label.hidden) label.focus();
    }
    if (event.target.matches("[data-primary]")) contacts.forEach((row) => { row.primary = row === contact; });
    dirty = true;
  });
  rowsBox?.addEventListener("click", (event) => {
    if (!event.target.closest("[data-remove-contact]")) return;
    // Entfernt nur die Zuordnung (wirksam beim Speichern); der Kontakt selbst bleibt unverändert.
    contacts.splice(contacts.indexOf(rowOf(event.target)), 1);
    dirty = true;
    renderContacts();
  });

  if (searchBox && globalThis.CalightPartnerPicker) {
    const input = searchBox.querySelector("input");
    section.querySelector("[data-add-object-contact]")?.addEventListener("click", () => {
      searchBox.hidden = false;
      input.focus();
    });
    CalightPartnerPicker.contactSearch({
      input, list: searchBox.querySelector(".suggest-select > div"), clear: searchBox.querySelector(".suggest-clear"),
      onError: (exception) => notify(message, exception.message, "error"),
      choose: (contact) => {
        // Rolle danach in der Zeile wählen; ein Kontakt darf mehrere Rollen haben (je eine Zeile).
        contacts.push({ id: "", contactId: contact.id, name: contact.displayName, organization: contact.kind === "org" ? "" : (contact.organization || ""),
          kind: contact.kind, role: "other", roleLabel: "", note: "", primary: contacts.length === 0, contactStatus: "active",
          phone: contact.phone || "", mobile: "", email: contact.email || "" });
        dirty = true;
        searchBox.hidden = true;
        renderContacts();
        rowsBox.querySelector(`tr[data-index="${contacts.length - 1}"] [data-role]`)?.focus();
      },
    });
  }

  const payload = () => ({
    ...Object.fromEntries(new FormData(form)),
    legacySiteAddress: item.legacySiteAddress || "",
    version: item.version || 1,
    contacts: contacts.map((contact) => ({ id: contact.id, contactId: contact.contactId, role: contact.role,
      roleLabel: contact.role === "custom" ? String(contact.roleLabel || "").trim() : "", note: String(contact.note || "").trim(), primary: Boolean(contact.primary) })),
  });

  form.addEventListener("input", () => { dirty = true; });
  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (saving || !form.reportValidity()) return;
    // Speichern sitzt im Seitenkopf (form-Attribut) – wie auf den übrigen Detailseiten.
    const submit = document.querySelector(`[type="submit"][form="${form.id}"]`) || { disabled: false };
    saving = true;
    submit.disabled = true;
    error.hidden = true;
    try {
      const saved = await api(endpoint, { method: "PUT", body: payload() });
      dirty = false;
      if (returnUrl) {
        location.assign(returnUrl);
        return;
      }
      item = saved;
      contacts = saved.contacts || [];
      fillObject();
      renderContacts();
      notify(message, "Objekt wurde gespeichert.", "success");
    } catch (exception) {
      error.textContent = exception.message;
      error.hidden = false;
      error.scrollIntoView({ block: "nearest" });
    } finally {
      saving = false;
      submit.disabled = false;
    }
  });

  // Abbrechen verwirft ungespeicherte Änderungen ohne Rückfrage und kehrt zur Detailansicht zurück.
  root.querySelector("[data-cancel]")?.addEventListener("click", () => { dirty = false; });

  window.addEventListener("beforeunload", (event) => {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = "";
  });

  if (!item) {
    notify(message, "Objekt wurde nicht gefunden.");
    return;
  }
  fillObject();
  renderContacts();
})();
