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

  function render() {
    heading.textContent = `Ansprechpartner (${contacts.length})`;
    // Gleiche Kontaktkarte wie am Objekt (Calight.contactCard), Aktionen am Kartenende.
    list.innerHTML = contacts.map((contact) => Calight.contactCard({
      contactId: contact.id, name: contact.name, primary: contact.primary, phones: [contact.mobile, contact.phone], email: contact.email,
      badges: [...(contact.primary ? [["Hauptansprechpartner", "status-active"]] : []), ...(contact.function ? [[contact.function, "project-role-badge"]] : []),
        ...(contact.inactive ? [["nicht mehr zugeordnet", "status-archived"]] : [])],
    }, { actions: `${contact.primary ? "" : `<button class="button button-light button-small" type="button" data-primary="${esc(contact.id)}">Als Hauptansprechpartner</button>`}
      <button class="icon-button icon-button-danger" type="button" data-remove="${esc(contact.id)}" data-icon="trash" title="Entfernen" aria-label="${esc(contact.name)} entfernen"></button>` })).join("");
    let empty = root.querySelector("[data-contacts-empty]");
    if (!empty) {
      empty = Object.assign(document.createElement("p"), { className: "empty-state", textContent: "Keine Ansprechpartner zugeordnet." });
      empty.dataset.contactsEmpty = "";
      list.after(empty);
    }
    empty.hidden = contacts.length > 0;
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

  // Auswahl nur bei Bedarf: kleiner Knopf „Zuordnen“ im Kopf blendet sie ein (wie im Kontaktdetail).
  const opener = root.querySelector("[data-contacts-open]");
  const toggleForm = (open) => {
    form.hidden = !open;
    opener?.setAttribute("aria-expanded", String(open));
    if (open) select.focus();
    else select.value = "";
  };
  opener?.addEventListener("click", () => toggleForm(form.hidden));
  root.querySelector("[data-contacts-close]")?.addEventListener("click", () => { toggleForm(false); opener?.focus(); });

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
    toggleForm(false);
  });
  list.addEventListener("click", (event) => {
    const primary = event.target.closest("[data-primary]");
    if (primary) save(contacts.map((contact) => ({ ...contact, primary: contact.id === primary.dataset.primary })));
    const remove = event.target.closest("[data-remove]");
    if (remove) save(contacts.filter((contact) => contact.id !== remove.dataset.remove));
  });
  loadPartner();
})();
