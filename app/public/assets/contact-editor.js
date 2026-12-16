// Kontakteditor (Phase 4.2): ein Editor für Personen und Organisationen mit Mehrfachwerten.
// Jeder vorhandene Wert trägt seine Referenz („TEL:0“); der Server ändert nur diese Eigenschaften
// und erhält alles Übrige der vCard. Die Version schützt vor parallelen Änderungen.
(() => {
  "use strict";

  const root = document.querySelector("#contact-editor");
  if (!root) return;

  const { api, esc } = Calight;
  const { PHONE_TYPES, EMAIL_TYPES, ADDRESS_PURPOSES, cardPayload, suggestedName } = CalightContacts;
  const contact = JSON.parse(root.dataset.contact || "null");
  const form = root.querySelector("[data-contact-form]");
  const errorBox = root.querySelector("[data-form-error]");
  const card = contact?.card ?? {
    kind: root.dataset.initialKind === "org" ? "org" : "individual",
    formatted_name: "", prefix: "", given_name: "", family_name: "", organization: "", title: "", note: "", categories: [],
    emails: [], phones: [], addresses: [], websites: [], other_properties: [],
  };
  let dirty = false;
  let saving = false;
  let counter = 0;

  // ---------------------------------------------------------------------------
  // Mehrfachwerte
  // ---------------------------------------------------------------------------
  const options = (labels, selected) => Object.entries(labels).map(([key, label]) => `<option value="${key}"${key === selected ? " selected" : ""}>${esc(label)}</option>`).join("");

  const templates = {
    phones: (row) => `
      <select name="type" aria-label="Art der Telefonnummer">${options(PHONE_TYPES, row.type || "work")}</select>
      <input name="value" type="tel" maxlength="200" value="${esc(row.value || "")}" aria-label="Telefonnummer" placeholder="Telefonnummer">
      <label class="check-inline contact-pref" title="Bevorzugte Telefonnummer"><input type="radio" name="pref-phones" data-pref${row.pref ? " checked" : ""}> bevorzugt</label>`,
    emails: (row) => `
      <select name="type" aria-label="Art der E-Mail-Adresse">${options(EMAIL_TYPES, row.type || "work")}</select>
      <input name="value" type="email" maxlength="200" value="${esc(row.value || "")}" aria-label="E-Mail-Adresse" placeholder="E-Mail-Adresse">
      <label class="check-inline contact-pref" title="Bevorzugte E-Mail-Adresse"><input type="radio" name="pref-emails" data-pref${row.pref ? " checked" : ""}> bevorzugt</label>`,
    websites: (row) => `<input name="value" type="url" maxlength="200" value="${esc(row.value || "")}" aria-label="Website" placeholder="https://…" class="contact-wide-input">`,
    addresses: (row) => `
      <div class="contact-address-grid">
        <select name="purpose" aria-label="Zweck der Anschrift">${options(ADDRESS_PURPOSES, row.purpose || "invoice")}</select>
        <input name="label" maxlength="200" value="${esc(row.label || "")}" aria-label="Bezeichnung" placeholder="Bezeichnung (optional)">
        <input name="street" maxlength="200" value="${esc(row.street || "")}" aria-label="Straße" placeholder="Straße" autocomplete="address-line1">
        <input name="house_number" maxlength="200" value="${esc(row.house_number || "")}" aria-label="Hausnummer" placeholder="Nr.">
        <input name="postal_code" maxlength="200" value="${esc(row.postal_code || "")}" aria-label="PLZ" placeholder="PLZ" autocomplete="postal-code">
        <input name="city" maxlength="200" value="${esc(row.city || "")}" aria-label="Ort" placeholder="Ort" autocomplete="address-level2">
        <input name="country" maxlength="200" value="${esc(row.country || "")}" aria-label="Land" placeholder="Land (optional)" autocomplete="country-name">
        <label class="check-inline contact-pref"><input type="radio" name="pref-addresses" data-pref${row.main ? " checked" : ""}> Hauptanschrift</label>
      </div>`,
  };

  function addRow(list, row = {}) {
    const container = root.querySelector(`[data-list="${list}"]`);
    const element = document.createElement("div");
    element.className = `contact-multi-row contact-multi-${list}`;
    element.dataset.ref = row.ref || "";
    element.dataset.key = `row-${counter += 1}`;
    element.innerHTML = `${templates[list](row)}<button class="icon-button icon-button-danger" type="button" data-remove data-icon="trash" title="Entfernen" aria-label="Entfernen"></button>`;
    container.append(element);
    return element;
  }

  const readRows = (list) => [...root.querySelectorAll(`[data-list="${list}"] > .contact-multi-row`)].map((element) => {
    const row = { ref: element.dataset.ref || undefined };
    element.querySelectorAll("input[name], select[name]").forEach((input) => {
      if (input.type !== "radio") row[input.name] = input.value;
    });
    const pref = element.querySelector("[data-pref]");
    if (pref) row[list === "addresses" ? "main" : "pref"] = pref.checked;
    return row;
  });

  // ---------------------------------------------------------------------------
  // Art und Namensfelder
  // ---------------------------------------------------------------------------
  const personFields = root.querySelector("[data-person-fields]");
  const orgFields = root.querySelector("[data-org-fields]");
  const kind = () => form.elements.kind.value || "individual";
  function applyKind() {
    const org = kind() === "org";
    personFields.hidden = org;
    orgFields.hidden = !org;
    // Die Organisation ist für beide Arten dasselbe vCard-Feld (ORG).
    if (org && !form.elements.organization_org.value) form.elements.organization_org.value = form.elements.organization_person.value;
    if (!org && !form.elements.organization_person.value) form.elements.organization_person.value = form.elements.organization_org.value;
    updateSuggestion();
  }

  const currentCard = () => ({
    kind: kind(),
    formatted_name: form.elements.formatted_name.value,
    prefix: kind() === "org" ? card.prefix : form.elements.prefix.value,
    given_name: kind() === "org" ? card.given_name : form.elements.given_name.value,
    family_name: kind() === "org" ? card.family_name : form.elements.family_name.value,
    organization: kind() === "org" ? form.elements.organization_org.value : form.elements.organization_person.value,
    title: form.elements.title.value,
    note: form.elements.note.value,
    categories: form.elements.categories.value,
    phones: readRows("phones"),
    emails: readRows("emails"),
    addresses: readRows("addresses"),
    websites: readRows("websites"),
  });

  // Ein eigener Anzeigename bleibt; ein abgeleiteter folgt den Namensfeldern.
  let customName = Boolean(card.formatted_name) && card.formatted_name !== suggestedName(card);
  function updateSuggestion() {
    const input = form.elements.formatted_name;
    input.placeholder = suggestedName(currentCard()) || "";
    if (!customName) input.value = "";
  }

  // ---------------------------------------------------------------------------
  // Formular füllen
  // ---------------------------------------------------------------------------
  form.elements.kind.value = card.kind;
  [...form.elements.kind].forEach((radio) => { radio.checked = radio.value === card.kind; });
  form.elements.prefix.value = card.prefix || "";
  form.elements.given_name.value = card.given_name || "";
  form.elements.family_name.value = card.family_name || "";
  form.elements.organization_person.value = card.organization || "";
  form.elements.organization_org.value = card.organization || "";
  form.elements.title.value = card.title || "";
  form.elements.note.value = card.note || "";
  form.elements.categories.value = (card.categories || []).join(", ");
  form.elements.formatted_name.value = customName ? card.formatted_name : "";
  if (customName) root.querySelector("[data-display-name-details]").open = true;
  for (const list of ["phones", "emails", "addresses", "websites"]) {
    (card[list] || []).forEach((row) => addRow(list, row));
  }
  if (!card.phones?.length) addRow("phones", { pref: true });
  if (!card.emails?.length) addRow("emails", { pref: true });
  if (!card.addresses?.length) addRow("addresses", { main: true });
  if (card.other_properties?.length) {
    const hint = root.querySelector("[data-other-properties]");
    hint.textContent = `Weitere vCard-Angaben bleiben beim Speichern unverändert erhalten (${card.other_properties.join(", ")}).`;
    hint.hidden = false;
  }
  applyKind();

  // ---------------------------------------------------------------------------
  // Ereignisse
  // ---------------------------------------------------------------------------
  form.addEventListener("input", (event) => {
    dirty = true;
    if (event.target === form.elements.formatted_name) customName = event.target.value.trim() !== "";
    else updateSuggestion();
  });
  form.addEventListener("change", (event) => {
    dirty = true;
    if (event.target.name === "kind") applyKind();
  });
  root.addEventListener("click", (event) => {
    const add = event.target.closest("[data-add]");
    if (add) {
      const row = addRow(add.dataset.add, {});
      row.querySelector("input:not([type=radio]), select")?.focus();
      dirty = true;
      return;
    }
    const remove = event.target.closest("[data-remove]");
    if (remove) {
      remove.closest(".contact-multi-row").remove();
      dirty = true;
    }
  });

  addEventListener("beforeunload", (event) => {
    if (!dirty || saving) return;
    event.preventDefault();
    event.returnValue = "";
  });
  root.querySelector("[data-cancel]").addEventListener("click", async (event) => {
    if (!dirty) return;
    event.preventDefault();
    const ok = await CalightModal.confirm({ title: "Änderungen verwerfen?", content: "<p>Die Eingaben wurden noch nicht gespeichert.</p>", confirmLabel: "Verwerfen", danger: true });
    if (ok) {
      dirty = false;
      location.href = root.dataset.backUrl;
    }
  });

  const showError = (text) => {
    errorBox.textContent = text;
    errorBox.hidden = false;
    errorBox.scrollIntoView({ block: "center", behavior: "smooth" });
  };

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (saving) return;
    errorBox.hidden = true;
    const payload = cardPayload(currentCard());
    if (!payload.formatted_name && !suggestedName(payload)) {
      showError(payload.kind === "org" ? "Bitte den Namen der Organisation angeben." : "Bitte Vor- oder Nachnamen angeben.");
      return;
    }
    saving = true;
    const submit = form.querySelector('button[type="submit"]');
    submit.disabled = true;
    try {
      if (contact) {
        await api(`/api/contacts/${encodeURIComponent(contact.id)}`, { method: "PUT", body: { card: payload, version: contact.version } });
        dirty = false;
        location.href = `/contacts/${encodeURIComponent(contact.id)}`;
        return;
      }
      const body = { card: payload, book_id: form.elements.book_id?.value || "" };
      if (form.elements.relate_to) {
        Object.assign(body, { relate_to: form.elements.relate_to.value, relation_function: form.elements.relation_function.value.trim(), relation_primary: form.elements.relation_primary.checked });
      }
      if (form.elements.customer_role?.checked) body.customer_role = true;
      if (form.elements.supplier_role?.checked) body.supplier_role = true;
      const created = await api("/api/contacts", { method: "POST", body });
      dirty = false;
      location.href = form.elements.relate_to ? root.dataset.backUrl : `/contacts/${encodeURIComponent(created.id)}`;
    } catch (error) {
      // Versionskonflikt: Eingaben bleiben stehen; Neuladen zeigt den aktuellen Stand.
      showError(error.message.includes("zwischenzeitlich geändert")
        ? `${error.message} Ihre Eingaben bleiben bis zum Neuladen sichtbar; bitte Änderungen notieren.`
        : error.message);
    } finally {
      saving = false;
      submit.disabled = false;
    }
  });
})();
