// Bearbeitungsseite der Objekte (/projects/{id}/edit). Die frühere Kundenbearbeitung ist seit
// Phase 4.5 entfernt (Kunden werden in der Kontaktverwaltung gepflegt).
(() => {
  "use strict";

  const root = document.querySelector("#customer-project-detail");
  if (!root) return;

  const { api, notify } = Calight;
  const id = root.dataset.id;
  const form = root.querySelector("form");
  const error = root.querySelector("[data-error]");
  const message = root.querySelector("[data-message]");
  const returnUrl = root.dataset.returnUrl || "";
  const endpoint = `/api/projects/${encodeURIComponent(id)}`;

  let item = null;
  let dirty = false;
  let saving = false;

  // Objekte sind kundenunabhängig: keine Kunden- oder Ansprechpartnerfelder.
  const PROJECT_FIELDS = ["projectNumber", "name", "status", "objectType", "description", "siteStreet", "siteHouseNumber", "sitePostalCode", "siteCity", "siteCountry"];

  function fillProject() {
    for (const name of PROJECT_FIELDS) form.elements[name].value = item[name] ?? "";
  }

  const payload = () => ({ ...Object.fromEntries(new FormData(form)), legacySiteAddress: item.legacySiteAddress || "" });

  async function load() {
    const data = await api("/api/customer-projects");
    item = data.projects.find((row) => row.id === id);
    if (!item) throw new Error("Objekt wurde nicht gefunden.");
    fillProject();
    dirty = false;
  }

  form.addEventListener("input", () => { dirty = true; });
  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (saving || !form.reportValidity()) return;
    // Speichern sitzt im Seitenkopf (form-Attribut) – wie auf den übrigen Detailseiten.
    const submit = form.querySelector('[type="submit"]') || document.querySelector(`[type="submit"][form="${form.id}"]`) || { disabled: false };
    saving = true;
    submit.disabled = true;
    error.hidden = true;
    try {
      await api(endpoint, { method: "PUT", body: payload() });
      dirty = false;
      if (returnUrl) {
        location.assign(returnUrl);
        return;
      }
      await load();
      notify(message, "Objekt wurde gespeichert.", "success");
    } catch (exception) {
      error.textContent = exception.message;
      error.hidden = false;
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
  load().catch((exception) => notify(message, exception.message));
})();
