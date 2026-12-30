// Einheitliche Geschäftspartnerauswahl (Phase 4.3, docs/CONTACTS_CONCEPT.md Abschnitt 21).
//
// CalightPartnerPicker.attach(select, { purpose }) erweitert ein vorhandenes <select> (Wert =
// Rollen-ID) um eine serverseitige Suche über /api/contact-picker. Formulardaten und change-
// Ereignisse bleiben unverändert (wie Calight.searchableSelect). Angeboten werden ausschließlich
// aktive Kunden- bzw. Lieferantenrollen; das Recht des Vorgangs prüft der Server.
//
// CalightPartnerPicker.details(select, { purpose, person, address }) füllt Ansprechpartner- und
// Anschriftenauswahl zum gewählten Geschäftspartner, schlägt Hauptansprechpartner und
// Rechnungs- bzw. Hauptanschrift vor und setzt beides bei einem Partnerwechsel zurück.
//
// Neuanlage, Rollenvergabe und neue Ansprechpartner laufen in kleinen Dialogen über dem
// geöffneten Formular (CalightModal.openOver) und nutzen die Kontakt-APIs mit deren Rechten.
(() => {
  "use strict";

  // Feste Kennung je Anlagedialog: erneutes Absenden legt keinen zweiten Kontakt an (Phase 4.4.3).
  function clientIdOf(form) {
    if (!form.dataset.clientId) {
      const bytes = crypto.getRandomValues(new Uint8Array(16));
      bytes[6] = (bytes[6] & 0x0f) | 0x40;
      bytes[8] = (bytes[8] & 0x3f) | 0x80;
      const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, "0")).join("");
      form.dataset.clientId = `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
    }
    return form.dataset.clientId;
  }

  const TYPES = { offers: "customer", orders: "customer", workreports: "customer", daily: "customer", purchases: "supplier", articles: "supplier", billings: "customer" };
  const NOUN = {
    customer: { one: "Kunde", acc: "Kunden", role: "customer_role", api: "customer-role", key: "customer", numberLabel: "Kundennummer" },
    supplier: { one: "Lieferant", acc: "Lieferanten", role: "supplier_role", api: "supplier-role", key: "supplier", numberLabel: "Lieferantennummer" },
  };
  const PURPOSE_LABELS = { work: "Geschäftlich", home: "Privat", billing: "Rechnungsadresse", invoice: "Rechnungsadresse", delivery: "Lieferadresse", site: "Baustelle", other: "Sonstige Adresse" };

  /** Anzeige eines Geschäftspartners: „Nummer · Name“. */
  const label = (item) => (item.number ? `${item.number} · ${item.name}` : item.name);
  const personLabel = (person) => (person.function ? `${person.name} · ${person.function}` : person.name);
  const addressLabel = (address) => {
    const purpose = address.label || PURPOSE_LABELS[address.purpose] || "Adresse";
    return `${purpose}${address.main ? " (Haupt)" : ""}: ${address.lines.join(", ") || "ohne Angaben"}`;
  };

  /** Kontakt (vCard-Editorsicht) für die Schnellanlage; leere Werte entfallen. */
  function quickCard(values) {
    const text = (key) => String(values[key] ?? "").trim();
    const kind = values.kind === "individual" ? "individual" : "org";
    const address = { purpose: "invoice", main: true, label: "", extension: text("extension"), street: text("street"),
      house_number: text("house_number"), postal_code: text("postal_code"), city: text("city"), country: "" };
    return {
      kind, formatted_name: "", prefix: "", title: text("function"), note: "", categories: [], websites: [],
      given_name: kind === "individual" ? text("given_name") : "",
      family_name: kind === "individual" ? text("family_name") : "",
      organization: kind === "org" ? text("organization") : "",
      emails: text("email") ? [{ type: "work", value: text("email"), pref: true }] : [],
      phones: text("phone") ? [{ type: "work", value: text("phone"), pref: true }] : [],
      addresses: ["street", "postal_code", "city"].some((key) => address[key]) ? [address] : [],
    };
  }

  const nameOf = (values) => (values.kind === "individual"
    ? [values.given_name, values.family_name].map((part) => String(part ?? "").trim()).filter(Boolean).join(" ")
    : String(values.organization ?? "").trim());

  const capabilityCache = new Map();
  function capabilities(purpose) {
    if (!capabilityCache.has(purpose)) {
      Calight.syncContactsDue?.();
      capabilityCache.set(purpose, Calight.api(`/api/contact-picker?purpose=${encodeURIComponent(purpose)}&q=`)
        .then((result) => result.capabilities || {}).catch(() => ({})));
    }
    return capabilityCache.get(purpose);
  }

  const partnerInfo = (purpose, id) => Calight.api(`/api/contact-picker/${encodeURIComponent(id)}?purpose=${encodeURIComponent(purpose)}`);

  /**
   * Hinweis auf mögliche Dubletten (nur Anzeige, keine Zusammenführung). Sucht in den lesbaren
   * Kontakten; ohne Kontaktleserecht entfällt der Hinweis.
   */
  function duplicateHint(form, { kind, canRead, onUse, useLabel }) {
    const box = form.querySelector("[data-duplicates]");
    let timer = null;
    let request = 0;
    const check = () => {
      clearTimeout(timer);
      const values = Object.fromEntries(new FormData(form));
      const name = nameOf({ ...values, kind: kind() });
      if (!canRead || name.length < 3) {
        box.hidden = true;
        return;
      }
      timer = setTimeout(async () => {
        const current = ++request;
        try {
          const found = await Calight.api(`/api/contacts/search?q=${encodeURIComponent(name)}&kind=${encodeURIComponent(kind())}`);
          if (current !== request) return;
          box.hidden = found.length === 0;
          box.innerHTML = `<p><strong>Mögliche bestehende Kontakte</strong> – bitte prüfen, um Dubletten zu vermeiden:</p>
            <ul>${found.slice(0, 5).map((contact) => `<li><span>${Calight.esc(contact.displayName)}${contact.city ? ` · ${Calight.esc(contact.city)}` : ""}${contact.email ? ` · ${Calight.esc(contact.email)}` : ""}</span>
              <button class="button button-light button-small" type="button" data-use-contact="${Calight.esc(contact.id)}">${Calight.esc(useLabel)}</button></li>`).join("")}</ul>`;
        } catch {
          box.hidden = true;
        }
      }, 300);
    };
    form.addEventListener("input", check);
    form.addEventListener("change", check);
    box.addEventListener("click", (event) => {
      const button = event.target.closest("[data-use-contact]");
      if (button) onUse(button.dataset.useContact);
    });
  }

  const fieldHtml = (name, text, attrs = "") => `<label><span class="field-label">${text}</span><input name="${name}" maxlength="200" autocomplete="off"${attrs}></label>`;
  const errorBox = () => '<p class="field-error" data-picker-error role="alert" hidden></p>';
  const showError = (form, message) => {
    const box = form.querySelector("[data-picker-error]");
    box.textContent = message;
    box.hidden = false;
  };

  /**
   * Rolle für einen bestehenden Kontakt bewusst vergeben (Nummer aus dem Nummernkreis) oder eine
   * bereits aktive Rolle übernehmen. Liefert { id, number, name } der Rolle.
   */
  async function ensureRole(type, contactId) {
    const noun = NOUN[type];
    const contact = await Calight.api(`/api/contacts/${encodeURIComponent(contactId)}`);
    const role = contact[noun.key];
    if (role && role.state === "active") return { id: role.id, number: role.number, name: contact.displayName };
    if (contact.status === "archived") throw new Error("Archivierte Kontakte erhalten keine neue Geschäftsrolle.");
    const ok = await CalightModal.confirm({
      title: `Als ${noun.one} führen?`,
      // Reiner Text (content wird als Text eingesetzt, nie als HTML).
      content: `${contact.displayName} wird ${role ? `wieder als ${noun.one} geführt (bisherige ${noun.numberLabel} bleibt).` : `als ${noun.one} geführt. Die ${noun.numberLabel} wird aus dem Nummernkreis vergeben.`}`,
      confirmLabel: `Als ${noun.one} führen`,
    });
    if (!ok) return null;
    const updated = await Calight.api(`/api/contacts/${encodeURIComponent(contactId)}/${noun.api}${role ? "/reactivate" : ""}`, { method: "POST", body: {} });
    const assigned = updated[noun.key];
    return { id: assigned.id, number: assigned.number, name: updated.displayName };
  }

  /** Neuen Kontakt mit Geschäftsrolle anlegen (Dublettenhinweis, bewusste Rollenvergabe). */
  function createPartnerDialog(type, typed, caps) {
    const noun = NOUN[type];
    const form = document.createElement("form");
    form.className = "form-stack partner-dialog";
    form.noValidate = true;
    form.innerHTML = `
      <div class="segmented" role="radiogroup" aria-label="Art des Kontakts">
        <label><input type="radio" name="kind" value="org" checked> <span>Organisation</span></label>
        <label><input type="radio" name="kind" value="individual"> <span>Person</span></label>
      </div>
      <div class="dialog-form-grid">
        <label class="span-all" data-org><span class="field-label">Name der Organisation <span aria-hidden="true">*</span></span><input name="organization" maxlength="200" autocomplete="off"></label>
        <span data-person hidden>${fieldHtml("given_name", "Vorname")}</span>
        <span data-person hidden>${fieldHtml("family_name", "Nachname")}</span>
        ${fieldHtml("email", "E-Mail (optional)", ' type="email"')}
        ${fieldHtml("phone", "Telefon (optional)", ' type="tel"')}
        <span class="span-all">${fieldHtml("extension", "Adresszusatz (optional)")}</span>
        ${fieldHtml("street", "Straße")}
        ${fieldHtml("house_number", "Hausnummer")}
        ${fieldHtml("postal_code", "PLZ", ' inputmode="numeric"')}
        ${fieldHtml("city", "Ort")}
      </div>
      <div class="notice partner-duplicates" data-duplicates hidden></div>
      <p class="muted">Der Kontakt wird im Standard-Kontaktbuch angelegt und als ${noun.one} geführt; die ${noun.numberLabel} vergibt der Nummernkreis.</p>
      ${errorBox()}`;
    form.elements.organization.value = typed;
    const kind = () => form.elements.kind.value;
    form.addEventListener("change", (event) => {
      if (event.target.name !== "kind") return;
      const person = kind() === "individual";
      form.querySelector("[data-org]").hidden = person;
      form.querySelectorAll("[data-person]").forEach((element) => { element.hidden = !person; });
      if (person && !form.elements.family_name.value && form.elements.organization.value) form.elements.family_name.value = form.elements.organization.value;
    });
    return new Promise((resolve) => {
      let result = null;
      duplicateHint(form, {
        kind, canRead: caps.assign, useLabel: `Als ${noun.one} verwenden`,
        onUse: async (contactId) => {
          try {
            result = await ensureRole(type, contactId);
            if (result) form.closest("dialog")?.querySelector("header button")?.click();
          } catch (error) {
            showError(form, error.message);
          }
        },
      });
      CalightModal.openOver({
        title: `${noun.one} anlegen`,
        content: form,
        initialFocus: '[name="organization"]',
        actions: [
          { label: "Abbrechen", value: null },
          {
            label: `${noun.one} anlegen`, primary: true,
            onClick: async () => {
              const values = Object.fromEntries(new FormData(form));
              if (!nameOf({ ...values, kind: kind() })) {
                showError(form, kind() === "org" ? "Bitte den Namen der Organisation angeben." : "Bitte Vor- oder Nachnamen angeben.");
                return false;
              }
              try {
                const created = await Calight.api("/api/contacts", { method: "POST", body: { card: quickCard({ ...values, kind: kind() }), [noun.role]: true, client_id: clientIdOf(form) } });
                const contact = await Calight.api(`/api/contacts/${encodeURIComponent(created.id)}`);
                result = { id: contact[noun.key].id, number: contact[noun.key].number, name: contact.displayName };
                return true;
              } catch (error) {
                showError(form, error.message);
                return false;
              }
            },
          },
        ],
      }).then(() => resolve(result));
    });
  }

  /** Bestehenden Kontakt suchen und ihm die Rolle bewusst zuweisen. */
  function assignRoleDialog(type) {
    const noun = NOUN[type];
    const form = document.createElement("form");
    form.className = "form-stack partner-dialog";
    form.innerHTML = `
      <label><span class="field-label">Kontakt suchen</span>
        <div class="suggest-select"><input type="search" autocomplete="off" placeholder="Name, Ort, E-Mail oder Telefon …"><button class="suggest-clear" type="button" aria-label="Suche leeren" hidden>×</button><div hidden></div></div></label>
      <p class="muted">Nur Kontakte aus Kontaktbüchern mit Leserecht. Die ${noun.numberLabel} wird erst bei der Vergabe gezogen.</p>
      ${errorBox()}`;
    return new Promise((resolve) => {
      let result = null;
      const input = form.querySelector("input");
      contactSearch({
        input, list: form.querySelector(".suggest-select > div"), clear: form.querySelector(".suggest-clear"),
        choose: async (contact) => {
          try {
            result = await ensureRole(type, contact.id);
            if (result) form.closest("dialog")?.querySelector("header button")?.click();
          } catch (error) {
            showError(form, error.message);
          }
        },
      });
      CalightModal.openOver({ title: `Vorhandenen Kontakt als ${noun.one} führen`, content: form, initialFocus: "input", actions: [{ label: "Abbrechen", value: null }] })
        .then(() => resolve(result));
    });
  }

  /**
   * Zentrale Suche bestehender Kontakte (alle aktiven Kontakte lesbarer Bücher, unabhängig von
   * Geschäftsrollen) – für die Rollenvergabe und die objektbezogenen Ansprechpartner.
   */
  function contactSearch({ input, list, clear = null, choose, onError = null }) {
    Calight.suggest({
      input, list, clear, onError,
      load: (query) => Calight.api(`/api/contacts/search?q=${encodeURIComponent(query)}`),
      render: (contact) => `<span><strong>${Calight.esc(contact.displayName)}</strong><small class="muted"> ${Calight.esc([
        contact.kind === "org" ? "Organisation" : "Person", contact.kind === "org" ? "" : contact.organization, contact.city, contact.phone, contact.email,
      ].filter(Boolean).join(" · "))}</small></span>`,
      choose,
    });
  }

  /**
   * Ansprechpartner zuordnen: bestehende Person verknüpfen (Beziehung zum Kontakt des
   * Geschäftspartners) oder neue Person anlegen. Beide Wege stehen gleichrangig als Umschalter
   * oben im Dialog; voreingestellt ist das Verknüpfen, sofern erlaubt (mode = "link" | "create").
   * Liefert die Kontakt-ID der Person.
   */
  function personDialog(partner, { mode = "" } = {}) {
    const form = document.createElement("form");
    form.className = "form-stack partner-dialog";
    form.noValidate = true;
    const caps = partner.capabilities || {};
    const canLink = Boolean(caps.linkPerson && partner.contactId);
    const canCreate = Boolean(caps.createPerson);
    let current = canLink && (mode !== "create" || !canCreate) ? "link" : "create";
    form.innerHTML = `
      ${canLink && canCreate ? `<div class="segmented" role="radiogroup" aria-label="Art der Zuordnung">
        <label><input type="radio" name="mode" value="link"${current === "link" ? " checked" : ""}> <span>Vorhandenen Kontakt verknüpfen</span></label>
        <label><input type="radio" name="mode" value="create"${current === "create" ? " checked" : ""}> <span>Neue Person anlegen</span></label>
      </div>` : ""}
      <div data-mode-link hidden>
        <label><span class="field-label">Person suchen <span aria-hidden="true">*</span></span>
          <div class="suggest-select"><input type="search" data-person-search autocomplete="off" placeholder="Name, Ort, E-Mail oder Telefon …"><button class="suggest-clear" type="button" aria-label="Suche leeren" hidden>×</button><div hidden></div></div></label>
        <p class="muted" data-person-selected>Bestehende Person aus den Kontakten wählen; sie wird mit ${Calight.esc(partner.name)} verknüpft.</p>
      </div>
      <div class="dialog-form-grid">
        <span data-mode-create hidden>${fieldHtml("given_name", "Vorname")}</span>
        <span data-mode-create hidden>${fieldHtml("family_name", "Nachname <span aria-hidden=\"true\">*</span>")}</span>
        <span class="span-all">${fieldHtml("function", "Funktion (optional)", ' placeholder="z. B. Bauleitung"')}</span>
        <span data-mode-create hidden>${fieldHtml("email", "E-Mail (optional)", ' type="email"')}</span>
        <span data-mode-create hidden>${fieldHtml("phone", "Telefon (optional)", ' type="tel"')}</span>
        <label class="check-inline span-all"><input type="checkbox" name="primary"> Hauptansprechpartner</label>
      </div>
      <div class="notice partner-duplicates" data-duplicates hidden></div>
      ${errorBox()}`;
    const assigned = new Set((partner.persons || []).map((person) => person.id));
    let selected = null;
    const selectedText = form.querySelector("[data-person-selected]");
    const searchInput = form.querySelector("[data-person-search]");
    return new Promise((resolve) => {
      let result = null;
      let primaryButton = null;
      const applyMode = () => {
        form.querySelector("[data-mode-link]").hidden = current !== "link";
        form.querySelectorAll("[data-mode-create]").forEach((element) => { element.hidden = current !== "create"; });
        if (current === "link") form.querySelector("[data-duplicates]").hidden = true;
        if (primaryButton) primaryButton.textContent = current === "link" ? "Verknüpfen" : "Anlegen und zuordnen";
        form.querySelector("[data-picker-error]").hidden = true;
      };
      const relate = async (personId) => {
        await Calight.api(`/api/contacts/${encodeURIComponent(partner.contactId)}/relations`, {
          method: "POST", body: { person_id: personId, function: form.elements.function.value.trim(), primary: form.elements.primary.checked },
        });
        result = personId;
      };
      // Dublettenhinweis im Anlegemodus: „Verknüpfen“ übernimmt die bestehende Person direkt.
      duplicateHint(form, {
        kind: () => "individual", canRead: canLink && current === "create", useLabel: "Stattdessen verknüpfen",
        onUse: async (personId) => {
          try {
            await relate(personId);
            form.closest("dialog")?.querySelector("header button")?.click();
          } catch (error) {
            showError(form, error.message);
          }
        },
      });
      if (canLink) {
        Calight.suggest({
          input: searchInput, list: form.querySelector("[data-mode-link] .suggest-select > div"), clear: form.querySelector("[data-mode-link] .suggest-clear"),
          load: (query) => Calight.api(`/api/contacts/search?q=${encodeURIComponent(query)}&kind=individual`)
            .then((found) => found.filter((contact) => contact.id !== partner.contactId && !assigned.has(contact.id))),
          render: (contact) => `<span><strong>${Calight.esc(contact.displayName)}</strong><small class="muted"> ${Calight.esc([contact.organization, contact.city, contact.phone, contact.email].filter(Boolean).join(" · "))}</small></span>`,
          empty: "Keine passende Person gefunden – ggf. neu anlegen.",
          choose: (contact) => {
            selected = contact;
            searchInput.value = contact.displayName;
            selectedText.innerHTML = `Ausgewählt: <strong>${Calight.esc(contact.displayName)}</strong>${contact.organization ? ` · ${Calight.esc(contact.organization)}` : ""}`;
            form.querySelector("[data-picker-error]").hidden = true;
          },
        });
        searchInput.addEventListener("input", () => {
          if (selected && searchInput.value !== selected.displayName) {
            selected = null;
            selectedText.textContent = `Bestehende Person aus den Kontakten wählen; sie wird mit ${partner.name} verknüpft.`;
          }
        });
      }
      form.addEventListener("change", (event) => {
        if (event.target.name !== "mode") return;
        current = event.target.value;
        applyMode();
        form.querySelector(current === "link" ? "[data-person-search]" : '[name="given_name"]')?.focus();
      });
      const submit = async () => {
        if (current === "link") {
          if (!selected) {
            showError(form, "Bitte eine Person aus den Suchergebnissen wählen.");
            return false;
          }
          try {
            await relate(selected.id);
            return true;
          } catch (error) {
            showError(form, error.message);
            return false;
          }
        }
        const values = Object.fromEntries(new FormData(form));
        if (!nameOf({ ...values, kind: "individual" })) {
          showError(form, "Bitte Vor- oder Nachnamen angeben.");
          return false;
        }
        try {
          const card = quickCard({ ...values, kind: "individual", function: "" });
          const created = await Calight.api("/api/contacts", { method: "POST", body: {
            card, client_id: clientIdOf(form), relate_to: partner.contactId, relation_function: String(values.function ?? "").trim(), relation_primary: Boolean(values.primary),
          } });
          result = created.id;
          return true;
        } catch (error) {
          showError(form, error.message);
          return false;
        }
      };
      const opened = CalightModal.openOver({
        title: `Ansprechpartner für ${partner.name}`,
        content: form,
        initialFocus: current === "link" ? "[data-person-search]" : '[name="given_name"]',
        actions: [
          { label: "Abbrechen", value: null },
          ...(canLink || canCreate ? [{ label: "", primary: true, onClick: submit }] : []),
        ],
      });
      primaryButton = form.closest("dialog")?.querySelector("[data-modal-primary]") || null;
      applyMode();
      opened.then(() => resolve(result));
    });
  }

  /**
   * Suchfeld für Geschäftspartner auf einem vorhandenen <select>.
   *
   * @param {HTMLSelectElement} select Wert = Rollen-ID (customerId/supplierId)
   * @param {{purpose:string, placeholder?:string}} options
   */
  function attach(select, { purpose, placeholder } = {}) {
    if (select.dataset.partnerPicker) return select._partnerPicker;
    const type = TYPES[purpose];
    if (!type) throw new Error(`Unbekannter Auswahlzweck: ${purpose}`);
    const noun = NOUN[type];
    select.dataset.partnerPicker = purpose;
    const box = document.createElement("div");
    box.className = "suggest-select partner-picker";
    box.innerHTML = `<input type="search" autocomplete="off" placeholder="${Calight.esc(placeholder || `${noun.numberLabel}, Name, Ort, E-Mail oder Telefon …`)}">`
      + '<button class="suggest-clear" type="button" aria-label="Auswahl leeren" title="Auswahl leeren" hidden>×</button><div class="suggest-results" hidden></div>';
    // Kundenaktionen (anlegen, zuordnen) als „+“-Menü direkt neben dem Feld.
    const actions = document.createElement("details");
    actions.className = "context-menu partner-picker-actions";
    actions.hidden = true;
    const row = document.createElement("div");
    row.className = "partner-picker-row";
    const input = box.querySelector("input");
    const clear = box.querySelector(".suggest-clear");
    const required = select.required;
    select.required = false;
    input.required = required;
    select.classList.add("visually-hidden");
    select.tabIndex = -1;
    select.setAttribute("aria-hidden", "true");
    row.append(box, actions);
    select.after(row);
    const fieldLabel = select.closest("label");
    if (fieldLabel) {
      input.id = `partner-picker-${Math.random().toString(36).slice(2)}`;
      fieldLabel.htmlFor = input.id;
    }

    const show = () => {
      const selected = select.selectedOptions[0];
      input.value = selected && selected.value ? selected.textContent : "";
      clear.hidden = input.value === "" || select.disabled;
      input.disabled = select.disabled;
      input.setCustomValidity("");
    };
    const choose = (entry) => {
      if (![...select.options].some((option) => option.value === entry.id)) select.add(new Option(label(entry), entry.id));
      select.value = entry.id;
      select.dispatchEvent(new Event("change", { bubbles: true }));
      show();
    };

    Calight.suggest({
      input, list: box.querySelector(".suggest-results"), clear: null, minLength: 1,
      load: (query) => Calight.api(`/api/contact-picker?purpose=${encodeURIComponent(purpose)}&q=${encodeURIComponent(query)}`).then((result) => result.items),
      render: (item) => `<span class="partner-option"><strong>${Calight.esc(item.name)}</strong><small>${Calight.esc([item.number, item.place].filter(Boolean).join(" · "))}</small></span>`,
      choose,
      empty: `Kein aktiver ${noun.one} gefunden.`,
    });
    input.addEventListener("input", () => {
      clear.hidden = input.value === "";
      if (select.value && input.value !== select.selectedOptions[0]?.textContent) {
        select.value = "";
        select.dispatchEvent(new Event("change", { bubbles: true }));
      }
      input.setCustomValidity(input.value !== "" && !select.value ? `Bitte einen ${noun.acc} aus der Liste wählen.` : "");
    });
    clear.addEventListener("click", () => {
      if (select.value) {
        select.value = "";
        select.dispatchEvent(new Event("change", { bubbles: true }));
      }
      show();
      input.focus();
    });

    const run = async (dialog) => {
      const entry = await dialog();
      if (entry) choose(entry);
    };
    capabilities(purpose).then((caps) => {
      const buttons = [];
      if (caps.create) buttons.push(`<button type="button" data-partner-create data-icon="plus">${noun.one} anlegen</button>`);
      if (caps.assign) buttons.push(`<button type="button" data-partner-assign data-icon="user-check">Vorhandenen Kontakt als ${noun.one} führen</button>`);
      actions.innerHTML = buttons.length ? `<summary class="icon-button" data-icon="plus" title="${noun.one} anlegen oder zuordnen" aria-label="${noun.one} anlegen oder zuordnen"></summary><div class="context-menu-panel">${buttons.join("")}</div>` : "";
      actions.hidden = buttons.length === 0 || select.disabled;
      actions.addEventListener("click", (event) => { if (event.target.closest(".context-menu-panel button")) actions.open = false; });
      actions.querySelector("[data-partner-create]")?.addEventListener("click", () => run(() => createPartnerDialog(type, select.value ? "" : input.value.trim(), caps)));
      actions.querySelector("[data-partner-assign]")?.addEventListener("click", () => run(() => assignRoleDialog(type)));
    });

    show();
    const api = {
      refresh: () => { show(); actions.hidden = actions.innerHTML === "" || select.disabled; },
      choose,
      setDisabled: (disabled) => { select.disabled = disabled; api.refresh(); },
    };
    select._partnerPicker = api;
    return api;
  }

  /**
   * Ansprechpartner (einzeln) und Anschrift zum gewählten Partner. Vorhandene Werte bleiben beim
   * ersten Laden erhalten (bestehender Vorgang); bei Partnerwechsel Vorschlag statt alter Auswahl.
   *
   * @param {HTMLSelectElement} select Partnerauswahl
   * @param {{purpose:string, person?:HTMLSelectElement|null, address?:HTMLSelectElement|null, onLoad?:Function}} options
   */
  function details(select, { purpose, person = null, address = null, onLoad = null } = {}) {
    let current = null;
    let request = 0;
    let addButton = null;
    if (person) {
      addButton = document.createElement("button");
      addButton.type = "button";
      addButton.className = "button button-light button-small partner-person-add";
      addButton.dataset.icon = "user-plus";
      addButton.textContent = "Ansprechpartner hinzufügen";
      addButton.hidden = true;
      // Kompakt unter der Auswahl innerhalb derselben Formulargruppe (nie als eigene Rasterzelle).
      const group = person.closest("label");
      if (group) group.append(addButton);
      else person.after(addButton);
      addButton.addEventListener("click", async () => {
        if (!current) return;
        const personId = await personDialog(current);
        if (personId) load(true, personId);
      });
    }
    // Hinweis unter der Anschrift, wenn kein geeigneter Vorschlag existiert (z. B. nur Lieferadressen).
    let addressNotice = null;
    if (address) {
      addressNotice = document.createElement("small");
      addressNotice.className = "muted partner-address-notice";
      addressNotice.hidden = true;
      (address.closest("label") || address.parentElement)?.append(addressNotice);
      address.addEventListener("change", () => { if (addressNotice.textContent) addressNotice.hidden = address.value !== ""; });
    }
    const fill = (target, options, value, empty) => {
      target.innerHTML = (empty ? `<option value="">${Calight.esc(empty)}</option>` : "") + options.join("");
      if ([...target.options].some((option) => option.value === value)) target.value = value;
    };
    async function load(reset, preferPerson = "") {
      const id = select.value;
      const ticket = ++request;
      const keepPerson = person ? person.value : "";
      const keepAddress = address ? address.value : "";
      const keepPersonLabel = person?.selectedOptions[0]?.textContent || "";
      const keepAddressLabel = address?.selectedOptions[0]?.textContent || "";
      current = null;
      if (!id) {
        if (person) { fill(person, [], "", "Kein Ansprechpartner"); person.disabled = true; }
        if (address) { fill(address, [], "", "Standardanschrift"); address.disabled = true; }
        if (addButton) addButton.hidden = true;
        onLoad?.(null);
        return;
      }
      try {
        const info = await partnerInfo(purpose, id);
        if (ticket !== request) return;
        current = info;
        if (person) {
          const options = info.persons.map((entry) => `<option value="${Calight.esc(entry.id)}">${Calight.esc(personLabel(entry))}${entry.primary ? " (Hauptansprechpartner)" : ""}</option>`);
          // Bestehende Zuordnung (z. B. beendete Beziehung) bleibt sichtbar und erhalten.
          if (!reset && keepPerson && !info.persons.some((entry) => entry.id === keepPerson)) options.push(`<option value="${Calight.esc(keepPerson)}">${Calight.esc(keepPersonLabel)}</option>`);
          const primary = info.persons.find((entry) => entry.primary)?.id || "";
          fill(person, options, preferPerson || (reset ? primary : keepPerson), info.persons.length || keepPerson ? "Kein Ansprechpartner" : "Keine Ansprechpartner hinterlegt");
          person.disabled = select.disabled;
          if (addButton) addButton.hidden = select.disabled || !(info.capabilities?.createPerson || info.capabilities?.linkPerson);
        }
        if (address) {
          const options = info.addresses.map((entry) => `<option value="${Calight.esc(entry.key)}">${Calight.esc(addressLabel(entry))}</option>`);
          if (!reset && keepAddress && !info.addresses.some((entry) => entry.key === keepAddress)) options.push(`<option value="${Calight.esc(keepAddress)}">${Calight.esc(keepAddressLabel || "Bisherige Anschrift")}</option>`);
          // Ohne Vorschlag (Kunde nur mit Lieferadressen) keine stille Vorauswahl: bewusst wählen lassen.
          const choose = info.addresses.length > 0 && !info.suggestedAddress;
          fill(address, options, reset ? info.suggestedAddress : keepAddress || info.suggestedAddress,
            info.addresses.length ? (choose ? "Anschrift bitte auswählen" : "") : "Keine Anschrift hinterlegt");
          address.disabled = select.disabled || address.options.length < 2;
          if (addressNotice) {
            addressNotice.textContent = info.addressNotice || "";
            addressNotice.hidden = !info.addressNotice || address.value !== "";
          }
        }
        onLoad?.(info);
      } catch (error) {
        onLoad?.(null, error);
      }
    }
    select.addEventListener("change", () => load(true));
    load(false);
    return { reload: () => load(false), current: () => current };
  }

  /**
   * Schnellanlage aus dem Kontakt (Phase 4.4.4): Übersichten öffnen ihren Anlegedialog bei
   * „?new=1“ einmalig. Die Parameter werden sofort aus der URL entfernt (kein erneutes Öffnen bei
   * Zurück/Neuladen). Gibt die Vorauswahl zurück oder null.
   */
  function takeNewIntent(search = typeof location === "undefined" ? "" : location.search) {
    const params = new URLSearchParams(search);
    if (params.get("new") !== "1") return null;
    const intent = {
      partner: params.get("partner") || "", partnerLabel: params.get("partner_label") || "",
      person: params.get("person") || "", personLabel: params.get("person_label") || "",
    };
    ["new", "partner", "partner_label", "person", "person_label"].forEach((key) => params.delete(key));
    if (typeof history !== "undefined" && typeof location !== "undefined" && search === location.search) {
      const rest = params.toString();
      history.replaceState(null, "", `${location.pathname}${rest ? `?${rest}` : ""}`);
    }
    return intent;
  }

  /** Vorauswahl vor attach()/details() setzen; der Server prüft die Auswahl beim Anlegen erneut. */
  function preselect(select, intent, person = null) {
    if (!intent?.partner) return;
    if (![...select.options].some((option) => option.value === intent.partner)) select.add(new Option(intent.partnerLabel || "Ausgewählter Kontakt", intent.partner));
    select.value = intent.partner;
    if (person && intent.person) {
      if (![...person.options].some((option) => option.value === intent.person)) person.add(new Option(intent.personLabel || "Ansprechpartner", intent.person));
      person.value = intent.person;
    }
  }

  globalThis.CalightPartnerPicker = Object.freeze({ ensureRole, attach, details, personDialog, contactSearch, partnerInfo, label, personLabel, addressLabel, quickCard, TYPES, takeNewIntent, preselect });
})();
