// Gemeinsame Helfer der Übersichts- und Detailseiten.
// Bewusst klein gehalten: Escaping, API-Aufrufe, Formatierung und Hinweise.
(() => {
  "use strict";

  const csrfToken = () => document.querySelector("[data-csrf]")?.dataset.csrf ?? "";

  const ESCAPES = { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" };
  const esc = (value) => String(value ?? "").replace(/[&<>"']/g, (character) => ESCAPES[character]);

  // Liefert `data` (bzw. das ganze Ergebnis) oder wirft einen Fehler mit der
  // Servermeldung. Validierungsdetails haben Vorrang vor der allgemeinen Meldung.
  async function api(path, { method = "GET", body, signal } = {}) {
    const headers = { Accept: "application/json" };
    const options = { method, credentials: "same-origin", headers, signal };
    if (method !== "GET") headers["X-CSRF-Token"] = csrfToken();
    if (body !== undefined) {
      headers["Content-Type"] = "application/json";
      options.body = JSON.stringify(body);
    }
    const response = await fetch(path, options);
    let result = {};
    try {
      result = await response.json();
    } catch {
      if (!response.ok) throw new Error(`Anfrage fehlgeschlagen (HTTP ${response.status}).`);
    }
    if (!response.ok) {
      const details = Array.isArray(result.details) ? result.details.filter(Boolean) : [];
      const error = new Error(details.join(" ") || result.error || "Anfrage fehlgeschlagen.");
      // Zusatzangaben für Konfliktdialoge (z. B. CardDAV: conflict, contactId).
      error.status = response.status;
      error.conflict = result.conflict || "";
      error.contactId = result.contactId || "";
      // Zulässig nach ausdrücklicher Bestätigung (z. B. Wiederverwendung einer früheren Nummer, RC-008).
      error.requiresConfirmation = result.requiresConfirmation === true;
      throw error;
    }
    return result.data ?? result;
  }

  const numberFormats = new Map();
  const decimal = (value, digits) => {
    if (!numberFormats.has(digits)) {
      numberFormats.set(digits, new Intl.NumberFormat("de-DE", { minimumFractionDigits: digits, maximumFractionDigits: digits }));
    }
    return numberFormats.get(digits).format(Number(value || 0));
  };
  const moneyFormat = new Intl.NumberFormat("de-DE", { style: "currency", currency: "EUR" });
  const dateFormat = new Intl.DateTimeFormat("de-DE", { dateStyle: "medium" });
  const dateTimeFormat = new Intl.DateTimeFormat("de-DE", { dateStyle: "medium", timeStyle: "short" });
  // Reine Kalenderdaten (YYYY-MM-DD) lokal interpretieren, sonst verschiebt die Zeitzone den Tag.
  const toDate = (value) => new Date(/^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T00:00:00` : value);

  const format = Object.freeze({
    number: decimal,
    // Mengen zentral: überflüssige Nullen entfallen (1 psch, 12,5 m, 2,75 h), vorhandene Stellen bleiben (max. 3).
    quantity: (value, unit = "") => {
      if (value === null || value === undefined || value === "") return "–";
      const text = decimal(String(value).replace(",", "."), 3).replace(/,?0+$/, "").replace(/^-0$/, "0") || "0";
      return unit ? `${text}\u00a0${unit}` : text;
    },
    hours: (value) => `${decimal(value, 3).replace(/,?0+$/, "") || "0"}\u00a0h`,
    // Arbeitsdauer aus Minuten wie in der Zeiterfassung: 450 → „7:30 h“ (Glossar, docs/ui-guidelines.md).
    duration: (minutes) => {
      const total = Math.round(Number(minutes) || 0);
      const sign = total < 0 ? "−" : "";
      const value = Math.abs(total);
      return `${sign}${Math.floor(value / 60)}:${String(value % 60).padStart(2, "0")}\u00a0h`;
    },
    // Prozent mit bis zu zwei Nachkommastellen ohne überflüssige Nullen: „19 %“, „12,5 %“.
    percent: (value) => `${decimal(value, 2).replace(/,?0+$/, "") || "0"}\u00a0%`,
    money: (value) => moneyFormat.format(Number(value || 0)),
    date: (value) => (value ? dateFormat.format(toDate(value)) : "–"),
    dateTime: (value) => (value ? dateTimeFormat.format(toDate(value)) : "–"),
    // Anzahl mit passender Einzahl/Mehrzahl: count(1, "Auftrag", "Aufträge") = „1 Auftrag“.
    count: (value, one, many) => `${Number(value) || 0} ${Number(value) === 1 ? one : many}`,
  });

  // Exakte Dezimalvorschau ohne Gleitkommazahlen (BigInt in festen Nachkommastellen).
  // Maßgeblich bleibt die Serverberechnung; die Vorschau rundet identisch (HalfUp auf Cent).
  const DECIMAL_PATTERN = /^-?\d+(?:[.,]\d+)?$/;
  function toUnits(value, scale) {
    const text = String(value ?? "0").trim().replace(",", ".") || "0";
    const negative = text.startsWith("-");
    const [whole, fraction = ""] = text.replace(/^[-+]/, "").split(".");
    const units = BigInt(whole || "0") * 10n ** BigInt(scale) + BigInt((fraction + "0".repeat(scale)).slice(0, scale) || "0");
    return negative ? -units : units;
  }
  function fromUnits(units, scale) {
    const negative = units < 0n;
    const digits = (negative ? -units : units).toString().padStart(scale + 1, "0");
    return `${negative ? "-" : ""}${digits.slice(0, -scale)}.${digits.slice(-scale)}`;
  }
  /** Menge (3 Stellen) × Preis (bis 4 Stellen) → Cent als BigInt, kaufmännisch gerundet. */
  function lineCents(quantityUnits, price) {
    const product = quantityUnits * toUnits(price, 4);
    const divisor = 10n ** 5n;
    const half = divisor / 2n;
    return product >= 0n ? (product + half) / divisor : -((-product + half) / divisor);
  }
  const exact = Object.freeze({ DECIMAL_PATTERN, toUnits, fromUnits, lineCents });

  const collator = new Intl.Collator("de-DE", { numeric: true, sensitivity: "base" });
  const normalize = (value) => String(value ?? "").toLocaleLowerCase("de-DE");
  const matches = (query, ...fields) => !query || normalize(fields.filter(Boolean).join(" ")).includes(query);

  // ---------------------------------------------------------------------------------------------
  // Toasts: kurze Rückmeldungen unten rechts im Fenster (docs/ui-guidelines.md, „Meldungen“).
  // Calight.toast(text, { type: "success"|"info"|"warning"|"error", sticky, duration, persistAcrossReload })
  // Erfolg 4 s, Information 5 s, Warnung 8 s, Fehler 10 s; sticky bleibt bis zum Schließen.
  // Gleiche Meldungen werden nicht gestapelt (der vorhandene Toast wird neu gestartet).
  // ---------------------------------------------------------------------------------------------
  const TOAST_DURATIONS = { success: 4000, info: 5000, warning: 8000, error: 10000 };
  const TOAST_ICONS = { success: "check", info: "info", warning: "triangle-alert", error: "circle-alert" };
  const TOAST_STORAGE = "calight.toast.pending";
  let toastRegion = null;

  function toastContainer() {
    if (toastRegion?.isConnected) return toastRegion;
    toastRegion = document.createElement("section");
    toastRegion.className = "toast-region";
    toastRegion.setAttribute("aria-label", "Benachrichtigungen");
    // Zwei Live-Regionen: Fehler unterbrechen (assertive), sonstige Meldungen höflich (polite).
    toastRegion.innerHTML = '<ol class="toast-list" role="status" aria-live="polite"></ol><ol class="toast-list" role="alert" aria-live="assertive"></ol>';
    document.body.append(toastRegion);
    return toastRegion;
  }

  // Fixierte Aktionsleisten (z. B. Speichern/Abbrechen) dürfen nicht verdeckt werden.
  function toastOffset() {
    let offset = 0;
    document.querySelectorAll(".contact-form-actions, [data-toast-avoid], .mobile-tabbar, #daily-report-form > .form-actions").forEach((bar) => {
      const rect = bar.getBoundingClientRect();
      if (rect.height && rect.bottom >= innerHeight - 2 && rect.top < innerHeight) offset = Math.max(offset, innerHeight - rect.top);
    });
    toastRegion.style.setProperty("--toast-offset", `${Math.round(offset)}px`);
  }

  function toast(text, { type = "success", sticky = false, duration = null, persistAcrossReload = false } = {}) {
    const message = String(text ?? "").trim();
    if (!message || typeof document === "undefined" || !document.body) return null;
    if (persistAcrossReload) {
      // Nach Weiterleitung/Neuladen anzeigen (z. B. „Empfänger geändert.“).
      try { sessionStorage.setItem(TOAST_STORAGE, JSON.stringify({ text: message, type })); } catch { /* privat: ohne Speicher */ }
      return null;
    }
    const kind = TOAST_DURATIONS[type] ? type : "info";
    const region = toastContainer();
    toastOffset();
    const list = region.querySelectorAll(".toast-list")[kind === "error" ? 1 : 0];
    const existing = [...region.querySelectorAll(".toast")].find((item) => item.dataset.type === kind && item.dataset.text === message);
    if (existing) {
      existing.restart?.();
      return existing;
    }
    const item = document.createElement("li");
    item.className = `toast toast-${kind}`;
    item.dataset.type = kind;
    item.dataset.text = message;
    item.innerHTML = `<span class="ui-icon icon-${TOAST_ICONS[kind]}" aria-hidden="true"></span><p class="toast-text"></p>
      <button class="toast-close" type="button" aria-label="Meldung schließen" title="Schließen"><span aria-hidden="true">×</span></button>`;
    item.querySelector(".toast-text").textContent = message;
    const wait = sticky ? 0 : duration ?? TOAST_DURATIONS[kind];
    let timer = 0;
    let remaining = wait;
    let started = 0;
    const close = () => {
      clearTimeout(timer);
      item.classList.add("is-leaving");
      const remove = () => item.remove();
      if (matchMedia?.("(prefers-reduced-motion: reduce)").matches) remove();
      else setTimeout(remove, 180);
    };
    const run = () => {
      if (!wait) return;
      clearTimeout(timer);
      started = Date.now();
      timer = setTimeout(close, remaining);
    };
    const pause = () => {
      if (!wait || !timer) return;
      clearTimeout(timer);
      timer = 0;
      remaining = Math.max(1200, remaining - (Date.now() - started));
    };
    item.restart = () => { remaining = wait; run(); item.classList.remove("is-pulse"); void item.offsetWidth; item.classList.add("is-pulse"); };
    // Automatisches Ausblenden pausiert bei Hover und Tastaturfokus.
    item.addEventListener("mouseenter", pause);
    item.addEventListener("mouseleave", run);
    item.addEventListener("focusin", pause);
    item.addEventListener("focusout", run);
    item.querySelector(".toast-close").addEventListener("click", close);
    list.append(item);
    // Höchstens fünf sichtbare Meldungen; die älteste nicht dauerhafte weicht.
    const all = region.querySelectorAll(".toast:not(.is-leaving)");
    if (all.length > 5) [...all].find((entry) => entry !== item && entry.dataset.type !== "error")?.querySelector(".toast-close").click();
    run();
    return item;
  }

  /**
   * Rückmeldung zu einer Aktion. Erfolg und Information erscheinen als Toast; Fehler ebenfalls,
   * außer in Dialogen oder bei Hinweisflächen mit data-notice="inline". Warnungen bleiben als
   * dauerhafter Hinweis im Kontext (fachliche Hinweise, Schreibschutz, Voraussetzungen).
   */
  function notify(element, text, type = "error") {
    const inline = !element ? false : element.dataset?.notice === "inline" || Boolean(element.closest?.("dialog"));
    if (type === "warning" || inline || typeof document === "undefined" || !document.body) {
      if (!element) return;
      element.textContent = text;
      element.className = `notice notice-${type}`;
      element.hidden = false;
      return;
    }
    if (element) element.hidden = true;
    toast(text, { type });
  }

  if (typeof document !== "undefined" && typeof document.addEventListener === "function") {
    document.addEventListener("DOMContentLoaded", () => {
      // Flash-Meldungen nach klassischen Formularen/Weiterleitungen und vorgemerkte Meldungen.
      document.querySelectorAll("[data-flash]").forEach((flash) => {
        toast(flash.textContent, { type: flash.dataset.flash });
        flash.remove();
      });
      try {
        const pending = JSON.parse(sessionStorage.getItem(TOAST_STORAGE) || "null");
        sessionStorage.removeItem(TOAST_STORAGE);
        if (pending?.text) toast(pending.text, { type: pending.type });
      } catch { /* ohne Speicher */ }
    });
  }

  // Standardablauf für Neuanlage-Dialoge: Validierung, Doppelklickschutz,
  // Fehlermeldung im Dialog und Warnung bei ungespeicherten Eingaben.
  function createDialog({ title, form, submitLabel, discardMessage, initialFocus, submit, extraActions = [], wide = false, size = null }) {
    const error = form.querySelector("[data-dialog-error]");
    let dirty = false;
    let saving = false;
    form.addEventListener("input", () => (dirty = true));
    form.addEventListener("change", () => (dirty = true));

    const run = async (operation) => {
      if (saving) return false;
      saving = true;
      if (error) error.hidden = true;
      try {
        await operation();
        dirty = false;
        return true;
      } catch (exception) {
        if (error) {
          error.textContent = exception.message;
          error.hidden = false;
        }
        return false;
      } finally {
        saving = false;
      }
    };

    CalightModal.open({
      title,
      content: form,
      confirmClose: { isDirty: () => dirty, message: discardMessage },
      initialFocus,
      wide,
      size,
      actions: [
        ...extraActions.filter((action) => action.start).map((action) => ({ ...action, onClick: () => action.onClick(run) })),
        { label: "Abbrechen", value: null },
        ...extraActions.filter((action) => !action.start).map((action) => ({ ...action, onClick: () => action.onClick(run) })),
        { label: submitLabel, primary: true, validate: true, onClick: () => run(submit) },
      ],
    });
    return { showError: (text) => { error.textContent = text; error.hidden = false; } };
  }


  // Gemeinsame Stammdatensuche mit Vorschlagsliste (z. B. Artikel/Lohnkostengruppen).
  // Die Daten liefert immer der Server (Berechtigungen bleiben dort); die Komponente
  // regelt nur Darstellung und Bedienung: Pfeiltasten, Enter, Escape, Leeren-Knopf.
  let suggestCount = 0;

  /**
   * Lage einer am Bildschirm ausgerichteten Vorschlagsliste: unterhalb des Feldes, bei zu wenig
   * Platz (und mehr Platz oberhalb) nach oben; Höhe auf den verfügbaren Platz begrenzt.
   *
   * @param {{top:number,bottom:number,left:number,width:number}} rect Feld (getBoundingClientRect)
   * @param {number} contentHeight benötigte Höhe der Liste
   * @param {number} viewportHeight
   */
  function suggestPlacement(rect, contentHeight, viewportHeight, gap = 2, margin = 8, limit = 300) {
    const below = viewportHeight - rect.bottom - gap - margin;
    const above = rect.top - gap - margin;
    const wanted = Math.min(contentHeight, limit);
    const up = below < wanted && above > below;
    const maxHeight = Math.max(80, Math.floor(Math.min(limit, up ? above : below)));
    return {
      left: Math.round(rect.left), width: Math.round(rect.width), up, maxHeight,
      top: up ? null : Math.round(rect.bottom + gap),
      bottom: up ? Math.round(viewportHeight - rect.top + gap) : null,
    };
  }
  function suggest({ input, list, clear = null, load, render, choose, minLength = 2, empty = "Keine Treffer.", onError = null }) {
    const id = `suggest-${++suggestCount}`;
    let items = [];
    let active = -1;
    let timer = null;
    let request = 0;
    list.id ||= id;
    list.classList.add("suggest-list");
    list.setAttribute("role", "listbox");
    input.setAttribute("role", "combobox");
    input.setAttribute("aria-autocomplete", "list");
    input.setAttribute("aria-controls", list.id);
    input.setAttribute("aria-expanded", "false");

    const options = () => [...list.querySelectorAll("[data-suggest-index]")];
    // In Dialogen und scrollenden Containern würde die Liste abgeschnitten oder vom Dialogfuß
    // überdeckt: dann am Bildschirm ausrichten (position: fixed, ohne extreme z-index-Werte)
    // und bei zu wenig Platz unterhalb nach oben aufklappen. Beim Scrollen mitführen.
    const clipped = () => Boolean(input.closest("dialog, .global-modal-content, .overview-table-wrap, .table-wrap"));
    const place = () => {
      if (list.hidden || !list.classList.contains("suggest-list-fixed")) return;
      const geometry = suggestPlacement(input.getBoundingClientRect(), list.scrollHeight, innerHeight);
      list.style.left = `${geometry.left}px`;
      list.style.width = `${geometry.width}px`;
      list.style.top = geometry.top === null ? "" : `${geometry.top}px`;
      list.style.bottom = geometry.bottom === null ? "" : `${geometry.bottom}px`;
      list.style.maxHeight = `${geometry.maxHeight}px`;
      list.classList.toggle("suggest-list-up", geometry.up);
    };
    const open = (value) => {
      list.hidden = !value;
      input.setAttribute("aria-expanded", String(value));
      if (value) {
        list.classList.toggle("suggest-list-fixed", clipped());
        place();
        addEventListener("scroll", place, true);
        addEventListener("resize", place);
      } else {
        removeEventListener("scroll", place, true);
        removeEventListener("resize", place);
        active = -1;
        input.removeAttribute("aria-activedescendant");
      }
    };
    const highlight = (index) => {
      const all = options();
      if (!all.length) return;
      active = (index + all.length) % all.length;
      all.forEach((option, position) => option.setAttribute("aria-selected", String(position === active)));
      input.setAttribute("aria-activedescendant", all[active].id);
      all[active].scrollIntoView({ block: "nearest" });
    };
    const reset = () => {
      clearTimeout(timer);
      request++;
      input.value = "";
      if (clear) clear.hidden = true;
      open(false);
    };
    const pick = (index) => {
      const item = items[index];
      if (!item) return;
      reset();
      choose(item);
    };

    input.addEventListener("input", () => {
      if (clear) clear.hidden = input.value === "";
      clearTimeout(timer);
      const query = input.value.trim();
      if (query.length < minLength) {
        open(false);
        return;
      }
      timer = setTimeout(async () => {
        const current = ++request;
        try {
          const result = await load(query);
          if (current !== request) return; // veraltete Antwort verwerfen
          items = result;
          list.innerHTML = items.length
            ? items.map((item, index) => `<button type="button" role="option" id="${list.id}-${index}" aria-selected="false" tabindex="-1" data-suggest-index="${index}">${render(item)}</button>`).join("")
            : `<p class="muted">${esc(empty)}</p>`;
          open(true);
          active = -1;
        } catch (exception) {
          if (onError) onError(exception);
        }
      }, 250);
    });
    input.addEventListener("keydown", (event) => {
      if (event.key === "ArrowDown" || event.key === "ArrowUp") {
        if (list.hidden) return;
        event.preventDefault();
        highlight(active + (event.key === "ArrowDown" ? 1 : -1));
      } else if (event.key === "Enter" && !list.hidden && active >= 0) {
        event.preventDefault();
        pick(active);
      } else if (event.key === "Escape" && !list.hidden) {
        event.stopPropagation();
        open(false);
      }
    });
    list.addEventListener("mousedown", (event) => event.preventDefault()); // Fokus bleibt im Suchfeld
    list.addEventListener("click", (event) => {
      const option = event.target.closest("[data-suggest-index]");
      if (option) pick(Number(option.dataset.suggestIndex));
    });
    input.addEventListener("blur", () => setTimeout(() => open(false), 150));
    clear?.addEventListener("click", () => {
      reset();
      input.focus();
    });
    return { reset };
  }

  // Auswahlfeld mit Suche: erweitert ein vorhandenes <select> um eine Eingabe mit
  // Vorschlägen (Calight.suggest). Durchsucht werden nur die bereits vom Server
  // gelieferten, berechtigungsgeprüften Optionen; der Wert bleibt im <select>
  // (Formulardaten, change-Ereignisse und bestehende Logik unverändert).
  function searchableSelect(select, { placeholder = "Nummer oder Name eingeben …" } = {}) {
    if (select.dataset.searchable) return;
    select.dataset.searchable = "1";
    const box = document.createElement("div");
    box.className = "suggest-select";
    box.innerHTML = `<input type="search" autocomplete="off" placeholder="${esc(placeholder)}"><button class="suggest-clear" type="button" aria-label="Auswahl leeren" title="Auswahl leeren" hidden>×</button><div class="suggest-results" hidden></div>`;
    const input = box.querySelector("input");
    const clear = box.querySelector("button");
    const required = select.required;
    select.required = false;
    input.required = required;
    select.classList.add("visually-hidden");
    select.tabIndex = -1;
    select.setAttribute("aria-hidden", "true");
    select.after(box);
    const label = select.closest("label");
    if (label) {
      // Die Beschriftung gilt jetzt für das Suchfeld (nicht für das ausgeblendete <select>).
      input.id = `searchable-${++suggestCount}`;
      label.htmlFor = input.id;
    }
    const options = () => [...select.options].filter((option) => option.value !== "");
    const show = () => {
      const selected = select.selectedOptions[0];
      input.value = selected && selected.value ? selected.textContent : "";
      clear.hidden = input.value === "";
      input.setCustomValidity("");
    };
    const validate = () => input.setCustomValidity(input.value !== "" && !select.value ? "Bitte einen Eintrag aus der Liste wählen." : "");
    suggest({
      input,
      list: box.querySelector(".suggest-results"),
      minLength: 1,
      load: async (query) => {
        const needle = normalize(query);
        return options().filter((option) => normalize(option.textContent).includes(needle)).slice(0, 50);
      },
      render: (option) => `<span>${esc(option.textContent)}</span>`,
      choose: (option) => {
        select.value = option.value;
        select.dispatchEvent(new Event("change", { bubbles: true }));
        show();
      },
    });
    input.addEventListener("input", () => {
      clear.hidden = input.value === "";
      if (select.value && input.value !== select.selectedOptions[0]?.textContent) {
        select.value = "";
        select.dispatchEvent(new Event("change", { bubbles: true }));
      }
      validate();
    });
    clear.addEventListener("click", () => {
      if (select.value) {
        select.value = "";
        select.dispatchEvent(new Event("change", { bubbles: true }));
      }
      show();
    });
    show();
    return { refresh: show };
  }

  // Gemeinsames Kostenziel „Auftrag / Kostenstelle“: ein Suchfeld für Kundenaufträge und
  // allgemeine Kostenstellen (vorhandene searchableSelect-Komponente). Der Wert trägt Typ und ID
  // („order:<id>“ bzw. „cost_center:<id>“) – nie wird anhand des Nummernpräfixes entschieden.
  const costTargetValue = (target) => `${target.type}:${target.id}`;
  /** Auswahl → { orderId, costCenterId } (höchstens eines gesetzt). */
  function parseCostTarget(value) {
    const [type, ...rest] = String(value || "").split(":");
    const id = rest.join(":");
    return { orderId: type === "order" ? id : "", costCenterId: type === "cost_center" ? id : "" };
  }
  /** Optionen: Aufträge und aktive Kostenstellen; deaktivierte nur, wenn bereits zugeordnet. */
  function costTargetOptions(targets, { orderId = "", costCenterId = "", emptyLabel = "Ohne Zuordnung" } = {}) {
    const selected = orderId ? `order:${orderId}` : costCenterId ? `cost_center:${costCenterId}` : "";
    const visible = (targets || []).filter((target) => target.active || costTargetValue(target) === selected);
    const options = visible.map((target) => {
      const value = costTargetValue(target);
      const suffix = target.type === "cost_center" ? (target.active ? " (Kostenstelle)" : " (Kostenstelle, deaktiviert)") : "";
      return `<option value="${esc(value)}"${value === selected ? " selected" : ""}>${esc(target.number)} · ${esc(target.label)}${suffix}</option>`;
    });
    // Bisherige Zuordnung, die nicht (mehr) in der Liste ist (z. B. abgerechneter Auftrag), bleibt erhalten.
    if (selected && !visible.some((target) => costTargetValue(target) === selected)) options.push(`<option value="${esc(selected)}" selected>bisherige Zuordnung</option>`);
    return `<option value="">${esc(emptyLabel)}</option>${options.join("")}`;
  }
  /** Füllt ein <select> und macht es durchsuchbar (Nummer und Bezeichnung). */
  function costTargetSelect(select, targets, options = {}) {
    select.innerHTML = costTargetOptions(targets, options);
    searchableSelect(select, { placeholder: "Auftrag oder Kostenstelle: Nummer oder Bezeichnung …" });
    return { value: () => parseCostTarget(select.value) };
  }

  // Seite eines deaktivierten Moduls (Layout setzt data-module-readonly): nur lesen.
  // readOnly(obj, keep) setzt alle Aktionskennzeichen can* auf false (außer keep) – der Server sperrt ohnehin.
  const moduleReadOnly = typeof document !== "undefined" && document.body?.dataset.moduleReadonly === "1";
  function readOnly(value, keep = []) {
    if (!moduleReadOnly || !value || typeof value !== "object") return value;
    const copy = { ...value };
    Object.keys(copy).forEach((key) => { if (/^can[A-Z]/.test(key) && !keep.includes(key) && typeof copy[key] === "boolean") copy[key] = false; });
    return copy;
  }

  // Oberfläche der aktuellen Seite (Büro oder mobiles Frontend, siehe layout/mobile.php). Geteilte
  // Editoren erzeugen ihre Links über paths, damit sie in beiden Oberflächen bleiben.
  const ui = typeof document !== "undefined" && document.body?.dataset.ui === "mobile" ? "mobile" : "office";
  const segment = (id) => encodeURIComponent(String(id));
  const paths = Object.freeze(ui === "mobile"
    ? {
        dailyReports: () => "/mobile/daily-reports",
        dailyReport: (id) => `/mobile/daily-reports/${segment(id)}`,
        workReports: () => "/mobile/rapports",
        workReport: (id) => `/mobile/rapports/${segment(id)}`,
        workReportSign: (id) => `/mobile/rapports/${segment(id)}/sign`,
        order: (id) => `/mobile/orders/${segment(id)}`,
        measurements: () => "/mobile/measurements",
        measurement: (id) => `/mobile/measurements/${segment(id)}`,
        materialRequests: () => "/mobile/material-requests",
      }
    : {
        dailyReports: () => "/daily-reports",
        dailyReport: (id) => `/daily-reports/${segment(id)}`,
        workReports: () => "/work-reports",
        workReport: (id) => `/work-reports/${segment(id)}`,
        workReportSign: (id) => `/work-reports/${segment(id)}/sign`,
        order: (id) => `/orders/${segment(id)}`,
        measurements: () => "/measurements",
        measurement: (id) => `/measurements/${segment(id)}`,
        materialRequests: () => "/material-requests",
      });

  /**
   * Einsatzort (Freitext) mit Schalter „Auswärtstätigkeit“ für Zeitbuchungen. Der Schalter setzt die
   * bestehende Einsatzart (assignmentKind): an = external, aus = regular (Erste Tätigkeitsstätte),
   * sofern ein Ort angegeben ist oder die Buchung schon so eingeordnet war – sonst „keine Angabe“.
   */
  function workLocationFields(values = {}, { labelClass = "field-label", fieldClass = "", optional = true } = {}) {
    return `<div class="work-location-field">
      <label${fieldClass ? ` class="${fieldClass}"` : ""}><span${labelClass ? ` class="${labelClass}"` : ""}>Einsatzort${optional ? " (optional)" : ""}</span><input name="workLocation" maxlength="200" autocomplete="off" value="${esc(values.workLocation || "")}" placeholder="z. B. Baustelle, Ort"></label>
      <label class="work-location-switch"><input type="checkbox" role="switch" name="external"${values.assignmentKind === "external" ? " checked" : ""}><span>Auswärtstätigkeit</span></label>
      <input type="hidden" name="previousAssignment" value="${esc(values.assignmentKind || "")}">
    </div>`;
  }
  function readWorkLocation(form) {
    const workLocation = String(form.elements.workLocation?.value ?? "").trim();
    const external = Boolean(form.elements.external?.checked);
    const previous = form.elements.previousAssignment?.value || "";
    const assignmentKind = external ? "external" : (workLocation !== "" || previous === "regular" ? "regular" : "");
    return { workLocation, assignmentKind };
  }

  /**
   * Abgleich externer Kontaktbücher bei Bedarf (Phase 4.4.2): höchstens einmal je Seitenaufruf, als
   * eigener Hintergrundaufruf mit kurzem Zeitbudget. Fehler (z. B. fehlendes Recht, Server nicht
   * erreichbar) bleiben folgenlos; die Arbeit mit den vorhandenen Daten wird nie blockiert.
   */
  let contactSync = null;
  function syncContactsDue() {
    if (typeof document === "undefined") return Promise.resolve(null);
    contactSync ??= api("/api/contacts/sync-due", { method: "POST", body: {} }).catch(() => null);
    return contactSync;
  }

  /** Text in die Zwischenablage (Clipboard-API, sonst Rückfall über Textauswahl). Wirft bei Fehlschlag. */
  async function copyText(text) {
    if (navigator.clipboard && globalThis.isSecureContext) {
      await navigator.clipboard.writeText(text);
      return;
    }
    const area = Object.assign(document.createElement("textarea"), { value: text });
    area.setAttribute("readonly", "");
    area.style.cssText = "position:fixed;opacity:0";
    document.body.append(area);
    area.select();
    const ok = document.execCommand("copy");
    area.remove();
    if (!ok) throw new Error("Kopieren ist in diesem Browser nicht möglich.");
  }

  // Einheitliche Kopierschaltflächen (<button data-copy="…">): kurze Rückmeldung am Knopf selbst.
  if (typeof document !== "undefined" && typeof document.addEventListener === "function") {
    document.addEventListener("click", async (event) => {
      const button = event.target.closest?.("[data-copy]");
      if (!button) return;
      const label = button.getAttribute("aria-label") || "Kopieren";
      try {
        await copyText(button.dataset.copy);
        button.classList.add("is-copied");
        button.title = "Kopiert";
      } catch {
        button.title = "Kopieren ist in diesem Browser nicht möglich.";
      }
      setTimeout(() => { button.classList.remove("is-copied"); button.title = label; }, 1500);
    });
  }

  /**
   * Kontakte und Geschäftspartner verlinken (nur Büro-Oberfläche mit Recht contacts.read, siehe
   * data-contacts-read im Layout). Kunden/Lieferanten über ihre Rollen-ID: /customers/{id} bzw.
   * /suppliers/{id} leiten nach Prüfung des Kontaktbuchrechts auf den Kontakt weiter.
   */
  const canOpenContacts = () => ui === "office" && typeof document !== "undefined" && document.body?.dataset.contactsRead === "1";
  function partnerLink(type, roleId, text) {
    if (!roleId || !canOpenContacts()) return esc(text);
    return `<a href="/${type === "supplier" ? "suppliers" : "customers"}/${segment(roleId)}">${esc(text)}</a>`;
  }
  const initials = (name) => {
    const words = String(name || "").trim().split(/\s+/u).filter((word) => /[\p{L}\p{N}]/u.test(word));
    if (!words.length) return "?";
    return (words[0].charAt(0) + (words.length > 1 ? words[words.length - 1].charAt(0) : "")).toLocaleUpperCase("de");
  };

  /**
   * Kontaktkarte, gleiches Markup wie templates/partials/contact-card.php. person: contactId, name,
   * organization, canOpen, hasPhoto, primary, badges [[Text, Klasse]], phones, email, notes; actions
   * ist fertiges HTML (z. B. Knöpfe) und erscheint am Kartenende.
   */
  function contactCard(person, { actions = "" } = {}) {
    const open = Boolean(person.canOpen ?? canOpenContacts()) && Boolean(person.contactId);
    const tel = (phone) => `tel:${String(phone).replace(/[^0-9+]/g, "")}`;
    const copy = (value, label) => `<button class="icon-button contact-copy" type="button" data-icon="copy" data-copy="${esc(value)}" title="${esc(label)} kopieren" aria-label="${esc(label)} kopieren"></button>`;
    const phones = [...new Set((person.phones || []).filter(Boolean))];
    const badges = (person.badges || []).map(([text, css]) => `<span class="status-badge ${esc(css)}">${esc(text)}</span>`).join("");
    return `<li class="object-person${person.primary ? " is-primary" : ""}">`
      + (open && person.hasPhoto
        ? `<img class="contact-avatar" src="/api/contacts/${segment(person.contactId)}/photo" alt="" loading="lazy" width="36" height="36">`
        : `<span class="contact-avatar" aria-hidden="true">${esc(initials(person.name))}</span>`)
      + `<div class="object-person-body"><div class="object-person-name"><strong>${open ? `<a href="/contacts/${segment(person.contactId)}">${esc(person.name)}</a>` : esc(person.name)}</strong>`
      + (person.organization ? `<span class="muted">${esc(person.organization)}</span>` : "") + "</div>"
      + (badges ? `<div class="object-person-roles">${badges}</div>` : "")
      + (phones.length || person.email ? `<ul class="object-person-communication">${phones.map((phone) => `<li><a href="${esc(tel(phone))}" data-icon="phone">${esc(phone)}</a>${copy(phone, "Telefonnummer")}</li>`).join("")}`
        + (person.email ? `<li><a href="mailto:${esc(person.email)}" data-icon="mail" title="${esc(person.email)}">${esc(person.email)}</a>${copy(person.email, "E-Mail-Adresse")}</li>` : "") + "</ul>" : "")
      + [...new Set(person.notes || [])].map((note) => `<p class="muted object-contact-note">${esc(note)}</p>`).join("")
      + (actions ? `<div class="object-person-actions">${actions}</div>` : "")
      + "</div></li>";
  }

  // Dynamische Textareas (Phase 5.5.2.1): textarea[data-autogrow] beginnt einzeilig in Höhe benachbarter
  // Eingabefelder, wächst mit dem Inhalt bis zur Maximalhöhe (data-autogrow-max, Standard 240 px) und
  // schrumpft beim Löschen. Neuberechnung bei Eingabe, Fenstergröße, aufgeklappten Bereichen und autosize(root).
  function autosizeOne(element) {
    if (!(element instanceof HTMLTextAreaElement) || !element.isConnected || element.offsetParent === null) return;
    const max = Number(element.dataset.autogrowMax || 240);
    element.style.height = "auto";
    const style = getComputedStyle(element);
    const border = parseFloat(style.borderTopWidth) + parseFloat(style.borderBottomWidth);
    const height = Math.min(element.scrollHeight + border, max);
    element.style.height = `${height}px`;
    element.style.overflowY = element.scrollHeight + border > max ? "auto" : "hidden";
  }
  const autosize = (root = document) => root.querySelectorAll?.("textarea[data-autogrow]").forEach(autosizeOne);

  /**
   * Pflichtfelder einheitlich kennzeichnen (UI-014): Beschriftungen mit einem Pflichtfeld erhalten einen Stern,
   * sofern sie noch keinen haben – auch in später geöffneten Dialogen. Formulare mit `data-no-required-marks`
   * bleiben unberührt.
   */
  function markRequired(root = document) {
    root.querySelectorAll?.("label:has(> :is(input, select, textarea):required:not([readonly]))").forEach((label) => {
      if (label.dataset.requiredMarked || label.closest("[data-no-required-marks]") || label.textContent.includes("*")) return;
      const control = label.querySelector(":scope > :is(input, select, textarea)");
      if (!control || ["checkbox", "radio", "hidden"].includes(control.type)) return;
      const mark = document.createElement("span");
      mark.className = "required-mark";
      mark.setAttribute("aria-hidden", "true");
      mark.textContent = "*";
      const caption = label.querySelector(":scope > .field-label");
      if (caption) caption.append(" ", mark);
      else if (label.firstChild?.nodeType === 3 && label.firstChild.textContent.trim()) label.insertBefore(mark, label.firstChild.nextSibling);
      else return;
      label.dataset.requiredMarked = "1";
    });
  }
  if (typeof document !== "undefined" && typeof document.addEventListener === "function" && typeof MutationObserver === "function") {
    let markFrame = 0;
    const scheduleMarks = () => { cancelAnimationFrame(markFrame); markFrame = requestAnimationFrame(() => markRequired()); };
    document.addEventListener("DOMContentLoaded", () => {
      markRequired();
      new MutationObserver(scheduleMarks).observe(document.body, { childList: true, subtree: true });
    });
  }
  if (typeof document !== "undefined" && typeof document.addEventListener === "function") {
    document.addEventListener("input", (event) => { if (event.target.matches?.("textarea[data-autogrow]")) autosizeOne(event.target); });
    document.addEventListener("toggle", (event) => autosize(event.target), true);
    // Einheitliche Bereichsköpfe (Phase 5.5.2.2): Klicks in den Aktionsbereich eines aufklappbaren Kopfes
    // (auch zwischen den Schaltflächen) klappen den Bereich nicht auf oder zu.
    document.addEventListener("click", (event) => {
      const area = event.target.closest?.("summary :is(.section-actions, .step-section-actions)");
      if (area && !event.target.closest("a, button, input, select, textarea, label, summary:not(:has(.section-actions, .step-section-actions))")) event.preventDefault();
    });
    let resizeFrame = 0;
    window.addEventListener("resize", () => { cancelAnimationFrame(resizeFrame); resizeFrame = requestAnimationFrame(() => autosize()); });
  }

  /**
   * Geteilte PDF-Schaltfläche (Phase 5.7.1): Klick = Standardvorlage aus den Einstellungen; das Menü erzeugt
   * die Ausgabe einmalig als „Klassisch“ oder „Kompakt“ (ändert keine Einstellungen; archivierte Originale
   * bleiben unverändert). Ohne `variants` nur die einfache Schaltfläche. `outputs` (Phase 5.7.2) ergänzt
   * weitere Ausgaben desselben Dokuments ({ href, label }), z. B. Rest- oder Gesamtleistungsaufstellung.
   */
  function pdfButton(href, label, { small = false, title = "", variants = true, newTab = true, outputs = [] } = {}) {
    const size = small ? " button-small" : "";
    const target = newTab ? ' target="_blank" rel="noopener"' : "";
    const main = `<a class="button button-light${size}" href="${esc(href)}"${target} data-icon="file-down"${title ? ` title="${esc(title)}"` : ""}>${esc(label)}</a>`;
    if (!variants && !outputs.length) return main;
    const join = String(href).includes("?") ? "&" : "?";
    const item = (value, text) => `<a href="${esc(`${href}${join}layout=${value}`)}"${target}>${text}</a>`;
    const extra = outputs.length ? `<span class="pdf-split-heading">Ausgabe</span>${outputs.map((output) => `<a href="${esc(output.href)}"${target}>${esc(output.label)}</a>`).join("")}` : "";
    const layouts = variants ? `<span class="pdf-split-heading">Einmalig als</span>${item("classic", "Klassisch")}${item("compact", "Kompakt")}` : "";
    return `<span class="pdf-split">${main}<details class="context-menu pdf-split-menu"><summary class="button button-light${size} pdf-split-toggle" aria-label="${esc(label)}: weitere Ausgaben" title="Weitere Ausgaben und Vorlage"></summary><div class="context-menu-panel">${extra}${layouts}</div></details></span>`;
  }

  globalThis.Calight = Object.freeze({ pdfButton, ui, paths, autosize, partnerLink, contactCard, moduleReadOnly, readOnly, esc, api, format, exact, collator, normalize, matches, notify, createDialog, suggest, searchableSelect, suggestPlacement,
    costTargetOptions, costTargetSelect, parseCostTarget, workLocationFields, readWorkLocation, syncContactsDue, copyText, toast });
})();
