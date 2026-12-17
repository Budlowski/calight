// Angebot (Phase 4.3): Ansprechpartner und Empfängeranschrift im Entwurf wählen. Der Kunde bleibt
// fest; Auswahl und Vorschläge liefert CalightPartnerPicker, gespeichert wird sofort über
// PUT /api/offers/{id}/partner (serverseitige Prüfung). Ausgegebene Stände bleiben unverändert.
(() => {
  "use strict";

  const root = document.querySelector("#offer-partner[data-editable]");
  if (!root || !globalThis.CalightPartnerPicker) return;
  const customer = root.querySelector('[name="customerId"]');
  const person = root.querySelector('[name="contactPersonId"]');
  const address = root.querySelector('[name="addressKey"]');
  const status = root.querySelector("[data-partner-status]");
  let ready = false;

  const save = async () => {
    if (!ready) return;
    try {
      await Calight.api(`/api/offers/${encodeURIComponent(root.dataset.offerId)}/partner`, {
        method: "PUT", body: { contactPersonId: person.value, addressKey: address.value },
      });
      status.textContent = "Gespeichert. Die PDF-Vorschau verwendet die neue Auswahl.";
      status.classList.remove("field-error");
    } catch (error) {
      status.textContent = error.message;
      status.classList.add("field-error");
    }
  };

  CalightPartnerPicker.details(customer, {
    purpose: "offers", person, address,
    onLoad: (info, error) => {
      if (error) {
        status.textContent = error.message;
        return;
      }
      if (info && !ready) {
        ready = true;
        // Ein neu verknüpfter Ansprechpartner wird direkt übernommen.
      } else if (info) {
        save();
      }
    },
  });
  person.addEventListener("change", save);
  address.addEventListener("change", save);
})();
