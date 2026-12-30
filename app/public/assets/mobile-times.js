/*
 * Mobile persönliche Zeiterfassung (/mobile/times).
 *
 * Reiner Client der bestehenden API /api/time-tracking/*: keine eigene Berechnung, Prüfung oder
 * Sperrlogik. Maßgeblich ist immer der dem Benutzer zugeordnete Mitarbeiter (keine Auswahl).
 * Summen, Hinweise, Pauschalen und Sperren kommen vom Server; die Nettovorschau im Formular dient
 * nur der Orientierung. Keine Offline-Erfassung: ohne Verbindung wird nichts gespeichert.
 */
(function (global) {
  "use strict";

  // ---------------------------------------------------------------------------
  // Reine Hilfen (getestet in tests/js/mobile-times.test.js)
  // ---------------------------------------------------------------------------

  const WEEKDAYS = ["So", "Mo", "Di", "Mi", "Do", "Fr", "Sa"];
  const WEEKDAYS_LONG = ["Sonntag", "Montag", "Dienstag", "Mittwoch", "Donnerstag", "Freitag", "Samstag"];
  const MONTHS = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
  const DAY_STATUS = { open: "Offen", submitted: "Eingereicht", approved: "Festgeschrieben", reopened: "Zur Korrektur geöffnet" };
  const DAY_SYMBOL = { submitted: "⧗", approved: "✓", reopened: "↺" };
  const PERIOD_STATUS = { open: "Offen", submitted: "Eingereicht", approved: "Festgeschrieben", reopened: "Zur Korrektur geöffnet", mixed: "Teilweise eingereicht" };
  const SUBMISSION_STATUS = { submitted: "Eingereicht", approved: "Festgeschrieben", returned: "Zurückgegeben", reopened: "Wieder geöffnet" };

  /** Kalenderdatum (YYYY-MM-DD) in UTC, damit Sommerzeitwechsel keine Tage verschieben. */
  const parse = (date) => new Date(`${date}T00:00:00Z`);
  const iso = (value) => value.toISOString().slice(0, 10);
  const addDays = (date, days) => {
    const value = parse(date);
    value.setUTCDate(value.getUTCDate() + days);
    return iso(value);
  };
  const weekStart = (date) => addDays(date, -((parse(date).getUTCDay() + 6) % 7));
  const monthStart = (date) => `${date.slice(0, 7)}-01`;
  const addMonths = (date, months) => {
    const value = parse(monthStart(date));
    value.setUTCMonth(value.getUTCMonth() + months);
    return iso(value);
  };
  const germanDate = (date) => `${date.slice(8, 10)}.${date.slice(5, 7)}.${date.slice(0, 4)}`;
  const weekday = (date) => WEEKDAYS[parse(date).getUTCDay()];

  /** ISO-Kalenderwoche wie in der Büroansicht. */
  function isoWeek(date) {
    const value = parse(date);
    value.setUTCDate(value.getUTCDate() + 3 - ((value.getUTCDay() + 6) % 7));
    const firstThursday = new Date(Date.UTC(value.getUTCFullYear(), 0, 4));
    return 1 + Math.round(((value - firstThursday) / 86400000 - 3 + ((firstThursday.getUTCDay() + 6) % 7)) / 7);
  }

  /** Minuten als „7:30 h“. */
  function formatMinutes(minutes) {
    const value = Math.round(Number(minutes) || 0);
    const sign = value < 0 ? "-" : "";
    const absolute = Math.abs(value);
    return `${sign}${Math.floor(absolute / 60)}:${String(absolute % 60).padStart(2, "0")} h`;
  }

  /** „7:30“, „7,5“, „7.5“ oder „7“ (Stunden) → Minuten; ungültig → null. */
  function parseDuration(text) {
    const value = String(text ?? "").trim();
    if (value === "") return null;
    const clock = /^(\d{1,2}):([0-5]\d)$/.exec(value);
    if (clock) return Number(clock[1]) * 60 + Number(clock[2]);
    const decimal = /^(\d{1,2})(?:[.,](\d{1,2}))?$/.exec(value);
    if (!decimal) return null;
    return Math.round(Number(`${decimal[1]}.${decimal[2] || "0"}`) * 60);
  }

  /** Minuten als Eingabetext „7:30“ (leer bei null). */
  const durationText = (minutes) => (minutes === null || minutes === undefined ? "" : `${Math.floor(minutes / 60)}:${String(minutes % 60).padStart(2, "0")}`);

  /**
   * Tatsächlich verstrichene Minuten zwischen zwei Ortszeiten in Europe/Berlin (Sommer-/Winterzeit, OPS-014) –
   * wie die Serverberechnung: mehrdeutige Uhrzeit = erstes Auftreten, nicht existierende Uhrzeit = null.
   * Ohne Datum oder ohne Intl: Wanduhrdauer. Nur Vorschau; maßgeblich ist der Server.
   */
  const berlinInstant = (date, time) => {
    const wall = Date.parse(`${date}T${time}:00Z`);
    if (Number.isNaN(wall)) return undefined;
    const format = new Intl.DateTimeFormat("en-GB", { timeZone: "Europe/Berlin", hourCycle: "h23", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit" });
    const offset = (ms) => {
      const part = Object.fromEntries(format.formatToParts(new Date(ms)).map((item) => [item.type, item.value]));
      return Date.UTC(Number(part.year), Number(part.month) - 1, Number(part.day), Number(part.hour), Number(part.minute)) - ms;
    };
    const candidates = [...new Set([offset(wall - 43200000), offset(wall + 43200000)])].map((value) => wall - value).filter((ms) => ms + offset(ms) === wall);
    return candidates.length ? Math.min(...candidates) : null;
  };
  const elapsedMinutes = (date, start, end, nextDay) => {
    let wallSpan = (Number(end.slice(0, 2)) * 60 + Number(end.slice(3, 5))) - (Number(start.slice(0, 2)) * 60 + Number(start.slice(3, 5)));
    if (nextDay) wallSpan += 1440;
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date || "") || typeof Intl === "undefined") return wallSpan;
    const endDate = nextDay ? new Date(Date.parse(`${date}T00:00:00Z`) + 86400000).toISOString().slice(0, 10) : date;
    const from = berlinInstant(date, start);
    const to = berlinInstant(endDate, end);
    if (from === null || to === null) return null;
    return from === undefined || to === undefined ? wallSpan : Math.round((to - from) / 60000);
  };

  /** Nettovorschau aus Beginn, Ende und Pause (Ende ≤ Beginn: Folgetag), mit Datum in Europe/Berlin – nur Anzeige. */
  function previewNet(start, end, breakMinutes, date = null) {
    const pattern = /^([01]\d|2[0-3]):([0-5]\d)$/;
    if (!pattern.test(start || "") || !pattern.test(end || "")) return null;
    const minutes = (value) => Number(value.slice(0, 2)) * 60 + Number(value.slice(3, 5));
    if (minutes(end) === minutes(start)) return null;
    const span = elapsedMinutes(date, start, end, minutes(end) < minutes(start));
    if (span === null) return null;
    const pause = Number(breakMinutes) || 0;
    return span - pause > 0 ? span - pause : null;
  }

  /** Dezimaleingabe mit Komma → API-Format mit Punkt. */
  const decimalInput = (value) => String(value ?? "").trim().replace(/\s/g, "").replace(",", ".");

  /** Sperrfehler und Warnungen eines Zeitraums je Datum. */
  function hintsByDate(period) {
    const result = {};
    const add = (issue, level) => {
      if (!issue.date) return;
      (result[issue.date] ||= { errors: [], warnings: [] })[level].push(issue.message);
    };
    (period?.errors || []).forEach((issue) => add(issue, "errors"));
    (period?.warnings || []).forEach((issue) => add(issue, "warnings"));
    return result;
  }

  /** Monatsraster ab Montag; Lücken als null. */
  function monthCells(date) {
    const first = monthStart(date);
    const lead = (parse(first).getUTCDay() + 6) % 7;
    const cells = Array.from({ length: lead }, () => null);
    for (let day = first; day.slice(0, 7) === first.slice(0, 7); day = addDays(day, 1)) cells.push(day);
    while (cells.length % 7 !== 0) cells.push(null);
    return cells;
  }

  /** Formularwerte eines Zeitblocks → API-Nutzlast (dieselben Felder wie die Büroansicht). */
  function entryPayload(values, { untimed = false, fixedDuration = false } = {}) {
    const payload = {
      start: untimed ? "" : values.start || "",
      end: untimed ? "" : values.end || "",
      breakMinutes: untimed ? "" : String(values.breakMinutes ?? "").trim(),
      travelMinutes: String(values.travelMinutes ?? "").trim(),
      assignmentKind: values.assignmentKind || "",
      workLocation: String(values.workLocation ?? "").trim(),
      notes: String(values.notes ?? "").trim(),
    };
    if (!fixedDuration) {
      payload.date = values.date;
      payload.orderId = values.orderId || "";
      payload.costCenterId = values.costCenterId || "";
      if (untimed) {
        const minutes = parseDuration(values.duration);
        payload.durationMinutes = minutes === null ? "" : String(minutes);
      }
    }
    if (values.version !== undefined && values.version !== "") payload.version = Number(values.version);
    return payload;
  }

  /** Netzwerkfehler (fetch) verständlich melden; Serverfehler unverändert durchreichen. */
  function friendlyError(error) {
    if (error instanceof TypeError || /Failed to fetch|NetworkError|Load failed/i.test(String(error?.message))) {
      return "Keine Verbindung zum Server. Die Änderung wurde nicht gespeichert – bitte die Verbindung prüfen und erneut versuchen.";
    }
    return error?.message || "Die Anfrage ist fehlgeschlagen.";
  }

  global.CalightMobileTimes = Object.freeze({
    weekBookings, previousEntries,
    addDays, weekStart, monthStart, addMonths, isoWeek, formatMinutes, parseDuration, durationText, previewNet,
    decimalInput, hintsByDate, monthCells, entryPayload, friendlyError, germanDate,
  });

  // ---------------------------------------------------------------------------
  // Oberfläche
  // ---------------------------------------------------------------------------

  const root = typeof document !== "undefined" ? document.getElementById("mobile-times") : null;
  if (!root || !global.Calight) return;

  const { api, esc, format } = global.Calight;
  const readOnlyModule = global.Calight.moduleReadOnly;
  const content = root.querySelector("[data-content]");
  const message = root.querySelector("[data-message]");
  const sheet = document.querySelector("[data-sheet]");
  const sheetForm = sheet.querySelector("[data-sheet-form]");
  const sheetBody = sheet.querySelector("[data-sheet-body]");
  const sheetError = sheet.querySelector("[data-sheet-error]");
  const sheetActions = sheet.querySelector("[data-sheet-actions]");
  const today = root.dataset.today;

  const state = {
    view: root.dataset.view || "day",
    date: root.dataset.date || today,
    reference: null,
    day: null,
    period: null,
    sheet: null,
    dirty: false,
    ignorePop: false,
    busy: false,
  };

  const money = (value) => (value === null || value === undefined ? "–" : format.money(value));
  const km = (value) => `${format.number(value, 1)} km`;
  const canEdit = () => !readOnlyModule && Boolean(state.day?.canEdit);
  const periodType = () => (state.view === "month" ? "month" : "week");

  // Erfolg und Fehler als Toast, Warnungen (z. B. gesperrter Tag) bleiben im Kontext.
  function showMessage(text, type = "success") {
    if (!text) {
      message.hidden = true;
      return;
    }
    Calight.notify(message, text, type);
  }

  function writeUrl(push = false) {
    const query = new URLSearchParams();
    if (state.view !== "day") query.set("view", state.view);
    if (state.date !== today) query.set("date", state.date);
    const url = `${location.pathname}${query.toString() ? `?${query}` : ""}`;
    if (push) history.pushState({ view: state.view, date: state.date }, "", url);
    else history.replaceState({ view: state.view, date: state.date }, "", url);
  }

  function periodLabel() {
    if (state.view === "day") return `<strong>${WEEKDAYS_LONG[parse(state.date).getUTCDay()]}</strong><span>${germanDate(state.date)}</span>`;
    if (state.view === "week") {
      const from = weekStart(state.date);
      return `<strong>KW ${isoWeek(state.date)}</strong><span>${germanDate(from)} – ${germanDate(addDays(from, 6))}</span>`;
    }
    return `<strong>${MONTHS[Number(state.date.slice(5, 7)) - 1]} ${state.date.slice(0, 4)}</strong>`;
  }

  function step(direction) {
    if (state.view === "day") state.date = addDays(state.date, direction);
    else if (state.view === "week") state.date = addDays(state.date, 7 * direction);
    else state.date = addMonths(state.date, direction);
    load(true);
  }

  // --- Laden -----------------------------------------------------------------

  async function load(push = false) {
    writeUrl(push);
    root.querySelectorAll("[data-view-switch]").forEach((button) => button.setAttribute("aria-pressed", String(button.dataset.viewSwitch === state.view)));
    root.querySelector("[data-period-label]").innerHTML = periodLabel();
    // „Heute“ dauerhaft dezent; im aktuellen Zeitraum nur als Markierung (deaktiviert).
    const atToday = state.view === "day" ? state.date === today
      : state.view === "week" ? weekStart(state.date) === weekStart(today) : monthStart(state.date) === monthStart(today);
    const goToday = root.querySelector("[data-go-today]");
    goToday.hidden = false;
    goToday.disabled = atToday;
    content.setAttribute("aria-busy", "true");
    try {
      if (state.view === "day") {
        const [day, period] = await Promise.all([
          api(`/api/time-tracking/day?date=${state.date}`),
          api(`/api/time-tracking/period?type=week&date=${state.date}`).catch(() => null),
        ]);
        state.day = day;
        state.period = period;
        renderDay();
        const pending = state.openEntry;
        state.openEntry = null;
        const opened = pending ? (day.entries || []).find((entry) => entry.id === pending) : null;
        if (opened && canEdit() && opened.canEditTimes) entryForm(opened);
      } else {
        // Ein gemeinsamer Abruf der Einzelbuchungen des Zeitraums (keine Abrufe je Tag).
        const from = state.view === "week" ? weekStart(state.date) : monthStart(state.date);
        const to = state.view === "week" ? addDays(from, 6) : addDays(addMonths(from, 1), -1);
        const [period, range] = await Promise.all([
          api(`/api/time-tracking/period?type=${periodType()}&date=${state.date}`),
          api(`/api/time-tracking/range?from=${from}&to=${to}`).catch(() => null),
        ]);
        state.period = period;
        state.range = range;
        renderPeriod();
      }
    } catch (error) {
      content.innerHTML = `<p class="mobile-card notice notice-error">${esc(friendlyError(error))}</p>`;
    } finally {
      content.removeAttribute("aria-busy");
    }
  }

  // --- Tagesansicht ------------------------------------------------------------

  function hintList(errors, warnings) {
    if (!errors.length && !warnings.length) return "";
    return `<ul class="mobile-hint-list mobile-card">${errors.map((text) => `<li class="mobile-hint mobile-hint-error"><span aria-hidden="true">✕</span><span><span class="visually-hidden">Sperrfehler: </span>${esc(text)}</span></li>`).join("")}${warnings
      .map((text) => `<li class="mobile-hint mobile-hint-warning"><span aria-hidden="true">⚠</span><span><span class="visually-hidden">Hinweis: </span>${esc(text)}</span></li>`).join("")}</ul>`;
  }

  function entryItem(entry) {
    const range = global.CalightTimeCalendar ? global.CalightTimeCalendar.entryTimeRange(entry) : `${entry.start}–${entry.end}${entry.endsNextDay ? " (+1)" : ""}`;
    const time = entry.hasTimes ? esc(range) : (entry.timesMissing ? '<span class="mobile-warning-text">Uhrzeiten fehlen</span>' : "Ohne Uhrzeit");
    // Tagesübergreifend: Anteil dieses Kalendertags zusätzlich zur Gesamtzeit (Aufteilung vom Server).
    const shares = entry.endsNextDay && (entry.dayShares || []).length > 1 ? entry.dayShares : null;
    const target = entry.orderId ? `${esc(entry.orderNumber)} · ${esc(entry.orderTitle)}`
      : entry.costCenterId ? `${esc(entry.costCenterNumber)} · ${esc(entry.costCenterName)} <small class="muted">(Kostenstelle)</small>` : '<span class="muted">Ohne Zuordnung</span>';
    const extra = [
      entry.breakMinutes ? `Pause ${entry.breakMinutes} min` : "",
      entry.travelMinutes ? `davon Reisezeit ${formatMinutes(entry.travelMinutes)}` : "",
      entry.assignmentLabel || "",
    ].filter(Boolean).join(" · ");
    const editable = canEdit() && entry.canEditTimes;
    const tag = editable ? "button" : "div";
    return `<li><${tag} class="mobile-list-item mobile-entry mobile-booking tc-src-${esc(entry.sourceKind)}"${editable ? ` type="button" data-edit-entry="${esc(entry.id)}"` : ""}>
      <span class="mobile-list-main">
        <small class="mobile-list-kicker">${time} · ${esc(entry.sourceLabel)}</small>
        <strong>${target}</strong>
        ${extra ? `<small class="muted">${esc(extra)}</small>` : ""}
        ${entry.notes ? `<small>${esc(entry.notes)}</small>` : ""}
        ${entry.durationFixed && editable ? '<small class="muted">Dauer aus dem Bericht · Uhrzeiten ergänzen</small>' : ""}
        ${shares ? `<small class="muted">An diesem Tag ${formatMinutes(shares[0].netMinutes)} · Fortsetzung am Folgetag ${formatMinutes(shares[1].netMinutes)}</small>` : ""}
      </span>
      <span class="mobile-entry-hours">${formatMinutes(entry.netMinutes)}</span>
    </${tag}></li>`;
  }

  function renderDay() {
    const day = state.day;
    const hints = hintsByDate(state.period)[day.date] || { errors: [], warnings: [] };
    const editable = canEdit();
    const locked = day.lockStatus === "submitted" || day.lockStatus === "approved";
    const travel = day.travel;
    content.innerHTML = `
      <section class="mobile-card">
        <div class="mobile-card-heading"><h2>Arbeitszeit</h2><span class="status-badge mobile-lock-${esc(day.lockStatus)}">${esc(day.lockLabel)}</span></div>
        <p class="mobile-today"><strong class="mobile-today-value">${formatMinutes(day.totals.netMinutes)}</strong>
          <span class="muted">${day.entries.length === 1 ? "1 Buchung" : `${day.entries.length} Buchungen`}${day.totals.travelMinutes ? ` · davon Reisezeit ${formatMinutes(day.totals.travelMinutes)}` : ""}</span></p>
        ${global.CalightTimeCalendar && day.entries.some((entry) => entry.hasTimes) ? global.CalightTimeCalendar.strip(day.entries, (day.carriedOver || []).map((item) => ({ id: item.id || "", date: item.date, hasTimes: true, endsNextDay: true, start: item.start, end: item.end, netMinutes: item.totalNetMinutes ?? item.netMinutes, dayShares: item.dayShares, sourceKind: item.sourceKind }))) : ""}
        ${locked ? '<p class="mobile-card-text muted">Dieser Tag ist eingereicht oder festgeschrieben und kann nur gelesen werden. Korrekturen öffnet das Büro.</p>' : ""}
      </section>
      ${hintList(hints.errors, hints.warnings)}
      ${editable ? `<div class="mobile-action-row">
        <button class="button" type="button" data-new-entry data-icon="plus">Arbeitszeit</button>
        <button class="button button-light" type="button" data-new-absence data-icon="plus">Abwesenheit</button>
      </div>` : ""}
      <section class="mobile-card">
        <h2>Buchungen</h2>
        ${(day.carriedOver || []).length ? weekBookings([], day.carriedOver.map((item) => ({ ...item, netMinutes: item.totalNetMinutes ?? item.netMinutes })), day.date) : ""}
        ${day.entries.length ? `<ul class="mobile-list">${day.entries.map(entryItem).join("")}</ul>` : (day.carriedOver || []).length ? "" : '<p class="mobile-card-text muted">Keine Arbeitszeiten an diesem Tag.</p>'}
      </section>
      ${day.absences.length ? `<section class="mobile-card"><h2>Abwesenheit</h2><ul class="mobile-list">${day.absences.map((absence) => {
        const tag = editable ? "button" : "div";
        return `<li><${tag} class="mobile-list-item mobile-entry"${editable ? ` type="button" data-edit-absence="${esc(absence.id)}"` : ""}>
          <span class="mobile-list-main"><strong>${esc(absence.label)}</strong>${absence.notes ? `<small class="muted">${esc(absence.notes)}</small>` : ""}</span>
          <span class="mobile-entry-hours">${absence.fullDay ? "ganztägig" : formatMinutes(absence.minutes)}</span></${tag}></li>`;
      }).join("")}</ul><p class="mobile-card-text muted">Abwesenheiten zählen nicht zur Arbeitszeit.</p></section>` : ""}
      <section class="mobile-card">
        <div class="mobile-card-heading"><h2>Reisekosten und Auslagen</h2></div>
        ${travel && travel.category !== "none" ? `<p class="mobile-card-text"><strong>${esc(travel.categoryLabel)}</strong>${travel.abroad ? " · Ausland" : ""}${travel.location ? ` · ${esc(travel.location)}` : ""}</p>
          ${travel.allowance !== null ? `<p class="mobile-card-text muted">Verpflegungspauschale rechnerisch ${money(travel.allowance)}${travel.allowanceNote ? ` · ${esc(travel.allowanceNote)}` : ""}</p>` : ""}` : '<p class="mobile-card-text muted">Keine Auswärtstätigkeit erfasst.</p>'}
        ${day.trips.length ? `<h3>Privat-Pkw-Fahrten</h3><ul class="mobile-list">${day.trips.map((trip) => {
          const tag = editable ? "button" : "div";
          return `<li><${tag} class="mobile-list-item mobile-entry"${editable ? ` type="button" data-edit-trip="${esc(trip.id)}"` : ""}>
            <span class="mobile-list-main"><strong>${esc(trip.purpose)}</strong><small class="muted">${esc([trip.route, trip.orderNumber || trip.costCenterNumber].filter(Boolean).join(" · "))}</small></span>
            <span class="mobile-entry-hours">${km(trip.kilometers)}</span></${tag}></li>`;
        }).join("")}</ul>${travel?.kmAmount ? `<p class="mobile-card-text muted">${km(travel.privateKm)} · rechnerisch ${money(travel.kmAmount)}</p>` : ""}` : ""}
        ${day.expenses.length ? `<h3>Auslagen</h3><ul class="mobile-list">${day.expenses.map((expense) => `<li class="mobile-list-item">
            <span class="mobile-list-main"><strong>${esc(expense.purpose)}</strong><small class="muted">${esc([expense.orderNumber || expense.costCenterNumber, expense.receiptName].filter(Boolean).join(" · "))}</small>
              ${expense.hasReceipt ? `<a href="/api/time-tracking/expenses/${encodeURIComponent(expense.id)}/receipt" target="_blank" rel="noopener">Beleg öffnen</a>` : ""}</span>
            <span class="mobile-entry-hours">${money(expense.amount)}</span>
            ${editable ? `<button class="icon-button icon-button-danger mobile-icon-button" type="button" data-delete-expense="${esc(expense.id)}" data-icon="trash" aria-label="Auslage entfernen" title="Auslage entfernen"></button>` : ""}
          </li>`).join("")}</ul>` : ""}
        ${(day.travelWarnings || []).length ? hintList([], day.travelWarnings.map((item) => item.message || item)) : ""}
        ${editable ? `<div class="mobile-action-row">
          <button class="button button-light" type="button" data-edit-travel>Auswärtstätigkeit</button>
          <button class="button button-light" type="button" data-new-trip data-icon="plus">Fahrt</button>
          <button class="button button-light" type="button" data-new-expense data-icon="plus">Auslage</button>
        </div>` : ""}
      </section>
      ${state.period ? `<button class="button button-light mobile-wide-button" type="button" data-open-week>Woche ansehen und einreichen</button>` : ""}`;
    global.CalightTimeCalendar?.applyStrip(content);
  }

  // --- Woche und Monat -----------------------------------------------------------

  function dayMarkers(date, hints) {
    const hint = hints[date];
    if (hint?.errors.length) return '<span class="tc-marker is-error" role="img" aria-label="Sperrfehler">!</span>';
    return hint?.warnings.length && date <= today ? '<span class="tc-marker is-warning" role="img" aria-label="Hinweis"></span>' : "";
  }

  /** Einzelbuchungen eines Tages kompakt (Wochenansicht), chronologisch, ohne Uhrzeit mit Dauer. */
  function bookings(date) {
    const day = (state.range?.days || []).find((item) => item.date === date);
    return day ? weekBookings(day.entries || [], previousEntries(state.range, date), date) : "";
  }

  /**
   * Buchungsblöcke eines Kalendertags (Woche und Tag, rein darstellend). Jeder Block: Start–Ende und Nettoanteil
   * dieses Tages, darunter Kunde/Auftrag/Kostenstelle und Tätigkeit. Tagesübergreifende Buchungen erscheinen an
   * beiden Tagen („22:00–24:00 →“, „↳ 00:00–06:00“) mit den Tagesanteilen des Servers (dayShares, wie im Büro);
   * beide Blöcke öffnen dieselbe ganze Buchung (data-open-entry, Beginntag in data-entry-date).
   */
  /**
   * Buchungen des Vortags eines Tages im geladenen Zeitraum; am ersten Tag (Wochen-, Monats- oder Jahreswechsel)
   * die vom Server mitgelieferten Vortagsbuchungen (carriedIn).
   */
  function previousEntries(range, date) {
    const days = range?.days || [];
    const index = days.findIndex((item) => item.date === date);
    if (index < 0) return [];
    return index === 0 ? (range.carriedIn || []) : (days[index - 1].entries || []);
  }

  function weekBookings(entries, previous = [], date = "") {
    const calendar = global.CalightTimeCalendar;
    if (!calendar) return "";
    // Eigenes Escaping: reine Hilfsfunktion, auch ohne Calight-Laufzeit (Tests).
    const esc = global.Calight?.esc || ((value) => String(value ?? "").replace(/[&<>"']/g, (char) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char]));
    const items = [
      ...previous.filter((entry) => entry.hasTimes && entry.endsNextDay && entry.end !== "00:00").map((entry) => ({ entry, sort: "00:00", continued: true })),
      ...entries.map((entry) => ({ entry, sort: entry.hasTimes ? entry.start : "99", continued: false })),
    ].sort((a, b) => a.sort.localeCompare(b.sort));
    if (!items.length) return "";
    const block = (item) => {
      const { entry, continued } = item;
      const continuing = !continued && entry.hasTimes && entry.endsNextDay;
      const range = !entry.hasTimes ? "Ohne Uhrzeit"
        : continued ? `↳ 00:00–${entry.end}` : continuing ? `${entry.start}–24:00 →` : `${entry.start}–${entry.end}`;
      const minutes = entry.hasTimes ? calendar.segmentMinutes(entry, item) : entry.netMinutes;
      const target = [entry.customerName, calendar.entryContext(entry)].filter(Boolean).join(" · ") || calendar.entryTitle(entry);
      const activity = calendar.entryActivity(entry);
      const note = continued ? `Fortsetzung vom Vortag · gesamt ${formatMinutes(entry.netMinutes)}` : continuing ? `weiter am Folgetag · gesamt ${formatMinutes(entry.netMinutes)}` : "";
      return `<li><button type="button" class="mobile-week-booking tc-src-${esc(entry.sourceKind)}${continued ? " is-continued" : ""}${continuing ? " is-continuing" : ""}${entry.hasTimes ? "" : " is-untimed"}"
          data-open-entry="${esc(entry.id || "")}" data-entry-date="${esc(continued ? entry.date || date : date || entry.date || "")}" title="${esc(calendar.entryDescription(entry, item))}">
        <span class="mobile-week-booking-line"><b>${esc(range)}</b><span class="mobile-week-booking-hours">${formatMinutes(minutes)}</span></span>
        <span class="mobile-week-booking-target">${esc(target)}</span>
        ${activity || note ? `<small class="mobile-week-booking-sub">${esc([activity, note].filter(Boolean).join(" · "))}</small>` : ""}
      </button></li>`;
    };
    return `<ul class="mobile-week-bookings">${items.map(block).join("")}</ul>`;
  }


  /** Tag des Zeitraums mit den Fortsetzungen vom Vortag (Monatsindikatoren zeigen auch den zweiten Kalendertag). */
  function withCarried(date) {
    const day = (state.range?.days || []).find((item) => item.date === date);
    if (!day) return {};
    return { ...day, entries: [...previousEntries(state.range, date).filter((entry) => entry.hasTimes && entry.endsNextDay && entry.end !== "00:00"), ...(day.entries || [])] };
  }

  function renderPeriod() {
    const period = state.period;
    const hints = hintsByDate(period);
    const days = Object.fromEntries(period.days.map((day) => [day.date, day]));
    const body = state.view === "week"
      ? `<ul class="mobile-card mobile-week">${period.days.map((day) => {
          const bookingList = bookings(day.date);
          // Standardstatus „Offen“ wird nicht wiederholt; abweichende Status, Hinweise, Abwesenheiten und Feiertage bleiben sichtbar.
          const flags = [
            day.status !== "open" ? `<span class="mobile-week-status">${DAY_SYMBOL[day.status] ? `<span aria-hidden="true">${DAY_SYMBOL[day.status]}</span> ` : ""}${esc(DAY_STATUS[day.status] || day.status)}</span>` : "",
            dayMarkers(day.date, hints),
            ...day.absences.map((absence) => `<span class="mobile-week-absence">${esc(absence.label)}</span>`),
            day.holiday ? `<span class="mobile-week-holiday">${esc(day.holiday)}</span>` : "",
          ].filter(Boolean).join(" ");
          return `<li class="mobile-week-day${day.date === today ? " is-today" : ""}${bookingList ? "" : " is-empty"}">
            <button class="mobile-week-head" type="button" data-open-day="${esc(day.date)}" aria-label="${esc(`${weekday(day.date)} ${germanDate(day.date)}: ${day.netMinutes ? formatMinutes(day.netMinutes) : "keine Arbeitszeit"}${day.date === today ? ", heute" : ""} – Tag öffnen`)}">
              <span class="mobile-week-date"><strong>${weekday(day.date)}</strong> ${germanDate(day.date).slice(0, 6)}</span>
              ${flags ? `<span class="mobile-week-flags">${flags}</span>` : ""}
              <span class="mobile-week-sum">${day.netMinutes ? formatMinutes(day.netMinutes) : "–"}</span>
            </button>
            ${bookingList}
          </li>`;
        }).join("")}</ul>`
      : `<div class="mobile-card mobile-month" role="grid" aria-label="Monatskalender">
          ${["Mo", "Di", "Mi", "Do", "Fr", "Sa", "So"].map((name) => `<span class="mobile-month-head" role="columnheader">${name}</span>`).join("")}
          ${monthCells(state.date).map((date) => {
            if (!date) return '<span class="mobile-month-cell is-empty" aria-hidden="true"></span>';
            const day = days[date] || { netMinutes: 0, status: "open", absences: [] };
            const absence = day.absences.length ? `<small class="mobile-month-absence">${esc(`${day.absences[0].label.slice(0, 3)}.`)}</small>` : "";
            return `<button class="mobile-month-cell${date === today ? " is-today" : ""}${day.absences.length ? " has-absence" : ""}" type="button" data-open-day="${esc(date)}"
                aria-label="${germanDate(date)}: ${formatMinutes(day.netMinutes)}, ${esc(DAY_STATUS[day.status] || day.status)}">
              <span class="mobile-month-number">${Number(date.slice(8, 10))}${DAY_SYMBOL[day.status] ? `<span aria-hidden="true">${DAY_SYMBOL[day.status]}</span>` : ""}</span>
              <span class="mobile-month-hours">${day.netMinutes ? formatMinutes(day.netMinutes).replace(" h", "") : ""}</span>${absence}${dayMarkers(date, hints) ? `<span class="mobile-month-marker">${dayMarkers(date, hints)}</span>` : ""}
              ${global.CalightTimeCalendar ? global.CalightTimeCalendar.indicators(withCarried(date), 3) : ""}
            </button>`;
          }).join("")}
        </div>`;
    content.innerHTML = body + submissionCard(period);
  }

  function submissionCard(period) {
    const type = periodType();
    const allowed = (period.allowedTypes || []).includes(type);
    const totals = period.totals || {};
    const infoCodes = ["unfinished", "rhythm", "nothing_open"];
    const infos = (period.errors || []).filter((issue) => infoCodes.includes(issue.code));
    const general = (period.errors || []).filter((issue) => !issue.date && !infoCodes.includes(issue.code));
    const dated = (period.errors || []).filter((issue) => issue.date);
    const returned = (period.submissions || []).filter((submission) => submission.status === "returned" && submission.comment);
    const reasons = (period.events || []).filter((event) => event.reason && ["return", "reopen"].includes(event.action));
    return `<section class="mobile-card mobile-submission">
      <div class="mobile-card-heading"><h2>${esc(period.period.label)}</h2><span class="status-badge mobile-lock-${esc(period.status)}">${esc(PERIOD_STATUS[period.status] || period.status)}</span></div>
      <p class="mobile-today"><strong class="mobile-today-value">${formatMinutes(totals.netMinutes ?? period.days.reduce((sum, day) => sum + day.netMinutes, 0))}</strong>
        <span class="muted">Arbeitszeit im Zeitraum${totals.travelMinutes ? ` · davon Reisezeit ${formatMinutes(totals.travelMinutes)}` : ""}</span></p>
      ${infos.map((issue) => `<p class="mobile-card-text time-info-note">${esc(issue.code === "unfinished" ? issue.message.replace(/^Der Zeitraum ist noch nicht abgeschlossen und kann ab dem (.+) eingereicht werden\.$/, "Einreichung ab $1 möglich.") : issue.message)}</p>`).join("")}
      ${dated.length || general.length ? `<h3>Sperrfehler</h3>${hintList([...general, ...dated].map((issue) => issue.message), [])}` : ""}
      ${(period.warnings || []).length ? `<details class="mobile-disclosure"><summary>${period.warnings.length} Hinweise</summary>${hintList([], period.warnings.map((issue) => issue.message))}</details>` : ""}
      ${returned.length || reasons.length ? `<h3>Rückgaben und Korrekturen</h3><ul class="mobile-list">${[
        ...returned.map((submission) => `<li class="mobile-list-item"><span class="mobile-list-main"><strong>Zurückgegeben${submission.decidedByName ? ` von ${esc(submission.decidedByName)}` : ""}</strong><small>${esc(submission.comment)}</small></span></li>`),
        ...reasons.filter((event) => event.action === "reopen").map((event) => `<li class="mobile-list-item"><span class="mobile-list-main"><strong>Zur Korrektur geöffnet (${germanDate(event.from)}${event.to !== event.from ? ` – ${germanDate(event.to)}` : ""})</strong><small>${esc(event.reason)}</small></span></li>`),
      ].join("")}</ul>` : ""}
      ${(period.submissions || []).length ? `<details class="mobile-disclosure"><summary>Einreichungen (${period.submissions.length})</summary><ul class="mobile-list">${period.submissions.map((submission) => `<li class="mobile-list-item">
          <span class="mobile-list-main"><strong>${esc(submission.label)}</strong><small class="muted">${format.dateTime(submission.submittedAt)}${submission.decidedAt ? ` · entschieden ${format.dateTime(submission.decidedAt)}` : ""}</small></span>
          <span class="status-badge">${esc(SUBMISSION_STATUS[submission.status] || submission.status)}</span></li>`).join("")}</ul></details>` : ""}
      ${(period.statements || []).length ? `<h3>Stundennachweise</h3><ul class="mobile-list">${period.statements.map((statement) => `<li><a class="mobile-list-item" href="${esc(statement.url)}" target="_blank" rel="noopener">
          <span class="mobile-list-main"><strong>${esc(statement.label)}${statement.revision > 1 ? ` · Revision ${statement.revision}` : ""}</strong><small class="muted">${format.dateTime(statement.createdAt)}</small></span>
          <span class="status-badge">${statement.current ? "Aktuell" : "Ersetzt"}</span></a></li>`).join("")}</ul>` : ""}
      ${readOnlyModule ? "" : allowed
        ? (period.canSubmit ? `<button class="button mobile-wide-button" type="button" data-submit-period>${type === "week" ? "Woche" : "Monat"} einreichen</button>`
          : (period.status === "approved" || period.status === "submitted" || infos.length ? "" : '<p class="mobile-card-text muted">Einreichen ist möglich, sobald keine Sperrfehler mehr bestehen.</p>'))
        : `<p class="mobile-card-text muted">Eingereicht wird laut Betriebseinstellung ${type === "week" ? "monatlich" : "wöchentlich"}.</p>`}
    </section>`;
  }

  // --- Formulare (Vollbild-Blatt) -------------------------------------------------

  function field(label, control, hint = "") {
    return `<label class="mobile-field"><span>${label}</span>${control}${hint ? `<small class="muted">${hint}</small>` : ""}</label>`;
  }
  const checkbox = (name, label, checked) => `<label class="mobile-check"><input type="checkbox" name="${name}"${checked ? " checked" : ""}><span>${label}</span></label>`;
  const options = (map, selected, empty = "") => `${empty ? `<option value="">${esc(empty)}</option>` : ""}${Object.entries(map).map(([value, label]) => `<option value="${esc(value)}"${value === selected ? " selected" : ""}>${esc(label)}</option>`).join("")}`;

  function costTargetField(orderId = "", costCenterId = "") {
    return field("Auftrag / Kostenstelle", '<select name="costTarget" data-cost-target></select>', "Nummer oder Bezeichnung eingeben");
  }

  function initCostTarget(orderId, costCenterId) {
    const select = sheetForm.querySelector("[data-cost-target]");
    if (select) global.Calight.costTargetSelect(select, state.reference.costTargets, { orderId: orderId || "", costCenterId: costCenterId || "" });
  }

  function openSheet({ title, body, submitLabel = "Speichern", remove = null, submit, init = null }) {
    state.sheet = { submit, remove };
    sheet.querySelector("[data-sheet-title]").textContent = title;
    // Jedes Formular erhält einen neuen Container; Listener hängen nur an diesem.
    sheetBody.innerHTML = `<div class="mobile-sheet-content">${body}</div>`;
    sheetError.hidden = true;
    sheetActions.innerHTML = `${remove ? '<button class="button button-danger-light" type="button" data-sheet-remove data-icon="trash">Löschen</button>' : ""}
      <button class="button button-light" type="button" data-sheet-cancel>Abbrechen</button>
      <button class="button" type="submit" data-sheet-submit>${esc(submitLabel)}</button>`;
    init?.();
    state.dirty = false;
    sheet.hidden = false;
    document.body.classList.add("mobile-sheet-open");
    history.pushState({ sheet: true, view: state.view, date: state.date }, "", location.href);
    sheetBody.querySelector("input:not([type=hidden]):not([type=checkbox]), select, textarea")?.focus({ preventScroll: true });
  }

  function closeSheet({ fromHistory = false } = {}) {
    if (sheet.hidden) return;
    sheet.hidden = true;
    document.body.classList.remove("mobile-sheet-open");
    state.sheet = null;
    state.dirty = false;
    if (!fromHistory && history.state?.sheet) {
      state.ignorePop = true;
      history.back();
    }
  }

  async function confirmDiscard() {
    if (!state.dirty) return true;
    return global.CalightModal
      ? global.CalightModal.confirm({ title: "Änderungen verwerfen?", content: "Die Eingaben wurden noch nicht gespeichert.", confirmLabel: "Verwerfen", cancelLabel: "Weiter bearbeiten", danger: true })
      : false;
  }

  async function runSheet(operation, successText) {
    if (state.busy) return;
    state.busy = true;
    sheetError.hidden = true;
    sheetActions.querySelectorAll("button").forEach((button) => { button.disabled = true; });
    try {
      const result = await operation();
      closeSheet();
      // Nach dem Speichern zur Tagesansicht des betroffenen Tages zurück; nach einer Einreichung
      // bleibt die Wochen- bzw. Monatsansicht.
      if (result?.date) {
        state.date = result.date;
        state.view = "day";
      }
      showMessage(successText);
      await load();
    } catch (error) {
      sheetError.textContent = friendlyError(error);
      sheetError.hidden = false;
      sheetError.scrollIntoView({ block: "nearest" });
    } finally {
      state.busy = false;
      sheetActions.querySelectorAll("button").forEach((button) => { button.disabled = false; });
    }
  }

  const values = () => Object.fromEntries(new FormData(sheetForm).entries());

  function entryForm(entry = null, preset = {}) {
    const fixed = Boolean(entry?.durationFixed);
    // Manuelle Zeiterfassung immer mit Uhrzeiten; nur Berichtsstunden (fixed) dürfen ohne bleiben.
    const untimed = fixed && !entry.hasTimes;
    const body = `
      ${fixed ? `<p class="mobile-card-text"><strong>${esc(entry.sourceLabel)}</strong> · Dauer ${formatMinutes(entry.netMinutes)} (aus dem Bericht, hier nicht änderbar)${entry.orderNumber ? ` · ${esc(entry.orderNumber)}` : ""}</p>` : ""}
      ${fixed ? "" : field("Datum", `<input type="date" name="date" value="${esc(entry?.date || state.date)}" required>`)}
      ${fixed ? `<div class="mobile-segmented mobile-segmented-small" role="radiogroup" aria-label="Erfassungsart">
          <label><input type="radio" name="mode" value="times"${untimed ? "" : " checked"}><span>Mit Uhrzeit</span></label>
          <label><input type="radio" name="mode" value="duration"${untimed ? " checked" : ""}><span>Ohne Uhrzeit</span></label>
        </div>` : ""}
      <div class="mobile-field-row" data-times-fields>
        ${field("Beginn", `<input type="time" name="start" value="${esc(entry?.start || "")}" step="60">`)}
        ${field("Ende", `<input type="time" name="end" value="${esc(entry?.end || "")}" step="60">`)}
      </div>
      <div class="mobile-field-row">
        <div data-times-fields>${field("Pause (Min.)", `<input type="number" name="breakMinutes" inputmode="numeric" min="0" step="1" value="${esc(entry?.breakMinutes || "")}" placeholder="0">`)}</div>
        ${field("Davon Reisezeit (Min.)", `<input type="number" name="travelMinutes" inputmode="numeric" min="0" step="1" value="${esc(entry?.travelMinutes || "")}" placeholder="0">`)}
      </div>
      <p class="mobile-preview" data-net-preview aria-live="polite"></p>
      ${fixed ? "" : costTargetField()}
      ${Calight.workLocationFields({ workLocation: entry?.workLocation || "", assignmentKind: entry?.assignmentKind || "" }, { labelClass: "", fieldClass: "mobile-field" })}
      ${field("Bemerkung", `<textarea name="notes" rows="2" maxlength="500">${esc(entry?.notes || "")}</textarea>`)}
      <input type="hidden" name="version" value="${esc(entry?.version ?? "")}">`;
    openSheet({
      title: entry ? (fixed ? "Uhrzeiten ergänzen" : "Arbeitszeit bearbeiten") : "Arbeitszeit erfassen",
      body,
      remove: entry?.canDelete ? () => api(`/api/time-tracking/entries/${encodeURIComponent(entry.id)}`, { method: "DELETE", body: { version: entry.version } }) : null,
      init: () => {
        if (!fixed) initCostTarget(entry?.orderId || preset.orderId || "", entry?.costCenterId || "");
        const sync = () => {
          const mode = sheetForm.elements.mode?.value || "times";
          sheetForm.querySelectorAll("[data-times-fields]").forEach((element) => { element.hidden = mode !== "times"; });
          sheetForm.querySelectorAll("[data-duration-fields]").forEach((element) => { element.hidden = mode === "times"; });
          const net = previewNet(sheetForm.elements.start.value, sheetForm.elements.end.value, sheetForm.elements.breakMinutes.value, sheetForm.elements.date?.value || entry?.date || state.date);
          sheetForm.querySelector("[data-net-preview]").textContent = net === null ? "" : `Netto ${formatMinutes(net)}`;
        };
        const container = sheetBody.firstElementChild;
        container.addEventListener("input", sync);
        container.addEventListener("change", sync);
        sync();
      },
      submit: () => {
        const form = values();
        const target = global.Calight.parseCostTarget(form.costTarget);
        const untimedMode = (form.mode || "times") === "duration";
        const payload = entryPayload({ ...form, ...Calight.readWorkLocation(sheetForm), ...target }, { untimed: untimedMode, fixedDuration: fixed });
        return entry
          ? api(`/api/time-tracking/entries/${encodeURIComponent(entry.id)}`, { method: "PUT", body: payload })
          : api("/api/time-tracking/entries", { method: "POST", body: payload });
      },
    });
  }

  function absenceForm(absence = null) {
    const fullDay = absence ? absence.fullDay : true;
    openSheet({
      title: absence ? "Abwesenheit bearbeiten" : "Abwesenheit erfassen",
      body: `${field("Datum", `<input type="date" name="date" value="${esc(absence?.date || state.date)}" required>`)}
        ${field("Art", `<select name="absenceType" required>${options(state.reference.absenceTypes, absence?.type || "", "Bitte wählen …")}</select>`)}
        <div class="mobile-segmented mobile-segmented-small" role="radiogroup" aria-label="Umfang">
          <label><input type="radio" name="absenceScope" value="full"${fullDay ? " checked" : ""}><span>Ganztägig</span></label>
          <label><input type="radio" name="absenceScope" value="hours"${fullDay ? "" : " checked"}><span>Stunden</span></label>
        </div>
        <div data-hours-field${fullDay ? " hidden" : ""}>${field("Dauer", `<input type="text" name="hours" inputmode="decimal" placeholder="z. B. 4 oder 4:30" value="${esc(absence && !absence.fullDay ? durationText(absence.minutes) : "")}">`, "Stunden oder Stunden:Minuten")}</div>
        ${field("Bemerkung", `<textarea name="notes" rows="2" maxlength="500">${esc(absence?.notes || "")}</textarea>`, "Keine Diagnosen oder medizinischen Angaben eintragen.")}`,
      remove: absence ? () => api(`/api/time-tracking/absences/${encodeURIComponent(absence.id)}`, { method: "DELETE", body: { version: absence.version } }) : null,
      init: () => sheetForm.querySelectorAll('[name="absenceScope"]').forEach((input) => input.addEventListener("change", () => {
        sheetForm.querySelector("[data-hours-field]").hidden = sheetForm.elements.absenceScope.value === "full";
      })),
      submit: () => {
        const form = values();
        const payload = { date: form.date, absenceType: form.absenceType, fullDay: sheetForm.elements.absenceScope.value === "full", hours: form.hours || "", notes: form.notes || "" };
        return absence
          ? api(`/api/time-tracking/absences/${encodeURIComponent(absence.id)}`, { method: "PUT", body: { ...payload, version: absence.version } })
          : api("/api/time-tracking/absences", { method: "POST", body: payload });
      },
    });
  }

  function travelForm() {
    const details = state.day.details || {};
    const category = details.travelCategory || "none";
    const meals = state.reference.travelSettings?.mealAllowances !== false;
    openSheet({
      title: "Auswärtstätigkeit und Verpflegung",
      body: `<p class="mobile-card-text muted">${germanDate(state.date)} · Die Verpflegungspauschale berechnet der Server rechnerisch aus diesen Angaben.</p>
        ${field("Art der Auswärtstätigkeit", `<select name="travelCategory">${options(state.reference.travelCategories, category)}</select>`)}
        <div data-travel-fields${category === "none" ? " hidden" : ""}>
          ${checkbox("abroad", "Ausland", details.abroad)}
          ${field("Abwesenheitsdauer (optional)", `<input type="text" name="absence" inputmode="decimal" placeholder="z. B. 9:30" value="${esc(durationText(details.absenceMinutes ?? null))}">`)}
          ${checkbox("overnight", "Auswärtige Übernachtung", details.overnight)}
          ${meals ? `<fieldset class="mobile-fieldset"><legend>Gestellte Mahlzeiten</legend>
            ${checkbox("mealBreakfast", "Frühstück", details.mealBreakfast)}${checkbox("mealLunch", "Mittagessen", details.mealLunch)}${checkbox("mealDinner", "Abendessen", details.mealDinner)}</fieldset>` : ""}
          ${field("Einsatzort", `<input type="text" name="location" maxlength="200" value="${esc(details.location || "")}">`)}
        </div>
        ${field("Bemerkung", `<textarea name="notes" rows="2" maxlength="1000">${esc(details.notes || "")}</textarea>`)}`,
      init: () => sheetForm.elements.travelCategory.addEventListener("change", () => {
        sheetForm.querySelector("[data-travel-fields]").hidden = sheetForm.elements.travelCategory.value === "none";
      }),
      submit: () => {
        const form = values();
        const flag = (name) => Boolean(sheetForm.elements[name]?.checked);
        return api("/api/time-tracking/details", { method: "PUT", body: {
          date: state.date, travelCategory: form.travelCategory, abroad: flag("abroad"), absence: form.absence || "", overnight: flag("overnight"),
          mealBreakfast: flag("mealBreakfast"), mealLunch: flag("mealLunch"), mealDinner: flag("mealDinner"), location: form.location || "", notes: form.notes || "",
        } });
      },
    });
  }

  function tripForm(trip = null) {
    openSheet({
      title: trip ? "Fahrt bearbeiten" : "Privat-Pkw-Fahrt erfassen",
      body: `${field("Kilometer", `<input type="text" name="kilometers" inputmode="decimal" required placeholder="z. B. 42,5" value="${esc(trip ? String(trip.kilometers).replace(".", ",") : "")}">`)}
        ${field("Zweck", `<input type="text" name="purpose" maxlength="200" required value="${esc(trip?.purpose || "")}">`)}
        ${field("Strecke / Reiseziel", `<input type="text" name="route" maxlength="200" value="${esc(trip?.route || "")}">`)}
        ${costTargetField()}
        ${field("Bemerkung", `<textarea name="notes" rows="2" maxlength="500">${esc(trip?.notes || "")}</textarea>`)}`,
      remove: trip ? () => api(`/api/time-tracking/trips/${encodeURIComponent(trip.id)}`, { method: "DELETE", body: { version: trip.version } }) : null,
      init: () => initCostTarget(trip?.orderId || "", trip?.costCenterId || ""),
      submit: () => {
        const form = values();
        const payload = { date: state.date, kilometers: decimalInput(form.kilometers), purpose: form.purpose || "", route: form.route || "", notes: form.notes || "",
          ...global.Calight.parseCostTarget(form.costTarget) };
        return trip
          ? api(`/api/time-tracking/trips/${encodeURIComponent(trip.id)}`, { method: "PUT", body: { ...payload, version: trip.version } })
          : api("/api/time-tracking/trips", { method: "POST", body: payload });
      },
    });
  }

  async function uploadExpense(form, file) {
    const data = new FormData();
    data.set("date", state.date);
    data.set("amount", decimalInput(form.amount));
    data.set("purpose", form.purpose || "");
    const target = global.Calight.parseCostTarget(form.costTarget);
    data.set("orderId", target.orderId);
    data.set("costCenterId", target.costCenterId);
    if (file) data.set("file", file);
    const csrf = root.dataset.csrf;
    const response = await fetch("/api/time-tracking/expenses", { method: "POST", credentials: "same-origin", headers: { Accept: "application/json", "X-CSRF-Token": csrf }, body: data });
    let result = {};
    try { result = await response.json(); } catch { /* Antwort ohne JSON */ }
    if (!response.ok) throw new Error((result.details || []).join(" ") || result.error || `Anfrage fehlgeschlagen (HTTP ${response.status}).`);
    return result.data;
  }

  function expenseForm() {
    openSheet({
      title: "Auslage erfassen",
      body: `${field("Betrag (€)", '<input type="text" name="amount" inputmode="decimal" required placeholder="z. B. 12,90">')}
        ${field("Zweck", '<input type="text" name="purpose" maxlength="200" required>')}
        ${costTargetField()}
        <fieldset class="mobile-fieldset"><legend>Beleg (optional)</legend>
          <div class="mobile-action-row">
            <label class="button button-light mobile-file-button">Foto aufnehmen<input type="file" name="photo" accept="image/*" capture="environment" hidden></label>
            <label class="button button-light mobile-file-button">Datei wählen<input type="file" name="upload" accept="application/pdf,image/*" hidden></label>
          </div>
          <p class="mobile-card-text muted" data-file-name>Kein Beleg ausgewählt (PDF oder Bild, höchstens 15 MB).</p>
        </fieldset>`,
      init: () => {
        initCostTarget("", "");
        const show = (event) => {
          const file = event.target.files?.[0];
          // Nur ein Beleg: die jeweils andere Auswahl zurücksetzen.
          const other = event.target.name === "photo" ? sheetForm.elements.upload : sheetForm.elements.photo;
          if (file) other.value = "";
          sheetForm.querySelector("[data-file-name]").textContent = file ? `Beleg: ${file.name}` : "Kein Beleg ausgewählt (PDF oder Bild, höchstens 15 MB).";
        };
        sheetForm.elements.photo.addEventListener("change", show);
        sheetForm.elements.upload.addEventListener("change", show);
      },
      submit: () => uploadExpense(values(), sheetForm.elements.photo.files?.[0] || sheetForm.elements.upload.files?.[0] || null),
    });
  }

  function submitForm() {
    const period = state.period;
    const type = periodType();
    openSheet({
      title: `${type === "week" ? "Woche" : "Monat"} einreichen`,
      submitLabel: "Verbindlich einreichen",
      body: `<p class="mobile-card-text"><strong>${esc(period.period.label)}</strong> · ${formatMinutes(period.totals?.netMinutes ?? 0)}</p>
        ${(period.warnings || []).length ? `<p class="mobile-card-text">Das Büro prüft ${period.warnings.length} Hinweise:</p>${hintList([], period.warnings.map((issue) => issue.message))}` : ""}
        <p class="mobile-card-text muted">Nach dem Einreichen sind die offenen Tage des Zeitraums gesperrt. Korrekturen öffnet das Büro.</p>
        ${checkbox("confirmComplete", "Ich bestätige, dass meine Angaben für diesen Zeitraum vollständig und richtig sind.", false)}`,
      submit: async () => {
        if (!sheetForm.elements.confirmComplete.checked) throw new Error("Bitte die Vollständigkeit bestätigen.");
        await api("/api/time-tracking/submissions", { method: "POST", body: { type, date: state.date, confirmComplete: true } });
        return null;
      },
    });
  }

  // --- Ereignisse -------------------------------------------------------------

  root.querySelectorAll("[data-view-switch]").forEach((button) => button.addEventListener("click", () => {
    state.view = button.dataset.viewSwitch;
    load(true);
  }));
  root.querySelectorAll("[data-step]").forEach((button) => button.addEventListener("click", () => step(Number(button.dataset.step))));
  // Datum antippen: kompakte native Datumsauswahl zum direkten Springen.
  root.querySelector("[data-period-label]").addEventListener("click", () => {
    const picker = root.querySelector("[data-date-picker]");
    picker.value = state.date;
    try { picker.showPicker(); } catch { picker.focus(); picker.click(); }
  });
  root.querySelector("[data-date-picker]").addEventListener("change", (event) => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(event.target.value)) return;
    state.date = event.target.value;
    load(true);
  });
  root.querySelector("[data-go-today]").addEventListener("click", () => {
    state.date = today;
    load(true);
  });

  content.addEventListener("click", async (event) => {
    const target = event.target.closest("button, a");
    if (!target) return;
    const find = (list, id) => list.find((item) => item.id === id);
    if (target.hasAttribute("data-open-entry") && state.view === "day" && target.dataset.entryDate === state.date && state.day) {
      const entry = find(state.day.entries, target.dataset.openEntry);
      if (entry && canEdit() && entry.canEditTimes) entryForm(entry);
    } else if (target.hasAttribute("data-open-entry")) {
      // Block einer Buchung (auch Fortsetzung am Folgetag): Tag des Beginns öffnen, dort die ganze Buchung.
      state.view = "day";
      state.date = target.dataset.entryDate || state.date;
      state.openEntry = target.dataset.openEntry || null;
      load(true);
    } else if (target.dataset.openDay) {
      state.view = "day";
      state.date = target.dataset.openDay;
      load(true);
    } else if (target.hasAttribute("data-open-week")) {
      state.view = "week";
      load(true);
    } else if (target.hasAttribute("data-new-entry")) entryForm();
    else if (target.dataset.editEntry) entryForm(find(state.day.entries, target.dataset.editEntry));
    else if (target.hasAttribute("data-new-absence")) absenceForm();
    else if (target.dataset.editAbsence) absenceForm(find(state.day.absences, target.dataset.editAbsence));
    else if (target.hasAttribute("data-edit-travel")) travelForm();
    else if (target.hasAttribute("data-new-trip")) tripForm();
    else if (target.dataset.editTrip) tripForm(find(state.day.trips, target.dataset.editTrip));
    else if (target.hasAttribute("data-new-expense")) expenseForm();
    else if (target.hasAttribute("data-submit-period")) submitForm();
    else if (target.dataset.deleteExpense) {
      const ok = await global.CalightModal.confirm({ title: "Auslage entfernen?", content: "Die Auslage und ihr Beleg werden gelöscht.", confirmLabel: "Entfernen", danger: true });
      if (!ok) return;
      try {
        await api(`/api/time-tracking/expenses/${encodeURIComponent(target.dataset.deleteExpense)}`, { method: "DELETE", body: {} });
        showMessage("Auslage entfernt.");
        load();
      } catch (error) {
        showMessage(friendlyError(error), "error");
      }
    }
  });

  sheetForm.addEventListener("input", () => { state.dirty = true; });
  sheetForm.addEventListener("submit", (event) => {
    event.preventDefault();
    if (state.sheet) runSheet(state.sheet.submit, "Gespeichert.");
  });
  sheet.addEventListener("click", async (event) => {
    if (event.target.closest("[data-sheet-cancel]")) {
      if (await confirmDiscard()) closeSheet();
    } else if (event.target.closest("[data-sheet-remove]") && state.sheet?.remove) {
      const ok = await global.CalightModal.confirm({ title: "Eintrag löschen?", content: "Der Eintrag wird entfernt.", confirmLabel: "Löschen", danger: true });
      if (ok) runSheet(state.sheet.remove, "Gelöscht.");
    }
  });
  sheet.addEventListener("keydown", async (event) => {
    if (event.key === "Escape" && (await confirmDiscard())) closeSheet();
  });

  // Zurück-Taste schließt zuerst das Formular (mit Rückfrage bei ungespeicherten Eingaben).
  global.addEventListener("popstate", async (event) => {
    if (state.ignorePop) {
      state.ignorePop = false;
      return;
    }
    if (!sheet.hidden) {
      if (await confirmDiscard()) {
        closeSheet({ fromHistory: true });
      } else {
        history.pushState({ sheet: true, view: state.view, date: state.date }, "", location.href);
      }
      return;
    }
    if (event.state?.view) {
      state.view = event.state.view;
      state.date = event.state.date;
      load();
    }
  });
  global.addEventListener("beforeunload", (event) => {
    if (!sheet.hidden && state.dirty) {
      event.preventDefault();
      event.returnValue = "";
    }
  });

  // --- Start ------------------------------------------------------------------

  async function init() {
    try {
      state.reference = await api("/api/time-tracking/reference-data");
    } catch (error) {
      content.innerHTML = `<p class="mobile-card notice notice-error">${esc(friendlyError(error))}</p>`;
      return;
    }
    if (!state.reference.ownEmployeeId) {
      // Keine Zuordnung anhand von Namen: nur das Büro verknüpft Benutzer und Mitarbeiter.
      root.querySelectorAll(".mobile-segmented, .mobile-day-nav, [data-go-today]").forEach((element) => { element.hidden = true; });
      content.innerHTML = `<section class="mobile-card"><h2>Kein Mitarbeiter zugeordnet</h2>
        <p class="mobile-card-text">Ihrem Benutzerkonto ist kein Mitarbeiter zugeordnet. Persönliche Arbeitszeiten, Abwesenheiten und Reisekosten können erst erfasst werden, wenn das Büro unter Stammdaten → Mitarbeiter Ihr Benutzerkonto verknüpft.</p></section>`;
      return;
    }
    await load();
    const form = root.dataset.form;
    if (form && canEdit()) {
      if (form === "entry") entryForm(null, { orderId: root.dataset.order || "" });
      else if (form === "absence") absenceForm();
      else if (form === "travel") travelForm();
      else if (form === "trip") tripForm();
      else if (form === "expense") expenseForm();
    } else if (form && state.day && !state.day.canEdit) {
      showMessage("Dieser Tag ist gesperrt; es können keine Einträge erfasst werden.", "warning");
    }
  }

  init();
})(globalThis);
