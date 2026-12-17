// Objektdetailseite: Neuanlage eines Angebots im Objektkontext. Objekte sind kundenunabhängig,
// deshalb wird der Kunde des Angebots im Dialog frei gewählt.
(() => {
  "use strict";

  const root = document.querySelector("#project-detail");
  const template = root?.querySelector("[data-offer-template]");
  if (!root || !template) return;

  root.querySelector("[data-new-offer]")?.addEventListener("click", () => {
    const form = template.content.firstElementChild.cloneNode(true);
    // Phase 4.3: serverseitige Kundensuche (nur aktive Kunden) mit Ansprechpartner und Anschrift.
    CalightPartnerPicker.attach(form.elements.customerId, { purpose: "offers" });
    CalightPartnerPicker.details(form.elements.customerId, { purpose: "offers", person: form.elements.contactPersonId, address: form.elements.addressKey });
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
            contactPersonId: form.elements.contactPersonId.value,
            addressKey: form.elements.addressKey.value,
            title: form.elements.title.value,
          },
        });
        location.assign(result.url);
      },
    });
  });
})();
