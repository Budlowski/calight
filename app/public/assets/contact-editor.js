// Kontakteditor (Phase 4.2): ein Editor für Personen und Organisationen mit Mehrfachwerten.
// Jeder vorhandene Wert trägt seine Referenz („TEL:0“); der Server ändert nur diese Eigenschaften
// und erhält alles Übrige der vCard. Die Version schützt vor parallelen Änderungen.
(() => {
  "use strict";

  const root = document.querySelector("#contact-editor");
  if (!root) return;

  const { api, esc } = Calight;
  const { PHONE_TYPES, EMAIL_TYPES, addressTypeOptions, cardPayload, suggestedName } = CalightContacts;
  const contact = JSON.parse(root.dataset.contact || "null");
  const form = root.querySelector("[data-contact-form]");
  const errorBox = root.querySelector("[data-form-error]");
  const card = contact?.card ?? {
    kind: root.dataset.initialKind === "org" ? "org" : "individual",
    formatted_name: "", prefix: "", given_name: "", family_name: "", organization: "", department: "", title: "", note: "", categories: [],
    emails: [], phones: [], addresses: [], websites: [], other_properties: [],
  };
  let dirty = false;
  let saving = false;
  let counter = 0;
  // Phase 4.4.3: feste Kennung des neuen Kontakts; erneutes Senden (Doppelklick, Verbindungsabbruch)
  // legt ihn nicht doppelt an – weder lokal noch auf dem CardDAV-Server.
  const clientId = contact ? "" : newUuid();
  function newUuid() {
    if (crypto.randomUUID) return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, "0")).join("");
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
  }

  // ---------------------------------------------------------------------------
  // Mehrfachwerte
  // ---------------------------------------------------------------------------
  const options = (labels, selected) => Object.entries(labels).map(([key, label]) => `<option value="${key}"${key === selected ? " selected" : ""}>${esc(label)}</option>`).join("");

  const templates = {
    phones: (row) => `
      <select name="type" aria-label="Art der Telefonnummer">${options(PHONE_TYPES, row.type || "work")}</select>
      <input name="value" type="tel" maxlength="200" value="${esc(row.value || "")}" aria-label="Telefonnummer" placeholder="z. B. 0711 123456" autocomplete="tel">
      <label class="contact-pref contact-pref-star" title="Als bevorzugte Telefonnummer markieren"><input type="radio" name="pref-phones" data-pref${row.pref ? " checked" : ""}><span aria-hidden="true">★</span><span class="visually-hidden">Als bevorzugte Telefonnummer markieren</span></label>`,
    emails: (row) => `
      <select name="type" aria-label="Art der E-Mail-Adresse">${options(EMAIL_TYPES, row.type || "work")}</select>
      <input name="value" type="email" maxlength="200" value="${esc(row.value || "")}" aria-label="E-Mail-Adresse" placeholder="name@beispiel.de" autocomplete="email">
      <label class="contact-pref contact-pref-star" title="Als bevorzugte E-Mail-Adresse markieren"><input type="radio" name="pref-emails" data-pref${row.pref ? " checked" : ""}><span aria-hidden="true">★</span><span class="visually-hidden">Als bevorzugte E-Mail-Adresse markieren</span></label>`,
    websites: (row) => `<input name="value" type="url" maxlength="200" value="${esc(row.value || "")}" aria-label="Website" placeholder="https://…" class="contact-wide-input">`,
    addresses: (row) => {
      const field = (name, label, attrs = "") => `<label class="contact-field-${name}"><span class="field-label">${label}</span><input name="${name}" maxlength="200" value="${esc(row[name] || "")}"${attrs}></label>`;
      return `
      <div class="contact-address-grid">
        <label class="contact-field-purpose"><span class="field-label">Adresstyp</span><select name="purpose">${options(addressTypeOptions(row.purpose), row.purpose === "invoice" ? "billing" : (row.purpose || "work"))}</select></label>
        ${field("label", "Bezeichnung (optional)", ' placeholder="z. B. Lager Nord"')}
        ${field("extension", "Adresszusatz (optional)", ' placeholder="z. B. c/o, Gebäude, Etage" autocomplete="address-line2"')}
        ${field("street", "Straße", ' autocomplete="address-line1"')}
        ${field("house_number", "Hausnummer")}
        ${field("postal_code", "PLZ", ' autocomplete="postal-code" inputmode="numeric"')}
        ${field("city", "Ort", ' autocomplete="address-level2"')}
        ${field("country", "Land (optional)", ' autocomplete="country-name"')}
        <label class="check-inline contact-pref"><input type="radio" name="pref-addresses" data-pref${row.main ? " checked" : ""}> Hauptanschrift</label>
      </div>`;
    },
  };

  function addRow(list, row = {}) {
    const container = root.querySelector(`[data-list="${list}"]`);
    const element = document.createElement("div");
    element.className = `contact-multi-row contact-multi-${list}`;
    element.dataset.ref = row.ref || "";
    element.dataset.key = `row-${counter += 1}`;
    element.innerHTML = `${templates[list](row)}<button class="icon-button icon-button-danger" type="button" data-remove data-icon="trash" title="Entfernen" aria-label="Entfernen"></button>`;
    container.append(element);
    syncPreferred();
    return element;
  }

  // „Bevorzugt“/„Hauptanschrift“ nur bei mehreren Einträgen; ein einzelner Eintrag gilt als bevorzugt.
  function syncPreferred() {
    root.querySelectorAll("[data-list]").forEach((container) => {
      const rows = container.querySelectorAll(":scope > .contact-multi-row");
      container.classList.toggle("is-single", rows.length < 2);
      if (rows.length === 1) {
        const pref = rows[0].querySelector("[data-pref]");
        if (pref) pref.checked = true;
      }
    });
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
    department: kind() === "org" ? card.department || "" : form.elements.department.value,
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
  form.elements.department.value = card.department || "";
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
  // Kontaktbild: Auswahl und Entfernen werden erst mit „Speichern“ übernommen; „Abbrechen“
  // verwirft sie (keine unbeabsichtigt gespeicherten Änderungen). Neuanlage: nach dem Anlegen.
  // ---------------------------------------------------------------------------
  const photoFile = root.querySelector("[data-photo-file]");
  const photoPreview = root.querySelector("[data-photo-preview]");
  const photoClear = root.querySelector("[data-photo-clear]");
  const photoAllowed = contact ? Boolean(contact.permissions?.photo) : true;
  const originalPhoto = contact?.hasThumbnail ? `/api/contacts/${encodeURIComponent(contact.id)}/photo?v=${contact.version}` : "";
  let photoChange = null; // null | { file } | { remove: true }
  let previewUrl = "";
  function showPhoto(src) {
    // Initialen nach derselben Regel und aus demselben Namen wie in Detail und Übersicht (Anzeigename).
    const current = currentCard();
    photoPreview.innerHTML = src ? `<img src="${esc(src)}" alt="">` : esc(CalightContacts.initials(current.formatted_name.trim() || suggestedName(current) || contact?.displayName || ""));
    photoClear.hidden = !src;
  }
  async function uploadPhoto(id, version, file) {
    const data = new FormData();
    data.append("photo", file);
    data.append("version", String(version));
    const response = await fetch(`/api/contacts/${encodeURIComponent(id)}/photo`, {
      method: "POST", credentials: "same-origin", body: data,
      headers: { "X-CSRF-Token": root.dataset.csrf || "", Accept: "application/json" },
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error((result.details || []).join(" ") || result.error || "Das Bild konnte nicht gespeichert werden.");
    return result.data ?? result;
  }
  /** Vorgemerkte Bildänderung nach dem Speichern der Kontaktdaten ausführen. */
  async function applyPhoto(id, version) {
    if (photoChange?.file) await uploadPhoto(id, version, photoChange.file);
    else if (photoChange?.remove) await api(`/api/contacts/${encodeURIComponent(id)}/photo`, { method: "DELETE", body: { version } });
  }
  if (!photoAllowed) root.querySelector(".contact-photo-editor").hidden = true;
  showPhoto(originalPhoto);
  root.querySelector("[data-photo-pick]").addEventListener("click", () => photoFile.click());
  photoFile.addEventListener("change", () => {
    const file = photoFile.files?.[0];
    photoFile.value = "";
    if (!file) return;
    if (file.size > 10 * 1024 * 1024) { showError("Das Bild ist größer als 10 MiB."); return; }
    errorBox.hidden = true;
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    previewUrl = URL.createObjectURL(file);
    photoChange = { file };
    dirty = true;
    showPhoto(previewUrl);
  });
  photoClear.addEventListener("click", () => {
    photoChange = originalPhoto ? { remove: true } : null;
    dirty = true;
    showPhoto("");
  });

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
      syncPreferred();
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
    const ok = await CalightModal.confirm({ title: "Änderungen verwerfen?", html: "<p>Die Eingaben wurden noch nicht gespeichert.</p>", confirmLabel: "Verwerfen", danger: true });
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

  // Speicherziel oben anzeigen, sobald ein externes Buch gewählt ist.
  const bookSelect = form.elements.book_id instanceof HTMLSelectElement ? form.elements.book_id : null;
  const bookTarget = root.querySelector("[data-book-target]");
  const updateBookHint = () => {
    if (!bookTarget || !bookSelect) return;
    const option = bookSelect.selectedOptions[0];
    bookTarget.hidden = option?.dataset.kind !== "carddav";
    bookTarget.querySelector("[data-book-target-name]").textContent = option?.textContent.replace(/ \(CardDAV\)$/, "") ?? "";
  };
  bookSelect?.addEventListener("change", updateBookHint);
  updateBookHint();

  // Konflikt mit dem Serverstand (Phase 4.4.3): Eingaben bleiben im Formular stehen; der Benutzer
  // kann den aktuellen Stand in einem neuen Tab ansehen oder bewusst neu laden und erneut bearbeiten.
  const conflictBox = root.querySelector("[data-conflict]");
  function showConflict(error) {
    if (!conflictBox || !contact) return false;
    const reload = ["changed", "missing", "reload"].includes(error.conflict) || error.message.includes("zwischenzeitlich geändert");
    if (!reload && error.conflict !== "unknown") return false;
    errorBox.hidden = true;
    const unknown = error.conflict === "unknown";
    conflictBox.innerHTML = `
      <p><strong>${unknown ? "Ob die Änderung gespeichert wurde, ist unklar." : "Der Kontakt wurde inzwischen an anderer Stelle geändert."}</strong></p>
      <p>${esc(error.message)}</p>
      <p class="muted">Ihre Eingaben sind unten noch sichtbar und wurden nicht übertragen${unknown ? " oder nicht bestätigt" : ""}. Öffnen Sie den aktuellen Stand, um ihn zu vergleichen, und laden Sie den Editor danach neu, um Ihre Änderungen erneut einzutragen.</p>
      <div class="form-actions">
        <a class="button button-light" href="/contacts/${encodeURIComponent(contact.id)}" target="_blank" rel="noopener" data-icon="info">Aktuellen Stand ansehen</a>
        <button class="button" type="button" data-conflict-reload data-icon="refresh-cw">Serverstand laden und neu bearbeiten</button>
      </div>`;
    conflictBox.hidden = false;
    conflictBox.scrollIntoView({ block: "center", behavior: "smooth" });
    conflictBox.querySelector("[data-conflict-reload]").addEventListener("click", async (event) => {
      const button = event.currentTarget;
      const ok = await CalightModal.confirm({ title: "Serverstand laden?", html: "<p>Ihre nicht gespeicherten Eingaben werden verworfen. Bitte notieren Sie wichtige Änderungen vorher.</p>", confirmLabel: "Neu laden", danger: true });
      if (!ok) return;
      button.disabled = true;
      try {
        if (contact.remote) await api(`/api/contacts/${encodeURIComponent(contact.id)}/refresh`, { method: "POST", body: {} });
        dirty = false;
        location.reload();
      } catch (refreshError) {
        button.disabled = false;
        showError(refreshError.message);
      }
    });
    return true;
  }

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (saving) return;
    errorBox.hidden = true;
    const payload = cardPayload(currentCard());
    if (bookSelect && !bookSelect.value) {
      showError("Bitte ein Kontaktbuch wählen.");
      return;
    }
    if (!payload.formatted_name && !suggestedName(payload)) {
      showError(payload.kind === "org" ? "Bitte den Namen der Organisation angeben." : "Bitte Vor- oder Nachnamen angeben.");
      return;
    }
    saving = true;
    const submit = form.querySelector('button[type="submit"]');
    const submitLabel = submit.textContent;
    submit.disabled = true;
    submit.textContent = "Wird gespeichert …";
    if (conflictBox) conflictBox.hidden = true;
    try {
      if (contact) {
        const saved = await api(`/api/contacts/${encodeURIComponent(contact.id)}`, { method: "PUT", body: { card: payload, version: contact.version } });
        contact.version = saved.version ?? contact.version;
        if (photoChange) {
          await applyPhoto(contact.id, contact.version).catch((error) => {
            throw new Error(`Die Kontaktdaten sind gespeichert, das Bild jedoch nicht: ${error.message}`);
          });
          photoChange = null;
        }
        dirty = false;
        location.href = `/contacts/${encodeURIComponent(contact.id)}`;
        return;
      }
      const body = { card: payload, book_id: form.elements.book_id?.value || "", client_id: clientId };
      if (form.elements.relate_to) {
        Object.assign(body, { relate_to: form.elements.relate_to.value, relation_function: form.elements.relation_function.value.trim(), relation_primary: form.elements.relation_primary.checked });
      }
      if (form.elements.customer_role?.checked) body.customer_role = true;
      if (form.elements.supplier_role?.checked) body.supplier_role = true;
      let created;
      try {
        created = await api("/api/contacts", { method: "POST", body });
      } catch (error) {
        // Kontakt angelegt, Rolle/Verknüpfung offen: erneutes Speichern ergänzt nur das Fehlende.
        if (error.conflict === "partial") submit.textContent = "Erneut speichern";
        throw error;
      }
      dirty = false;
      if (photoChange?.file) {
        try {
          const fresh = await api(`/api/contacts/${encodeURIComponent(created.id)}`);
          await applyPhoto(created.id, fresh.version);
        } catch (error) {
          // Kontakt ist angelegt; der Hinweis erscheint auf der Detailseite (Bild dort über „Bearbeiten“ erneut wählen).
          sessionStorage.setItem("calight-contact-notice", `Der Kontakt wurde angelegt, das Kontaktbild jedoch nicht übertragen: ${error.message} Bitte das Bild über „Bearbeiten“ erneut wählen.`);
        }
      }
      location.href = form.elements.relate_to ? root.dataset.backUrl : `/contacts/${encodeURIComponent(created.id)}`;
    } catch (error) {
      // Konflikt oder fehlende Verbindung: Eingaben bleiben stehen, es wird nichts automatisch wiederholt.
      if (!showConflict(error)) {
        showError(error.message.includes("zwischenzeitlich geändert")
          ? `${error.message} Ihre Eingaben bleiben bis zum Neuladen sichtbar; bitte Änderungen notieren.`
          : error.message);
      }
      if (submit.textContent === "Wird gespeichert …") submit.textContent = submitLabel;
    } finally {
      saving = false;
      submit.disabled = false;
    }
  });
})();
