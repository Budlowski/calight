// Auftragsdetail (Büro): Mitarbeiter zuordnen und entfernen. Bestimmt die Auftragssichtbarkeit für
// Monteure (OrderVisibility). Rechte und Prüfungen liegen auf dem Server (OrderService).
// Gestaltung wie „Ansprechpartner“ (Phase 5.5.2.2): Kopf mit Anzahl und „Zuordnen“, Auswahl im Dialog.
(() => {
  "use strict";

  const root = document.querySelector("[data-order-employees]");
  if (!root || !globalThis.Calight) return;
  const { esc, api, notify } = Calight;
  const list = root.querySelector("[data-employees-list]");
  const title = root.querySelector("[data-employees-title]");
  const openButton = root.querySelector("[data-employees-open]");
  const message = root.querySelector("[data-employees-message]");
  const base = `/api/orders/${encodeURIComponent(root.dataset.orderId)}/employees`;
  let busy = false;
  let state = { assigned: [], available: [], canEdit: false };

  const label = (employee) => `${employee.name}${employee.personnelNumber ? ` · Nr. ${employee.personnelNumber}` : ""}`;

  function render(data) {
    state = data;
    const editable = data.canEdit && !Calight.moduleReadOnly;
    title.textContent = `Zugeordnete Mitarbeiter (${data.assigned.length})`;
    openButton.hidden = !editable;
    openButton.disabled = data.available.length === 0;
    openButton.title = data.available.length ? "" : "Alle aktiven Mitarbeiter sind bereits zugeordnet.";
    list.innerHTML = data.assigned.length ? data.assigned.map((employee) => `
      <li class="order-employee">
        <span><strong>${esc(employee.name)}</strong>${employee.personnelNumber ? ` <small class="muted">· Nr. ${esc(employee.personnelNumber)}</small>` : ""}
          ${employee.hasLogin ? "" : ' <small class="muted">· ohne Benutzerkonto</small>'}${employee.active ? "" : ' <small class="muted">· inaktiv</small>'}</span>
        ${editable ? `<button class="icon-button icon-button-danger" type="button" data-remove-employee="${esc(employee.id)}" data-icon="trash" aria-label="${esc(employee.name)} entfernen" title="Zuordnung entfernen"></button>` : ""}
      </li>`).join("") : '<li class="muted">Noch keine Mitarbeiter zugeordnet.</li>';
  }

  async function run(operation, text) {
    if (busy) return;
    busy = true;
    try {
      render(await operation());
      if (text) notify(message, text, "success");
    } catch (error) {
      notify(message, error.message);
    } finally {
      busy = false;
    }
  }

  /** Auswahl im Dialog: Suche nach Name oder Personalnummer, Mehrfachauswahl; bereits Zugeordnete erscheinen nicht. */
  async function choose() {
    const content = document.createElement("div");
    content.className = "form-stack assign-picker";
    content.innerHTML = `<label><span class="field-label">Suche</span><input type="search" data-assign-search autocomplete="off" placeholder="Name oder Personalnummer …"></label>
      <ul class="assign-picker-list" data-assign-list>${state.available.map((employee) => `<li data-assign-item data-search="${esc(label(employee).toLocaleLowerCase("de"))}">
        <label class="check-inline"><input type="checkbox" value="${esc(employee.id)}"><span><strong>${esc(employee.name)}</strong>${employee.personnelNumber ? ` <small class="muted">· Nr. ${esc(employee.personnelNumber)}</small>` : ""}</span></label></li>`).join("")}</ul>
      <p class="muted" data-assign-empty hidden>Kein passender Mitarbeiter gefunden.</p>`;
    const search = content.querySelector("[data-assign-search]");
    search.addEventListener("input", () => {
      const query = search.value.trim().toLocaleLowerCase("de");
      let shown = 0;
      content.querySelectorAll("[data-assign-item]").forEach((item) => {
        item.hidden = query !== "" && !item.dataset.search.includes(query);
        if (!item.hidden) shown += 1;
      });
      content.querySelector("[data-assign-empty]").hidden = shown > 0;
    });
    const ok = await CalightModal.open({
      title: "Mitarbeiter zuordnen", content, size: "fit", initialFocus: "[data-assign-search]",
      actions: [{ label: "Abbrechen", value: false }, { label: "Zuordnen", value: true, primary: true }],
    });
    if (!ok) return;
    const ids = [...content.querySelectorAll("input[type=checkbox]:checked")].map((input) => input.value)
      .filter((id) => !state.assigned.some((employee) => employee.id === id));
    if (!ids.length) return;
    await run(async () => {
      let result = state;
      for (const employeeId of ids) result = await api(base, { method: "POST", body: { employeeId } });
      return result;
    }, ids.length === 1 ? "Mitarbeiter zugeordnet." : `${ids.length} Mitarbeiter zugeordnet.`);
  }

  openButton.addEventListener("click", () => choose());
  list.addEventListener("click", async (event) => {
    const button = event.target.closest("[data-remove-employee]");
    if (!button) return;
    const ok = await CalightModal.confirm({
      title: "Zuordnung entfernen?",
      content: "Der Mitarbeiter sieht den Auftrag danach je nach Einstellung nicht mehr. Erfasste Zeiten, Berichte und eigene Entwürfe bleiben erhalten.",
      confirmLabel: "Entfernen",
      danger: true,
    });
    if (ok) run(() => api(`${base}/${encodeURIComponent(button.dataset.removeEmployee)}`, { method: "DELETE", body: {} }), "Zuordnung entfernt.");
  });

  run(() => api(base));
})();
