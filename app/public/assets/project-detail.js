// Objektdetailseite: Neuanlage eines Angebots im Objektkontext. Objekte sind kundenunabhängig,
// deshalb wird der Kunde des Angebots im Dialog frei gewählt.
(() => {
  "use strict";

  const root = document.querySelector("#project-detail");
  const template = root?.querySelector("[data-offer-template]");
  if (!root || !template) return;

  const message = root.querySelector("[data-message]");

  root.querySelector("[data-new-offer]")?.addEventListener("click", async () => {
    let customers;
    try {
      customers = (await Calight.api("/api/customer-projects")).customers.filter((customer) => customer.active);
    } catch (exception) {
      Calight.notify(message, exception.message);
      return;
    }
    const form = template.content.firstElementChild.cloneNode(true);
    form.elements.customerId.insertAdjacentHTML("beforeend", customers
      .map((customer) => `<option value="${Calight.esc(customer.id)}">${Calight.esc(customer.customerNumber || "Ohne Nr.")} · ${Calight.esc(customer.displayName)}</option>`)
      .join(""));
    Calight.searchableSelect(form.elements.customerId, { placeholder: "Kundennummer oder Name eingeben …" });
    Calight.createDialog({
      title: "Angebot anlegen",
      form,
      submitLabel: "Entwurf anlegen",
      discardMessage: "Den begonnenen Angebotsentwurf verwerfen?",
      initialFocus: ".suggest-select input",
      submit: async () => {
        const result = await Calight.api("/api/offers", {
          method: "POST",
          body: {
            projectId: root.dataset.projectId,
            customerId: form.elements.customerId.value,
            title: form.elements.title.value,
          },
        });
        location.assign(result.url);
      },
    });
  });
})();
