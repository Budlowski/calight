// CardDAV-Verbindungen (Einstellungen → Kontakte → CardDAV-Verbindungen, nur Administratoren, Modul
// „CardDAV-Anbindung“): Verbindungen anlegen, prüfen, pausieren und entfernen; Adressbücher einbinden.
// Passwörter werden nie geladen – der Server meldet nur, ob eines gespeichert ist.
(() => {
  "use strict";

  /** Wirksamer Zustand → Bezeichnung und Badge-Klasse (gemeinsame Statusfarben). */
  const STATES = {
    ok: ["Verbunden", "status-active"],
    unknown: ["Noch nicht geprüft", "status-draft"],
    error: ["Fehler", "status-dav-error"],
    unreachable: ["Server nicht erreichbar", "status-in_progress"],
    credentials_missing: ["Zugangsdaten neu eingeben", "status-in_progress"],
    paused: ["Pausiert", "status-archived"],
    disabled: ["Anbindung deaktiviert", "status-archived"],
  };
  const ACCESS = { write: "Lesen und schreiben", read: "Nur lesen", none: "Kein Zugriff", unknown: "Rechte unbekannt" };
  const AUTH = { basic: "Standard (Basic)", digest: "Digest", bearer: "Token (Bearer)" };

  const stateLabel = (state) => (STATES[state] || STATES.unknown)[0];

  /** Kurze Serveranzeige: nur Host und Port (Pfade, UUIDs und volle URL nur in den technischen Details). */
  function serverLabel(url) {
    try {
      return new URL(url).host;
    } catch {
      return String(url || "").replace(/^[a-z]+:\/\//i, "").split("/")[0];
    }
  }

  /**
   * RC-006: Hinweise passend zur Verbindungsart (DOM-frei, für Tests exportiert). Die Sicherheitsprüfungen des
   * Servers (Freigabe lokaler Netze, Zertifikatsprüfung, CA-Pfad) bleiben unverändert; hier geht es nur um den Text.
   *
   * @returns {{level: "warning"|"info", text: string}[]}
   */
  function networkHints({ baseUrl = "", privateNetwork = false, tlsDisabled = false } = {}) {
    const http = isHttp(String(baseUrl).trim());
    const hints = [];
    if (privateNetwork) {
      hints.push({ level: http ? "warning" : "info", text: "Calight darf damit diesen Server im lokalen Netz erreichen. Nur für vertrauenswürdige eigene Server verwenden."
        + (http ? "" : " Die Verbindung ist per HTTPS verschlüsselt; bei einer eigenen Zertifizierungsstelle (z. B. Caddy) das öffentliche CA-Zertifikat unter „Erweiterte Einstellungen“ hinterlegen.") });
    }
    if (http) {
      hints.push({ level: "warning", text: "Unverschlüsselte Verbindung (http): Passwort und Kontaktdaten werden im Klartext übertragen. Nur im eigenen lokalen Netz verwenden." });
    } else if (tlsDisabled) {
      hints.push({ level: "warning", text: "Zertifikatsprüfung abgeschaltet: Die Verbindung ist verschlüsselt, die Identität des Servers wird aber nicht geprüft. Besser das CA-Zertifikat hinterlegen und die Prüfung aktiviert lassen." });
    }
    return hints;
  }

  /** Formularwerte → API-Daten (leeres Passwort = unverändert). */
  function payload(values, existing = null) {
    const data = {
      name: String(values.name || "").trim(),
      baseUrl: String(values.baseUrl || "").trim(),
      username: String(values.username || "").trim(),
      password: String(values.password || ""),
      removePassword: Boolean(values.removePassword),
      networkScope: values.privateNetwork ? "private" : "public",
      privateConfirmed: Boolean(values.privateNetwork),
      authScheme: values.authScheme || "basic",
      tlsVerify: !values.tlsDisabled,
      tlsConfirmed: Boolean(values.tlsDisabled),
      caBundlePath: String(values.caBundlePath || "").trim(),
    };
    if (existing) data.id = existing.id;
    return data;
  }

  /** Ermittelte Adressbücher (Testergebnis im Formular). */
  function bookList(books, esc) {
    if (!books?.length) return '<p class="muted">Keine Adressbücher gefunden.</p>';
    return `<ul class="carddav-books">${books.map((book) => `<li>
      <span data-icon="contact" aria-hidden="true"></span>
      <span><strong>${esc(book.name)}</strong>${book.description ? `<small class="muted">${esc(book.description)}</small>` : ""}</span>
      <span class="status-badge ${book.access === "write" ? "status-active" : "status-draft"}">${esc(ACCESS[book.access] || ACCESS.unknown)}</span>
    </li>`).join("")}</ul>`;
  }

  const isHttp = (url) => /^http:\/\//i.test(String(url || ""));

  /**
   * Tabelle der ermittelten Adressbücher mit Einbindungsstatus: „Einbinden“ oder Verweis auf das
   * bereits eingebundene Kontaktbuch. Vollständige Adressen nur in den technischen Details.
   */
  function bookTable(connection, { esc, moduleEnabled }) {
    const books = connection.books || [];
    if (!books.length) return '<p class="muted">Noch keine Adressbücher ermittelt. „Verbindung testen“ sucht die Adressbücher.</p>';
    const integrated = new Map((connection.integrated || []).map((book) => [book.url, book]));
    const canIntegrate = moduleEnabled && !connection.pausedAt;
    return `<div class="table-wrap"><table class="carddav-book-table">
      <thead><tr><th>Adressbuch</th><th>Recht auf dem Server</th><th>In Calight</th><th class="cell-actions"><span class="visually-hidden">Aktion</span></th></tr></thead>
      <tbody>${books.map((book) => {
        const local = integrated.get(book.url);
        const status = local ? `<a href="/settings/contact-books" data-icon="contact">${esc(local.name)}</a>` : '<span class="muted">Nicht eingebunden</span>';
        const action = local ? '<span class="status-badge status-active">Eingebunden</span>'
          : `<button class="button button-light button-small" type="button" data-integrate="${esc(book.url)}" data-icon="plus"${canIntegrate && book.access !== "none" ? "" : " disabled"}>Einbinden</button>`;
        return `<tr><td><strong>${esc(book.name)}</strong>${book.description ? `<small class="muted carddav-book-description">${esc(book.description)}</small>` : ""}</td>
          <td><span class="status-badge ${book.access === "write" ? "status-active" : "status-draft"}">${esc(ACCESS[book.access] || ACCESS.unknown)}</span></td>
          <td>${status}</td><td class="cell-actions">${action}</td></tr>`;
      }).join("")}</tbody></table></div>`;
  }

  /** Adresse eines Adressbuchs ohne die bereits gezeigte Serveradresse (nur der Pfad), sonst vollständig. */
  function bookPath(url, baseUrl) {
    try {
      const book = new URL(url);
      const base = new URL(baseUrl);
      return book.origin === base.origin ? `${book.pathname}${book.search}` : url;
    } catch {
      return String(url || "");
    }
  }

  /** Jüngster erfolgreicher Kontaktabgleich der eingebundenen Bücher (ISO-Zeit oder null). */
  const lastSync = (books) => (books || []).map((book) => book.lastSyncSuccessAt).filter(Boolean).sort().pop() || null;

  /** Karte einer Verbindung (DOM-frei, für Tests exportiert). */
  function connectionCard(connection, { esc, dateTime, moduleEnabled }) {
    const [label, badge] = STATES[connection.state] || STATES.unknown;
    const paused = Boolean(connection.pausedAt);
    const actions = [
      `<button class="button button-light button-small" type="button" data-test="${esc(connection.id)}" data-icon="refresh-cw"${!moduleEnabled || paused ? " disabled" : ""}>Verbindung testen</button>`,
      `<span class="carddav-icon-actions">`,
      `<button class="icon-button" type="button" data-edit="${esc(connection.id)}" data-icon="square-pen" title="Bearbeiten" aria-label="Bearbeiten"${moduleEnabled ? "" : " disabled"}></button>`,
      moduleEnabled ? `<button class="icon-button" type="button" data-${paused ? "resume" : "pause"}="${esc(connection.id)}" data-icon="${paused ? "play" : "pause"}" title="${paused ? "Fortsetzen" : "Pausieren (keine Serverzugriffe)"}" aria-label="${paused ? "Fortsetzen" : "Pausieren"}"></button>` : "",
      `<button class="icon-button icon-button-danger" type="button" data-remove="${esc(connection.id)}" data-icon="trash" title="Entfernen" aria-label="Entfernen"></button>`,
      `</span>`,
    ].join("");
    const books = connection.books || [];
    const http = isHttp(connection.baseUrl);
    return `<article class="management-card carddav-card" data-connection="${esc(connection.id)}">
      <div class="management-card-head">
        <div><h3>${esc(connection.name)}</h3></div>
        <span class="status-badge ${badge}">${esc(label)}</span>
      </div>
      <dl class="carddav-facts">
        <div><dt>Server</dt><dd>${esc(serverLabel(connection.baseUrl))}</dd></div>
        <div><dt>Benutzer</dt><dd>${esc(connection.username || "–")}</dd></div>
        <div><dt>Letzter Verbindungstest</dt><dd>${esc(dateTime(connection.lastCheckedAt))}</dd></div>
        ${connection.integrated?.length ? `<div><dt>Letzter Kontaktabgleich</dt><dd>${esc(dateTime(lastSync(connection.integrated)))}</dd></div>` : ""}
        <div><dt>Adressbücher</dt><dd>${books.length === 1 ? "1 Adressbuch" : `${books.length} Adressbücher`}${connection.integrated?.length ? ` · ${connection.integrated.length} eingebunden` : ""}</dd></div>
      </dl>
      ${connection.lastError && connection.state !== "ok" ? `<p class="notice notice-error">${esc(connection.lastError)}</p>` : ""}
      ${http ? '<p class="carddav-http" data-icon="info" title="Passwort und Kontaktdaten werden im lokalen Netz im Klartext übertragen.">Unverschlüsselte Verbindung (http) – nur im eigenen Netz verwenden.</p>' : ""}
      ${!http && connection.tlsVerify === false ? '<p class="carddav-http" data-icon="info" title="Die Identität des Servers wird nicht geprüft.">Zertifikatsprüfung abgeschaltet – besser das CA-Zertifikat hinterlegen.</p>' : ""}
      ${bookTable(connection, { esc, moduleEnabled })}
      <details class="carddav-technical"><summary>Technische Details</summary>
        <dl class="object-facts">
          <div><dt>Serveradresse</dt><dd>${esc(connection.baseUrl)}</dd></div>
          <div><dt>Anmeldung</dt><dd>${esc(AUTH[connection.authScheme] || connection.authScheme)} · Passwort ${connection.secretSet ? "gespeichert" : "nicht gesetzt"}</dd></div>
          <div><dt>Netzbereich</dt><dd>${connection.networkScope === "private" ? "Lokales Netz (ausdrücklich freigegeben)" : "Internet"}</dd></div>
          <div><dt>Verschlüsselung</dt><dd>${http ? "Keine (http, unverschlüsselt)" : connection.tlsVerify ? "https, Zertifikat wird geprüft" : "https, <strong>Zertifikatsprüfung abgeschaltet</strong>"}${!http && connection.caBundlePath ? ` · eigene CA: ${esc(connection.caBundlePath)}` : ""}</dd></div>
          ${books.map((book) => `<div><dt>${esc(book.name)}</dt><dd>${esc(bookPath(book.url, connection.baseUrl))}${book.vcardVersions?.length ? ` · vCard ${esc(book.vcardVersions.join(", "))}` : ""}</dd></div>`).join("")}
        </dl>
      </details>
      <div class="carddav-actions">${actions}</div>
    </article>`;
  }

  globalThis.CalightCardDav = Object.freeze({ STATES, ACCESS, stateLabel, serverLabel, payload, connectionCard, bookList, bookTable, bookPath, networkHints });

  const root = typeof document === "undefined" ? null : document.querySelector("#carddav-app");
  if (!root) return;

  const { api, esc, notify, format } = Calight;
  const list = root.querySelector("[data-connections]");
  const message = root.querySelector("[data-dav-message]");
  let state = { moduleEnabled: false, key: null, connections: [] };

  const render = () => {
    root.querySelector("[data-dav-module]").hidden = state.moduleEnabled;
    const key = root.querySelector("[data-dav-key]");
    key.hidden = !state.moduleEnabled || state.key?.state === "ok";
    key.textContent = state.key ? `Schlüssel für Zugangsdaten: ${state.key.message}` : "";
    root.querySelector("[data-new-connection]").disabled = !state.moduleEnabled;
    list.innerHTML = state.connections.length
      ? state.connections.map((connection) => connectionCard(connection, { esc, dateTime: format.dateTime, moduleEnabled: state.moduleEnabled })).join("")
      : `<p class="muted">${state.moduleEnabled ? "Noch keine Verbindung eingerichtet." : "Keine Verbindungen gespeichert."}</p>`;
  };
  const load = async () => {
    try {
      state = await api("/api/carddav/connections");
      render();
    } catch (error) {
      root.hidden = false;
      notify(message, error.message, "error");
    }
  };

  function editor(connection = null) {
    const form = document.createElement("form");
    form.className = "form-stack carddav-form";
    form.noValidate = true;
    const value = (key) => esc(connection?.[key] ?? "");
    form.innerHTML = `
      <label><span class="field-label">Bezeichnung <span aria-hidden="true">*</span></span><input name="name" maxlength="100" required value="${value("name")}" placeholder="z. B. Radicale Büro"></label>
      <label><span class="field-label">Serveradresse <span aria-hidden="true">*</span></span><input name="baseUrl" maxlength="500" required value="${value("baseUrl")}" placeholder="https://dav.example.de/ oder http://192.168.1.10:5232/" inputmode="url" autocomplete="off">
        <small class="muted">Adresse des Servers oder direkt eines Adressbuchs. Calight sucht die Adressbücher selbst.</small></label>
      <div class="form-grid">
        <label><span class="field-label">Benutzername</span><input name="username" maxlength="200" value="${value("username")}" autocomplete="off"></label>
        <label><span class="field-label">Passwort bzw. App-Passwort</span><input name="password" type="password" maxlength="1000" autocomplete="new-password" placeholder="${connection?.secretSet ? "unverändert" : ""}"></label>
      </div>
      ${connection?.secretSet ? '<label class="check-inline"><input type="checkbox" name="removePassword"> Gespeichertes Passwort entfernen</label>' : ""}
      <label class="check-inline"><input type="checkbox" name="privateNetwork"${connection?.networkScope === "private" ? " checked" : ""}> Server im lokalen Netz (z. B. Radicale auf dem eigenen Server)</label>

      <details class="carddav-advanced"><summary>Erweiterte Einstellungen</summary>
        <label><span class="field-label">Anmeldeverfahren</span><select name="authScheme">${Object.entries(AUTH).map(([key, label]) => `<option value="${key}"${(connection?.authScheme || "basic") === key ? " selected" : ""}>${esc(label)}</option>`).join("")}</select></label>
        <label><span class="field-label">Eigenes CA-Zertifikat (Pfad im Container, optional)</span><input name="caBundlePath" maxlength="500" value="${value("caBundlePath")}" placeholder="/var/www/secrets/radicale-ca.pem"></label>
        <label class="check-inline"><input type="checkbox" name="tlsDisabled"${connection && !connection.tlsVerify ? " checked" : ""}> Zertifikatsprüfung abschalten (nicht empfohlen)</label>
      </details>
      <div class="carddav-test-result" data-test-result aria-live="polite"></div>
      <p class="field-error" data-dialog-error hidden></p>`;
    // RC-006: Hinweise je nach Lage (lokal mit HTTPS, http, abgeschaltete Zertifikatsprüfung) unter dem Netzschalter.
    const privateBox = form.elements.privateNetwork;
    const hintHost = document.createElement("div");
    hintHost.className = "form-stack";
    hintHost.dataset.networkHints = "";
    privateBox.closest("label").after(hintHost);
    const syncHints = () => {
      hintHost.innerHTML = networkHints({ baseUrl: form.elements.baseUrl.value, privateNetwork: privateBox.checked, tlsDisabled: form.elements.tlsDisabled.checked })
        .map((hint) => `<p class="notice ${hint.level === "warning" ? "notice-warning" : ""}">${esc(hint.text)}</p>`).join("");
    };
    for (const name of ["baseUrl", "privateNetwork", "tlsDisabled"]) {
      form.elements[name].addEventListener(name === "baseUrl" ? "input" : "change", syncHints);
    }
    syncHints();
    const values = () => Object.fromEntries([...form.elements].filter((element) => element.name).map((element) => [element.name, element.type === "checkbox" ? element.checked : element.value]));
    const result = form.querySelector("[data-test-result]");

    Calight.createDialog({
      title: connection ? "CardDAV-Verbindung bearbeiten" : "CardDAV-Verbindung hinzufügen",
      form,
      wide: true,
      submitLabel: connection ? "Speichern" : "Verbindung speichern",
      discardMessage: "Eingaben verwerfen?",
      initialFocus: '[name="name"]',
      extraActions: [{
        label: "Verbindung testen",
        // Prüft nur und speichert nichts; der Dialog bleibt offen (Rückgabe false).
        onClick: async () => {
          result.innerHTML = '<p class="muted carddav-loading" role="status">Verbindung wird geprüft …</p>';
          try {
            const outcome = await api("/api/carddav/connections/test", { method: "POST", body: payload(values(), connection) });
            result.innerHTML = `<p class="notice ${outcome.ok ? "notice-success" : "notice-error"}">${esc(outcome.message)}</p>${outcome.ok ? bookList(outcome.books, esc) : ""}`;
          } catch (error) {
            result.innerHTML = `<p class="notice notice-error">${esc(error.message)}</p>`;
          }
          return false;
        },
      }],
      submit: async () => {
        const data = payload(values(), connection);
        if (!data.name || !data.baseUrl) throw new Error("Bitte Bezeichnung und Serveradresse angeben.");
        const saved = await api(connection ? `/api/carddav/connections/${encodeURIComponent(connection.id)}` : "/api/carddav/connections", { method: connection ? "PUT" : "POST", body: data });
        // Ein erfolgreicher Test mit unveränderten Angaben wird serverseitig übernommen (health „ok“).
        const tested = saved?.health === "ok";
        notify(message, tested ? `Verbindung gespeichert und geprüft: ${(saved.books || []).length === 1 ? "1 Adressbuch" : `${(saved.books || []).length} Adressbücher`} gefunden.`
          : connection ? "Verbindung gespeichert." : "Verbindung gespeichert. Jetzt „Verbindung testen“ wählen, um die Adressbücher zu ermitteln.", "success");
        await load();
      },
    });
  }

  /** Adressbuch einbinden: lokaler Name, Büro-Recht, Hinweis auf Server-Recht, danach erster Abgleich. */
  function integrate(connection, book) {
    const form = document.createElement("form");
    form.className = "form-stack";
    form.noValidate = true;
    form.innerHTML = `
      <p>Adressbuch „<strong>${esc(book.name)}</strong>“ der Verbindung „${esc(connection.name)}“ in Calight einbinden.</p>
      <label><span class="field-label">Name in Calight <span aria-hidden="true">*</span></span><input name="name" maxlength="100" required value="${esc(book.name)}">
        <small class="muted">Kann später unabhängig vom Servernamen geändert werden.</small></label>
      <label><span class="field-label">Bürozugriff</span><select name="office_access">
        <option value="read" selected>Lesen</option><option value="none">Kein Zugriff</option></select>
        <small class="muted">Nach dem Einbinden zunächst nur lesend. Schreiben auf dem Server lässt sich danach unter „Kontaktbücher → Bearbeiten“ freigeben. Rollen und Ansprechpartner bleiben in Calight bearbeitbar.</small></label>
      <dl class="object-facts"><div><dt>Recht auf dem Server</dt><dd>${esc(ACCESS[book.access] || ACCESS.unknown)}${book.access === "write" ? " (Schreiben in Calight erst nach Freigabe)" : ""}</dd></div></dl>
      <p class="notice">Nach dem Einbinden werden alle Kontakte einmal vollständig vom Server geladen. Das kann bei großen Adressbüchern etwas dauern. Das Einbinden selbst verändert auf dem Server nichts.</p>
      <p class="field-error" data-dialog-error hidden></p>`;
    Calight.createDialog({
      title: "Adressbuch einbinden",
      form,
      submitLabel: "Einbinden und abgleichen",
      discardMessage: "Einbinden abbrechen?",
      initialFocus: '[name="name"]',
      submit: async () => {
        const name = form.elements.name.value.trim();
        if (!name) throw new Error("Bitte einen Namen angeben.");
        const outcome = await api(`/api/carddav/connections/${encodeURIComponent(connection.id)}/books`, {
          method: "POST", body: { url: book.url, name, office_access: form.elements.office_access.value },
        });
        notify(message, `„${name}“ eingebunden. ${outcome.sync?.message || ""}`, outcome.sync?.ok === false ? "error" : "success");
        await load();
      },
    });
  }

  root.querySelector("[data-new-connection]").addEventListener("click", () => editor());
  list.addEventListener("click", async (event) => {
    const button = event.target.closest("button");
    if (!button) return;
    if (button.dataset.integrate) {
      const owner = state.connections.find((item) => item.id === button.closest("[data-connection]")?.dataset.connection);
      const book = owner?.books?.find((item) => item.url === button.dataset.integrate);
      if (owner && book) integrate(owner, book);
      return;
    }
    const id = ["test", "edit", "pause", "resume", "remove"].map((key) => [key, button.dataset[key]]).find(([, value]) => value);
    if (!id) return;
    const [action, connectionId] = id;
    const connection = state.connections.find((item) => item.id === connectionId);
    if (!connection) return;
    const base = `/api/carddav/connections/${encodeURIComponent(connection.id)}`;
    try {
      if (action === "edit") return editor(connection);
      if (action === "test") {
        button.disabled = true;
        button.classList.add("is-loading");
        button.textContent = "Wird geprüft …";
        const outcome = await api(`${base}/test`, { method: "POST", body: {} });
        notify(message, outcome.message, outcome.ok ? "success" : "error");
        return await load();
      }
      if (action === "remove") {
        const ok = await CalightModal.confirm({
          title: "Verbindung entfernen?",
          html: `<p>„${esc(connection.name)}“ und das gespeicherte Passwort werden aus Calight entfernt. Die Adressbücher auf dem Server bleiben unverändert.</p>`,
          confirmLabel: "Entfernen",
          danger: true,
        });
        if (!ok) return;
        await api(`${base}/remove`, { method: "POST", body: {} });
        notify(message, "Verbindung entfernt.", "success");
        return await load();
      }
      await api(`${base}/${action}`, { method: "POST", body: {} });
      notify(message, action === "pause" ? "Verbindung pausiert. Calight sendet keine Anfragen mehr an diesen Server." : "Verbindung fortgesetzt.", "success");
      return await load();
    } catch (error) {
      notify(message, error.message, "error");
      return load();
    }
  });
  load();
})();
