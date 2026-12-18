// Angebot (Phase 4.3, erweitert): Empfänger, Ansprechpartner und Empfängeranschrift im Entwurf
// wählen. Bei regulären Entwürfen ohne Revision ist auch der Kunde über die zentrale Kontaktauswahl
// änderbar (serverseitig geprüft, Ansprechpartner/Anschrift werden zum neuen Kunden neu vorgeschlagen).
// Gespeichert wird sofort über PUT /api/offers/{id}/partner. Ausgegebene Stände bleiben unverändert.
(() => {
  "use strict";

  const root = document.querySelector("#offer-partner[data-editable]");
  if (!root || !globalThis.CalightPartnerPicker) return;
  const customer = root.querySelector('[name="customerId"]');
  const person = root.querySelector('[name="contactPersonId"]');
  const address = root.querySelector('[name="addressKey"]');
  const status = root.querySelector("[data-partner-status]");
  const original = customer.dataset.original || customer.value;
  const changeable = !customer.hidden && customer.dataset.original !== undefined;
  let ready = false;

  // Der Angebotseditor hält Inhalte im Browser: ein Kundenwechsel lädt den Entwurf neu und setzt
  // deshalb einen gespeicherten Stand voraus (Speichern-Knopf deaktiviert = nichts offen).
  const editorClean = () => {
    const save = document.querySelector("#save-offer");
    return !save || save.disabled;
  };

  const report = (text, error = false) => {
    status.textContent = text;
    status.classList.toggle("field-error", error);
  };

  const save = async () => {
    if (!ready) return;
    const customerChanged = changeable && customer.value && customer.value !== original;
    if (customerChanged && !editorClean()) {
      report("Bitte zuerst die Änderungen am Angebot speichern; danach den Kunden wechseln.", true);
      return;
    }
    try {
      const body = { contactPersonId: person.value, addressKey: address.value };
      if (customerChanged) body.customerId = customer.value;
      const result = await Calight.api(`/api/offers/${encodeURIComponent(root.dataset.offerId)}/partner`, { method: "PUT", body });
      if (result?.reload) {
        Calight.toast?.("Empfänger geändert.", { type: "success", persistAcrossReload: true });
        location.reload();
        return;
      }
      report("Gespeichert. Die PDF-Vorschau verwendet die neue Auswahl.");
    } catch (error) {
      report(error.message, true);
    }
  };

  if (changeable) CalightPartnerPicker.attach(customer, { purpose: "offers" });
  CalightPartnerPicker.details(customer, {
    purpose: "offers", person, address,
    onLoad: (info, error) => {
      if (error) {
        report(error.message, true);
        return;
      }
      if (info && !ready) {
        ready = true;
      } else if (info) {
        // Neuer Kunde oder neu verknüpfter Ansprechpartner: Vorschläge übernehmen und speichern.
        save();
      }
    },
  });
  person.addEventListener("change", save);
  address.addEventListener("change", save);
})();
