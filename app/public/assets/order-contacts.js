// Auftrag (Phase 4.3): Ansprechpartner zuordnen, Hauptansprechpartner festlegen, entfernen.
// Auswahl aus den aktiven Ansprechpartnern des Auftragskunden (CalightPartnerPicker); neue Personen
// lassen sich bei Berechtigung direkt anlegen oder verknüpfen. Speichern über PUT /api/orders/{id}/contacts.
(() => {
  "use strict";

  const root = document.querySelector("[data-order-contacts][data-editable]");
  if (!root || !globalThis.CalightPartnerPicker) return;
  const { api, esc, notify } = Calight;
  const list = root.querySelector("[data-contacts-list]");
  const form = root.querySelector("[data-contacts-add]");
  const select = form.elements.personId;
  const message = root.querySelector("[data-contacts-message]");
  const heading = root.querySelector("[data-contacts-title]") || root.querySelector("h2");
  let contacts = JSON.parse(root.dataset.contacts || "[]");
  // Personen unter den Ansprechpartnern des Auftragsobjekts (eigene Gruppe, Migration 0063).
  const objectPersons = JSON.parse(root.dataset.objectContacts || "[]");
  let partner = null;

  const tel = (value) => `tel:${String(value).replace(/[^0-9+]/g, "")}`;
  function render() {
    heading.textContent = `Ansprechpartner (${contacts.length})`;
    list.innerHTML = contacts.length ? contacts.map((contact) => `
      <li data-contact="${esc(contact.id)}"><span><strong>${esc(contact.name)}</strong>${contact.function ? ` <span class="muted">· ${esc(contact.function)}</span>` : ""}
        ${contact.primary ? ' <span class="status-badge status-active">Hauptansprechpartner</span>' : ""}${contact.inactive ? ' <span class="status-badge status-archived">nicht mehr zugeordnet</span>' : ""}</span>
        <span class="order-contact-links">${[contact.mobile, contact.phone].filter(Boolean).map((phone) => `<a href="${esc(tel(phone))}" data-icon="phone">${esc(phone)}</a>`).join("")}${contact.email ? `<a href="mailto:${esc(contact.email)}" data-icon="mail">${esc(contact.email)}</a>` : ""}</span>
        <span class="order-contact-actions">
          ${contact.primary ? "" : `<button class="button button-light button-small" type="button" data-primary="${esc(contact.id)}">Als Hauptansprechpartner</button>`}
          <button class="icon-button icon-button-danger" type="button" data-remove="${esc(contact.id)}" data-icon="trash" title="Entfernen" aria-label="${esc(contact.name)} entfernen"></button>
        </span></li>`).join("") : '<li class="muted">Keine Ansprechpartner zugeordnet.</li>';
    const assigned = new Set(contacts.map((contact) => contact.id));
    const available = (partner?.persons || []).filter((person) => !assigned.has(person.id));
    const customerIds = new Set(available.map((person) => person.id));
    const objectAvailable = objectPersons.filter((person) => !assigned.has(person.id) && !customerIds.has(person.id));
    const option = (person) => `<option value="${esc(person.id)}">${esc(CalightPartnerPicker.personLabel(person))}</option>`;
    select.innerHTML = `<option value="">${available.length || objectAvailable.length ? "Ansprechpartner hinzufügen …" : "Keine weiteren Ansprechpartner"}</option>`
      + (objectAvailable.length
        ? `<optgroup label="Ansprechpartner des Kunden">${available.map(option).join("")}</optgroup><optgroup label="Ansprechpartner am Objekt">${objectAvailable.map(option).join("")}</optgroup>`
        : available.map(option).join(""))
      + (partner?.capabilities?.linkPerson || partner?.capabilities?.createPerson
        ? `<optgroup label="Weitere">${partner.capabilities.linkPerson ? '<option value="__link">Vorhandenen Kontakt verknüpfen …</option>' : ""}${partner.capabilities.createPerson ? '<option value="__new">Neue Person anlegen …</option>' : ""}</optgroup>`
        : "");
  }

  async function save(next) {
    try {
      const order = await api(`/api/orders/${encodeURIComponent(root.dataset.orderId)}/contacts`, {
        method: "PUT", body: { contacts: next.map((contact) => ({ id: contact.id, primary: contact.primary })) },
      });
      contacts = order.contacts || [];
      message.hidden = true;
      render();
    } catch (error) {
      notify(message, error.message, "error");
    }
  }

  async function loadPartner() {
    try {
      partner = await CalightPartnerPicker.partnerInfo("orders", root.dataset.customerId);
    } catch (error) {
      notify(message, error.message, "error");
    }
    render();
  }

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    let id = select.value;
    if (!id) return;
    if (id === "__new" || id === "__link") {
      id = await CalightPartnerPicker.personDialog(partner, { mode: id === "__new" ? "create" : "link" });
      select.value = "";
      if (!id) return;
      await loadPartner();
    }
    // Der erste Ansprechpartner wird Hauptansprechpartner; die Funktion stammt aus der Beziehung.
    await save([...contacts, { id, primary: contacts.length === 0 }]);
  });
  list.addEventListener("click", (event) => {
    const primary = event.target.closest("[data-primary]");
    if (primary) save(contacts.map((contact) => ({ ...contact, primary: contact.id === primary.dataset.primary })));
    const remove = event.target.closest("[data-remove]");
    if (remove) save(contacts.filter((contact) => contact.id !== remove.dataset.remove));
  });
  loadPartner();
})();
