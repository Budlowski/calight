// Kontaktbücher verwalten (Einstellungen → Kontakte → Kontaktbücher, nur Administratoren): lokale und
// externe (CardDAV-)Bücher in einer Übersicht; externe Bücher abgleichen, pausieren, umwandeln, entfernen.
(() => {
  "use strict";

  const ACCESS_LABELS = { none: "Kein Zugriff", read: "Lesen", write: "Lesen und schreiben" };

  /** Abgleichzustand externer Bücher → Badge-Klasse (gemeinsame Statusfarben). */
  const SYNC_BADGES = {
    ok: "status-active", never: "status-draft", pending: "status-in_progress", error: "status-dav-error", unreachable: "status-in_progress",
    credentials_missing: "status-in_progress", paused: "status-archived", connection_paused: "status-archived", disabled: "status-archived",
  };

  /** Knappe Zusammenfassung des letzten Abgleichs (nur Zähler). */
  function summaryText(summary) {
    if (!summary || typeof summary !== "object") return "";
    if (summary.error) return summary.error;
    const parts = [["created", "neu"], ["updated", "aktualisiert"], ["restored", "wieder vorhanden"], ["removed", "entfernt"], ["missing", "Quelle fehlt"], ["failed", "fehlerhaft"]]
      .filter(([key]) => Number(summary[key]) > 0).map(([key, label]) => `${Number(summary[key])} ${label}`);
    if (!("created" in summary)) return "";
    return parts.length ? parts.join(", ") : "keine Änderungen";
  }

  /**
   * Rechte in einer Zeile: bei externen Büchern Schreibfreigabe (Server) und Bürozugriff getrennt.
   * Administratoren schreiben in externe Bücher, sobald die Schreibfreigabe erteilt ist.
   */
  function accessText(book) {
    const office = `Büro: ${ACCESS_LABELS[book.officeAccess] || ACCESS_LABELS.none}`;
    if (book.kind !== "carddav") return office;
    const server = book.external?.remoteAccess;
    if (["read", "none"].includes(server)) return `Server nur lesend · ${office}`;
    return `${book.writeEnabled ? "Schreiben freigegeben" : "Nur lesen"} · ${office}`;
  }

  /** Zeile eines Buchs (DOM-frei, für Tests exportiert). */
  function bookRow(book, esc, dateTime = (value) => value || "–") {
    const removed = Boolean(book.archivedAt);
    const external = book.kind === "carddav" ? book.external || {} : null;
    const status = removed ? '<span class="status-badge status-archived">Entfernt</span>'
      : book.isDefault ? '<span class="status-badge status-active">Standardbuch</span>' : "";
    // Direkt sichtbar: Aktualisieren (extern) und Bearbeiten; selteneres im Drei-Punkte-Menü.
    const menu = (items) => (items.filter(Boolean).length ? `<details class="contact-more-actions contact-book-menu">
        <summary class="icon-button" data-icon="ellipsis" title="Weitere Aktionen" aria-label="Weitere Aktionen"></summary>
        <div class="contact-more-menu">${items.join("")}</div></details>` : "");
    let actions = "";
    if (!removed && !external) {
      actions = [
        `<button class="icon-button" type="button" data-edit-book="${esc(book.id)}" data-icon="square-pen" title="Bearbeiten" aria-label="Bearbeiten"></button>`,
        book.isDefault ? "" : menu([
          `<button type="button" data-default-book="${esc(book.id)}" data-icon="user-check">Als Standard festlegen</button>`,
          `<button type="button" class="danger" data-remove-book="${esc(book.id)}" data-icon="trash" title="${book.contactCount ? "Nur leere Bücher können entfernt werden" : "Entfernen"}"${book.contactCount ? " disabled" : ""}>Entfernen</button>`,
        ]),
      ].join("");
    } else if (!removed) {
      const paused = Boolean(external.pausedAt);
      const syncable = !["disabled", "connection_paused", "paused", "credentials_missing"].includes(external.state) && !external.syncing;
      actions = [
        `<button class="icon-button" type="button" data-sync-book="${esc(book.id)}" data-icon="refresh-cw" title="Jetzt aktualisieren" aria-label="Jetzt aktualisieren"${syncable ? "" : " disabled"}></button>`,
        `<button class="icon-button" type="button" data-edit-book="${esc(book.id)}" data-icon="square-pen" title="Bearbeiten" aria-label="Bearbeiten"></button>`,
        menu([
          book.isDefault || !book.writeEnabled ? "" : `<button type="button" data-default-book="${esc(book.id)}" data-icon="user-check">Als Standard festlegen</button>`,
          `<button type="button" data-${paused ? "resume" : "pause"}-book="${esc(book.id)}" data-icon="${paused ? "play" : "pause"}">${paused ? "Abgleich fortsetzen" : "Abgleich pausieren"}</button>`,
          `<button type="button" data-convert-book="${esc(book.id)}" data-icon="folder-input">In lokales Kontaktbuch umwandeln</button>`,
          `<button type="button" class="danger" data-remove-book="${esc(book.id)}" data-icon="trash">Entfernen</button>`,
        ]),
      ].join("");
    }
    const source = external
      ? `CardDAV · ${esc(external.connectionName || "Verbindung")}${external.remoteName && external.remoteName !== book.name ? `<small class="muted">Server: ${esc(external.remoteName)}</small>` : ""}`
      : book.convertedAt ? "Lokal <small class=\"muted\">umgewandelt aus CardDAV</small>" : "Lokal";
    const sync = external && !removed
      ? `<span class="status-badge ${SYNC_BADGES[external.state] || "status-draft"}">${esc(external.syncing ? "Abgleich läuft …" : external.stateLabel || "")}</span>
         <small class="muted">Zuletzt erfolgreich: ${esc(dateTime(external.lastSyncSuccessAt))}${summaryText(external.summary) ? ` · ${esc(summaryText(external.summary))}` : ""}</small>
         ${external.lastError && external.state !== "ok" ? `<small class="field-error">${esc(external.lastError)}</small>` : ""}`
      : '<span class="muted">–</span>';
    return `<tr${removed ? ' class="archived-row"' : ""}>
      <td><strong>${esc(book.name)}</strong> ${status}</td>
      <td class="contact-book-source">${source}</td>
      <td class="cell-count">${removed || !Number(book.contactCount) ? Number(book.contactCount) || 0
        : `<a href="/contacts?book=${encodeURIComponent(book.id)}&amp;status=all" title="Kontakte dieses Buchs anzeigen">${Number(book.contactCount)}</a>`}</td>
      <td>${esc(accessText(book))}</td>
      <td class="contact-book-sync">${sync}</td>
      <td class="cell-actions"><span class="contact-book-actions">${actions}</span></td>
    </tr>`;
  }

  globalThis.CalightContactBooks = Object.freeze({ ACCESS_LABELS, accessText, bookRow, summaryText });

  const root = typeof document === "undefined" ? null : document.querySelector("#contact-books-app");
  if (!root) return;

  const { api, esc, notify, format } = Calight;
  const body = root.querySelector("[data-books]");
  const message = root.querySelector("[data-message]");
  let books = [];

  const render = () => {
    body.innerHTML = books.length ? books.map((book) => bookRow(book, esc, format.dateTime)).join("") : '<tr><td colspan="6" class="muted">Keine Kontaktbücher.</td></tr>';
  };
  const load = async () => {
    try {
      books = await api("/api/contact-books");
      render();
    } catch (error) {
      notify(message, error.message, "error");
    }
  };

  function editor(book = null) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    const external = book?.kind === "carddav";
    const serverReadOnly = external && ["read", "none"].includes(book.external?.remoteAccess);
    form.innerHTML = `
      <label><span class="field-label">Name <span aria-hidden="true">*</span></span><input name="name" maxlength="100" required value="${esc(book?.name || "")}">
        ${external ? '<small class="muted">Unabhängig vom Namen auf dem Server.</small>' : ""}</label>
      ${external ? `<label class="check-inline"><input type="checkbox" name="write_enabled"${book.writeEnabled ? " checked" : ""}${serverReadOnly ? " disabled" : ""}> Schreiben auf dem Server freigeben</label>
        <small class="muted">${serverReadOnly ? "Der CardDAV-Server erlaubt für dieses Adressbuch nur das Lesen."
          : "Ohne Freigabe ist das Buch in Calight schreibgeschützt. Mit Freigabe können Administratoren Kontakte anlegen, ändern und löschen – direkt auf dem Server."}</small>` : ""}
      <label><span class="field-label">Bürozugriff</span><select name="office_access">
        ${Object.entries(ACCESS_LABELS).map(([key, label]) => `<option value="${key}"${key === (book?.officeAccess || "write") ? " selected" : ""}>${esc(label)}</option>`).join("")}
      </select>${external ? '<small class="muted">„Lesen und schreiben“ setzt die Schreibfreigabe voraus.</small>' : ""}</label>
      <p class="field-error" data-dialog-error hidden></p>`;
    Calight.createDialog({
      title: book ? "Kontaktbuch bearbeiten" : "Kontaktbuch anlegen",
      form,
      submitLabel: book ? "Speichern" : "Anlegen",
      discardMessage: "Eingaben verwerfen?",
      submit: async () => {
        const payload = { name: form.elements.name.value.trim(), office_access: form.elements.office_access.value };
        if (external) {
          payload.write_enabled = form.elements.write_enabled.checked;
          if (payload.office_access === "write" && !payload.write_enabled) throw new Error("Für „Lesen und schreiben“ bitte zuerst das Schreiben auf dem Server freigeben.");
        }
        if (!payload.name) throw new Error("Bitte einen Namen angeben.");
        await api(book ? `/api/contact-books/${encodeURIComponent(book.id)}` : "/api/contact-books", { method: book ? "PUT" : "POST", body: payload });
        notify(message, book ? "Kontaktbuch gespeichert." : "Kontaktbuch angelegt.", "success");
        await load();
      },
    });
  }

  /** Umwandeln in ein lokales Buch (CONTACTS_CONCEPT 11.1): Vorschau, Bestätigung durch Eingabe des Namens. */
  async function convertDialog(book) {
    const preview = await api(`/api/contact-books/${encodeURIComponent(book.id)}/convert`);
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `
      <p>„<strong>${esc(preview.name)}</strong>“ wird dauerhaft vom Server gelöst und zu einem lokalen, bearbeitbaren Kontaktbuch.</p>
      <ul class="contact-book-convert-facts">
        <li>${Number(preview.contacts)} Kontakt(e) bleiben mit ihren IDs, vCards, Rollen, Beziehungen, Dokumenten und Rechten erhalten.</li>
        ${Number(preview.sourceMissing) ? `<li>${Number(preview.sourceMissing)} Kontakt(e) mit „Quelle fehlt“ werden wieder aktiv.</li>` : ""}
        <li>Der Server wird nicht verändert; künftige Änderungen dort werden nicht mehr übernommen.</li>
        <li>Das Umwandeln kann nicht rückgängig gemacht werden.</li>
      </ul>
      <label><span class="field-label">Zur Bestätigung den Namen „${esc(preview.name)}“ eingeben</span><input name="confirm_name" autocomplete="off" required></label>
      <p class="field-error" data-dialog-error hidden></p>`;
    Calight.createDialog({
      title: "In lokales Kontaktbuch umwandeln",
      form,
      submitLabel: "Umwandeln",
      discardMessage: "Umwandeln abbrechen?",
      initialFocus: '[name="confirm_name"]',
      submit: async () => {
        const confirmName = form.elements.confirm_name.value.trim();
        if (confirmName.toLowerCase() !== String(preview.name).toLowerCase()) throw new Error("Bitte den Namen des Kontaktbuchs genau eingeben.");
        await api(`/api/contact-books/${encodeURIComponent(book.id)}/convert`, { method: "POST", body: { confirm_name: confirmName } });
        notify(message, `„${preview.name}“ ist jetzt ein lokales Kontaktbuch.`, "success");
        await load();
      },
    });
  }

  root.querySelector("[data-new-book]").addEventListener("click", () => editor());
  // Drei-Punkte-Menüs: nach Auswahl und bei Klick außerhalb schließen.
  document.addEventListener("click", (event) => {
    root.querySelectorAll(".contact-book-menu[open]").forEach((menu) => {
      if (!menu.contains(event.target) || event.target.closest(".contact-more-menu button")) menu.removeAttribute("open");
    });
  });
  body.addEventListener("click", async (event) => {
    const find = (attribute) => books.find((book) => book.id === event.target.closest(`[${attribute}]`)?.getAttribute(attribute));
    const edit = find("data-edit-book");
    if (edit) return editor(edit);
    const makeDefault = find("data-default-book");
    if (makeDefault) {
      const ok = await CalightModal.confirm({ title: "Standardbuch ändern?", html: `<p>Neue Kontakte werden künftig in „${esc(makeDefault.name)}“ angelegt.${makeDefault.kind === "carddav" ? " Sie werden dabei direkt auf dem CardDAV-Server gespeichert. Ist das Buch nicht erreichbar, meldet Calight das, statt lokal zu speichern." : ""}</p>`, confirmLabel: "Als Standard festlegen" });
      if (!ok) return;
      return api(`/api/contact-books/${encodeURIComponent(makeDefault.id)}/default`, { method: "POST", body: {} }).then(load, (error) => notify(message, error.message, "error"));
    }
    const base = (book) => `/api/contact-books/${encodeURIComponent(book.id)}`;
    const failed = (error) => { notify(message, error.message, "error"); return load(); };
    const sync = find("data-sync-book");
    if (sync) {
      const button = event.target.closest("button");
      button.disabled = true;
      button.classList.add("is-loading");
      return api(`${base(sync)}/sync`, { method: "POST", body: {} })
        .then((outcome) => { notify(message, `„${sync.name}“: ${outcome.message}`, outcome.ok ? "success" : "error"); return load(); }, failed);
    }
    const pause = find("data-pause-book");
    if (pause) {
      return api(`${base(pause)}/pause`, { method: "POST", body: {} })
        .then(() => { notify(message, `„${pause.name}“ pausiert. Es findet kein Abgleich statt; die Kontakte bleiben nutzbar.`, "success"); return load(); }, failed);
    }
    const resume = find("data-resume-book");
    if (resume) {
      return api(`${base(resume)}/resume`, { method: "POST", body: {} })
        .then(() => { notify(message, `„${resume.name}“ fortgesetzt. Bitte einmal „Jetzt aktualisieren“ wählen; danach läuft der Abgleich wieder automatisch.`, "success"); return load(); }, failed);
    }
    const convert = find("data-convert-book");
    if (convert) return convertDialog(convert).catch(failed);
    const remove = find("data-remove-book");
    if (remove && remove.kind === "carddav") {
      const ok = await CalightModal.confirm({
        title: "Externes Kontaktbuch entfernen?",
        html: `<p>Die abgeglichenen Kontakte von „${esc(remove.name)}“ werden aus Calight gelöscht; das Buch wird archiviert. Auf dem Server bleibt alles unverändert.</p>
          <p>Nur möglich, wenn keiner dieser Kontakte als Kunde, Lieferant, Ansprechpartner, in Dokumenten oder Vorgängen verwendet wird – sonst bitte in ein lokales Buch umwandeln.</p>`,
        confirmLabel: "Entfernen",
        danger: true,
      });
      if (!ok) return undefined;
      return api(`${base(remove)}/remove`, { method: "POST", body: {} }).then(() => { notify(message, "Kontaktbuch entfernt.", "success"); return load(); }, failed);
    }
    if (remove) {
      const ok = await CalightModal.confirm({
        title: "Kontaktbuch entfernen?",
        html: `<p>„${esc(remove.name)}“ ist leer und wird entfernt. Der Name bleibt reserviert; es gehen keine Kontakte verloren.</p>`,
        confirmLabel: "Entfernen",
        danger: true,
      });
      if (!ok) return;
      return api(`/api/contact-books/${encodeURIComponent(remove.id)}/remove`, { method: "POST", body: {} }).then(load, (error) => notify(message, error.message, "error"));
    }
    return undefined;
  });
  load();
})();
