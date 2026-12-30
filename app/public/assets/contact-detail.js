// Kontaktdetail (Phase 4.2): Reiter, Rollen, Beziehungen, Archiv, Löschen, Verschieben (Foto über den Editor).
// Jede Aktion läuft über die API mit Versions- und Rechteprüfung; danach wird die Seite neu geladen,
// damit Anzeige und Serverzustand übereinstimmen.
(() => {
  "use strict";

  const root = document.querySelector("#contact-detail");
  if (!root) return;

  const { api, esc, notify } = Calight;
  const contact = JSON.parse(root.dataset.contact || "{}");
  const books = JSON.parse(root.dataset.books || "[]");
  const message = root.querySelector("#contact-message");
  const base = `/api/contacts/${encodeURIComponent(contact.id)}`;

  // -------------------------------------------------------------------------
  // Reiter (Auswahl im URL-Hash wie in der Auftragsansicht)
  // -------------------------------------------------------------------------
  const tabs = [...root.querySelectorAll("[data-contact-tab]")];
  function showTab(key) {
    // „#roles“ (früherer eigener Reiter Geschäftsrollen) führt in den gemeinsamen Reiter.
    const tab = tabs.find((item) => item.dataset.contactTab === (key === "roles" ? "relations" : key)) || tabs[0];
    tabs.forEach((item) => {
      const active = item === tab;
      item.classList.toggle("active", active);
      item.setAttribute("aria-selected", active ? "true" : "false");
    });
    root.querySelectorAll("[data-contact-panel]").forEach((panel) => { panel.hidden = panel.dataset.contactPanel !== tab.dataset.contactTab; });
  }
  tabs.forEach((tab) => tab.addEventListener("click", () => {
    history.replaceState(null, "", tab.dataset.contactTab === "overview" ? location.pathname : `#${tab.dataset.contactTab}`);
    showTab(tab.dataset.contactTab);
  }));
  showTab(location.hash.slice(1));
  addEventListener("hashchange", () => showTab(location.hash.slice(1)));

  const reload = (tab) => {
    if (tab) history.replaceState(null, "", `#${tab}`);
    location.reload();
  };
  const fail = (error) => notify(message, error.message, "error");
  const closeMenu = () => root.querySelector(".contact-more-actions")?.removeAttribute("open");

  // Kommunikationsdaten und Anschriften kopieren: gemeinsamer Handler in calight.js ([data-copy]).

  // -------------------------------------------------------------------------
  // Formularbausteine für Dialoge
  // -------------------------------------------------------------------------
  const dialogForm = (html) => {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `${html}<p class="field-error" data-dialog-error hidden></p>`;
    return form;
  };
  const field = (label, control, hint = "") => `<label><span class="field-label">${label}</span>${control}${hint ? `<small class="muted">${hint}</small>` : ""}</label>`;
  const value = (form, name) => (form.elements[name]?.value ?? "").trim();

  // -------------------------------------------------------------------------
  // Geschäftsrollen
  // -------------------------------------------------------------------------
  const ROLE = {
    customer: { label: "Kunde", role: "Kundenrolle" },
    supplier: { label: "Lieferant", role: "Lieferantenrolle" },
  };

  // RC-008: Nummer an die Buchhaltungssoftware angleichen; frühere Dokumente behalten ihren Stand.
  const NUMBER_HINT = "Änderbar, z. B. zum Abgleich mit der Buchhaltungssoftware. Bereits abgegebene und festgeschriebene Dokumente behalten die bisherige Nummer; die bisherige Nummer wird nicht automatisch erneut vergeben. Eine früher vergebene Nummer lässt sich nach Bestätigung wiederverwenden; für einen Tausch zuerst eine freie Zwischennummer vergeben.";

  function roleForm(type, action) {
    const role = contact[type] || {};
    if (type === "customer") {
      return dialogForm(`
        ${action === "assign"
          ? field("Kundennummer", '<input name="customer_number" maxlength="100" autocomplete="off">', "Leer lassen: Die Nummer wird aus dem Nummernkreis vergeben.")
          : field("Kundennummer", `<input name="customer_number" maxlength="100" autocomplete="off" value="${esc(role.number || "")}">`, NUMBER_HINT)}
        ${field("Umsatzsteuer-ID", `<input name="vat_id" maxlength="50" value="${esc(role.vatId || "")}">`)}
        ${field("Rechnungs-E-Mail", `<input name="invoice_email" type="email" maxlength="200" value="${esc(role.invoiceEmail || "")}">`)}
        ${field("Unsere Lieferantennummer beim Kunden", `<input name="our_supplier_number" maxlength="100" value="${esc(role.ourSupplierNumber || "")}">`)}
        ${field("Interne Notiz", `<textarea name="notes" rows="3" maxlength="5000">${esc(role.notes || "")}</textarea>`, "Nur in Calight, nicht in der vCard.")}`);
    }
    return dialogForm(`
      ${action === "assign"
        ? field("Lieferantennummer", '<input name="supplier_number" maxlength="100" autocomplete="off">', "Leer lassen: Die Nummer wird aus dem Nummernkreis vergeben.")
        : field("Lieferantennummer", `<input name="supplier_number" maxlength="100" autocomplete="off" value="${esc(role.number || "")}">`, NUMBER_HINT)}
      ${field("Unsere Kundennummer beim Lieferanten", `<input name="customer_number" maxlength="100" value="${esc(role.customerNumber || "")}">`)}
      ${field("Bestell-E-Mail", `<input name="order_email" type="email" maxlength="200" value="${esc(role.orderEmail || "")}">`)}
      ${field("Bestell-Empfängerzusatz", `<input name="order_recipient" maxlength="200" value="${esc(role.orderRecipient || "")}">`, "Erscheint in Bestellungen unter dem Lieferantennamen.")}
      ${field("Interne Notiz", `<textarea name="supplier_notes" rows="3" maxlength="5000">${esc(role.notes || "")}</textarea>`, "Nur in Calight, nicht in der vCard.")}`);
  }

  async function roleAction(type, action) {
    closeMenu();
    const info = ROLE[type];
    const url = `${base}/${type}-role`;
    if (action === "end") {
      const ok = await CalightModal.confirm({
        title: `${info.role} beenden?`,
        html: `<p>Die Rolle bleibt mit Nummer erhalten und kann später reaktiviert werden. Bestehende Vorgänge, Dokumente und Nummern bleiben unverändert. Für neue Vorgänge steht der Kontakt als ${info.label} nicht mehr zur Auswahl.</p>`,
        confirmLabel: "Rolle beenden",
        danger: true,
      });
      if (!ok) return;
      return api(`${url}/end`, { method: "POST", body: {} }).then(() => reload("relations"), fail);
    }
    if (action === "reactivate") {
      const ok = await CalightModal.confirm({
        title: `${info.role} reaktivieren?`,
        html: `<p>Nummer und bisherige Vorgänge bleiben erhalten.${contact.status === "archived" ? " Der archivierte Kontakt wird dabei ebenfalls reaktiviert." : ""}</p>`,
        confirmLabel: "Reaktivieren",
      });
      if (!ok) return;
      return api(`${url}/reactivate`, { method: "POST", body: {} }).then(() => reload("relations"), fail);
    }
    const form = roleForm(type, action);
    Calight.createDialog({
      title: action === "assign" ? `Als ${info.label} führen` : `${info.role} bearbeiten`,
      form,
      submitLabel: action === "assign" ? `Als ${info.label} führen` : "Speichern",
      discardMessage: "Eingaben verwerfen?",
      submit: async () => {
        const body = Object.fromEntries([...new FormData(form).entries()].map(([key, entry]) => [key, String(entry).trim()]));
        const method = action === "assign" ? "POST" : "PUT";
        try {
          await api(url, { method, body });
        } catch (error) {
          // RC-008: früher vergebene, aktuell freie Nummer nur nach ausdrücklicher Bestätigung übernehmen.
          if (error.status !== 409 || !error.requiresConfirmation) throw error;
          const ok = await CalightModal.confirm({
            title: "Früher vergebene Nummer verwenden?",
            html: `<p>${esc(error.message)}</p>`,
            confirmLabel: "Nummer wiederverwenden",
            danger: true,
          });
          if (!ok) throw new Error("Abgebrochen. Die Nummer wurde nicht geändert.");
          await api(url, { method, body: { ...body, confirm_number_reuse: true } });
        }
        reload("relations");
      },
    });
  }

  root.addEventListener("click", (event) => {
    const button = event.target.closest("[data-role-action]");
    if (!button) return;
    const [type, action] = button.dataset.roleAction.split(":");
    roleAction(type, action);
  });

  // -------------------------------------------------------------------------
  // Beziehungen
  // -------------------------------------------------------------------------
  const contactPicker = () => `
      ${field("Kontakt suchen", '<input type="search" name="search" autocomplete="off" placeholder="Name, Ort oder E-Mail" data-picker-search>')}
      <input type="hidden" name="selected">
      <div class="contact-picker-results" data-picker-results role="listbox" aria-label="Suchergebnisse"><p class="muted">Mindestens zwei Zeichen eingeben.</p></div>`;

  function bindPicker(form, { kind, exclude }) {
    const input = form.querySelector("[data-picker-search]");
    const results = form.querySelector("[data-picker-results]");
    const selected = form.elements.selected;
    let timer = null;
    let controller = null;
    const render = (items) => {
      const filtered = items.filter((item) => !exclude.includes(item.id));
      results.innerHTML = filtered.length
        ? filtered.map((item) => `<button type="button" class="contact-picker-option" role="option" aria-selected="false" data-pick="${esc(item.id)}">
            <strong>${esc(item.displayName)}</strong><small>${esc([item.kind === "org" ? "Organisation" : "Person", item.city, item.email].filter(Boolean).join(" · "))}</small></button>`).join("")
        : '<p class="muted">Keine passenden aktiven Kontakte.</p>';
    };
    input.addEventListener("input", () => {
      clearTimeout(timer);
      selected.value = "";
      const term = input.value.trim();
      if (term.length < 2) {
        results.innerHTML = '<p class="muted">Mindestens zwei Zeichen eingeben.</p>';
        return;
      }
      timer = setTimeout(async () => {
        controller?.abort();
        controller = new AbortController();
        try {
          const query = new URLSearchParams({ q: term, ...(kind ? { kind } : {}) });
          render(await api(`/api/contacts/search?${query}`, { signal: controller.signal }));
        } catch (error) {
          if (error.name !== "AbortError") results.innerHTML = `<p class="field-error">${esc(error.message)}</p>`;
        }
      }, 250);
    });
    results.addEventListener("click", (event) => {
      const option = event.target.closest("[data-pick]");
      if (!option) return;
      selected.value = option.dataset.pick;
      results.querySelectorAll("[data-pick]").forEach((item) => {
        const active = item === option;
        item.classList.toggle("selected", active);
        item.setAttribute("aria-selected", active ? "true" : "false");
      });
    });
  }

  const relationFields = (relation = {}) => `
    ${field("Funktion", `<input name="function" maxlength="200" value="${esc(relation.function || "")}" placeholder="z. B. Bauleitung, Buchhaltung">`)}
    <label class="check-inline"><input type="checkbox" name="primary"${relation.primary ? " checked" : ""}> Hauptansprechpartner</label>`;

  function linkDialog(direction) {
    closeMenu();
    const personMode = direction === "person";
    const exclude = [contact.id, ...contact.relations.filter((relation) => !relation.endedAt).map((relation) => relation.other.id)];
    const options = { kind: personMode ? "individual" : "", exclude };
    const form = dialogForm(`${contactPicker()}${relationFields()}`);
    bindPicker(form, options);
    Calight.createDialog({
      title: personMode ? "Bestehende Person als Ansprechpartner verknüpfen" : `${contact.displayName} als Ansprechpartner zuordnen`,
      form,
      submitLabel: "Verknüpfen",
      discardMessage: "Auswahl verwerfen?",
      initialFocus: "[data-picker-search]",
      submit: async () => {
        if (!form.elements.selected.value) throw new Error("Bitte einen Kontakt aus den Suchergebnissen auswählen.");
        await api(`${base}/relations`, {
          method: "POST",
          body: { [personMode ? "person_id" : "target_id"]: form.elements.selected.value, function: value(form, "function"), primary: form.elements.primary.checked },
        });
        reload("relations");
      },
    });
  }

  root.querySelector("[data-link-person]")?.addEventListener("click", () => linkDialog("person"));
  root.querySelector("[data-link-target]")?.addEventListener("click", () => linkDialog("target"));

  root.addEventListener("click", async (event) => {
    const edit = event.target.closest("[data-edit-relation]");
    const end = event.target.closest("[data-end-relation]");
    if (!edit && !end) return;
    const relation = contact.relations.find((item) => item.id === (edit || end).dataset[edit ? "editRelation" : "endRelation"]);
    if (!relation) return;
    if (end) {
      const ok = await CalightModal.confirm({
        title: "Beziehung beenden?",
        html: `<p>${esc(relation.other.displayName)} bleibt als Kontakt erhalten. Die Beziehung erscheint anschließend unter „Beendete Beziehungen“ und kann durch erneutes Verknüpfen wieder aufgenommen werden.</p>`,
        confirmLabel: "Beziehung beenden",
        danger: true,
      });
      if (!ok) return;
      api(`${base}/relations/${encodeURIComponent(relation.id)}/end`, { method: "POST", body: {} }).then(() => reload("relations"), fail);
      return;
    }
    const form = dialogForm(relationFields(relation));
    Calight.createDialog({
      title: `Beziehung zu ${relation.other.displayName}`,
      form,
      submitLabel: "Speichern",
      discardMessage: "Änderungen verwerfen?",
      submit: async () => {
        await api(`${base}/relations/${encodeURIComponent(relation.id)}`, { method: "PUT", body: { function: value(form, "function"), primary: form.elements.primary.checked } });
        reload("relations");
      },
    });
  });

  // -------------------------------------------------------------------------
  // Archivieren, Löschen, Verschieben
  // -------------------------------------------------------------------------
  root.querySelector("[data-archive]")?.addEventListener("click", async (event) => {
    closeMenu();
    const archive = event.currentTarget.dataset.archive === "1";
    const activeRoles = ["customer", "supplier"].filter((type) => contact[type]?.state === "active").map((type) => ROLE[type].role);
    const ok = await CalightModal.confirm({
      title: archive ? "Kontakt archivieren?" : "Kontakt reaktivieren?",
      html: archive
        ? `<p>Der Kontakt wird in Übersichten ausgeblendet. Daten, Beziehungen, Dokumente und bestehende Vorgänge bleiben unverändert.${contact.remote ? " Auf dem CardDAV-Server ändert sich nichts." : ""}</p>${activeRoles.length ? `<p><strong>Dabei enden:</strong> ${esc(activeRoles.join(" und "))} (Nummern bleiben erhalten).</p>` : ""}`
        : "<p>Der Kontakt erscheint wieder in den Übersichten. Beendete Geschäftsrollen bleiben beendet und können einzeln reaktiviert werden.</p>",
      confirmLabel: archive ? "Archivieren" : "Reaktivieren",
      danger: archive,
    });
    if (!ok) return;
    api(`${base}/archive`, { method: "POST", body: { archived: archive } }).then(() => reload(), fail);
  });

  // Vier bewusst getrennte Aktionen (Phase 4.4.3): „Geschäftsrolle beenden“ (Rollenkarte),
  // „Kontakt archivieren“ (nur lokal), „Kontaktbuch entkoppeln“ (Kontaktbuchverwaltung) und
  // „Kontakt auf dem Server löschen“ (hier, nur ohne Geschäftsbezüge).
  const external = Boolean(contact.remote);
  let busy = false;
  const once = async (operation) => {
    if (busy) return;
    busy = true;
    try { await operation(); } finally { busy = false; }
  };
  root.querySelector("[data-delete]")?.addEventListener("click", async () => {
    closeMenu();
    const ok = await CalightModal.confirm({
      title: external ? "Kontakt auf dem Server löschen?" : "Kontakt endgültig löschen?",
      html: external
        ? `<p><strong>${esc(contact.displayName)}</strong> aus dem externen Kontaktbuch <strong>${esc(contact.book.name)}</strong> wird <strong>auf dem CardDAV-Server gelöscht</strong> – und damit auch auf allen Geräten, die dieses Adressbuch nutzen.</p>
           <p class="muted">Nur möglich ohne Geschäftsrolle, Beziehung und Dokumente. Zum bloßen Ausblenden in Calight stattdessen archivieren.</p>`
        : `<p><strong>${esc(contact.displayName)}</strong> wird dauerhaft gelöscht. Das ist nur möglich, solange der Kontakt keine Geschäftsrolle, keine Beziehung und keine Dokumente hat. Im Zweifel stattdessen archivieren.</p>`,
      confirmLabel: external ? "Auf dem Server löschen" : "Endgültig löschen",
      danger: true,
    });
    if (!ok) return;
    once(async () => {
      try {
        await api(base, { method: "DELETE", body: { version: contact.version } });
        location.href = "/contacts";
      } catch (error) {
        fail(error);
      }
    });
  });

  const bookLabel = (book) => `${book.name}${book.kind === "carddav" ? " (CardDAV)" : ""}`;
  const bookSelect = (list) => `<select name="book_id" required>${list.map((book) => `<option value="${esc(book.id)}" data-kind="${esc(book.kind)}">${esc(bookLabel(book))}</option>`).join("")}</select>`;

  // Verschieben: gleiche Kontakt-ID, Rollen, Beziehungen und Dokumente. Extern → lokal löscht den
  // Kontakt danach auf dem Server; das steht ausdrücklich im Dialog und auf der Schaltfläche.
  root.querySelector("[data-move]")?.addEventListener("click", () => {
    closeMenu();
    const targets = books.filter((book) => book.id !== contact.book.id && (!external || book.kind === "local"));
    const form = dialogForm(`
      <p class="muted">Aktuell: ${esc(bookLabel(contact.book))}. Kontakt-ID, Geschäftsrollen, Beziehungen und Dokumente bleiben erhalten.</p>
      ${field("Ziel-Kontaktbuch", bookSelect(targets))}
      <p class="notice notice-warning" data-move-hint hidden></p>`);
    const hint = form.querySelector("[data-move-hint]");
    const select = form.elements.book_id;
    const updateHint = () => {
      const kind = select.selectedOptions[0]?.dataset.kind;
      hint.textContent = external
        ? `Danach wird „${contact.displayName}“ aus dem Adressbuch „${contact.book.name}“ auf dem CardDAV-Server gelöscht – auch auf allen Geräten, die dieses Adressbuch nutzen. Soll der Server unverändert bleiben, stattdessen „Lokale Kopie anlegen“ wählen.`
        : kind === "carddav"
          ? "Der Kontakt wird auf dem CardDAV-Server angelegt und ist danach auch auf anderen Geräten sichtbar. Geschäftsrollen und interne Angaben bleiben nur in Calight."
          : "";
      hint.hidden = hint.textContent === "";
    };
    select.addEventListener("change", updateHint);
    updateHint();
    Calight.createDialog({
      title: external ? "In lokales Kontaktbuch verschieben" : "In anderes Kontaktbuch verschieben",
      form,
      submitLabel: external ? "Verschieben und auf dem Server löschen" : "Verschieben",
      discardMessage: "Auswahl verwerfen?",
      submit: async () => {
        const result = await api(`${base}/move`, { method: "POST", body: { book_id: value(form, "book_id"), version: contact.version } });
        if (result?.notice) sessionStorage.setItem("calight-contact-notice", result.notice);
        reload();
      },
    });
  });

  // Kopieren: neue, unabhängige Kontaktkarte ohne Rollen und Verlauf; die Quelle bleibt unverändert.
  root.querySelector("[data-copy]")?.addEventListener("click", () => {
    closeMenu();
    const targets = external ? books.filter((book) => book.kind === "local") : books;
    const form = dialogForm(`
      <p class="muted">Es entsteht ein eigenständiger Kontakt mit denselben Kontaktdaten. Geschäftsrollen, Beziehungen, Dokumente und Verlauf werden nicht übernommen.${external ? " Auf dem CardDAV-Server ändert sich nichts." : ""}</p>
      ${field("Ziel-Kontaktbuch", bookSelect(targets))}`);
    Calight.createDialog({
      title: external ? "Lokale Kopie anlegen" : "Kontakt kopieren",
      form,
      submitLabel: "Kopie anlegen",
      discardMessage: "Auswahl verwerfen?",
      submit: async () => {
        const result = await api(`${base}/copy`, { method: "POST", body: { book_id: value(form, "book_id") } });
        location.href = `/contacts/${encodeURIComponent(result.id)}`;
      },
    });
  });

  root.querySelector("[data-remote-refresh]")?.addEventListener("click", (event) => {
    const button = event.currentTarget;
    once(async () => {
      button.disabled = true;
      try {
        const result = await api(`${base}/refresh`, { method: "POST", body: {} });
        if (result?.refreshed === "removed" || result?.refreshed === "missing") {
          location.href = "/contacts";
          return;
        }
        reload();
      } catch (error) {
        button.disabled = false;
        fail(error);
      }
    });
  });
  const storedNotice = sessionStorage.getItem("calight-contact-notice");
  if (storedNotice) {
    sessionStorage.removeItem("calight-contact-notice");
    notify(message, storedNotice, "warning");
  }

  // Menü schließt bei Klick außerhalb.
  document.addEventListener("click", (event) => {
    const menu = root.querySelector(".contact-more-actions[open]");
    if (menu && !menu.contains(event.target)) menu.removeAttribute("open");
  });
})();
