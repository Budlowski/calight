// Jeder verwendete Icon-Name braucht eine CSS-Klasse `.icon-<name>` in app.css,
// deren SVG-Datei lokal vorhanden ist. Sonst zeigt ui.js ein leeres weißes Quadrat.
import { readFileSync, readdirSync, existsSync, statSync } from "node:fs";
import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const css = readFileSync(join(root, "public/assets/app.css"), "utf8");
const iconDir = join(root, "public/assets/icons/lucide");

const classes = new Map();
for (const match of css.matchAll(/\.icon-([a-z0-9-]+)\s*\{\s*--icon-url:\s*url\('\/assets\/icons\/lucide\/([a-z0-9-]+)\.svg'\)/g)) {
  classes.set(match[1], match[2]);
}

const files = [];
const walk = dir => {
  for (const name of readdirSync(dir)) {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) walk(path);
    else if (/\.(php|js)$/.test(name) && !path.includes("/vendor/")) files.push(path);
  }
};
["templates", "public/assets", "src"].forEach(dir => walk(join(root, dir)));

const literal = /['"]([a-z][a-z0-9]*(?:-[a-z0-9]+)*)['"](?!\s*\])/g;
const used = new Map();
const note = (name, file) => {
  if (!used.has(name)) used.set(name, new Set());
  used.get(name).add(file.slice(root.length + 1));
};

for (const file of files) {
  const source = readFileSync(file, "utf8");
  // Statische Attribute.
  for (const m of source.matchAll(/data-icon=\\?["']([a-z0-9-]+)\\?["']/g)) note(m[1], file);
  // Dynamische Attribute: Literale im Ausdruck (PHP `<?= … ?>` bzw. JS `${…}`).
  for (const m of source.matchAll(/data-icon="(?:<\?=([^?]*)\?>|\$\{([^}]*)\})"/g)) {
    for (const l of (m[1] ?? m[2]).matchAll(literal)) note(l[1], file);
  }
  // Zuweisungen in JS und abgeleitete Icons in ui.js.
  for (const m of source.matchAll(/dataset\.icon\s*\|*=\s*['"]([a-z0-9-]+)['"]/g)) note(m[1], file);
  for (const m of source.matchAll(/\[\s*'[^']+'\s*,\s*'([a-z0-9-]+)'\s*\]/g)) if (file.endsWith("ui.js")) note(m[1], file);
  // Handlungsbedarf im Auftrag: $add('level','icon', …).
  for (const m of source.matchAll(/\$add\(\s*'[a-z]+'\s*,\s*'([a-z0-9-]+)'/g)) note(m[1], file);
}

const problems = [];
for (const [name, where] of used) {
  const svg = classes.get(name);
  if (!svg) problems.push(`${name}: keine CSS-Klasse .icon-${name} (${[...where].join(", ")})`);
  else if (!existsSync(join(iconDir, `${svg}.svg`))) problems.push(`${name}: SVG ${svg}.svg fehlt`);
}
for (const [name, svg] of classes) {
  if (!existsSync(join(iconDir, `${svg}.svg`))) problems.push(`.icon-${name}: SVG ${svg}.svg fehlt`);
}

if (used.size < 40) throw new Error(`Icon-Suche unvollständig (${used.size} Namen gefunden)`);
if (problems.length) throw new Error(`Ungültige Icons:\n${problems.join("\n")}`);
console.log(`icons tests passed (${used.size} Icons geprüft)`);
