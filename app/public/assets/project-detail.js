// Objektdetailseite: Neuanlage eines Angebots oder Regieauftrags im Objektkontext. Objekte sind
// kundenunabhängig, deshalb wird der Kunde im Dialog bewusst gewählt; das Objekt ist vorbelegt.
(() => {
  "use strict";

  const root = document.querySelector("#project-detail");
  if (!root) return;
  const projectId = root.dataset.projectId;

  const offerTemplate = root.querySelector("[data-offer-template]");
  root.querySelector("[data-new-offer]")?.addEventListener("click", () => {
    if (!offerTemplate) return;
    const form = offerTemplate.content.firstElementChild.cloneNode(true);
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
            projectId,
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

  // Regieauftrag wie in der Auftragsübersicht; das Objekt ist fest vorbelegt.
  const orderTemplate = root.querySelector("[data-order-template]");
  root.querySelector("[data-new-order]")?.addEventListener("click", () => {
    if (!orderTemplate) return;
    const form = orderTemplate.content.firstElementChild.cloneNode(true);
    CalightPartnerPicker.attach(form.elements.customerId, { purpose: "orders" });
    CalightPartnerPicker.details(form.elements.customerId, { purpose: "orders", person: form.elements.contactPersonId });
    Calight.createDialog({
      title: "Regieauftrag anlegen",
      form,
      submitLabel: "Anlegen",
      discardMessage: "Den begonnenen Regieauftrag verwerfen?",
      initialFocus: ".suggest-select input",
      submit: async () => {
        const person = form.elements.contactPersonId.value;
        const order = await Calight.api("/api/orders", {
          method: "POST",
          body: {
            projectId,
            customerId: form.elements.customerId.value,
            title: form.elements.title.value,
            orderDate: form.elements.orderDate.value,
            description: form.elements.description.value,
            contacts: person ? [{ id: person, primary: true }] : [],
          },
        });
        location.assign(`/orders/${encodeURIComponent(order.id)}`);
      },
    });
  });
})();
