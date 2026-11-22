(() => {
  "use strict";

  const root = document.querySelector("#number-range-app");
  if (!root) return;
  const { api, esc, notify } = Calight;
  const groupsBox = root.querySelector("[data-groups]");
  const message = root.querySelector("[data-message]");
  const resetLabels = { none: "Nie", yearly: "Jährlich", monthly: "Monatlich" };
  let groups = [];

  const render = () => {
    groupsBox.innerHTML = groups.map((group) => `<section class="card number-range-group">
      <h2>${esc(group.label)}</h2>
      <div class="table-wrap"><table class="number-range-table">
        <thead><tr><th>Bezeichnung</th><th>Nummernformat</th><th>Nächste Nummer</th><th>Zählerstand</th><th>Rückstellung</th><th><span class="visually-hidden">Aktion</span></th></tr></thead>
        <tbody>${group.items.map((item) => `<tr>
          <td data-label="Bezeichnung"><strong>${esc(item.label)}</strong></td>
          <td data-label="Nummernformat"><code>${esc(item.format)}</code>${item.prefix ? `<small>Präfix: ${esc(item.prefix)}</small>` : ""}</td>
          <td data-label="Nächste Nummer"><strong>${esc(item.nextNumber)}</strong></td>
          <td data-label="Zählerstand">${esc(item.effectiveNextCounter)}</td>
          <td data-label="Rückstellung">${esc(resetLabels[item.resetMode] || item.resetMode)}</td>
          <td class="number-range-action"><button type="button" class="button button-light button-small" data-edit="${esc(item.code)}">Bearbeiten</button></td>
        </tr>`).join("")}</tbody>
      </table></div>
    </section>`).join("");
  };

  const findItem = (code) => groups.flatMap((group) => group.items).find((item) => item.code === code);
  const replaceItem = (saved) => {
    for (const group of groups) {
      const index = group.items.findIndex((item) => item.code === saved.code);
      if (index >= 0) group.items[index] = saved;
    }
    render();
  };

  const edit = (item) => {
    const form = document.createElement("form");
    form.className = "dialog-form-grid number-range-form";
    form.innerHTML = `
      <label>Präfix<input name="prefix" maxlength="30" value="${esc(item.prefix)}"></label>
      <label>Mindestlänge des Zählers<input name="minimumLength" type="number" min="1" max="12" required value="${esc(item.minimumLength)}"></label>
      <label class="span-all">Nummernformat<input name="format" maxlength="100" required value="${esc(item.format)}">
        <small class="muted">{K} – Präfix · {JJJJ} – vierstelliges Jahr · {JJ} – zweistelliges Jahr · {MM} – Monat · {NR} – fortlaufender Zähler</small>
      </label>
      <label>Rückstellung<select name="resetMode"><option value="none">Nie</option><option value="yearly">Jährlich</option><option value="monthly">Monatlich</option></select></label>
      <label>Nächster Zählerstand<input name="nextCounter" type="number" min="${esc(item.nextCounter)}" max="999999999999" required value="${esc(item.nextCounter)}"><small class="muted">Kann nur erhöht werden.</small></label>
      <div class="span-all number-range-preview"><span>Nächste Nummer</span><strong data-preview>${esc(item.nextNumber)}</strong><small class="muted" data-preview-message>Vorschau der nächsten freien Nummer</small></div>
      <div class="notice span-all" data-error role="alert" hidden></div>`;
    form.elements.resetMode.value = item.resetMode;
    let timer = null;
    let controller = null;
    const preview = form.querySelector("[data-preview]");
    const previewMessage = form.querySelector("[data-preview-message]");
    const error = form.querySelector("[data-error]");
    const values = () => ({
      prefix: form.elements.prefix.value,
      format: form.elements.format.value,
      minimumLength: Number(form.elements.minimumLength.value),
      nextCounter: Number(form.elements.nextCounter.value),
      resetMode: form.elements.resetMode.value,
    });
    const updatePreview = () => {
      clearTimeout(timer);
      timer = setTimeout(async () => {
        controller?.abort();
        controller = new AbortController();
        const params = new URLSearchParams({ preview: item.code, ...Object.fromEntries(Object.entries(values()).map(([key, value]) => [key, String(value)])) });
        previewMessage.textContent = "Vorschau wird berechnet …";
        try {
          const result = await api(`/api/number-ranges?${params}`, { signal: controller.signal });
          preview.textContent = result.number;
          previewMessage.textContent = `Zählerstand ${result.counter}`;
          error.hidden = true;
        } catch (exception) {
          if (exception.name === "AbortError") return;
          preview.textContent = "–";
          previewMessage.textContent = "Vorschau nicht möglich";
          notify(error, exception.message);
        }
      }, 180);
    };
    form.addEventListener("input", updatePreview);
    form.addEventListener("change", updatePreview);

    CalightModal.open({
      title: `${item.label} bearbeiten`, content: form, initialFocus: '[name="prefix"]',
      actions: [
        { label: "Abbrechen", value: false },
        { label: "Speichern", primary: true, validate: true, onClick: async () => {
          try {
            const saved = await api(`/api/number-ranges/${encodeURIComponent(item.code)}`, { method: "PUT", body: { ...values(), expectedUpdatedAt: item.updatedAt } });
            replaceItem(saved);
            notify(message, `Nummernkreis „${item.label}“ wurde gespeichert.`, "success");
          } catch (exception) {
            notify(error, exception.message);
            return false;
          }
          return true;
        } },
      ],
    });
  };

  groupsBox.addEventListener("click", (event) => {
    const button = event.target.closest("[data-edit]");
    const item = button && findItem(button.dataset.edit);
    if (item) edit(item);
  });

  api("/api/number-ranges").then((data) => { groups = data; render(); }).catch((error) => notify(message, error.message));
})();
