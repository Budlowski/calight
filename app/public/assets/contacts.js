// Kontaktverwaltung (Phase 4.2): gemeinsame Hilfsfunktionen und die Kontaktübersicht.
// Die Hilfsfunktionen sind DOM-frei und als CalightContacts verfügbar (auch für Detailseite,
// Editor und die JS-Tests).
(() => {
  "use strict";

  const esc = (value) => String(value ?? "").replace(/[&<>"']/g, (char) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char]);

  const ROLE_LABELS = { customer: "Kunde", supplier: "Lieferant" };
  const PHONE_TYPES = { work: "Geschäftlich", work_cell: "Geschäftlich mobil", home: "Privat", home_cell: "Privat mobil", cell: "Mobil", work_fax: "Fax geschäftlich", home_fax: "Fax privat", fax: "Fax", other: "Sonstige" };
  const EMAIL_TYPES = { work: "Geschäftlich", home: "Privat", other: "Sonstige" };
  /** Adresstypen für neue Anschriften; „site“ (Baustelle) nur noch für bestehende Einträge. */
  const ADDRESS_PURPOSES = { work: "Geschäftlich", home: "Privat", billing: "Rechnungsadresse", delivery: "Lieferadresse", other: "Sonstige Adresse" };
  const ADDRESS_TYPE_LABELS = { ...ADDRESS_PURPOSES, site: "Baustelle", invoice: "Rechnungsadresse" };
  /** Auswahl für eine Anschriftenzeile: bestehende Baustellen bleiben wählbar. */
  function addressTypeOptions(current) {
    return current === "site" ? { ...ADDRESS_PURPOSES, site: ADDRESS_TYPE_LABELS.site } : ADDRESS_PURPOSES;
  }

  const contactHref = (id) => `/contacts/${encodeURIComponent(id)}`;

  /** tel:-Link nur mit Ziffern und führendem Plus. */
  const telHref = (phone) => {
    const digits = String(phone ?? "").replace(/[^0-9+]/g, "");
    return digits ? `tel:${digits}` : "";
  };

  /** Kartenlink für eine Anschrift (OpenStreetMap-Suche, keine Daten werden vorab übertragen). */
  const mapHref = (address) => {
    const query = [[address.street, address.house_number].filter(Boolean).join(" "), [address.postal_code, address.city].filter(Boolean).join(" "), address.country]
      .map((part) => String(part ?? "").trim()).filter(Boolean).join(", ");
    return query ? `https://www.openstreetmap.org/search?query=${encodeURIComponent(query)}` : "";
  };

  const placeLine = (item) => [item.postalCode, item.city].filter(Boolean).join(" ");

  /**
   * Rollenbadges mit Nummer; beendete Rollen erscheinen gedämpft. Ohne aktive oder beendete
   * Rolle kein Badge.
   */
  const roleBadges = (item) => ["customer", "supplier"].map((type) => {
    const role = item[type];
    if (!role) return "";
    const ended = role.state !== "active";
    const label = `${ROLE_LABELS[type]}${role.number ? ` ${role.number}` : ""}`;
    return `<span class="status-badge contact-role-badge contact-role-${type}${ended ? " is-ended" : ""}" title="${ended ? "Rolle beendet" : "Aktive Rolle"}">${esc(label)}${ended ? " · beendet" : ""}</span>`;
  }).join("");

  const kindIcon = (kind) => (kind === "org" ? "building" : "user");
  const kindLabel = (kind) => (kind === "org" ? "Organisation" : "Person");

  /** Initialen für den Fotoplatzhalter. */
  const initials = (name) => {
    const words = String(name ?? "").trim().split(/\s+/).filter((word) => /[\p{L}\p{N}]/u.test(word));
    if (!words.length) return "?";
    const first = words[0][0] ?? "";
    const last = words.length > 1 ? words[words.length - 1][0] ?? "" : "";
    return (first + last).toLocaleUpperCase("de");
  };

  const avatar = (item) => (item.hasPhoto
    ? `<img class="contact-avatar" src="/api/contacts/${encodeURIComponent(item.id)}/photo" alt="" loading="lazy" width="40" height="40">`
    : `<span class="contact-avatar" aria-hidden="true">${esc(initials(item.displayName))}</span>`);

  /**
   * Editorinhalt für die API aufbereiten: leere Mehrfachwerte entfallen, genau ein bevorzugter
   * Wert je Liste bleibt erhalten, Kategorien kommen als Liste.
   */
  function cardPayload(card) {
    const keepFilled = (rows, test) => (rows || []).filter(test);
    const onePreferred = (rows, key) => {
      let seen = false;
      return rows.map((row) => {
        const flag = Boolean(row[key]) && !seen;
        seen = seen || flag;
        return { ...row, [key]: flag };
      });
    };
    const hasAddress = (row) => ["extension", "street", "house_number", "postal_code", "city", "country"].some((key) => String(row[key] ?? "").trim());
    return {
      kind: card.kind === "org" ? "org" : "individual",
      formatted_name: String(card.formatted_name ?? "").trim(),
      prefix: String(card.prefix ?? "").trim(),
      given_name: String(card.given_name ?? "").trim(),
      family_name: String(card.family_name ?? "").trim(),
      organization: String(card.organization ?? "").trim(),
      department: String(card.department ?? "").trim(),
      title: String(card.title ?? "").trim(),
      note: String(card.note ?? "").trim(),
      categories: [...new Set(String(Array.isArray(card.categories) ? card.categories.join(",") : card.categories ?? "")
        .split(",").map((value) => value.trim()).filter(Boolean))],
      emails: onePreferred(keepFilled(card.emails, (row) => String(row.value ?? "").trim()), "pref"),
      phones: onePreferred(keepFilled(card.phones, (row) => String(row.value ?? "").trim()), "pref"),
      websites: keepFilled(card.websites, (row) => String(row.value ?? "").trim()),
      addresses: onePreferred(keepFilled(card.addresses, hasAddress), "main"),
    };
  }

  /** Vorschlag für den Anzeigenamen, solange der Benutzer ihn nicht selbst festlegt. */
  const suggestedName = (card) => (card.kind === "org"
    ? String(card.organization ?? "").trim()
    : [card.given_name, card.family_name].map((part) => String(part ?? "").trim()).filter(Boolean).join(" ") || String(card.organization ?? "").trim());

  globalThis.CalightContacts = Object.freeze({
    PHONE_TYPES, EMAIL_TYPES, ADDRESS_PURPOSES, ADDRESS_TYPE_LABELS, addressTypeOptions, ROLE_LABELS,
    contactHref, telHref, mapHref, placeLine, roleBadges, kindIcon, kindLabel, initials, avatar, cardPayload, suggestedName,
  });

  // ---------------------------------------------------------------------------
  // Übersicht
  // ---------------------------------------------------------------------------
  // Detailseite und Editor: „Kontakte“-Links führen zum zuletzt verwendeten Listenstatus zurück.
  if (typeof document !== "undefined" && !document.querySelector("#contacts-app")) {
    globalThis.CalightListView?.restoreListLinks(document, "/contacts");
  }

  const root = typeof document === "undefined" ? null : document.querySelector("#contacts-app");
  if (!root) return;

  const { format } = Calight;
  const message = root.querySelector("#contacts-message");
  const results = root.querySelector("#contact-list");
  const roleFilter = root.querySelector("#contact-role-filter");
  const tabs = [...root.querySelectorAll("[data-role-tab]")];

  const newButton = root.querySelector("[data-new-contact]");
  const NEW_LABELS = { customer: "Kunde anlegen", supplier: "Lieferant anlegen" };

  // Reiter markieren; der Anlegen-Button folgt dem Reiter und vergibt die Rolle direkt mit.
  const syncTabs = () => {
    const role = new URLSearchParams(location.search).get("role") || "";
    // „Ohne Geschäftsrolle“ ist ein erweiterter Filter innerhalb von „Alle Kontakte“.
    const tabRole = NEW_LABELS[role] ? role : "";
    tabs.forEach((tab) => {
      const active = tab.dataset.roleTab === tabRole;
      tab.classList.toggle("active", active);
      tab.setAttribute("aria-current", active ? "true" : "false");
    });
    if (newButton) {
      newButton.href = NEW_LABELS[role] ? `/contacts/new?role=${role}` : "/contacts/new";
      const label = NEW_LABELS[role] || "Kontakt anlegen";
      const textNode = [...newButton.childNodes].find((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim());
      if (textNode) textNode.textContent = label; else newButton.append(label);
    }
  };

  // Kommunikation: bevorzugte Telefonnummer und E-Mail (zentral serverseitig ermittelt), je eigene Zeile.
  const phoneLink = (item) => (item.phone ? `<a class="contact-comm-line" href="${esc(telHref(item.phone))}" data-stop-row data-icon="phone"><span class="contact-comm-text">${esc(item.phone)}</span></a>` : "");
  const mailLink = (item) => (item.email ? `<a class="contact-comm-line" href="mailto:${esc(item.email)}" data-stop-row data-icon="mail" title="${esc(item.email)}"><span class="contact-comm-text">${esc(item.email)}</span></a>` : "");
  const communication = (item) => [phoneLink(item), mailLink(item)].filter(Boolean).join("") || '<span class="muted">–</span>';

  // Bei Personen die verknüpfte Organisation (Beziehung), sonst die Organisation aus der vCard.
  const personOrg = (item) => (item.kind === "individual" ? item.linkedOrganization || item.organization || "" : "");

  // Kontaktbuch nur anzeigen, wenn mehrere Bücher lesbar sind (Buchfilter sichtbar) – mit Adressbuch-Icon.
  const showBooks = () => Boolean(root.querySelector("#contact-book-filter:not([hidden])"));
  const bookBadge = (item) => (item.bookName && showBooks() ? `<span class="contact-book-tag" data-icon="contact" title="Kontaktbuch">${esc(item.bookName)}</span>` : "");
  const nameCell = (item) => `<span class="contact-name-cell">${avatar(item)}<span><strong>${esc(item.displayName)}</strong>`
    + `<small><span data-icon="${kindIcon(item.kind)}" aria-hidden="true"></span>${kindLabel(item.kind)}${personOrg(item) ? ` · ${esc(personOrg(item))}` : ""}${bookBadge(item)}</small></span></span>`;
  const sourceBadge = (item) => (item.status === "source_missing" ? '<span class="status-badge status-in_progress" title="Auf dem CardDAV-Server nicht mehr vorhanden; letzter bekannter Stand">Quelle fehlt</span>' : "");

  const rowClass = (item) => (item.status === "archived" ? ' class="archived-row"' : "");

  const contactTable = (items, header) => {
    syncTabs();
    return `
    <thead><tr>
      ${header("name", "Name", "cell-title contact-col-name")}<th class="cell-text contact-col-roles">Rollen</th><th class="cell-text contact-col-comm">Kommunikation</th>
      ${header("city", "Ort", "cell-text contact-col-place")}${header("updated", "Geändert", "cell-date contact-col-date")}
    </tr></thead>
    <tbody>${items.map((item) => `
      <tr tabindex="0" data-href="${contactHref(item.id)}"${rowClass(item)}>
        <td class="cell-title">${nameCell(item)}</td>
        <td class="cell-text"><span class="contact-badges">${roleBadges(item) || '<span class="muted">–</span>'}${item.status === "archived" ? '<span class="status-badge status-archived">Archiviert</span>' : ""}${sourceBadge(item)}</span></td>
        <td class="cell-text"><div class="contact-communication">${communication(item)}</div></td>
        <td class="cell-text">${esc(placeLine(item) || "–")}</td>
        <td class="cell-date">${format.date(item.updatedAt)}</td>
      </tr>`).join("")}</tbody>`;
  };

  const contactCard = (item) => {
    syncTabs();
    const badges = `${roleBadges(item)}${item.status === "archived" ? '<span class="status-badge status-archived">Archiviert</span>' : ""}${sourceBadge(item)}`;
    const place = placeLine(item);
    const body = [phoneLink(item), mailLink(item), place ? `<span class="contact-comm-line" data-icon="map-pin"><span class="contact-comm-text">${esc(place)}</span></span>` : ""].filter(Boolean).join("");
    const book = bookBadge(item);
    return `
    <article class="overview-card contact-card${item.status === "archived" ? " archived-row" : ""}" tabindex="0" data-href="${contactHref(item.id)}">
      <div class="contact-card-head">${avatar(item)}<div class="contact-card-title"><div class="overview-card-title" title="${esc(item.displayName)}">${esc(item.displayName)}</div>
        <small class="muted">${kindLabel(item.kind)}${personOrg(item) ? ` · ${esc(personOrg(item))}` : ""}</small>${book}
        ${badges ? `<div class="contact-badges contact-card-badges">${badges}</div>` : ""}</div></div>
      ${body ? `<div class="contact-card-body">${body}</div>` : ""}
    </article>`;
  };

  // Kommunikationslinks öffnen tel:/mailto: statt der Detailseite.
  results.addEventListener("click", (event) => {
    if (event.target.closest("[data-stop-row]")) event.stopPropagation();
  }, true);

  const list = CalightListView.createListPage({
    root,
    module: "contacts",
    endpoint: "/api/contacts",
    results,
    search: root.querySelector("#contact-search"),
    filters: {
      role: roleFilter,
      kind: root.querySelector("#contact-kind-filter"),
      book: root.querySelector("#contact-book-filter"),
      status: root.querySelector("#contact-status-filter"),
    },
    primaryFilters: [],
    // Kunden/Lieferanten sind Reiter: kein Chip, „Alle zurücksetzen“ behält den Reiter.
    tabFilters: { role: ["customer", "supplier"] },
    sortSelect: root.querySelector("#contact-sort"),
    count: root.querySelector("#contact-result-count"),
    reset: root.querySelector("#contact-reset"),
    message,
    defaultSort: "name",
    sorts: {
      name: { label: "Name", dir: "asc" },
      city: { label: "Ort", dir: "asc" },
      customer_number: { label: "Kundennummer", dir: "asc" },
      supplier_number: { label: "Lieferantennummer", dir: "asc" },
      updated: { label: "Zuletzt geändert", type: "date", dir: "desc" },
    },
    emptyText: "Noch keine Kontakte vorhanden.",
    noMatchText: "Keine Kontakte entsprechen der aktuellen Auswahl.",
    loadingText: "Kontakte werden geladen …",
    renderTable: contactTable,
    renderCard: contactCard,
  });

  tabs.forEach((tab) => tab.addEventListener("click", () => {
    roleFilter.value = tab.dataset.roleTab;
    roleFilter.dispatchEvent(new Event("change"));
    syncTabs();
  }));
  addEventListener("popstate", syncTabs);
  roleFilter.addEventListener("change", syncTabs);
  syncTabs();
  list.start();
  // Externe Kontaktbücher bei Bedarf im Hintergrund abgleichen; bei Änderungen die Liste neu laden.
  if (root.dataset.externalBooks === "1") {
    Calight.syncContactsDue().then((result) => {
      const changed = (result?.books || []).some((book) => ["created", "updated", "removed", "missing", "restored"].some((key) => Number(book.summary?.[key]) > 0));
      if (changed) list.reload?.();
    });
  }
})();
