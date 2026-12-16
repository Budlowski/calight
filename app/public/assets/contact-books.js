// Kontaktbücher verwalten (Einstellungen → Kontakte → Kontaktbücher, nur Administratoren).
(() => {
  "use strict";

  const ACCESS_LABELS = { none: "Kein Zugriff", read: "Lesen", write: "Lesen und schreiben" };

  /** Zeile eines Buchs (DOM-frei, für Tests exportiert). */
  function bookRow(book, esc) {
    const removed = Boolean(book.archivedAt);
    const status = removed ? '<span class="status-badge status-archived">Entfernt</span>'
      : book.isDefault ? '<span class="status-badge status-active">Standardbuch</span>' : "";
    const actions = removed || book.kind !== "local" ? "" : [
      `<button class="icon-button" type="button" data-edit-book="${esc(book.id)}" data-icon="square-pen" title="Bearbeiten" aria-label="Bearbeiten"></button>`,
      book.isDefault ? "" : `<button class="button button-light button-small" type="button" data-default-book="${esc(book.id)}">Als Standard</button>`,
      book.isDefault ? "" : `<button class="icon-button icon-button-danger" type="button" data-remove-book="${esc(book.id)}" data-icon="trash" title="${book.contactCount ? "Nur leere Bücher können entfernt werden" : "Entfernen"}" aria-label="Entfernen"${book.contactCount ? " disabled" : ""}></button>`,
    ].join("");
    return `<tr${removed ? ' class="archived-row"' : ""}>
      <td><strong>${esc(book.name)}</strong> ${status}</td>
      <td>${book.kind === "local" ? "Lokal" : "CardDAV"}</td>
      <td class="cell-count">${Number(book.contactCount) || 0}</td>
      <td>${esc(ACCESS_LABELS[book.officeAccess] || ACCESS_LABELS.none)}</td>
      <td class="cell-actions"><span class="contact-book-actions">${actions}</span></td>
    </tr>`;
  }

  globalThis.CalightContactBooks = Object.freeze({ ACCESS_LABELS, bookRow });

  const root = typeof document === "undefined" ? null : document.querySelector("#contact-books-app");
  if (!root) return;

  const { api, esc, notify } = Calight;
  const body = root.querySelector("[data-books]");
  const message = root.querySelector("[data-message]");
  let books = [];

  const render = () => {
    body.innerHTML = books.length ? books.map((book) => bookRow(book, esc)).join("") : '<tr><td colspan="5" class="muted">Keine Kontaktbücher.</td></tr>';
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
    form.innerHTML = `
      <label><span class="field-label">Name <span aria-hidden="true">*</span></span><input name="name" maxlength="100" required value="${esc(book?.name || "")}"></label>
      <label><span class="field-label">Recht der Rolle Büro</span><select name="office_access">
        ${Object.entries(ACCESS_LABELS).map(([key, label]) => `<option value="${key}"${key === (book?.officeAccess || "write") ? " selected" : ""}>${esc(label)}</option>`).join("")}
      </select></label>
      <p class="field-error" data-dialog-error hidden></p>`;
    Calight.createDialog({
      title: book ? "Kontaktbuch bearbeiten" : "Kontaktbuch anlegen",
      form,
      submitLabel: book ? "Speichern" : "Anlegen",
      discardMessage: "Eingaben verwerfen?",
      submit: async () => {
        const payload = { name: form.elements.name.value.trim(), office_access: form.elements.office_access.value };
        if (!payload.name) throw new Error("Bitte einen Namen angeben.");
        await api(book ? `/api/contact-books/${encodeURIComponent(book.id)}` : "/api/contact-books", { method: book ? "PUT" : "POST", body: payload });
        notify(message, book ? "Kontaktbuch gespeichert." : "Kontaktbuch angelegt.", "success");
        await load();
      },
    });
  }

  root.querySelector("[data-new-book]").addEventListener("click", () => editor());
  body.addEventListener("click", async (event) => {
    const find = (attribute) => books.find((book) => book.id === event.target.closest(`[${attribute}]`)?.getAttribute(attribute));
    const edit = find("data-edit-book");
    if (edit) return editor(edit);
    const makeDefault = find("data-default-book");
    if (makeDefault) {
      const ok = await CalightModal.confirm({ title: "Standardbuch ändern?", content: `<p>Neue Kontakte werden künftig in „${esc(makeDefault.name)}“ angelegt.</p>`, confirmLabel: "Als Standard festlegen" });
      if (!ok) return;
      return api(`/api/contact-books/${encodeURIComponent(makeDefault.id)}/default`, { method: "POST", body: {} }).then(load, (error) => notify(message, error.message, "error"));
    }
    const remove = find("data-remove-book");
    if (remove) {
      const ok = await CalightModal.confirm({
        title: "Kontaktbuch entfernen?",
        content: `<p>„${esc(remove.name)}“ ist leer und wird entfernt. Der Name bleibt reserviert; es gehen keine Kontakte verloren.</p>`,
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
