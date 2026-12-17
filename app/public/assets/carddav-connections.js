// CardDAV-Verbindungen (Einstellungen → Kontaktbücher, nur Administratoren, Modul „CardDAV-Anbindung“).
// Phase 4.4.1: Verbindungen anlegen, prüfen, pausieren und entfernen; Adressbücher anzeigen.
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

  /** Kurze Serveranzeige ohne Pfaddetails (Host und Port). */
  function serverLabel(url) {
    try {
      const parsed = new URL(url);
      return parsed.host + (parsed.pathname && parsed.pathname !== "/" ? parsed.pathname : "");
    } catch {
      return url || "";
    }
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

  function bookList(books, esc) {
    if (!books?.length) return '<p class="muted">Keine Adressbücher gefunden.</p>';
    return `<ul class="carddav-books">${books.map((book) => `<li>
      <span data-icon="contact" aria-hidden="true"></span>
      <span><strong>${esc(book.name)}</strong>${book.description ? `<small class="muted">${esc(book.description)}</small>` : ""}</span>
      <span class="status-badge ${book.access === "write" ? "status-active" : "status-draft"}">${esc(ACCESS[book.access] || ACCESS.unknown)}</span>
    </li>`).join("")}</ul>`;
  }

  /** Karte einer Verbindung (DOM-frei, für Tests exportiert). */
  function connectionCard(connection, { esc, dateTime, moduleEnabled }) {
    const [label, badge] = STATES[connection.state] || STATES.unknown;
    const paused = Boolean(connection.pausedAt);
    const actions = [
      `<button class="button button-light button-small" type="button" data-test="${esc(connection.id)}" data-icon="refresh-cw"${!moduleEnabled || paused ? " disabled" : ""}>Verbindung testen</button>`,
      `<button class="icon-button" type="button" data-edit="${esc(connection.id)}" data-icon="square-pen" title="Bearbeiten" aria-label="Bearbeiten"${moduleEnabled ? "" : " disabled"}></button>`,
      moduleEnabled ? `<button class="icon-button" type="button" data-${paused ? "resume" : "pause"}="${esc(connection.id)}" data-icon="${paused ? "redo-2" : "circle-stop"}" title="${paused ? "Fortsetzen" : "Vorübergehend pausieren"}" aria-label="${paused ? "Fortsetzen" : "Vorübergehend pausieren"}"></button>` : "",
      `<button class="icon-button icon-button-danger" type="button" data-remove="${esc(connection.id)}" data-icon="trash" title="Entfernen" aria-label="Entfernen"></button>`,
    ].join("");
    const books = connection.books || [];
    return `<article class="management-card carddav-card" data-connection="${esc(connection.id)}">
      <div class="management-card-head">
        <div><h3>${esc(connection.name)}</h3><p class="muted">${esc(serverLabel(connection.baseUrl))}${connection.username ? ` · ${esc(connection.username)}` : ""}</p></div>
        <span class="status-badge ${badge}">${esc(label)}</span>
      </div>
      ${connection.lastError && connection.state !== "ok" ? `<p class="notice notice-error">${esc(connection.lastError)}</p>` : ""}
      <p class="muted carddav-meta">Letzte Prüfung: ${esc(dateTime(connection.lastCheckedAt))} · ${books.length === 1 ? "1 Adressbuch" : `${books.length} Adressbücher`}${connection.networkScope === "private" ? " · lokales Netz freigegeben" : ""}${connection.tlsVerify ? "" : ' · <strong>Zertifikatsprüfung aus</strong>'}</p>
      ${books.length ? bookList(books, esc) : ""}
      <details class="carddav-technical"><summary>Technische Details</summary>
        <dl class="project-facts">
          <div><dt>Serveradresse</dt><dd>${esc(connection.baseUrl)}</dd></div>
          <div><dt>Anmeldung</dt><dd>${esc(AUTH[connection.authScheme] || connection.authScheme)} · Passwort ${connection.secretSet ? "gespeichert" : "nicht gesetzt"}</dd></div>
          <div><dt>Netzbereich</dt><dd>${connection.networkScope === "private" ? "Lokales Netz (ausdrücklich freigegeben)" : "Internet"}</dd></div>
          <div><dt>Zertifikat</dt><dd>${connection.tlsVerify ? "wird geprüft" : "Prüfung abgeschaltet"}${connection.caBundlePath ? ` · eigene CA: ${esc(connection.caBundlePath)}` : ""}</dd></div>
          ${books.map((book) => `<div><dt>${esc(book.name)}</dt><dd>${esc(book.url)}${book.vcardVersions?.length ? ` · vCard ${esc(book.vcardVersions.join(", "))}` : ""}</dd></div>`).join("")}
        </dl>
      </details>
      <div class="carddav-actions">${actions}</div>
    </article>`;
  }

  globalThis.CalightCardDav = Object.freeze({ STATES, ACCESS, stateLabel, serverLabel, payload, connectionCard, bookList });

  const root = typeof document === "undefined" ? null : document.querySelector("#carddav-app");
  if (!root) return;

  const { api, esc, notify, format } = Calight;
  const list = root.querySelector("[data-connections]");
  const message = root.querySelector("[data-dav-message]");
  let state = { moduleEnabled: false, key: null, connections: [] };

  const render = () => {
    root.hidden = false;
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
      <p class="notice notice-warning" data-private-hint hidden>Calight darf damit diesen Server im lokalen Netz erreichen. Nur für vertrauenswürdige eigene Server verwenden. Unverschlüsseltes http überträgt das Passwort im Klartext im lokalen Netz.</p>
      <details class="carddav-advanced"><summary>Erweiterte Einstellungen</summary>
        <label><span class="field-label">Anmeldeverfahren</span><select name="authScheme">${Object.entries(AUTH).map(([key, label]) => `<option value="${key}"${(connection?.authScheme || "basic") === key ? " selected" : ""}>${esc(label)}</option>`).join("")}</select></label>
        <label><span class="field-label">Eigenes CA-Zertifikat (Pfad im Container, optional)</span><input name="caBundlePath" maxlength="500" value="${value("caBundlePath")}" placeholder="/var/www/secrets/radicale-ca.pem"></label>
        <label class="check-inline"><input type="checkbox" name="tlsDisabled"${connection && !connection.tlsVerify ? " checked" : ""}> Zertifikatsprüfung abschalten (nicht empfohlen)</label>
      </details>
      <div class="carddav-test-result" data-test-result aria-live="polite"></div>
      <p class="field-error" data-dialog-error hidden></p>`;
    const privateBox = form.elements.privateNetwork;
    const hint = form.querySelector("[data-private-hint]");
    const syncHint = () => { hint.hidden = !privateBox.checked; };
    privateBox.addEventListener("change", syncHint);
    syncHint();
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
        await api(connection ? `/api/carddav/connections/${encodeURIComponent(connection.id)}` : "/api/carddav/connections", { method: connection ? "PUT" : "POST", body: data });
        notify(message, connection ? "Verbindung gespeichert." : "Verbindung gespeichert. Jetzt „Verbindung testen“ wählen, um die Adressbücher zu ermitteln.", "success");
        await load();
      },
    });
  }

  root.querySelector("[data-new-connection]").addEventListener("click", () => editor());
  list.addEventListener("click", async (event) => {
    const button = event.target.closest("button");
    if (!button) return;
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
          content: `<p>„${esc(connection.name)}“ und das gespeicherte Passwort werden aus Calight entfernt. Auf dem Server wird nichts verändert.</p>`,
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
