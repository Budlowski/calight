// Zeitkalender: Abschnitte, Überlappung, Buchungen ohne Uhrzeit, Monatseinträge (reine Darstellung).
await import("../../public/assets/time-calendar.js");
const assert = (condition, message) => { if (!condition) throw new Error(message); };
const { segments, grid, monthItems, indicators, strip, entryExtras, isWeekend, segmentMinutes, entryTimeRange } = globalThis.CalightTimeCalendar;

const entry = (id, start, end, extra = {}) => ({ id, hasTimes: start !== null, start, end, endsNextDay: false, netMinutes: 60, breakMinutes: 0, travelMinutes: 0, sourceKind: "manual", sourceLabel: "Manuell", ...extra });

// Überlappende Buchungen nebeneinander, nicht überlappende in voller Breite.
const list = segments([entry("a", "07:00", "09:00"), entry("b", "08:00", "10:00"), entry("c", "08:30", "08:45"), entry("d", "11:00", "12:00")]);
const byId = Object.fromEntries(list.map((item) => [item.entry.id, item]));
assert(byId.a.lanes === 3 && byId.b.lanes === 3 && byId.c.lanes === 3, "Überlappungsgruppe hat drei Spalten");
assert(new Set([byId.a.lane, byId.b.lane, byId.c.lane]).size === 3, "jede Buchung eigene Spalte");
assert(byId.d.lanes === 1 && byId.d.lane === 0, "spätere Buchung wieder volle Breite");

// Ohne Uhrzeit: nie im Raster, eigener Bereich nur wenn vorhanden.
const untimed = entry("u", null, null, { netMinutes: 150, sourceKind: "work_report", sourceLabel: "Rapport", reportActivity: "Montage" });
assert(segments([untimed]).length === 0, "keine künstliche Uhrzeit");
const html = grid([{ date: "2026-11-16", entries: [untimed, entry("t", "07:00", "15:00", { netMinutes: 450, breakMinutes: 30, travelMinutes: 20 })], absences: [] }], { today: "2026-11-16", nowMinutes: 600 });
assert(html.includes("Ohne Uhrzeit") && html.includes("2:30 h"), "Bereich ohne Uhrzeit mit Dauer");
assert(!grid([{ date: "2026-11-16", entries: [entry("t", "07:00", "08:00")], absences: [] }]).includes("Ohne Uhrzeit"), "Bereich nur bei Einträgen");
assert(html.includes('data-tc-start="420"') && html.includes('data-tc-end="900"'), "Block 07:00–15:00 nach tatsächlichen Zeiten");
assert(html.includes("7:30 h") && html.includes("30 min Pause") && html.includes("davon 0:20 h Reise"), "Netto, Pause und enthaltene Reisezeit als Hinweis");
assert(html.includes("data-tc-now"), "aktuelle Uhrzeit am heutigen Tag");
assert(entryExtras(entry("x", "07:00", "08:00")) === "", "keine leeren Hinweise");

// Über Mitternacht: bis 24:00 am Tag, Fortsetzung ab 00:00 am Folgetag.
const night = entry("n", "22:00", "02:00", { endsNextDay: true });
assert(segments([night])[0].end === 1440, "Block endet am Tagesende");
const next = segments([], [night]);
assert(next.length === 1 && next[0].start === 0 && next[0].end === 120 && next[0].continued, "Fortsetzung am Folgetag");

// Tagesübergreifend (30.12.2026 22:00 – 31.12.2026 06:00, ohne Pause): je Kalendertag der eigene Anteil laut Server.
const shift = entry("s", "22:00", "06:00", { date: "2026-12-30", endsNextDay: true, netMinutes: 480,
  dayShares: [{ date: "2026-12-30", netMinutes: 120, travelMinutes: 0 }, { date: "2026-12-31", netMinutes: 360, travelMinutes: 0 }] });
const weekHtml = grid([{ date: "2026-12-30", entries: [shift], absences: [] }, { date: "2026-12-31", entries: [], absences: [] }]);
const blocks = weekHtml.split('class="tc-block ').slice(1);
assert(blocks.length === 2, "zwei Kalenderblöcke");
assert(blocks[0].includes("22:00–24:00") && blocks[0].includes("<b>2:00 h</b>") && !blocks[0].includes("<b>8:00 h</b>"), "erster Block 22:00–24:00 mit 2:00 h");
assert(blocks[1].includes("00:00–06:00") && blocks[1].includes("<b>6:00 h</b>"), "zweiter Block 00:00–06:00 mit 6:00 h");
assert(blocks[0].includes("is-continuing") && blocks[0].includes("tc-block-cont") && blocks[1].includes("is-continued") && blocks[1].includes("↳"), "Fortsetzung dezent gekennzeichnet");
assert(blocks[0].includes("8:00 h netto gesamt") && blocks[0].includes("davon an diesem Tag 2:00 h") && blocks[0].includes("Fortsetzung am Folgetag"), "Tooltip mit Gesamtzeit und Tagesanteil");
assert(blocks[1].includes("davon an diesem Tag 6:00 h") && blocks[1].includes("Fortsetzung vom Vortag"), "Tooltip Folgetag");
assert(blocks[0].includes('data-tc-entry="s"') && blocks[1].includes('data-tc-entry="s"') && blocks[1].includes('data-tc-date="2026-12-30"'), "beide Blöcke öffnen die ganze Buchung (Beginntag)");
// Pause und Zeitumstellung: Anteile kommen unverändert vom Server.
const dst = entry("d", "22:00", "06:00", { date: "2026-10-24", endsNextDay: true, netMinutes: 510, breakMinutes: 30,
  dayShares: [{ date: "2026-10-24", netMinutes: 113, travelMinutes: 0 }, { date: "2026-10-25", netMinutes: 397, travelMinutes: 0 }] });
assert(segmentMinutes(dst, { continued: false }) === 113 && segmentMinutes(dst, { continued: true }) === 397, "Anteile mit Pause und Zeitumstellung");
assert(segmentMinutes(entry("x", "07:00", "08:00")) === 60, "gewöhnliche Buchung: gesamte Nettozeit");
assert(entryTimeRange(shift) === "30.12.2026 22:00 – 31.12.2026 06:00", `beide Datumsangaben: ${entryTimeRange(shift)}`);
assert(entryTimeRange(entry("x", "07:00", "08:00")) === "07:00–08:00" && entryTimeRange(entry("u", null, null)) === "Ohne Uhrzeit", "Zeitraum ohne Datum");

// Monat: chronologisch, „+n weitere“, Abwesenheit getrennt.
const day = { entries: [entry("2", "10:30", "12:00", { customerName: "Schmidt" }), entry("1", "07:00", "10:00", { customerName: "Müller" }), entry("3", "13:00", "14:00"), untimed], absences: [] };
const items = monthItems(day, 3);
assert(items.indexOf("Müller") < items.indexOf("Schmidt"), "chronologisch sortiert");
assert(items.includes("+2 weitere"), `weitere Einträge zusammengefasst: ${items}`);
assert(monthItems({ entries: [], absences: [{ label: "Urlaub", fullDay: true, type: "vacation" }] }).includes("Urlaub"), "Abwesenheit erscheint");
assert(indicators(day, 3).split("<i").length - 1 === 4, "Indikatoren begrenzt plus Mehr-Kennzeichen");
assert(strip([entry("a", "07:00", "09:00")]).includes('data-tc-from="420"'), "Tagesstrahl");
assert(isWeekend("2026-11-21") && !isWeekend("2026-11-20"), "Wochenende");
console.log("time-calendar: ok");
