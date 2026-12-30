/*
 * Gemeinsamer Zeitkalender für Büro (/time-tracking) und mobil (/mobile/times).
 *
 * Reine Darstellung der vom Server gelieferten Buchungen (TimeTrackingService::day/range): keine
 * eigene Berechnung von Arbeitszeit, Pausen oder Reisezeit. Buchungen ohne Uhrzeit erhalten nie eine
 * künstliche Uhrzeit, sondern erscheinen im Bereich „Ohne Uhrzeit“. Positionen werden wegen der
 * Content-Security-Policy (keine Inline-Styles) als data-Attribute ausgegeben und erst nach dem
 * Einfügen per CSSOM gesetzt (applyLayout).
 */
(function (global) {
  "use strict";

  const esc = (value) => String(value ?? "").replace(/[&<>"']/g, (char) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#039;" })[char]);
  const hours = (minutes) => `${Math.floor(minutes / 60)}:${String(minutes % 60).padStart(2, "0")} h`;
  const toMinutes = (time) => Number(String(time).slice(0, 2)) * 60 + Number(String(time).slice(3, 5));
  const toTime = (minutes) => `${String(Math.floor((minutes % 1440) / 60)).padStart(2, "0")}:${String(minutes % 60).padStart(2, "0")}`;
  const WEEKDAYS = ["So", "Mo", "Di", "Mi", "Do", "Fr", "Sa"];
  const parse = (date) => new Date(`${date}T00:00:00Z`);
  const weekday = (date) => WEEKDAYS[parse(date).getUTCDay()];
  const isWeekend = (date) => [0, 6].includes(parse(date).getUTCDay());
  const SOURCE_SHORT = { manual: "Manuell", work_report: "Rapport", daily_report: "Tagesbericht" };

  /** Kurzbezeichnung einer Buchung: Kunde bzw. Kostenstelle und Tätigkeit. */
  function entryTitle(entry) {
    return entry.customerName || (entry.costCenterId ? entry.costCenterName : "") || entry.orderTitle || "Ohne Zuordnung";
  }
  function entryActivity(entry) {
    return entry.sourceKind === "manual" ? (entry.notes || entry.activityLabel || "") : (entry.reportActivity || "");
  }
  function entryContext(entry) {
    if (entry.orderNumber) return `${entry.orderNumber}${entry.orderTitle ? ` · ${entry.orderTitle}` : ""}`;
    if (entry.costCenterNumber) return `${entry.costCenterNumber} · ${entry.costCenterName || ""}`;
    return "";
  }
  /** Pause und enthaltene Reisezeit als Hinweis (keine eigenen Zeitabschnitte, keine Doppelzählung). */
  function entryExtras(entry) {
    return [entry.breakMinutes ? `${entry.breakMinutes} min Pause` : "", entry.travelMinutes ? `davon ${hours(entry.travelMinutes)} Reise` : ""].filter(Boolean).join(" · ");
  }
  /** Vollständige Beschreibung für Tooltip und Screenreader. */
  /**
   * Nettoarbeitszeit eines Kalenderabschnitts: bei tagesübergreifenden Buchungen der Anteil dieses Kalendertags
   * laut Server (dayShares, Pause anteilig, Zeitumstellung berücksichtigt), sonst die gesamte Nettozeit.
   */
  function segmentMinutes(entry, segment = null) {
    const shares = entry.dayShares || [];
    if (!segment || !entry.endsNextDay || shares.length < 2) return segment?.continued && shares.length === 1 ? shares[0].netMinutes : entry.netMinutes;
    return segment.continued ? shares[1].netMinutes : shares[0].netMinutes;
  }

  /** Zeitraum einer Buchung; tagesübergreifend mit beiden Datumsangaben („30.12.2026 22:00 – 31.12.2026 06:00“). */
  function entryTimeRange(entry, formatDate = (iso) => iso.split("-").reverse().join(".")) {
    if (!entry.hasTimes) return "Ohne Uhrzeit";
    if (!entry.endsNextDay) return `${entry.start}–${entry.end}`;
    if (!/^\d{4}-\d{2}-\d{2}$/.test(entry.date || "")) return `${entry.start}–${entry.end} (+1 Tag)`;
    const next = new Date(Date.parse(`${entry.date}T00:00:00Z`) + 86400000).toISOString().slice(0, 10);
    return `${formatDate(entry.date)} ${entry.start} – ${formatDate(next)} ${entry.end}`;
  }

  function entryDescription(entry, segment = null) {
    const time = entry.hasTimes ? `${entry.start}–${entry.end}${entry.endsNextDay ? " (+1 Tag)" : ""}` : "ohne Uhrzeit";
    const split = Boolean(segment && entry.endsNextDay && (entry.dayShares || []).length > 1);
    return [time, `${hours(entry.netMinutes)} netto${split ? " gesamt" : ""}`, split ? `davon an diesem Tag ${hours(segmentMinutes(entry, segment))}` : "",
      entryTitle(entry), entryContext(entry), entryActivity(entry), entry.sourceLabel || SOURCE_SHORT[entry.sourceKind], entryExtras(entry),
      segment?.continued ? "Fortsetzung vom Vortag" : (segment && entry.endsNextDay ? "Fortsetzung am Folgetag" : "")].filter(Boolean).join(" · ");
  }

  /**
   * Zeitabschnitte eines Kalendertags: eigene Buchungen mit Uhrzeit (über Mitternacht bis 24:00)
   * und die Fortsetzung von Vortagsbuchungen (00:00 bis Ende). Ohne Uhrzeit: keine Abschnitte.
   */
  function segments(entries, carried = []) {
    const list = [];
    for (const entry of carried) {
      if (entry.hasTimes && entry.endsNextDay && toMinutes(entry.end) > 0) list.push({ entry, start: 0, end: toMinutes(entry.end), continued: true });
    }
    for (const entry of entries) {
      if (!entry.hasTimes) continue;
      const start = toMinutes(entry.start);
      const end = entry.endsNextDay ? 1440 : toMinutes(entry.end);
      list.push({ entry, start, end: Math.max(end, start + 1), continued: false });
    }
    return lanes(list.sort((a, b) => a.start - b.start || b.end - a.end));
  }

  /** Überlappende Abschnitte nebeneinander: Spalte (lane) und Spaltenzahl je Überlappungsgruppe. */
  function lanes(list) {
    let group = [];
    let groupEnd = -1;
    const close = () => {
      const count = Math.max(1, ...group.map((item) => item.lane + 1));
      group.forEach((item) => { item.lanes = count; });
      group = [];
    };
    for (const item of list) {
      if (group.length && item.start >= groupEnd) close();
      const used = new Set(group.filter((other) => other.end > item.start).map((other) => other.lane));
      let lane = 0;
      while (used.has(lane)) lane += 1;
      item.lane = lane;
      group.push(item);
      groupEnd = Math.max(groupEnd, item.end);
    }
    if (group.length) close();
    return list;
  }

  /** Zeitblock im Raster (Position über data-Attribute, Inhalt je nach Höhe per CSS gekürzt). */
  function block(segment, date) {
    const { entry } = segment;
    const duration = segment.end - segment.start;
    const extras = entryExtras(entry);
    const continues = !segment.continued && entry.endsNextDay;
    // Bearbeiten und Details beziehen sich immer auf die ganze Buchung (Beginntag).
    const entryDate = segment.continued && entry.date ? entry.date : date;
    return `<button type="button" class="tc-block tc-src-${esc(entry.sourceKind)}${duration < 30 ? " is-short" : ""}${duration >= 30 && duration < 75 ? " is-compact" : ""}${duration >= 75 ? " is-tall" : ""}${duration >= 150 ? " is-xtall" : ""}${segment.continued ? " is-continued" : ""}${continues ? " is-continuing" : ""}${entry.reportDraft ? " is-draft" : ""}"
        data-tc-entry="${esc(entry.id)}" data-tc-date="${esc(entryDate)}" data-tc-start="${segment.start}" data-tc-end="${segment.end}" data-tc-lane="${segment.lane}" data-tc-lanes="${segment.lanes}"
        title="${esc(entryDescription(entry, segment))}" aria-label="${esc(entryDescription(entry, segment))}">
      <span class="tc-block-time">${segment.continued ? "↳ " : ""}${esc(toTime(segment.start))}–${esc(segment.end >= 1440 ? "24:00" : toTime(segment.end))}${continues ? '<span class="tc-block-cont" aria-hidden="true"> →</span>' : ""}<b>${hours(segmentMinutes(entry, segment))}</b></span>
      <span class="tc-block-title">${esc(entryTitle(entry))}${entryActivity(entry) ? `<span class="tc-block-sub"> · ${esc(entryActivity(entry))}</span>` : ""}</span>
      ${entryContext(entry) ? `<span class="tc-block-line">${esc(entryContext(entry))}</span>` : ""}
      ${entryActivity(entry) ? `<span class="tc-block-line">${esc(entryActivity(entry))}</span>` : ""}
      <span class="tc-block-line tc-block-meta">${esc(SOURCE_SHORT[entry.sourceKind] || entry.sourceLabel)}${extras ? ` · ${esc(extras)}` : ""}</span>
    </button>`;
  }

  /** Eintrag im Bereich „Ohne Uhrzeit“ (wie ganztägige Kalendereinträge). */
  function untimedChip(entry, date) {
    return `<button type="button" class="tc-chip tc-src-${esc(entry.sourceKind)}" data-tc-entry="${esc(entry.id)}" data-tc-date="${esc(date)}" title="${esc(entryDescription(entry))}" aria-label="${esc(entryDescription(entry))}">
      <b>${hours(entry.netMinutes)}</b><span>${esc(entryTitle(entry))}${entryActivity(entry) ? ` · ${esc(entryActivity(entry))}` : ""}</span><small>${esc(SOURCE_SHORT[entry.sourceKind] || entry.sourceLabel)}</small></button>`;
  }
  /** Abwesenheit: fachlich getrennt, neutral. */
  function absenceChip(absence, date) {
    const text = `${absence.label}${absence.fullDay ? " · ganztägig" : ` · ${hours(absence.minutes)}`}`;
    return `<span class="tc-chip tc-absence is-${esc(absence.type)}" data-tc-absence="${esc(absence.id || "")}" data-tc-date="${esc(date)}" title="${esc(`${text}${absence.notes ? ` · ${absence.notes}` : ""} – keine Arbeitszeit`)}"><span>${esc(text)}</span></span>`;
  }

  /**
   * Stundenraster für einen oder mehrere Tage (Tag: 1 Spalte, Woche: 7 Spalten).
   * days: [{ date, entries, absences, holiday, netMinutes, travelMinutes, lockStatus, marker }]
   * options: { today, nowMinutes, showHeader, hourHeight, carriedIn, headerLink }
   */
  function grid(days, options = {}) {
    const showHeader = options.showHeader ?? days.length > 1;
    const untimed = days.some((day) => (day.entries || []).some((entry) => !entry.hasTimes) || (day.absences || []).length);
    const hoursColumn = Array.from({ length: 24 }, (_, hour) => `<span class="tc-hour-label">${hour ? `${String(hour).padStart(2, "0")}:00` : ""}</span>`).join("");
    const header = showHeader ? `<div class="tc-head"><span class="tc-axis-spacer"></span>${days.map((day) => {
      const classes = ["tc-day-head", day.date === options.today ? "is-today" : "", isWeekend(day.date) ? "is-weekend" : "", day.holiday ? "is-holiday" : ""].filter(Boolean).join(" ");
      return `<button type="button" class="${classes}" data-open-day="${esc(day.date)}" aria-label="${esc(`${weekday(day.date)} ${day.date.slice(8, 10)}.${day.date.slice(5, 7)}.: ${day.netMinutes ? hours(day.netMinutes) : "keine Arbeitszeit"}${day.holiday ? `, ${day.holiday}` : ""} – Tag öffnen`)}">
        <span class="tc-day-name">${weekday(day.date)} <strong>${Number(day.date.slice(8, 10))}.</strong>${day.marker || ""}</span>
        <span class="tc-day-total">${day.netMinutes ? hours(day.netMinutes) : "–"}</span>
        ${day.holiday ? `<small class="tc-day-holiday" title="${esc(day.holiday)}">${esc(day.holiday)}</small>` : ""}
      </button>`;
    }).join("")}</div>` : "";
    const allDay = untimed ? `<div class="tc-allday"><span class="tc-axis-label">Ohne Uhrzeit</span>${days.map((day) => `<div class="tc-allday-cell${isWeekend(day.date) ? " is-weekend" : ""}">
        ${(day.absences || []).map((absence) => absenceChip(absence, day.date)).join("")}
        ${(day.entries || []).filter((entry) => !entry.hasTimes).map((entry) => untimedChip(entry, day.date)).join("")}</div>`).join("")}</div>` : "";
    const carried = options.carriedIn || [];
    const columns = days.map((day, index) => {
      const previous = index === 0 ? carried : (days[index - 1].entries || []);
      const list = segments(day.entries || [], previous.filter((entry) => entry.endsNextDay));
      const now = day.date === options.today && Number.isFinite(options.nowMinutes) ? `<span class="tc-now" data-tc-now="${options.nowMinutes}" aria-hidden="true"></span>` : "";
      return `<div class="tc-col${day.date === options.today ? " is-today" : ""}${isWeekend(day.date) ? " is-weekend" : ""}${day.holiday ? " is-holiday" : ""}" data-tc-slot-date="${esc(day.date)}">${list.map((segment) => block(segment, day.date)).join("")}${now}</div>`;
    }).join("");
    return `<div class="tc-grid${days.length > 1 ? " is-multi" : " is-single"}" data-tc-grid data-tc-days="${days.length}">
      <div class="tc-scroll" data-tc-scroll>
        ${header || allDay ? `<div class="tc-sticky" data-tc-sticky>${header}${allDay}</div>` : ""}
        <div class="tc-body"><div class="tc-axis" aria-hidden="true">${hoursColumn}</div><div class="tc-cols">${columns}</div></div>
      </div>
      <div class="tc-overflow"><button type="button" class="tc-more is-before" data-tc-jump="before" hidden></button><button type="button" class="tc-more is-after" data-tc-jump="after" hidden></button></div>
    </div>`;
  }

  /**
   * Setzt Positionen und Höhen (CSSOM, CSP-konform), scrollt zum üblichen Arbeitsbeginn (06:00 oder
   * frühere Buchung) und blendet Hinweise auf Buchungen außerhalb des sichtbaren Bereichs ein.
   */
  function applyLayout(container, { startHour = 6 } = {}) {
    container.querySelectorAll("[data-tc-grid]").forEach((gridElement) => {
      const scroll = gridElement.querySelector("[data-tc-scroll]");
      const body = gridElement.querySelector(".tc-body");
      const height = body.getBoundingClientRect().height || 1;
      const perMinute = height / 1440;
      gridElement.querySelectorAll(".tc-block").forEach((element) => {
        const start = Number(element.dataset.tcStart);
        const end = Number(element.dataset.tcEnd);
        const lane = Number(element.dataset.tcLane);
        const count = Number(element.dataset.tcLanes) || 1;
        element.style.top = `${(start / 1440) * 100}%`;
        element.style.height = `max(${Math.max(1, ((end - start) / 1440) * 100)}%, 18px)`;
        element.style.left = `calc(${(lane / count) * 100}% + 2px)`;
        element.style.width = `calc(${100 / count}% - 4px)`;
      });
      gridElement.querySelectorAll("[data-tc-now]").forEach((element) => { element.style.top = `${(Number(element.dataset.tcNow) / 1440) * 100}%`; });
      // Kopfzeile und „Ohne Uhrzeit“ stehen fest über dem Raster (sticky); sichtbarer Bereich ohne diese Höhe.
      const sticky = () => gridElement.querySelector("[data-tc-sticky]")?.getBoundingClientRect().height || 0;
      const ownStarts = [...gridElement.querySelectorAll(".tc-block:not(.is-continued)")].map((element) => Number(element.dataset.tcStart));
      const first = Math.min(startHour * 60, ...ownStarts.map((start) => Math.max(0, start - 30)));
      scroll.scrollTop = Math.max(0, first * perMinute - 8);
      const update = () => {
        const top = scroll.scrollTop / perMinute;
        const bottom = (scroll.scrollTop + scroll.clientHeight - sticky()) / perMinute;
        const blocks = [...gridElement.querySelectorAll(".tc-block")];
        const before = blocks.filter((element) => Number(element.dataset.tcEnd) <= top + 1).length;
        const after = blocks.filter((element) => Number(element.dataset.tcStart) >= bottom - 1).length;
        const beforeButton = gridElement.querySelector('[data-tc-jump="before"]');
        const afterButton = gridElement.querySelector('[data-tc-jump="after"]');
        beforeButton.hidden = !before;
        beforeButton.textContent = `↑ ${before} ${before === 1 ? "frühere Buchung" : "frühere Buchungen"}`;
        afterButton.hidden = !after;
        afterButton.textContent = `↓ ${after} ${after === 1 ? "spätere Buchung" : "spätere Buchungen"}`;
      };
      if (!scroll.dataset.tcBound) {
        scroll.dataset.tcBound = "1";
        scroll.addEventListener("scroll", update, { passive: true });
        gridElement.querySelector(".tc-overflow").addEventListener("click", (event) => {
          const jump = event.target.closest("[data-tc-jump]");
          if (!jump) return;
          const blocks = [...gridElement.querySelectorAll(".tc-block")].map((element) => Number(element.dataset.tcStart));
          const top = scroll.scrollTop / perMinute;
          const target = jump.dataset.tcJump === "before" ? Math.min(...blocks.filter((start) => start < top)) : Math.min(...blocks.filter((start) => start >= (scroll.scrollTop + scroll.clientHeight - sticky()) / perMinute - 1));
          scroll.scrollTo({ top: Math.max(0, (target - 30) * perMinute), behavior: "smooth" });
        });
      }
      update();
    });
  }

  /** Minute eines Klicks in eine freie Stelle des Rasters (auf 15 Minuten gerundet) oder null. */
  function slotFromClick(event) {
    if (event.target.closest(".tc-block, .tc-chip, .tc-now")) return null;
    const column = event.target.closest("[data-tc-slot-date]");
    if (!column) return null;
    const rect = column.getBoundingClientRect();
    const minute = Math.max(0, Math.min(1425, Math.floor((((event.clientY - rect.top) / rect.height) * 1440) / 15) * 15));
    return { date: column.dataset.tcSlotDate, start: toTime(minute) };
  }

  /**
   * Kompakte Monatszelle: chronologisch (mit Uhrzeit zuerst, dann ohne Uhrzeit mit Dauer), höchstens
   * `limit` Einträge, danach „+n weitere“. Abwesenheiten als neutrale Zeile.
   */
  function monthItems(day, limit = 3) {
    const timed = (day.entries || []).filter((entry) => entry.hasTimes).sort((a, b) => a.start.localeCompare(b.start));
    const untimed = (day.entries || []).filter((entry) => !entry.hasTimes);
    const items = [
      ...(day.absences || []).map((absence) => `<span class="tc-month-item tc-absence" title="${esc(`${absence.label}${absence.fullDay ? " (ganztägig)" : ` ${hours(absence.minutes)}`} – keine Arbeitszeit`)}">${esc(absence.label)}</span>`),
      ...timed.map((entry) => `<span class="tc-month-item tc-src-${esc(entry.sourceKind)}" title="${esc(entryDescription(entry))}"><b>${esc(entry.start)}</b> ${esc(entryTitle(entry))}${entryActivity(entry) ? ` · ${esc(entryActivity(entry))}` : ""}</span>`),
      ...untimed.map((entry) => `<span class="tc-month-item tc-src-${esc(entry.sourceKind)} is-untimed" title="${esc(entryDescription(entry))}"><b>${hours(entry.netMinutes).replace(" h", "")} h</b> ${esc(entryTitle(entry))}</span>`),
    ];
    const visible = items.length > limit ? items.slice(0, limit - 1) : items;
    const rest = items.length - visible.length;
    return `${visible.join("")}${rest ? `<span class="tc-month-more">+${rest} weitere</span>` : ""}`;
  }

  /** Farbige Kurzindikatoren für kleine Bildschirme (je Buchung ein Balken, Herkunft im Titel). */
  function indicators(day, limit = 4) {
    const list = [...(day.entries || [])].sort((a, b) => String(a.start || "99").localeCompare(String(b.start || "99")));
    return list.length ? `<span class="tc-indicators" aria-hidden="true">${list.slice(0, limit).map((entry) => `<i class="tc-src-${esc(entry.sourceKind)}"></i>`).join("")}${list.length > limit ? "<i class=\"is-more\"></i>" : ""}</span>` : "";
  }

  /** Kompakter Tagesstrahl 0–24 Uhr (mobil): Abschnitte farbig, ohne künstliche Uhrzeiten. */
  function strip(entries, carried = []) {
    const list = segments(entries, carried);
    return `<div class="tc-strip" role="img" aria-label="${esc(list.length ? `Zeitstrahl: ${list.map((item) => `${toTime(item.start)}–${item.end >= 1440 ? "24:00" : toTime(item.end)}`).join(", ")}` : "Keine Buchungen mit Uhrzeit")}">
      <span class="tc-strip-track">${list.map((item) => `<i class="tc-src-${esc(item.entry.sourceKind)}" data-tc-from="${item.start}" data-tc-to="${item.end}"></i>`).join("")}</span>
      <span class="tc-strip-scale" aria-hidden="true"><span>0</span><span>6</span><span>12</span><span>18</span><span>24</span></span>
    </div>`;
  }
  function applyStrip(container) {
    container.querySelectorAll(".tc-strip-track > i").forEach((element) => {
      element.style.left = `${(Number(element.dataset.tcFrom) / 1440) * 100}%`;
      element.style.width = `max(${((Number(element.dataset.tcTo) - Number(element.dataset.tcFrom)) / 1440) * 100}%, 3px)`;
    });
  }

  /** Kleine Legende (Herkunft nicht nur über Farbe: Bezeichnung in jedem Block und Tooltip). */
  function legend() {
    return `<p class="tc-legend" aria-label="Legende">${Object.entries(SOURCE_SHORT).map(([kind, label]) => `<span class="tc-legend-item tc-src-${kind}"><i aria-hidden="true"></i>${label}</span>`).join("")}<span class="tc-legend-item tc-absence"><i aria-hidden="true"></i>Abwesenheit</span>
      <span class="tc-legend-item"><span class="tc-marker is-warning" aria-hidden="true"></span>Hinweis (Details im Tag)</span><span class="tc-legend-item"><span class="tc-marker is-error" aria-hidden="true">!</span>Sperrfehler</span></p>`;
  }

  global.CalightTimeCalendar = Object.freeze({ segments, lanes, grid, applyLayout, slotFromClick, monthItems, indicators, strip, applyStrip, legend, entryTitle, entryActivity, entryContext, entryExtras, entryDescription, segmentMinutes, entryTimeRange, toMinutes, toTime, isWeekend });
})(globalThis);
