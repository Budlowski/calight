<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Pdf\PdfFont;
use App\Infrastructure\Pdf\SimplePdf;

/**
 * Gemeinsame Seitengestaltung aller Geschäftsdokumente (Phase 5.7.1, Feinschliff 5.7.1.1).
 *
 * Zwei Vorlagen mit gemeinsamer Gestaltung (Schrift, Farben, Abstände, Tabellen, Summen, Folgeseiten).
 * Typografie für den Druck: Grundschrift 9 pt (Tabellen, Positionen), Fließtext 10 pt, Tabellenköpfe
 * 8,25 pt, Abschnittsüberschriften 11,5 pt, Beschriftungen 8 pt, Fußzeile 7,5 pt. Schrift: Noto Sans
 * (eingebettet) oder Helvetica laut Einstellung.
 *
 * - **Klassisch**: Geschäftsbrief nach DIN 5008 Form B für Fensterbriefumschläge. Maßkritische
 *   Positionen sind in Millimetern festgelegt und hängen nicht von Logo, Firmenname oder Inhalt ab:
 *   Anschriftfeld 85 × 45 mm, 20 mm vom linken und 45 mm vom oberen Blattrand (Zusatz- und Vermerkzone
 *   17,7 mm mit Rücksendeangabe, Anschriftzone 27,3 mm, Text 5 mm eingerückt), Informationsblock ab
 *   125 mm links und 50 mm oben, Falzmarken bei 105 und 210 mm, Lochmarke bei 148,5 mm.
 * - **Kompakt**: platzsparender Kopf mit kleinem Logo, Empfänger und Dokumentangaben nebeneinander;
 *   der Inhalt beginnt bei üblichen Daten nach etwa 60 mm. Keine Fenstergeometrie, keine Falzmarken.
 *
 * Dokumentspezifische Inhalte (Positionen, Spalten, Texte) liefern die jeweiligen Dienste über die
 * Bausteine section(), paragraph(), facts(), table(), totals(), image() und confirmationBlock().
 * Firmenangaben stammen ausschließlich aus den Dokumenteinstellungen; nichts ist fest hinterlegt.
 */
final class LetterheadPdf
{
    /** Punkt je Millimeter. */
    public const MM = 72 / 25.4;

    private const TEXT = '.12 .14 .17';
    /** Grautöne für kleine Beschriftungen mit ausreichendem Kontrast (etwa 6:1 bzw. 4,5:1 auf Weiß). */
    private const MUTED = '.33 .37 .42';
    private const FAINT = '.45 .49 .53';
    private const RULE = '.8 .83 .86';
    private const WARNING = '.7 .16 .1';

    /** Zentrale Abstände in Punkt (über Überschriften stets größer als darunter). */
    private const SPACE_SECTION_BEFORE = 20.0;
    private const SPACE_SECTION_AFTER = 11.0;
    private const SPACE_BLOCK = 8.0;
    /** Höchstens dieser Anteil einer Seite bleibt frei, um einen Block zusammenzuhalten (5.7.2.1). */
    private const KEEP_WASTE = .3;
    /** Höchstens so viele Punkte darf ein kurzer Block in den vorangehenden Blockabstand rücken (RC-068). */
    private const SQUEEZE_MAX = 4.0;
    /** Sicherheitsreserve dynamisch bemessener Beschriftungsspalten (Rundung, Unterschneidung), Punkt. */
    private const LABEL_RESERVE = 2.0;

    /** Grundschrift in Punkt: Standard und zulässiger Bereich (kleinere frühere Werte werden angehoben). */
    public const BASE_FONT_DEFAULT = 9.0;
    public const BASE_FONT_MIN = 9.0;
    public const BASE_FONT_MAX = 10.5;
    /** Fußzeile und Seitenzahl. */
    private const FOOTER_SIZE = 7.5;

    private SimplePdf $pdf;
    private string $template;
    private string $footerMode;
    private string $accent;
    private float $left;
    private float $right;
    private float $bottom;
    private float $followTop;
    private float $font;
    private float $y = 0;
    private float $sectionTopSpacing = 0;
    private string $documentLabel = '';
    private string $reference = '';
    private string $recipientName = '';
    /** Projektüberschrift unter der Dokumentart (für das Vermeiden doppelter Angaben in facts()). */
    private string $subtitle = '';
    private bool $addressOverflow = false;
    /** Beginn des Inhalts auf Seite 1 (keine Abstände vor einer ersten Überschrift). */
    private float $contentStart = -1;
    /** @var array<string,mixed>|null vorab gesetzte Fußzeile (RC-045) */
    private ?array $footer = null;
    /** @var array{keep:float,start:float}|null letzte Empfehlung von tableKeep() (Rückfall in section()) */
    private ?array $tableKeepHint = null;
    /** @var (callable():void)|null Wiederholter Tabellenkopf nach Seitenumbruch */
    private $repeatHeader = null;

    /**
     * @param array<string,mixed> $settings Dokumenteinstellungen
     * @param string $documentType Dokumentart aus PdfTemplates::TYPES (bestimmt Standardvorlage und Fußzeile)
     * @param string|null $template einmalige Auswahl (classic|compact); null = Einstellung bzw. Standard
     */
    public function __construct(private readonly array $settings, ?string $watermark = null, string $documentType = '', ?string $template = null)
    {
        $this->pdf = new SimplePdf($watermark, PdfFont::fromSetting($settings['pdfFont'] ?? null));
        $this->template = PdfTemplates::resolve($settings, $documentType, $template);
        $this->footerMode = PdfTemplates::footer($documentType);
        $this->accent = self::color((string) ($settings['accentColor'] ?? '#155a8a'));
        $this->font = self::baseFontSize($settings['baseFontSize'] ?? null);
        if ($this->classic()) {
            // DIN 5008: linker Rand 25 mm, rechter Rand mindestens 20 mm.
            $this->left = 25 * self::MM;
            $this->right = SimplePdf::WIDTH - 20 * self::MM;
        } else {
            $this->left = 18 * self::MM;
            $this->right = SimplePdf::WIDTH - 18 * self::MM;
        }
        $this->bottom = $this->footerHeight();
        $this->followTop = self::top(25);
        $this->pdf->finalizePages(fn (int $page, int $total) => $this->finishPage($page, $total));
    }

    public function template(): string
    {
        return $this->template;
    }

    /** Grundschrift aus der Einstellung, auf den lesbaren Bereich begrenzt und auf 0,5 pt gerundet. */
    public static function baseFontSize(mixed $value): float
    {
        $size = is_numeric($value) ? (float) $value : self::BASE_FONT_DEFAULT;
        return max(self::BASE_FONT_MIN, min(self::BASE_FONT_MAX, round($size * 2) / 2));
    }

    /** true, wenn die Empfängeranschrift nicht vollständig in das Anschriftfeld passte (nur Klassisch). */
    public function addressOverflow(): bool
    {
        return $this->addressOverflow;
    }

    /** Zusätzlicher Abstand oberhalb aller folgenden Abschnittsüberschriften. */
    public function sectionTopSpacing(float $spacing): void
    {
        $this->sectionTopSpacing = max(0, $spacing);
    }

    /** Dokumentbezug im Kopf der Folgeseiten (Standard: erster Wert der Dokumentangaben). */
    public function reference(string $reference): void
    {
        $this->reference = trim($reference);
    }

    /**
     * Erste Seite mit Empfänger, Dokumentangaben und Dokumenttitel.
     *
     * @param list<string> $recipient Empfängerzeilen (erste Zeile = Name, fett)
     * @param list<array{0:string,1:string}> $meta Beschriftung und Wert (leere Werte entfallen)
     */
    public function begin(string $documentLabel, string $subtitle, array $recipient, array $meta): void
    {
        $recipient = array_values(array_filter(array_map('trim', $recipient), static fn (string $line): bool => $line !== ''));
        $meta = array_values(array_filter($meta, static fn (array $pair): bool => trim((string) $pair[1]) !== ''));
        $this->documentLabel = $documentLabel;
        $this->subtitle = trim($subtitle);
        $this->recipientName = $recipient[0] ?? '';
        if ($this->reference === '' && $meta !== []) {
            $this->reference = trim((string) $meta[0][1]);
        }
        $this->pdf->metadata(trim($documentLabel . ' ' . $this->reference), $this->company());
        $this->classic() ? $this->beginClassic($documentLabel, $subtitle, $recipient, $meta) : $this->beginCompact($documentLabel, $subtitle, $recipient, $meta);
        $this->contentStart = $this->y;
    }

    /** Abschnittsüberschrift; bleibt mit mindestens etwas Folgeinhalt auf derselben Seite. */
    public function section(string $title, float $keepWithNext = 40): void
    {
        $this->repeatHeader = null;
        $size = $this->font + 2.5;
        $before = self::SPACE_SECTION_BEFORE + $this->sectionTopSpacing;
        // Der Abstand gehört in die Platzberechnung: keine Überschrift allein am Seitenende.
        $hint = $this->tableKeepHint;
        $this->tableKeepHint = null;
        if ($hint !== null && $keepWithNext >= $hint['keep'] && !$this->fits($before + $size + self::SPACE_SECTION_AFTER + $keepWithNext)
            && $this->remaining() > $this->contentHeight() * self::KEEP_WASTE) {
            // RC-046/060: Passt die ganze kurze Tabelle knapp nicht mehr, beginnt sie hier (Kopf, führende Titel und
            // erste Position) statt eine große Fläche frei zu lassen.
            $keepWithNext = $hint['start'] + ($keepWithNext - $hint['keep']);
        }
        $this->ensure($before + $size + self::SPACE_SECTION_AFTER + $keepWithNext);
        if (!$this->atPageTop()) {
            $this->y -= $before;
        }
        $lines = $this->lines($title, $this->width(), $size, true);
        foreach ($lines as $index => $line) {
            $this->pdf->text($this->left, $this->y, $size, $line, true, $this->accent);
            if ($index < count($lines) - 1) {
                $this->y -= $size * 1.25;
            }
        }
        $this->y -= 4.5;
        $this->pdf->rule($this->left, $this->y, $this->right, $this->y, .5, self::RULE);
        $this->y -= self::SPACE_SECTION_AFTER + $this->font * .3;
    }

    /** Mehrzeiliger Text mit Umbruch nach tatsächlicher Breite; Seitenumbrüche zeilenweise. */
    public function paragraph(string $text, ?float $size = null, bool $bold = false, string $color = '0 0 0', int $width = 105): void
    {
        $size ??= $this->font + 1;
        $color = $color === '0 0 0' ? self::TEXT : $color;
        $pitch = $size * 1.34;
        $lines = $this->lines($text, $this->width(), $size, $bold);
        // RC-046: Kurze Absätze (bis vier Zeilen) nicht trennen – keine einzelne Zeile allein auf der Folgeseite.
        // Unter der Grundlinie der letzten Zeile wird nur die Unterlänge benötigt, kein voller Zeilenabstand.
        $descent = $size * .3;
        if (count($lines) <= 4) {
            $need = (count($lines) - 1) * $pitch + $descent;
            // RC-068: Fehlen nur wenige Punkte, rückt der Absatz kontrolliert in den Abstand zum vorherigen Block
            // (jeder Block endet mit mindestens 4 pt Abstand), statt allein auf eine Folgeseite zu wandern.
            $short = $need - ($this->y - $this->bottom);
            if ($short > 0 && $short <= self::SQUEEZE_MAX && !$this->atPageTop()) {
                $this->y += $short + .05;
            }
            $this->ensure($need);
        }
        foreach ($lines as $line) {
            $this->ensure($descent);
            if ($line !== '') {
                $this->pdf->text($this->left, $this->y, $size, $line, $bold, $color);
            }
            $this->y -= $pitch;
        }
        $this->y -= self::SPACE_BLOCK - 2;
    }

    /**
     * Aufzählung mit einheitlichem Zeichen und hängendem Einzug mehrzeiliger Einträge (RC-058); kurze Einträge
     * werden nicht über Seiten getrennt.
     *
     * @param list<string> $items
     */
    public function bulletList(array $items, ?float $size = null): void
    {
        $size ??= $this->font + 1;
        $pitch = $size * 1.34;
        $indent = 4 * self::MM;
        foreach ($items as $item) {
            $lines = $this->lines($item, $this->width() - $indent, $size);
            $this->ensure(min(count($lines), 4) * $pitch);
            foreach ($lines as $index => $line) {
                $this->ensure($pitch);
                if ($index === 0) {
                    $this->pdf->text($this->left, $this->y, $size, '•', false, self::MUTED);
                }
                $this->pdf->text($this->left + $indent, $this->y, $size, $line, false, self::TEXT);
                $this->y -= $pitch;
            }
            $this->y -= 2;
        }
        $this->y -= self::SPACE_BLOCK - 4;
    }

    /**
     * @param list<array{0:string,1:string}> $pairs Beschriftung und Wert (leere Werte entfallen)
     * @param bool $skipRepeated Angaben auslassen, die die Projektüberschrift bereits vollständig enthält
     */
    public function facts(array $pairs, bool $skipRepeated = false): void
    {
        // Beschriftungsspalte so breit wie die längste vorhandene Beschriftung des Blocks (gemessen in der Schrift
        // und Größe des Dokuments) plus kleiner Sicherheitsreserve, dann 4 mm bis zum Wert (Phase 5.7.4);
        // höchstens 40 % des Satzspiegels, längere Beschriftungen brechen um. Angaben, die die Projektüberschrift
        // bereits vollständig enthält, entfallen auf Wunsch des Aufrufers (keine doppelte Auftragsbezeichnung).
        $pairs = array_values(array_filter($pairs, fn (array $pair): bool => trim((string) $pair[1]) !== '' && !($skipRepeated && $this->repeatsSubtitle((string) $pair[1]))));
        $labelMax = .4 * $this->width();
        $labelWidth = 0.0;
        foreach ($pairs as [$label, $value]) {
            if (trim($value) !== '') {
                $labelWidth = max($labelWidth, min($labelMax, $this->pdf->measure($label, $this->font - 1, false)));
            }
        }
        $labelColumn = $labelWidth + self::LABEL_RESERVE;
        $labelWidth = $labelColumn + 4 * self::MM;
        $pitch = $this->font * 1.36;
        foreach ($pairs as [$label, $value]) {
            if (trim($value) === '') {
                continue;
            }
            $lines = $this->lines($value, $this->width() - $labelWidth, $this->font);
            // Nur überlange Beschriftungen umbrechen (sonst bliebe ein Wort bei exakt passender Breite nicht ganz).
            $labels = $this->pdf->measure($label, $this->font - 1, false) <= $labelColumn ? [$label] : ($this->wordWrap($label, $labelColumn, $this->font - 1) ?: ['']);
            $count = max(count($lines), count($labels));
            $this->ensure($pitch * $count);
            for ($index = 0; $index < $count; $index++) {
                if (isset($labels[$index])) {
                    $this->pdf->text($this->left, $this->y, $this->font - 1, $labels[$index], false, self::MUTED);
                }
                if (isset($lines[$index])) {
                    $this->pdf->text($this->left + $labelWidth, $this->y, $this->font, $lines[$index], false, self::TEXT);
                }
                $this->y -= $pitch;
            }
            $this->y -= 1;
        }
        $this->y -= self::SPACE_BLOCK - 2;
    }

    /** Wert ist bereits vollständig Teil der Projektüberschrift (nur längere Angaben, keine zufälligen Treffer). */
    private function repeatsSubtitle(string $value): bool
    {
        $value = trim($value);
        return $this->subtitle !== '' && mb_strlen($value) >= 8 && str_contains($this->subtitle, $value);
    }

    /**
     * Tabelle mit Spaltenkopf, der nach jedem Seitenumbruch wiederholt wird. Spaltenbreiten werden
     * proportional auf den Satzspiegel der Vorlage verteilt. Spalten mit „wrap“ brechen nach Breite um,
     * andere bleiben einzeilig (Beträge werden nie getrennt). Zeilen bleiben zusammen; Zeilen, die höher
     * als eine Seite sind, werden zeilenweise umbrochen.
     *
     * Mit $keepLastWith bleibt die letzte Zeile mit dem folgenden Inhalt dieser Höhe (z. B. dem Summenblock)
     * auf einer Seite: Ein Summenblock steht dadurch nie allein auf einer Folgeseite. Ist die letzte Zeile
     * eine fette Summenzeile, wandert die Zeile davor mit (keine Summe ohne zugehörige Position).
     *
     * @param list<array{label:string,width:float,align?:string,wrap?:int}> $columns
     * Zeilen mit `detail` zeigen unter dem Text der ersten umbrechenden Spalte eine ausführliche
     * Beschreibung (regulär, etwas kleiner, gedämpft, mit kleinem Abstand); `strong` hebt den Kurztext
     * dieser Spalte fett hervor. Titelzeilen (fett, mit Nummer in Spalte 1) halten kurze Gruppen bis zum
     * nächsten Titel gleicher Ebene auf einer Seite zusammen.
     *
     * @param list<array{cells:list<string>,bold?:bool,muted?:bool,indent?:int,strong?:bool,detail?:string}> $rows
     */
    public function table(array $columns, array $rows, float $keepLastWith = 0): void
    {
        [$columns, $rows] = $this->withoutEmptyOptional($columns, $rows);
        $columns = $this->scaleColumns($columns, $rows);
        $size = $this->font;
        $pitch = $size * 1.28;
        $count = count($columns);
        $header = function () use ($columns, $count): void {
            // Spaltenüberschriften nie abschneiden: Reicht die Breite nicht, höchstens zweizeilig und unten bündig.
            $size = $this->headerSize();
            $labels = $this->headerLines($columns);
            $rows = max(array_map('count', $labels));
            $x = $this->left;
            foreach ($columns as $index => $column) {
                $offset = $rows - count($labels[$index]);
                foreach ($labels[$index] as $line => $label) {
                    $this->cell($x, $column, $index, $count, $label, $size, true, self::MUTED, $this->y - ($offset + $line) * $size * 1.15);
                }
                $x += $column['width'];
            }
            $this->y -= ($rows - 1) * $size * 1.15 + 4;
            $this->pdf->rule($this->left, $this->y, $this->right, $this->y, .8, $this->accent);
            $this->y -= $this->font * .87 + 5.5;
        };
        $this->ensure(30 + $this->rowHeight($columns, $rows[0] ?? ['cells' => []], $pitch));
        $header();
        $this->repeatHeader = $header;
        // Zusammenhalten am Tabellenende: ab welcher Zeile welche Resthöhe mit auf die Seite muss.
        // Nach der eigenen Zeilenhöhe folgen noch Trennlinie, Zeilenabstand und Blockabstand der Tabelle.
        $after = $size * .85 + 3.9 + self::SPACE_BLOCK - 4;
        $keepFrom = count($rows) - 1;
        $keepRest = $keepLastWith + $after;
        if ($keepLastWith > 0 && count($rows) > 1 && ($rows[$keepFrom]['bold'] ?? false)) {
            $keepRest += $this->rowAdvance($columns, $rows[$keepFrom], $pitch, false);
            $keepFrom--;
        }
        $keepLimit = $this->contentHeight() * .45;
        foreach ($rows as $rowIndex => $row) {
            // Kurze Titelgruppe vollständig auf die nächste Seite, statt sie zu trennen.
            if ($this->isTitleRow($row)) {
                $group = 0.0;
                for ($following = $rowIndex; $following < count($rows); $following++) {
                    if ($following > $rowIndex && $this->isTitleRow($rows[$following]) && (int) ($rows[$following]['indent'] ?? 0) <= (int) ($row['indent'] ?? 0)) {
                        break;
                    }
                    $group += $this->rowAdvance($columns, $rows[$following], $pitch, $following === 0);
                }
                // Nach der letzten Zeile genügt ihre eigene Höhe (kein Abstand zur nächsten Zeile).
                $group -= $size * .85 + 3.9;
                // Nur verschieben, wenn dabei wenig Platz frei bliebe; sonst die Gruppe hier beginnen und
                // den Titel wenigstens mit der folgenden Zeile zusammenhalten (5.7.2.1).
                if ($group <= $keepLimit && ($this->fits($group) || $this->remaining() <= $this->contentHeight() * self::KEEP_WASTE)) {
                    $this->ensure($group);
                } elseif (isset($rows[$rowIndex + 1])) {
                    $this->ensure($this->rowAdvance($columns, $row, $pitch, $rowIndex === 0) + $this->rowAdvance($columns, $rows[$rowIndex + 1], $pitch, false) - ($size * .85 + 3.9));
                }
            }
            $detailFrom = null;
            $wrapped = $this->wrapRow($columns, $row, $detailFrom);
            $lines = max(array_map('count', $wrapped));
            $bold = (bool) ($row['bold'] ?? false);
            $indent = min((int) ($row['indent'] ?? 0), 4);
            $color = ($row['muted'] ?? false) ? self::MUTED : self::TEXT;
            $lead = $bold && $rowIndex > 0 ? 2.0 : 0.0;
            $gap = $detailFrom !== null ? 2.5 : 0.0;
            $height = $lead + $gap + ($lines - 1) * $pitch + $size * .15 + 4.1;
            if ($height <= $this->contentHeight() - 30) {
                $rest = $rowIndex === $keepFrom ? $keepRest : ($rowIndex > $keepFrom ? $keepLastWith + $after : 0.0);
                $tail = $keepLastWith > 0 && $height + $rest <= $this->contentHeight() - 30 ? $rest : 0.0;
                $this->ensure($height + $tail);
                $this->y -= $lead;
                $last = $this->y;
                for ($line = 0; $line < $lines; $line++) {
                    if ($line === $detailFrom) {
                        $this->y -= $gap;
                    }
                    $last = $this->y;
                    $this->drawRowLine($columns, $wrapped, $line, $bold, $color, $size, $indent, $row, $detailFrom);
                    $this->y -= $pitch;
                }
            } else {
                // Sehr lange Zeilen kontrolliert über Seiten fortsetzen (Kopf wird wiederholt).
                $last = $this->y;
                for ($line = 0; $line < $lines; $line++) {
                    if ($line === $detailFrom) {
                        $this->y -= $gap;
                    }
                    $this->ensure($size * .15 + 4.1);
                    $last = $this->y;
                    $this->drawRowLine($columns, $wrapped, $line, $bold, $color, $size, $indent, $row, $detailFrom);
                    $this->y -= $pitch;
                }
            }
            $ruleY = $last - ($size * .15 + 4.0);
            $this->pdf->rule($this->left, $ruleY, $this->right, $ruleY, .35, self::RULE);
            $this->y = $ruleY - ($size * .87 + 4.0);
        }
        $this->repeatHeader = null;
        $this->y -= self::SPACE_BLOCK - 4;
    }

    /**
     * Summenblock rechtsbündig; bleibt zusammen. Beschriftungen werden nie gekürzt: Sie nutzen die Breite
     * bis zum Betrag und brechen bei Bedarf um (Belegnummern und Datumsangaben bleiben vollständig).
     *
     * @param list<array{0:string,1:string,2?:string}> $rows Beschriftung, Betrag, Art (normal|muted|subtotal|total)
     */
    public function totals(array $rows, float $widthMm = 88): void
    {
        $width = min($this->width(), $widthMm * self::MM);
        $x = $this->right - $width;
        $this->ensure($this->totalsHeight($rows, $widthMm));
        $this->y -= 4;
        foreach ($rows as $row) {
            [$label, $value] = $row;
            $kind = $row[2] ?? 'normal';
            $total = $kind === 'total';
            $bold = $total || $kind === 'subtotal';
            $size = $total ? $this->font + 2.5 : $this->font + .5;
            $color = $kind === 'muted' ? self::MUTED : self::TEXT;
            $pitch = $size * ($total ? 1.25 : 1.3);
            if ($total) {
                $this->y -= 3;
                $this->pdf->rule($x, $this->y + $this->font + 3, $this->right, $this->y + $this->font + 3, .9, $this->accent);
                $this->y -= 5;
            }
            $lines = $this->totalsLabel($label, $value, $width, $size, $bold);
            $this->pdf->textRight($this->right, $this->y, $size, $value, $bold, $total ? $this->accent : $color);
            foreach ($lines as $index => $line) {
                if ($index > 0) {
                    $this->y -= $pitch;
                }
                $this->pdf->text($x, $this->y, $size, $line, $bold, $total ? self::TEXT : $color);
            }
            $this->y -= $size * ($total ? 1.5 : 1.6);
        }
        $this->y -= self::SPACE_BLOCK;
    }

    /**
     * Einzelne Summenzeile direkt unter der letzten Tabelle (Phase 5.7.4), statt eines Abschnitts
     * „Zusammenfassung“ mit nur einer Zeile: dezente Trennlinie, Beschriftung und Betrag (fett, Akzentfarbe)
     * rechtsbündig an der Betragsspalte. Mit table(…, sumLineHeight()) bleibt sie bei der letzten Position.
     */
    public function sumLine(string $label, string $value): void
    {
        $size = $this->font + 2.5;
        if (!$this->atPageTop()) {
            // Blockabstand der Tabelle zurücknehmen: Die Summe gehört zur Tabelle.
            $this->y += self::SPACE_BLOCK - 4;
        }
        $this->ensure($this->sumLineHeight());
        $ruleY = $this->y + $this->font * .87 + 4.0;
        $this->pdf->rule($this->left, $ruleY, $this->right, $ruleY, .7, self::MUTED);
        $this->y -= 3;
        $valueWidth = $this->pdf->measure($value, $size, true);
        $lines = $this->lines($label, max(40 * self::MM, $this->width() - $valueWidth - 6 * self::MM), $size, true) ?: [''];
        $this->pdf->textRight($this->right, $this->y, $size, $value, true, $this->accent);
        foreach ($lines as $index => $line) {
            if ($index > 0) {
                $this->y -= $size * 1.25;
            }
            $this->pdf->textRight($this->right - $valueWidth - 6 * self::MM, $this->y, $size, $line, true, self::TEXT);
        }
        // Kompakter Abschluss: der folgende Abschnitt bringt seinen eigenen Abstand mit.
        $this->y -= $size * 1.2;
    }

    /** Höhe einer Abschnittsüberschrift einschließlich Abstand davor und danach (für Zusammenhalte-Reserven). */
    public function sectionHeight(): float
    {
        return self::SPACE_SECTION_BEFORE + $this->font + 2.5 + self::SPACE_SECTION_AFTER;
    }

    public function sumLineHeight(): float
    {
        return ($this->font + 2.5) * 1.5 + 6;
    }

    /**
     * Platzbedarf des Summenblocks (für das Zusammenhalten mit der letzten Tabellenzeile).
     *
     * @param list<array{0:string,1:string,2?:string}> $rows
     */
    public function totalsHeight(array $rows, float $widthMm = 88): float
    {
        $width = min($this->width(), $widthMm * self::MM);
        $height = 10.0;
        foreach ($rows as $row) {
            $total = ($row[2] ?? 'normal') === 'total';
            $bold = $total || ($row[2] ?? 'normal') === 'subtotal';
            $size = $total ? $this->font + 2.5 : $this->font + .5;
            $extra = (count($this->totalsLabel((string) $row[0], (string) $row[1], $width, $size, $bold)) - 1) * $size * ($total ? 1.25 : 1.3);
            $height += ($total ? 8 + $size * 1.5 : $size * 1.6) + $extra;
        }
        return $height;
    }

    /** @return list<string> Beschriftung, umbrochen auf die Breite links vom Betrag */
    private function totalsLabel(string $label, string $value, float $width, float $size, bool $bold): array
    {
        $available = max($width * .4, $width - $this->pdf->measure($value, $size, $bold) - 4 * self::MM);
        return $this->lines($label, $available, $size, $bold) ?: [''];
    }

    /**
     * Platzbedarf, den eine Abschnittsüberschrift für die folgende Tabelle reservieren soll: die ganze Tabelle,
     * wenn sie kurz ist (höchstens 45 % einer Seite) und dafür nicht mehr als 30 % der aktuellen Seite frei
     * blieben; sonst Kopf, führende Titel und die erste Position.
     *
     * @param list<array{label:string,width:float,align?:string,wrap?:int}> $columns
     * @param list<array<string,mixed>> $rows
     */
    public function tableKeep(array $columns, array $rows, float $minimum = 40): float
    {
        [$columns, $rows] = $this->withoutEmptyOptional($columns, $rows);
        $columns = $this->scaleColumns($columns, $rows);
        $pitch = $this->font * 1.28;
        $height = $this->headerSize() + 4 + $this->font * .87 + 5.5 - ($this->font * .85 + 3.0)
            + (max(array_map('count', $this->headerLines($columns))) - 1) * $this->headerSize() * 1.15;
        $start = null;
        foreach ($rows as $index => $row) {
            $height += $this->rowAdvance($columns, $row, $pitch, $index === 0);
            // Anfang der Tabelle: Kopf, führende Titel und die erste Position.
            if ($start === null && !$this->isTitleRow($row)) {
                $start = $height;
            }
        }
        $start = max($start ?? $height, $minimum);
        if ($height > $this->contentHeight() * .45) {
            return $start;
        }
        // Kurze Tabelle zusammenhalten – aber nicht, wenn dafür ein großer Teil der Seite leer bliebe.
        $available = $this->remaining() - (self::SPACE_SECTION_BEFORE + $this->sectionTopSpacing + $this->font + 2.5 + self::SPACE_SECTION_AFTER);
        $keep = $height <= $available || $available <= $this->contentHeight() * self::KEEP_WASTE ? max($height, $minimum) : $start;
        $this->tableKeepHint = ['keep' => $keep, 'start' => $start];
        return $keep;
    }

    /** Verbleibende Höhe bis zum Fußbereich der aktuellen Seite. */
    public function remaining(): float
    {
        return $this->y - $this->bottom;
    }

    private function fits(float $height): bool
    {
        return $this->y - $height >= $this->bottom;
    }

    /** Schriftgröße der Tabellenköpfe. */
    public function headerSize(): float
    {
        return $this->font - .75;
    }

        /**
     * RC-075: Platzbedarf der ersten Fotozeile (Rahmen, Bild, Bildunterschrift, Hinweis), damit die Überschrift
     * „Fotos“ nie allein am Seitenende steht, auch bei mehrzeiligen Dateinamen.
     *
     * @param list<array{data:?string,caption:string,note?:string}> $photos
     */
    public function photoGridKeep(array $photos): float
    {
        return $photos === [] ? 0.0 : $this->photoRowHeight(array_slice($photos, 0, 2)) + 10;
    }

    /** @param list<array{data:?string,caption:string,note?:string}> $row */
    private function photoRowHeight(array $row): float
    {
        $cell = ($this->width() - 12.0) / 2;
        $caption = $this->font - .5;
        $textHeight = 0.0;
        foreach ($row as $photo) {
            $lines = count($this->lines($photo['caption'], $cell - 10.0, $caption, true)) + (($photo['note'] ?? '') !== '' ? 1 : 0);
            $textHeight = max($textHeight, $lines * $caption * 1.3);
        }
        return 5.0 + 150.0 + 5.0 + $textHeight + 5.0;
    }

/**
     * Fotos als zweispaltiges Raster: je Foto ein Rahmen mit proportional eingepasstem Bild (höchstens
     * 150 pt hoch), darunter Titel und optional ein Hinweis. Nicht lesbare Bilder erscheinen als Platzhalter
     * im Rahmen. Eine Zeile wandert als Ganzes auf die Folgeseite.
     *
     * @param list<array{data:?string,caption:string,note?:string}> $photos
     * @return list<string> Titel der nicht darstellbaren Bilder
     */
    public function photoGrid(array $photos): array
    {
        $gap = 12.0;
        $cell = ($this->width() - $gap) / 2;
        $imageHeight = 150.0;
        $pad = 5.0;
        $caption = $this->font - .5;
        $failed = [];
        foreach (array_chunk($photos, 2) as $row) {
            $height = $this->photoRowHeight($row);
            $this->ensure($height + 10);
            $top = $this->y;
            foreach ($row as $index => $photo) {
                $x = $this->left + $index * ($cell + $gap);
                $bottom = $top - $height;
                foreach ([[$x, $top, $x + $cell, $top], [$x, $bottom, $x + $cell, $bottom], [$x, $top, $x, $bottom], [$x + $cell, $top, $x + $cell, $bottom]] as [$x1, $y1, $x2, $y2]) {
                    $this->pdf->rule($x1, $y1, $x2, $y2, .6, self::RULE);
                }
                $placed = $photo['data'] !== null ? $this->pdf->imageContained($photo['data'], $x + $pad, $top - $pad - $imageHeight, $cell - 2 * $pad, $imageHeight) : null;
                if ($placed === null) {
                    $failed[] = $photo['caption'];
                    $this->pdf->text($x + $pad, $top - $pad - $imageHeight / 2, $this->font - 1, 'Bilddatei nicht verfügbar', false, self::MUTED);
                }
                $y = $top - 2 * $pad - $imageHeight - $caption;
                foreach ($this->lines($photo['caption'], $cell - 2 * $pad, $caption, true) as $line) {
                    $this->pdf->text($x + $pad, $y, $caption, $line, true, self::TEXT);
                    $y -= $caption * 1.3;
                }
                if (($photo['note'] ?? '') !== '') {
                    $this->pdf->text($x + $pad, $y, $caption - .5, (string) $photo['note'], false, self::MUTED);
                }
            }
            $this->y = $top - $height - 10;
        }
        return $failed;
    }

    /** JPEG- oder PNG-Bild proportional eingepasst (Originaldaten bleiben unverändert). */
    public function image(string $jpeg, float $maxWidth, float $maxHeight, string $caption = ''): bool
    {
        $this->ensure($maxHeight + ($caption !== '' ? 16 : 6));
        $placed = $this->pdf->imageContained($jpeg, $this->left, $this->y - $maxHeight, min($maxWidth, $this->width()), $maxHeight);
        if ($placed === null) {
            return false;
        }
        $this->y -= $maxHeight + 4;
        if ($caption !== '') {
            foreach ($this->lines($caption, $this->width(), $this->font - 1) as $line) {
                $this->pdf->text($this->left, $this->y - 6, $this->font - 1, $line, false, self::MUTED);
                $this->y -= ($this->font - 1) * 1.3;
            }
            $this->y -= 14 - ($this->font - 1) * 1.3;
        }
        $this->y -= 6;
        return true;
    }

    /**
     * Bestätigungsbereich: entweder gespeicherte Unterschrift mit Angaben oder leere Felder für eine
     * handschriftliche Unterschrift. Text, Unterschrift, Name, Zeitpunkt, Hinweis und Prüfsumme bilden einen
     * Block: Er wird vorab vollständig vermessen und wandert bei Platzmangel als Ganzes auf die Folgeseite
     * (Phase 5.7.4; nie eine Seite nur mit der Prüfsumme).
     *
     * @param list<string> $statement Bestätigungstext
     * @param array{signature?:?string,name?:string,date?:string,note?:string,checksum?:string,checksumLabel?:string} $confirmation
     */
    public function confirmationBlock(array $statement, array $confirmation): void
    {
        $this->repeatHeader = null;
        $width = $this->width();
        $pitch = $this->font * 1.34;
        $height = 0.0;
        foreach ($statement as $text) {
            $height += count($this->lines($text, $width, $this->font)) * $pitch + self::SPACE_BLOCK - 2;
        }
        $note = trim((string) ($confirmation['note'] ?? ''));
        // RC-072: Eine angekündigte, aber fehlende oder nicht lesbare Unterschriftsgrafik wird offen benannt.
        $signature = $confirmation['signature'] ?? null;
        $size = is_string($signature) && $signature !== '' ? @getimagesizefromstring($signature) : false;
        $drawable = is_array($size) && $size[0] > 0 && $size[1] > 0 && in_array($size[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true);
        if (($confirmation['signatureExpected'] ?? false) === true && !$drawable) {
            $note = trim($note . ' Die Unterschriftsgrafik ist nicht darstellbar; maßgeblich ist der gespeicherte Bestätigungsnachweis.');
        }
        $noteSize = $this->font - .5;
        $height += 6 + 76 + 22;
        if ($note !== '') {
            $height += count($this->lines($note, $width, $noteSize)) * $noteSize * 1.34 + self::SPACE_BLOCK - 2;
        }
        $checksum = (string) ($confirmation['checksum'] ?? '');
        $checksumSize = 7.5; // RC-056: besser lesbar; Beschriftung und Hashwert bei Bedarf in getrennten Zeilen
        $checksumLines = $checksum !== '' ? $this->checksumLines((string) ($confirmation['checksumLabel'] ?? 'Prüfsumme (SHA-256)'), $checksum, $checksumSize) : [];
        $height += $checksumLines !== [] ? 4 + count($checksumLines) * $checksumSize * 1.35 : 0;
        $this->section('Bestätigung durch den Kunden', $height);
        foreach ($statement as $text) {
            $this->paragraph($text, $this->font, false, '0 0 0');
        }
        $this->y -= 6;
        $lineY = $this->y - 76;
        $half = ($width - 24) / 2;
        $nameX = $this->left + $half + 24;
        if ($drawable && $this->pdf->imageContained((string) $signature, $this->left + 6, $lineY + 6, $half - 12, 64) === null) {
            $this->pdf->text($this->left + 6, $lineY + 6, $this->font - 1, 'Unterschriftsgrafik nicht darstellbar', false, self::MUTED);
        }
        $this->pdf->rule($this->left, $lineY, $this->left + $half, $lineY, .6, self::MUTED);
        $this->pdf->rule($nameX, $lineY, $this->right, $lineY, .6, self::MUTED);
        $this->pdf->text($this->left, $lineY - 10, $this->font - 1, 'Unterschrift Kunde', false, self::MUTED);
        $this->pdf->text($nameX, $lineY - 10, $this->font - 1, 'Name in Druckbuchstaben, Datum', false, self::MUTED);
        if (($confirmation['name'] ?? '') !== '') {
            $name = (string) $confirmation['name'];
            $nameSize = $this->font + 1.5;
            while ($nameSize > $this->font - 1 && $this->pdf->measure($name, $nameSize, true) > $half) {
                $nameSize -= .5;
            }
            foreach (array_reverse($this->lines($name, $half, $nameSize, true)) as $index => $line) {
                $this->pdf->text($nameX, $lineY + 20 + $index * $nameSize * 1.15, $nameSize, $line, true, self::TEXT);
            }
            if (($confirmation['date'] ?? '') !== '') {
                $this->pdf->text($nameX, $lineY + 7, $this->font, (string) $confirmation['date'], false, self::TEXT);
            }
        }
        $this->y = $lineY - 22;
        if ($note !== '') {
            $this->paragraph($note, $noteSize, false, self::MUTED);
        }
        // Prüfsumme vollständig, dezent, mit eindeutigem Bezug; bei Bedarf kontrolliert umbrochen.
        if ($checksumLines !== []) {
            $this->y -= 4;
            foreach ($checksumLines as $line) {
                $this->pdf->text($this->left, $this->y, $checksumSize, $line, false, self::MUTED);
                $this->y -= $checksumSize * 1.35;
            }
        }
    }

    /**
     * Beschriftung und vollständige Prüfsumme: wenn möglich in einer Zeile, sonst Beschriftung und Wert getrennt;
     * der Wert wird nur bei sehr schmalem Satzspiegel (hart, ohne Auslassung) umbrochen.
     *
     * @return list<string>
     */
    public function checksumLines(string $label, string $checksum, float $size): array
    {
        $line = $label . ': ' . $checksum;
        if ($this->pdf->measure($line, $size) <= $this->width()) {
            return [$line];
        }
        return [...$this->lines($label . ':', $this->width(), $size), ...$this->lines($checksum, $this->width(), $size)];
    }

    public function output(): string
    {
        return $this->pdf->output();
    }

    /** Sorgt für ausreichend Platz; sonst neue Seite mit Folgekopf, Fuß und ggf. wiederholtem Tabellenkopf. */
    public function ensure(float $height): void
    {
        // Oben auf einer Seite bringt ein Umbruch keinen Platz: kein leeres Blatt bei Blöcken über Seitenhöhe (RC-070).
        if ($this->y - $height >= $this->bottom || $this->atPageTop()) {
            return;
        }
        $this->newPage();
    }

    /** Erzwingt eine neue Seite (z. B. für eine Abschlussübersicht). */
    public function newPage(): void
    {
        $this->pdf->page();
        $this->decorateFollowPage();
        $this->y = $this->followTop;
        if ($this->repeatHeader !== null) {
            ($this->repeatHeader)();
        }
    }

    // --- Bausteine für dokumentspezifische Darstellungen (z. B. Angebotspositionen) ---------------

    public function pdf(): SimplePdf
    {
        return $this->pdf;
    }

    public function y(): float
    {
        return $this->y;
    }

    public function down(float $points): void
    {
        $this->y -= $points;
    }

    public function left(): float
    {
        return $this->left;
    }

    public function right(): float
    {
        return $this->right;
    }

    public function width(): float
    {
        return $this->right - $this->left;
    }

    public function fontSize(): float
    {
        return $this->font;
    }

    public function accent(): string
    {
        return $this->accent;
    }

    public function textColor(): string
    {
        return self::TEXT;
    }

    public function mutedColor(): string
    {
        return self::MUTED;
    }

    /** Nutzbare Höhe einer Folgeseite. */
    public function contentHeight(): float
    {
        return $this->followTop - $this->bottom;
    }

    /** @param (callable():void)|null $header wird nach jedem Seitenumbruch gezeichnet */
    public function repeatOnNewPage(?callable $header): void
    {
        $this->repeatHeader = $header;
    }

    /** Linie über die Satzbreite (oder ab x). */
    public function separator(float $width = .35, ?float $from = null, ?string $color = null): void
    {
        $this->pdf->rule($from ?? $this->left, $this->y, $this->right, $this->y, $width, $color ?? self::RULE);
    }

    // --- Seitenaufbau --------------------------------------------------------------------------------

    private function classic(): bool
    {
        return $this->template === PdfTemplates::CLASSIC;
    }

    /** y-Koordinate (PDF, von unten) für einen Abstand in mm von der oberen Blattkante. */
    private static function top(float $millimetres): float
    {
        return SimplePdf::HEIGHT - $millimetres * self::MM;
    }

    /**
     * @param list<string> $recipient
     * @param list<array{0:string,1:string}> $meta
     */
    private function beginClassic(string $documentLabel, string $subtitle, array $recipient, array $meta): void
    {
        if ($this->settings['showHeader'] ?? true) {
            // Briefkopf (0–45 mm): Logo oder Wortmarke rechtsbündig; ohne Einfluss auf Anschrift und Infoblock.
            $this->brand($this->right, self::top(10), 80 * self::MM, 27 * self::MM, true, 15);
        }
        $this->foldMarks();
        $this->addressField($recipient);
        // Informationsblock in der Zone ab 125 mm (DIN 5008), rechtsbündig am rechten Inhaltsrand.
        $infoBottom = $this->infoBlock(125 * self::MM, $this->right, self::top(50), $meta) - 2.2;
        // Betreff (Dokumentart) zwei Leerzeilen unter dem Anschriftfeld (98,4 mm) bzw. unter dem Infoblock.
        $this->y = min(self::top(103.5), $infoBottom - 9 * self::MM);
        $this->title($documentLabel, $subtitle);
    }

    /**
     * @param list<string> $recipient
     * @param list<array{0:string,1:string}> $meta
     */
    private function beginCompact(string $documentLabel, string $subtitle, array $recipient, array $meta): void
    {
        $headerBottom = self::top(24);
        if ($this->settings['showHeader'] ?? true) {
            $headerBottom = min($headerBottom, $this->brand($this->left, self::top(11), 52 * self::MM, 14 * self::MM, false, 12.5));
        }
        // Dokumentart rechts im Kopf (5.7.4): Grundlinie auf der Unterkante von Logo bzw. Wortmarke, damit
        // etwa 3 mm über der Trennlinie; ohne Logo und ohne Kopf gilt die Mindesthöhe des Kopfbereichs.
        $labelSize = 14.5;
        while ($labelSize > 10 && $this->pdf->measure($documentLabel, $labelSize, true) > 85 * self::MM) {
            $labelSize -= .5;
        }
        $label = $documentLabel;
        $this->pdf->textRight($this->right, $headerBottom, $labelSize, $label, true, $this->accent);
        $ruleY = $headerBottom - 3 * self::MM;
        $this->pdf->rule($this->left, $ruleY, $this->right, $ruleY, .5, self::RULE);

        $blockTop = $ruleY - 6.5 * self::MM;
        $split = $this->left + 90 * self::MM;
        // Letzte Grundlinie je Spalte: der Abstand richtet sich nach der tatsächlich tieferen Spalte.
        $recipientLast = $blockTop;
        if ($recipient !== []) {
            $y = $blockTop;
            foreach ($recipient as $index => $line) {
                $size = $index === 0 ? $this->font + 1.5 : $this->font + .5;
                foreach ($this->lines($line, $split - $this->left - 6 * self::MM, $size, $index === 0) as $part) {
                    $this->pdf->text($this->left, $y, $size, $part, $index === 0, self::TEXT);
                    $recipientLast = $y;
                    $y -= $size * 1.32;
                }
            }
        }
        $metaLast = $this->infoBlock($split, $this->right, $blockTop, $meta);
        // 5.7.4: etwa 10 mm von der letzten Zeile der Kopfangaben bis zur Grundlinie der Projektüberschrift.
        $this->y = min($recipientLast, $metaLast) - 10 * self::MM;
        if (trim($subtitle) !== '') {
            $size = $this->font + 3;
            foreach ($this->lines($subtitle, $this->width(), $size, true) as $line) {
                $this->pdf->text($this->left, $this->y, $size, $line, true, self::TEXT);
                $this->y -= $size * 1.3;
            }
            $this->y -= 7;
        }
    }

    /** Dokumentart und Bezeichnung (klassische Vorlage). */
    private function title(string $documentLabel, string $subtitle): void
    {
        $size = $this->font + 8;
        foreach ($this->lines($documentLabel, $this->width(), $size, true) as $line) {
            $this->pdf->text($this->left, $this->y, $size, $line, true, $this->accent);
            $this->y -= $size * 1.2;
        }
        if (trim($subtitle) !== '') {
            $this->y -= 1;
            $sub = $this->font + 3;
            foreach ($this->lines($subtitle, $this->width(), $sub, true) as $line) {
                $this->pdf->text($this->left, $this->y, $sub, $line, true, self::TEXT);
                $this->y -= $sub * 1.32;
            }
        }
        $this->y -= 9;
    }

    /**
     * Logo (proportional, oben ausgerichtet) oder Wortmarke aus dem Firmennamen. Kein doppelter
     * Firmenname: Mit Logo erscheint der Name nur in Rücksendeangabe und Fußzeile.
     *
     * @return float untere Kante des Elements (PDF-Koordinate)
     */
    private function brand(float $anchorX, float $topY, float $maxWidth, float $maxHeight, bool $alignRight, float $wordmarkSize, bool $tagline = true): float
    {
        $logo = $this->logoData();
        if ($logo !== null) {
            $size = @getimagesizefromstring($logo);
            if (is_array($size) && $size[0] > 0 && $size[1] > 0) {
                $dimensions = SimplePdf::containDimensions((float) $size[0], (float) $size[1], $maxWidth, $maxHeight);
                $x = $alignRight ? $anchorX - $dimensions['width'] : $anchorX;
                if ($this->pdf->image($logo, $x, $topY - $dimensions['height'], $dimensions['width'], $dimensions['height'])) {
                    return $topY - $dimensions['height'];
                }
            }
        }
        $company = $this->company();
        if ($company === '') {
            return $topY;
        }
        // Wortmarke: an die verfügbare Breite angepasst, lange Namen zweizeilig.
        $size = $wordmarkSize;
        while ($size > 9 && $this->pdf->measure($company, $size, true) > $maxWidth) {
            $size -= .5;
        }
        $lines = $this->lines($company, $maxWidth, $size, true);
        $y = $topY - $size;
        foreach ($lines as $line) {
            $alignRight ? $this->pdf->textRight($anchorX, $y, $size, $line, true, $this->accent) : $this->pdf->text($anchorX, $y, $size, $line, true, $this->accent);
            $y -= $size * 1.15;
        }
        $owner = trim((string) ($this->settings['owner'] ?? ''));
        if ($tagline && $owner !== '' && $this->footerMode === 'full') {
            foreach ($this->lines($owner, $maxWidth, 7) as $line) {
                $alignRight ? $this->pdf->textRight($anchorX, $y - 1, 7, $line, false, self::MUTED) : $this->pdf->text($anchorX, $y - 1, 7, $line, false, self::MUTED);
                $y -= 9;
            }
        }
        return $y + $size * .15;
    }

    /** Falz- und Lochmarken am linken Rand (DIN 5008 Form B). */
    private function foldMarks(): void
    {
        // Paare statt Array-Schlüssel: Gleitkommaschlüssel würden auf ganze Zahlen gekürzt (148,5 → 148).
        foreach ([[105.0, 4.0], [210.0, 4.0], [148.5, 6.0]] as [$millimetres, $length]) {
            $y = self::top($millimetres);
            $this->pdf->rule(4 * self::MM, $y, (4 + $length) * self::MM, $y, .4, self::FAINT);
        }
    }

    /**
     * Anschriftfeld 85 × 45 mm (20 mm links, 45 mm oben). Zusatz- und Vermerkzone 17,7 mm mit
     * Rücksendeangabe in der untersten Zeile, Anschriftzone 27,3 mm. Text 5 mm eingerückt, höchstens
     * 75 mm breit (Abstand zum Fensterrand). Passt die Anschrift nicht, wird sie verkleinert; reicht
     * das nicht, erscheint unterhalb des Felds ein deutlicher Hinweis.
     *
     * @param list<string> $recipient
     */
    private function addressField(array $recipient): void
    {
        $x = 25 * self::MM;
        $maxWidth = 75 * self::MM;
        $sender = implode(' · ', array_filter([$this->company(), $this->street(), $this->city()]));
        if ($sender !== '') {
            $size = 7.0;
            while ($size > 6.0 && $this->pdf->measure($sender, $size) > $maxWidth) {
                $size -= .25;
            }
            // RC-054: nie gekürzt; passt sie auch in 6 pt nicht, zwei Zeilen (Firma, Anschrift) in der Vermerkzone.
            $lines = $this->pdf->measure($sender, $size) <= $maxWidth ? [$sender]
                : [...$this->lines($this->company(), $maxWidth, $size), ...$this->lines(implode(' · ', array_filter([$this->street(), $this->city()])), $maxWidth, $size)];
            $baseline = self::top(60.6) + (count($lines) - 1) * $size * 1.2;
            foreach ($lines as $line) {
                $this->pdf->text($x, $baseline, $size, $line, false, self::MUTED);
                $baseline -= $size * 1.2;
            }
            $last = $lines[count($lines) - 1];
            $this->pdf->rule($x, self::top(60.6) - 1.6, $x + $this->pdf->measure($last, $size), self::top(60.6) - 1.6, .3, self::FAINT);
        }
        if ($recipient === []) {
            return;
        }
        $zoneTop = self::top(62.7);
        $zoneHeight = 27.3 * self::MM;
        // Schriftgröße/Zeilenabstand stufenweise: 10/12 pt (6 Zeilen), 9/10,2 pt (7), 8/9,35 pt (8 Zeilen).
        foreach ([[10.0, 12.0], [9.0, 10.2], [8.0, 9.35]] as [$size, $pitch]) {
            $lines = [];
            foreach ($recipient as $index => $line) {
                foreach ($this->lines($line, $maxWidth, $size, $index === 0) as $part) {
                    $lines[] = [$part, $index === 0];
                }
            }
            // Erste Grundlinie .95 × Schriftgröße unter der Zonenoberkante, Unterlänge .22 × Schriftgröße.
            $capacity = (int) floor(($zoneHeight - 1.17 * $size) / $pitch) + 1;
            if (count($lines) <= $capacity) {
                break;
            }
        }
        $this->addressOverflow = count($lines) > $capacity;
        $y = $zoneTop - $size * .95;
        foreach (array_slice($lines, 0, $capacity) as [$line, $bold]) {
            $this->pdf->text($x, $y, $size, $line, $bold, self::TEXT);
            $y -= $pitch;
        }
        if ($this->addressOverflow) {
            // Außerhalb des Fensters: erkennbarer Hinweis statt stillschweigend abgeschnittener Anschrift.
            $this->pdf->text($x, self::top(93.5), 7, 'Hinweis: Die Anschrift passt nicht vollständig in das Anschriftfeld (' . count($lines) . ' Zeilen). Bitte prüfen.', true, self::WARNING);
        }
    }

    /**
     * Dokumentangaben (5.7.4): rechtsbündiger Block, dessen rechte Kante mit dem rechten Inhaltsrand
     * (Tabellen, Trennlinien) fluchtet. Beschriftungen linksbündig in eigener Spalte, Werte rechtsbündig an
     * der gemeinsamen rechten Kante. Spaltenbreiten nach dem Inhalt; der Block beginnt frühestens bei $minX.
     * Lange Beschriftungen und Werte brechen um, nichts wird gekürzt.
     *
     * @param list<array{0:string,1:string}> $meta
     * @return float Grundlinie der letzten Zeile (PDF-Koordinate)
     */
    private function infoBlock(float $minX, float $right, float $topBaseline, array $meta): float
    {
        if ($meta === []) {
            return $topBaseline;
        }
        $labelSize = $this->font - 1;
        $gap = 6 * self::MM;
        $available = $right - $minX;
        $labelWidth = 0.0;
        foreach ($meta as [$label]) {
            $labelWidth = max($labelWidth, $this->pdf->measure((string) $label, $labelSize));
        }
        // Beschriftungen höchstens 45 % der Zone, aber nie schmaler als ihr längstes Wort (RC-047: keine Trennung
        // einfacher Feldbezeichnungen mitten im Wort; längere Beschriftungen brechen nur an Wortgrenzen um).
        $longestWord = 0.0;
        foreach ($meta as [$label]) {
            foreach (preg_split('/ +/', (string) $label) ?: [] as $word) {
                $longestWord = max($longestWord, $this->pdf->measure($word, $labelSize));
            }
        }
        $labelWidth = max($longestWord, min($labelWidth, $available * .45));
        $valueMax = $available - $labelWidth - $gap;
        $valueWidth = 0.0;
        foreach ($meta as [, $value]) {
            foreach ($this->lines((string) $value, $valueMax, $this->font) as $line) {
                $valueWidth = max($valueWidth, $this->pdf->measure($line, $this->font));
            }
        }
        $x = $right - $labelWidth - $gap - $valueWidth;
        $pitch = $this->font * 1.3;
        $y = $topBaseline;
        $last = $topBaseline;
        foreach ($meta as [$label, $value]) {
            $labelLines = $this->wordWrap((string) $label, $labelWidth + .5, $labelSize);
            $valueLines = $this->lines((string) $value, $valueMax, $this->font);
            foreach ($labelLines as $index => $line) {
                $this->pdf->text($x, $y - $index * $pitch, $labelSize, $line, false, self::MUTED);
            }
            foreach ($valueLines as $index => $line) {
                $this->pdf->textRight($right, $y - $index * $pitch, $this->font, $line, false, self::TEXT);
            }
            $rows = max(count($labelLines), count($valueLines), 1);
            $last = $y - ($rows - 1) * $pitch;
            $y = $last - $pitch - 2.2;
        }
        return $last;
    }

    /**
     * Kompakter Kopf der Folgeseiten (RC-051): Firmenname links, Dokumentart mit Nummer und Empfänger rechts,
     * Trennlinie. Nichts wird gekürzt: Lange Angaben brechen um; der Kopf wächst dann nach oben.
     */
    private function decorateFollowPage(): void
    {
        $pitch = 3.5 * self::MM;
        $reference = trim($this->documentLabel . ($this->reference !== '' ? ' · ' . $this->reference : ''));
        $rightMax = $this->width() * .6;
        $right = [];
        foreach ($this->lines($reference, $rightMax, $this->font - .5, true) as $line) {
            $right[] = [$line, $this->font - .5, true, self::TEXT];
        }
        foreach ($this->recipientName !== '' ? $this->lines($this->recipientName, $rightMax, $this->font - 1) : [] as $line) {
            $right[] = [$line, $this->font - 1, false, self::MUTED];
        }
        $rightWidth = 0.0;
        foreach ($right as [$line, $size, $bold]) {
            $rightWidth = max($rightWidth, $this->pdf->measure($line, $size, $bold));
        }
        $company = $this->company();
        $left = ($this->settings['showHeader'] ?? true) && $company !== ''
            ? $this->lines($company, max($this->width() * .3, $this->width() - $rightWidth - 8 * self::MM), $this->font, true)
            : [];
        $first = self::top(12.5 - max(0, max(count($left), count($right)) - 2) * 3.5);
        foreach ($left as $index => $line) {
            $this->pdf->text($this->left, $first - $index * $pitch, $this->font, $line, true, $this->accent);
        }
        foreach ($right as $index => [$line, $size, $bold, $color]) {
            $this->pdf->textRight($this->right, $first - $index * $pitch, $size, $line, $bold, $color);
        }
        $this->pdf->rule($this->left, self::top(19.5), $this->right, self::top(19.5), .5, self::RULE);
    }

    /** Vom Inhalt freizuhaltende Höhe am Seitenende (Fußzeile nach tatsächlichem Platzbedarf, Seitenzahl, Abstand). */
    private function footerHeight(): float
    {
        if (!($this->settings['showFooter'] ?? true)) {
            return 15 * self::MM;
        }
        // RC-045: Die Fußzeile wird vorab vollständig gesetzt; ihre Höhe bestimmt den Satzspiegel.
        return $this->footerLayout()['ruleY'] + ($this->footerMode === 'full' ? 6 : 5) * self::MM;
    }

    /**
     * Fußzeile ohne Kürzungen (RC-044/045). „full“: vier Gruppen (Unternehmen, Kommunikation, Register und Steuer,
     * Bank) nebeneinander, wenn sie in mindestens 7 pt passen, sonst als Raster mit zwei Gruppen je Zeile; einzelne
     * Angaben brechen dort bei Bedarf um (IBAN an Vierergruppen). „contact“: eine Zeile, sonst zwei Zeilen
     * (Unternehmen und Anschrift, Kommunikation). Die Seitenzahl erhält immer eigenen Platz.
     *
     * @return array{ruleY:float,size:float,pitch:float,blocks:list<array{x:float,y:float,lines:list<array{0:string,1:bool}>}>,pageY:float}
     */
    private function footerLayout(): array
    {
        if ($this->footer !== null) {
            return $this->footer;
        }
        $s = $this->settings;
        $width = $this->width();
        $hasFooterText = trim((string) ($s['footerText'] ?? '')) !== '';
        if ($this->footerMode === 'contact') {
            $address = trim($this->street() . ', ' . $this->city(), ', ');
            $first = array_values(array_filter([$this->company(), $address], static fn (string $value): bool => $value !== ''));
            $second = array_values(array_filter([($s['phone'] ?? '') !== '' ? 'Tel. ' . $s['phone'] : '', trim((string) ($s['email'] ?? '')), trim((string) ($s['website'] ?? ''))], static fn (string $value): bool => $value !== ''));
            $available = $width - $this->pdf->measure('Seite 99 von 99', self::FOOTER_SIZE) - 6 * self::MM;
            $size = self::FOOTER_SIZE;
            $joined = implode('  ·  ', [...$first, ...$second]);
            $lines = [];
            foreach ([self::FOOTER_SIZE, self::FOOTER_SIZE - .5] as $candidate) {
                if ($this->pdf->measure($joined, $candidate) <= $available) {
                    [$size, $lines] = [$candidate, [$joined]];
                    break;
                }
            }
            if ($lines === []) {
                foreach ([implode('  ·  ', $first), implode('  ·  ', $second)] as $line) {
                    array_push($lines, ...$this->lines($line, $available, $size));
                }
            }
            $pitch = $size * 1.3;
            $last = $hasFooterText ? 5.5 * self::MM + 9 : 9.5 * self::MM;
            $ruleY = $last + (count($lines) - 1) * $pitch + 10;
            return $this->footer = ['ruleY' => $ruleY, 'size' => $size, 'pitch' => $pitch, 'pageY' => $ruleY - 10,
                'blocks' => [['x' => $this->left, 'y' => $ruleY - 10, 'lines' => array_map(static fn (string $line): array => [$line, false], array_values(array_filter($lines, static fn (string $line): bool => $line !== '')))]]];
        }
        $groups = array_values(array_filter(array_map(
            static fn (array $lines): array => array_values(array_filter($lines, static fn ($value): bool => trim((string) $value) !== '')),
            [
                [$this->company(), $this->street(), $this->city()],
                [($s['phone'] ?? '') !== '' ? 'Tel. ' . $s['phone'] : '', (string) ($s['email'] ?? ''), (string) ($s['website'] ?? '')],
                [
                    ($s['owner'] ?? '') !== '' ? 'Inhaber: ' . $s['owner'] : '', (string) ($s['commercialRegister'] ?? ''),
                    ($s['taxNumber'] ?? '') !== '' ? 'St.-Nr. ' . $s['taxNumber'] : '', ($s['vatId'] ?? '') !== '' ? 'USt-IdNr. ' . $s['vatId'] : '',
                ],
                [(string) ($s['bankName'] ?? ''), ($s['iban'] ?? '') !== '' ? 'IBAN ' . self::ibanGroups((string) $s['iban']) : '', ($s['bic'] ?? '') !== '' ? 'BIC ' . $s['bic'] : ''],
            ],
        ), static fn (array $lines): bool => $lines !== []));
        $gap = 4 * self::MM;
        $blocks = [];
        $size = self::FOOTER_SIZE;
        $rows = [];
        foreach ([self::FOOTER_SIZE, self::FOOTER_SIZE - .5] as $candidate) {
            $natural = array_map(fn (array $lines): float => max(array_map(fn (string $line, int $index): float => $this->pdf->measure($line, $candidate, $index === 0 && $lines === $groups[0]), $lines, array_keys($lines))), $groups);
            if ($groups !== [] && array_sum($natural) + $gap * (count($groups) - 1) <= $width) {
                $size = $candidate;
                // Eine Zeile: gleichmäßige Zwischenräume, oben bündig.
                $spacing = count($groups) > 1 ? ($width - array_sum($natural)) / (count($groups) - 1) : 0;
                $x = $this->left;
                $row = [];
                foreach ($groups as $index => $lines) {
                    $row[] = ['x' => $x, 'lines' => array_map(static fn (string $line, int $lineIndex): array => [$line, $index === 0 && $lineIndex === 0], $lines, array_keys($lines))];
                    $x += $natural[$index] + $spacing;
                }
                $rows = [$row];
                break;
            }
        }
        if ($rows === [] && $groups !== []) {
            // Vier Spalten: Jede Spalte ist mindestens so breit wie ihre unteilbaren Angaben (Telefon, E-Mail, Website,
            // IBAN, BIC, Steuernummern) und das längste Wort; der Rest wird nach Bedarf verteilt. Nur Firmierung,
            // Anschrift, Inhaber, Register und Bankname brechen an Wortgrenzen um. Mehr als fünf Zeilen → Raster.
            $size = self::FOOTER_SIZE - .5;
            $unbreakable = static fn (string $line): bool => preg_match('/^(Tel\.|IBAN|BIC|St\.-Nr\.|USt-IdNr\.)|@|^www\.|^https?:/u', $line) === 1;
            $minimum = [];
            $natural = [];
            foreach ($groups as $index => $lines) {
                $minimum[$index] = 0.0;
                $natural[$index] = 0.0;
                foreach ($lines as $lineIndex => $line) {
                    $bold = $index === 0 && $lineIndex === 0;
                    $full = $this->pdf->measure((string) $line, $size, $bold);
                    $natural[$index] = max($natural[$index], $full);
                    // Die Bankverbindung (Bankname, IBAN, BIC) bleibt je Zeile zusammen.
                    $keep = $unbreakable((string) $line) || preg_grep('/^(IBAN|BIC) /', $lines) !== [];
                    $words = $keep ? [$full] : array_map(fn (string $word): float => $this->pdf->measure($word, $size, $bold), preg_split('/ +/', (string) $line) ?: ['']);
                    $minimum[$index] = max($minimum[$index], ...$words);
                }
            }
            $free = $width - $gap * (count($groups) - 1);
            $widths = $minimum;
            if (array_sum($minimum) <= $free) {
                // Restplatz schrittweise an die jeweils höchste Spalte: so wenige Fußzeilenzeilen wie möglich.
                $extra = $free - array_sum($minimum);
                $count = function (int $index, float $columnWidth) use ($groups, $size): int {
                    $total = 0;
                    foreach ($groups[$index] as $lineIndex => $line) {
                        $total += count($this->lines((string) $line, $columnWidth + .5, $size, $index === 0 && $lineIndex === 0));
                    }
                    return $total;
                };
                $step = 2.0;
                while ($extra >= $step) {
                    $heights = array_map(fn (int $index): int => $count($index, $widths[$index]), array_keys($widths));
                    $tallest = array_keys($heights, max($heights), true);
                    $grown = false;
                    foreach ($tallest as $index) {
                        if ($widths[$index] < $natural[$index]) {
                            $widths[$index] += $step;
                            $extra -= $step;
                            $grown = true;
                            break;
                        }
                    }
                    if (!$grown) {
                        break;
                    }
                }
                foreach ($widths as $index => $value) {
                    $widths[$index] = $value + $extra / count($widths);
                }
            }
            $row = [];
            $x = $this->left;
            $tall = array_sum($minimum) <= $free ? 0 : PHP_INT_MAX;
            foreach ($groups as $index => $lines) {
                $wrapped = [];
                foreach ($lines as $lineIndex => $line) {
                    $bold = $index === 0 && $lineIndex === 0;
                    foreach ($this->lines((string) $line, $widths[$index] + .5, $size, $bold) as $part) {
                        $wrapped[] = [$part, $bold];
                    }
                }
                $tall = max($tall, count($wrapped));
                $row[] = ['x' => $x, 'lines' => $wrapped];
                $x += $widths[$index] + $gap;
            }
            if ($tall <= 5) {
                $rows = [$row];
            }
        }
        if ($rows === [] && $groups !== []) {
            // Raster mit zwei Gruppen je Zeile; Angaben brechen innerhalb ihrer Spalte um, nichts wird gekürzt.
            $column = ($width - $gap) / 2;
            foreach (array_chunk($groups, 2, true) as $pair) {
                $row = [];
                foreach (array_values($pair) as $position => $lines) {
                    $wrapped = [];
                    foreach ($lines as $lineIndex => $line) {
                        $bold = $lines === $groups[0] && $lineIndex === 0;
                        foreach ($this->lines((string) $line, $column, $size, $bold) as $part) {
                            $wrapped[] = [$part, $bold];
                        }
                    }
                    $row[] = ['x' => $this->left + $position * ($column + $gap), 'lines' => $wrapped];
                }
                $rows[] = $row;
            }
        }
        $pitch = $size * 1.22;
        $rowGap = 2.5 * self::MM;
        $heights = array_map(static fn (array $row): int => max(array_map(static fn (array $block): int => count($block['lines']), $row)), $rows);
        $span = $rows === [] ? 0 : (array_sum($heights) - count($rows)) * $pitch + (count($rows) - 1) * ($rowGap + $pitch);
        $ruleY = ($hasFooterText ? 9.3 : 8.8) * self::MM + $span + 10;
        $y = $ruleY - 10;
        foreach ($rows as $index => $row) {
            foreach ($row as $block) {
                $blocks[] = ['x' => $block['x'], 'y' => $y, 'lines' => $block['lines']];
            }
            $y -= $heights[$index] * $pitch + $rowGap;
        }
        return $this->footer = ['ruleY' => $ruleY, 'size' => $size, 'pitch' => $pitch, 'pageY' => $ruleY + 6, 'blocks' => $blocks];
    }

    /** IBAN in lesbaren Vierergruppen (Umbruch nur an Gruppengrenzen). */
    private static function ibanGroups(string $iban): string
    {
        $compact = (string) preg_replace('/\s+/', '', $iban);
        return trim(chunk_split($compact, 4, ' '));
    }

    /** Fußzeile und Seitenzahl; wird bei der Ausgabe je Seite gezeichnet. */
    private function finishPage(int $page, int $total): void
    {
        $s = $this->settings;
        $pageText = $total > 1 ? 'Seite ' . $page . ' von ' . $total : '';
        if (!($s['showFooter'] ?? true)) {
            if ($pageText !== '') {
                $this->pdf->textRight($this->right, 9 * self::MM, self::FOOTER_SIZE, $pageText, false, self::MUTED);
            }
            return;
        }
        $layout = $this->footerLayout();
        $this->pdf->rule($this->left, $layout['ruleY'], $this->right, $layout['ruleY'], .4, self::RULE);
        if ($pageText !== '') {
            $this->pdf->textRight($this->right, $layout['pageY'], self::FOOTER_SIZE, $pageText, false, self::MUTED);
        }
        foreach ($layout['blocks'] as $block) {
            $y = $block['y'];
            foreach ($block['lines'] as [$line, $bold]) {
                $this->pdf->text($block['x'], $y, $layout['size'], $line, $bold, $bold ? self::TEXT : self::MUTED);
                $y -= $layout['pitch'];
            }
        }
        $footerText = trim((string) ($s['footerText'] ?? ''));
        if ($footerText !== '') {
            // Zusätzlicher Fußzeilentext (z. B. Demo-Hinweis) unter der Fußzeile, bei Bedarf verkleinert, nie gekürzt.
            $size = self::FOOTER_SIZE - .5;
            while ($size > 6 && $this->pdf->measure($footerText, $size) > $this->width()) {
                $size -= .25;
            }
            $this->pdf->text($this->left, 5.5 * self::MM, $size, $this->pdf->measure($footerText, $size) <= $this->width() ? $footerText : ($this->lines($footerText, $this->width(), $size)[0] ?? ''), false, self::FAINT);
        }
    }

    // --- Tabellenhilfen -----------------------------------------------------------------------------

    /**
     * Spalten mit `optional` entfallen, wenn keine Zeile einen Wert enthält (leer oder nur „–“); ihre Breite erhält
     * die letzte umbrechende Spalte (RC-056/057). Sobald ein Wert vorhanden ist, bleibt die Spalte erhalten.
     *
     * @param list<array<string,mixed>> $columns
     * @param list<array<string,mixed>> $rows
     * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>}
     */
    private function withoutEmptyOptional(array $columns, array $rows): array
    {
        $drop = [];
        foreach ($columns as $index => $column) {
            if (!($column['optional'] ?? false)) {
                continue;
            }
            $values = array_filter($rows, static fn (array $row): bool => !in_array(trim((string) ($row['cells'][$index] ?? '')), ['', '–', '-'], true));
            if ($values === []) {
                $drop[] = $index;
            }
        }
        if ($drop === []) {
            return [$columns, $rows];
        }
        $freed = 0.0;
        foreach ($drop as $index) {
            $freed += (float) $columns[$index]['width'];
            unset($columns[$index]);
        }
        $columns = array_values($columns);
        // Letzte umbrechende Spalte, sonst die erste linksbündige (nie eine Betrags- oder Stundenspalte).
        $target = null;
        foreach ($columns as $index => $column) {
            if (isset($column['wrap'])) {
                $target = $index;
            }
        }
        foreach ($target === null ? $columns : [] as $index => $column) {
            if (($column['align'] ?? 'left') !== 'right') {
                $target = $index;
                break;
            }
        }
        $target ??= 0;
        $columns[$target]['width'] = (float) $columns[$target]['width'] + $freed;
        $rows = array_map(static function (array $row) use ($drop): array {
            foreach ($drop as $index) {
                unset($row['cells'][$index]);
            }
            $row['cells'] = array_values($row['cells'] ?? []);
            return $row;
        }, $rows);
        return [$columns, $rows];
    }

    /**
     * @param list<array<string,mixed>> $columns
     * @return list<array<string,mixed>>
     */
    private function scaleColumns(array $columns, array $rows = []): array
    {
        $sum = array_sum(array_map(static fn (array $column): float => (float) $column['width'], $columns));
        $factor = $sum > 0 ? $this->width() / $sum : 1;
        $columns = array_map(static fn (array $column): array => ['width' => (float) $column['width'] * $factor] + $column, $columns);
        // Einzeilige Spalten (Nummern, Mengen, Beträge) werden nie gekürzt: Reicht die Breite nicht, wird sie
        // zulasten der ersten umbrechenden Spalte so weit wie nötig vergrößert (5.7.2.1).
        $flexible = null;
        foreach ($columns as $index => $column) {
            if (isset($column['wrap'])) {
                $flexible = $index;
                break;
            }
        }
        if ($flexible === null || $rows === []) {
            return $columns;
        }
        $count = count($columns);
        foreach ($columns as $index => $column) {
            if (isset($column['wrap'])) {
                continue;
            }
            // Überschrift: das längste Wort muss passen (mehrere Wörter dürfen zweizeilig stehen).
            $needed = max(array_map(fn (string $word): float => $this->pdf->measure($word, $this->headerSize(), true), preg_split('/ +/', (string) $column['label']) ?: ['']));
            foreach ($rows as $row) {
                $value = (string) ($row['cells'][$index] ?? '');
                if ($value !== '' && !($index === 0 && $this->isTitleRow($row))) {
                    $strongCell = (bool) ($row['bold'] ?? false) || ($column['strong'] ?? false);
                    $full = $this->pdf->measure($value, $this->font, $strongCell);
                    // RC-071: Segmentierte Kennungen (Artikelnummern mit Binde-, Schräg- oder Unterstrich zwischen
                    // Buchstaben/Ziffern) beanspruchen höchstens 20 % der Breite, mindestens ihr längstes Segment;
                    // sie brechen an den Trennstellen um. Beträge, Mengen und Daten sind nicht betroffen.
                    if (preg_match('/[\p{L}\d][-\/_][\p{L}\d]/u', $value) === 1 && preg_match('/\p{L}/u', $value) === 1) {
                        $segments = preg_split('/(?<=[-\/_])/u', $value) ?: [$value];
                        $longest = max(array_map(fn (string $segment): float => $this->pdf->measure($segment, $this->font, $strongCell), $segments));
                        $full = max($longest, min($full, $this->width() * .2));
                    }
                    $needed = max($needed, $full);
                }
            }
            $extra = $needed + $this->padding($index, $count) + .5 - $column['width'];
            // Die umbrechende Textspalte gibt höchstens bis auf 20 % der Breite ab (5.7.4: neunspaltige Tabellen in
            // „Klassisch“ brauchen das, damit Köpfe wie „Vereinbart“ nie gekürzt werden; sie bricht dafür öfter um).
            $spare = $columns[$flexible]['width'] - $this->width() * .2;
            if ($extra > 0 && $spare > 0) {
                $extra = min($extra, $spare);
                $columns[$index]['width'] += $extra;
                $columns[$flexible]['width'] -= $extra;
            }
        }
        return $columns;
    }

    /**
     * @param list<array<string,mixed>> $columns
     * @param array<string,mixed> $row
     * @return list<list<string>>
     */
    private function wrapRow(array $columns, array $row, ?int &$detailFrom = null): array
    {
        $wrapped = [];
        $detailFrom = null;
        $bold = (bool) ($row['bold'] ?? false);
        $textColumn = $this->textColumn($columns);
        $span = $this->spanEnd($columns, $row);
        foreach ($columns as $index => $column) {
            $value = (string) ($row['cells'][$index] ?? '');
            $indent = $index === 1 ? min((int) ($row['indent'] ?? 0), 4) * 7 : 0;
            $available = $column['width'] - $this->padding($index, count($columns)) - $indent;
            if ($index === $textColumn && $span > $textColumn) {
                // Titel- und Summenzeilen: Der Text überspannt die folgenden leeren Spalten (Phase 5.7.4).
                $width = array_sum(array_map(static fn (array $spanned): float => (float) $spanned['width'], array_slice($columns, $textColumn, $span - $textColumn + 1)));
                $available = $width - ($textColumn > 0 ? 3.0 : 0.0) - ($span < count($columns) - 1 ? 3.0 : 0.0) - $indent;
            }
            $strong = $bold || ($index === $textColumn && ($row['strong'] ?? false)) || ($column['strong'] ?? false);
            $wrapped[$index] = isset($column['wrap'])
                ? ($this->lines($value, $available, $this->font, $strong) ?: [''])
                : ($this->pdf->measure($value, $this->font, $strong) <= $available ? [$value] : ($this->lines($value, $available, $this->font, $strong) ?: ['']));
            if ($index === $textColumn && trim((string) ($row['detail'] ?? '')) !== '') {
                $detailFrom = count($wrapped[$index]);
                array_push($wrapped[$index], ...$this->lines((string) $row['detail'], $available, $this->font - .5));
            }
        }
        return $wrapped;
    }

    /**
     * Zeilen der Spaltenüberschriften (höchstens zwei; nur wenn auch zwei nicht reichen, wird gekürzt).
     *
     * @param list<array<string,mixed>> $columns
     * @return list<list<string>>
     */
    private function headerLines(array $columns): array
    {
        $size = $this->headerSize();
        $count = count($columns);
        $result = [];
        foreach ($columns as $index => $column) {
            $available = $column['width'] - $this->padding($index, $count);
            $label = (string) $column['label'];
            $lines = $this->pdf->measure($label, $size, true) <= $available ? [$label] : self::wordLines($label, $available, $size, $this->pdf->font());

            $result[$index] = $lines ?: [''];
        }
        return $result;
    }

    /**
     * Umbruch nur an Leerzeichen (Überschriften): ein Wort wird nie zeichenweise getrennt, sondern notfalls gekürzt.
     *
     * @return list<string>
     */
    private static function wordLines(string $text, float $width, float $size, ?PdfFont $font): array
    {
        $measure = self::measurer($font);
        $lines = [];
        $current = '';
        foreach (preg_split('/ +/', trim($text)) ?: [] as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($current !== '' && $measure($candidate, $size, true) > $width) {
                $lines[] = $current;
                $current = $word;
                continue;
            }
            $current = $candidate;
        }
        $lines[] = $current;
        // Ein einzelnes überlanges Wort wird hart getrennt statt gekürzt (RC-044).
        $result = [];
        foreach ($lines as $line) {
            array_push($result, ...($measure($line, $size, true) <= $width ? [$line] : self::wrapWidth($line, $width, $size, true, $font)));
        }
        return $result;
    }

    /**
     * Letzte Spalte, bis zu der der Text einer fetten Zeile (Titel, Summe) bzw. einer Zeile ohne weitere Angaben
     * reicht: alle folgenden leeren Zellen bis vor die nächste gefüllte.
     *
     * @param list<array<string,mixed>> $columns
     * @param array<string,mixed> $row
     */
    private function spanEnd(array $columns, array $row): int
    {
        $textColumn = $this->textColumn($columns);
        $cells = $row['cells'] ?? [];
        $after = array_filter(array_slice($cells, $textColumn + 1, null, true), static fn ($cell): bool => trim((string) $cell) !== '');
        if (!($row['bold'] ?? false) && $after !== []) {
            return $textColumn;
        }
        $next = $after === [] ? count($columns) : (int) array_key_first($after);
        return max($textColumn, $next - 1);
    }

    /** @param list<array<string,mixed>> $columns Index der ersten umbrechenden Spalte (Beschreibung) */
    private function textColumn(array $columns): int
    {
        foreach ($columns as $index => $column) {
            if (isset($column['wrap'])) {
                return $index;
            }
        }
        return min(1, count($columns) - 1);
    }

    /** @param array<string,mixed> $row Titelzeile: fett mit Nummer in der ersten Spalte (Summenzeilen haben keine). */
    private function isTitleRow(array $row): bool
    {
        // Titelzeile: fett, Nummer in der ersten Spalte und genau ein weiterer Text – auch wenn die Textspalte nicht die
        // zweite ist (z. B. Artikelnummer davor, RC-070).
        return ($row['bold'] ?? false) && trim((string) ($row['cells'][0] ?? '')) !== '' && count(array_filter($row['cells'] ?? [], static fn ($cell): bool => trim((string) $cell) !== '')) === 2;
    }

    /**
     * @param list<array<string,mixed>> $columns
     * @param array<string,mixed> $row
     */
    private function rowHeight(array $columns, array $row, float $pitch): float
    {
        if ($row['cells'] === []) {
            return $pitch;
        }
        $detailFrom = null;
        $lines = max(array_map('count', $this->wrapRow($columns, $row, $detailFrom)));
        return ($lines - 1) * $pitch + $this->font * .3 + 4 + ($detailFrom !== null ? 2.5 : 0);
    }

    /**
     * Tatsächlicher Vorschub einer Tabellenzeile bis zur Grundlinie der nächsten (wie in table() gezeichnet).
     *
     * @param list<array<string,mixed>> $columns
     * @param array<string,mixed> $row
     */
    private function rowAdvance(array $columns, array $row, float $pitch, bool $first): float
    {
        $detailFrom = null;
        $lines = $row['cells'] === [] ? 1 : max(array_map('count', $this->wrapRow($columns, $row, $detailFrom)));
        $lead = ($row['bold'] ?? false) && !$first ? 2.0 : 0.0;
        return $lead + ($detailFrom !== null ? 2.5 : 0) + ($lines - 1) * $pitch + $this->font * 1.02 + 8;
    }

    /**
     * @param list<array<string,mixed>> $columns
     * @param list<list<string>> $wrapped
     */
    private function drawRowLine(array $columns, array $wrapped, int $line, bool $bold, string $color, float $size, int $indent, array $row = [], ?int $detailFrom = null): void
    {
        $x = $this->left;
        $textColumn = $this->textColumn($columns);
        foreach ($columns as $index => $column) {
            $text = $wrapped[$index][$line] ?? '';
            if ($text !== '') {
                if ($index === $textColumn && $detailFrom !== null && $line >= $detailFrom) {
                    // Ausführliche Beschreibung: regulär, etwas kleiner, gedämpft.
                    $this->cell($x, $column, $index, count($columns), $text, $size - .5, false, self::MUTED, $this->y, $index === 1 ? $indent : 0);
                } else {
                    $strong = $bold || ($index === $textColumn && ($row['strong'] ?? false)) || ($column['strong'] ?? false);
                    $this->cell($x, $column, $index, count($columns), $text, $size, $strong, $color, $this->y, $index === 1 ? $indent : 0);
                }
            }
            $x += $column['width'];
        }
    }

    private function padding(int $index, int $count): float
    {
        return ($index > 0 ? 3.0 : 0.0) + ($index < $count - 1 ? 3.0 : 0.0);
    }

    /** @param array<string,mixed> $column */
    private function cell(float $x, array $column, int $index, int $count, string $text, float $size, bool $bold, string $color, float $y, int $indent = 0): void
    {
        $leftPad = $index > 0 ? 3.0 : 0.0;
        $rightPad = $index < $count - 1 ? 3.0 : 0.0;
        if (($column['align'] ?? 'left') === 'right') {
            $this->pdf->textRight($x + $column['width'] - $rightPad, $y, $size, $text, $bold, $color);
            return;
        }
        $this->pdf->text($x + $leftPad + $indent * 7, $y, $size, $text, $bold, $color);
    }

    private function atPageTop(): bool
    {
        return abs($this->y - $this->followTop) < .01 || abs($this->y - $this->contentStart) < .01;
    }

    // --- Stammdaten ---------------------------------------------------------------------------------

    private function logoData(): ?string
    {
        $logo = $this->settings['logoData'] ?? null;
        if (!is_string($logo) || preg_match('#^data:image/(?:jpeg|png);base64,#', $logo, $prefix) !== 1) {
            return null;
        }
        $data = base64_decode(substr($logo, strlen($prefix[0])), true);
        return $data === false || $data === '' ? null : $data;
    }

    private function company(): string
    {
        return trim((string) ($this->settings['companyName'] ?? '') . ' ' . (string) ($this->settings['legalForm'] ?? ''));
    }

    private function street(): string
    {
        return trim((string) ($this->settings['street'] ?? '') . ' ' . (string) ($this->settings['houseNumber'] ?? ''));
    }

    private function city(): string
    {
        return trim((string) ($this->settings['postalCode'] ?? '') . ' ' . (string) ($this->settings['city'] ?? ''));
    }

    // --- Text -----------------------------------------------------------------------------------------

    /**
     * Umbruch nach tatsächlicher Breite (Schriftmetriken; ohne Angabe Helvetica). Beträge und Prozentangaben bleiben mit
     * ihrem Zeichen zusammen; überlange Wörter werden hart getrennt. Leerzeilen bleiben erhalten.
     *
     * @return list<string>
     */
    public static function wrapWidth(string $text, float $width, float $size, bool $bold = false, ?PdfFont $font = null): array
    {
        $measure = self::measurer($font);
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            return [];
        }
        $lines = [];
        foreach (explode("\n", $text) as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                $lines[] = '';
                continue;
            }
            // Geschütztes Leerzeichen vor €, % und Einheiten wie „h“ nach Zahlen nicht trennen.
            $paragraph = (string) preg_replace('/(?<=\d) (?=[€%])/u', "\u{00A0}", $paragraph);
            // RC-073: Maßangaben (3 × 1,5 mm²) und eine unmittelbar vorangehende Typbezeichnung (NYM-J) nicht trennen.
            $paragraph = (string) preg_replace('/(?<=\d) ([×x]) (?=\d)/u', "\u{00A0}$1\u{00A0}", $paragraph);
            $paragraph = (string) preg_replace('/(\b[\p{Lu}\d]{2,}-[\p{Lu}\d]{1,3}) (?=\d+(?:,\d+)?\x{00A0}[×x])/u', "$1\u{00A0}", $paragraph);
            // RC-049: Zahl und technische Einheit (230 V, 16 A, 1,5 mm², 36 Stk.) nicht trennen.
            $paragraph = (string) preg_replace('/(?<=\d) (?=(?:mA|kVA|kWh|kW|V|A|W|Hz|mm²|mm|cm|m²|m³|m|kg|g|h|min|TE|Stk\.?|St\.|°C|K|lfm|psch)(?=$|[\s,.;:)\/]))/u', "\u{00A0}", $paragraph);
            $current = '';
            foreach (preg_split('/ +/', $paragraph) ?: [] as $word) {
                $candidate = $current === '' ? $word : $current . ' ' . $word;
                if ($measure($candidate, $size, $bold) <= $width) {
                    $current = $candidate;
                    continue;
                }
                if ($current !== '') {
                    $lines[] = $current;
                }
                // Überlanges Wort zeichenweise aufteilen.
                while ($measure($word, $size, $bold) > $width && mb_strlen($word) > 1) {
                    $cut = mb_strlen($word) - 1;
                    while ($cut > 1 && $measure(mb_substr($word, 0, $cut), $size, $bold) > $width) {
                        $cut--;
                    }
                    // RC-064: bevorzugt nach dem letzten passenden Binde- oder Schrägstrich trennen
                    // (Doppelnamen, Artikelnummern), statt einzelne Buchstaben abzuschneiden.
                    // Kein Rest unter drei Zeichen allein in der nächsten Zeile (RC-071), sonst die letzte Trennstelle.
                    $head = mb_substr($word, 0, $cut);
                    $breaks = [];
                    foreach (preg_split('//u', $head, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $position => $char) {
                        if ($position >= 2 && in_array($char, ['-', '/', '_'], true) && $position + 1 < mb_strlen($word)) {
                            $breaks[] = $position + 1;
                        }
                    }
                    $good = array_values(array_filter($breaks, static fn (int $at): bool => mb_strlen($word) - $at >= 3));
                    if ($good !== [] || $breaks !== []) {
                        $cut = $good !== [] ? end($good) : end($breaks);
                    }
                    $lines[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $current = $word;
            }
            if ($current !== '') {
                $lines[] = $current;
            }
        }
        return $lines;
    }

    /** Kürzt einen Text mit „…“ auf die verfügbare Breite. */
    public static function fit(string $text, float $width, float $size, bool $bold = false, ?PdfFont $font = null): string
    {
        $measure = self::measurer($font);
        if ($width <= 0 || $measure($text, $size, $bold) <= $width) {
            return $text;
        }
        $length = mb_strlen($text);
        while ($length > 1 && $measure(rtrim(mb_substr($text, 0, $length)) . '…', $size, $bold) > $width) {
            $length--;
        }
        return rtrim(mb_substr($text, 0, $length)) . '…';
    }

    /**
     * Umbruch in der Schrift dieses Dokuments (siehe wrapWidth()).
     *
     * @return list<string>
     */
    public function lines(string $text, float $width, float $size, bool $bold = false): array
    {
        return self::wrapWidth($text, $width, $size, $bold, $this->pdf->font());
    }

    /**
     * Umbruch nur an Leerzeichen (Beschriftungen): Ein Wort bleibt immer ganz, auch wenn es etwas übersteht.
     *
     * @return list<string>
     */
    public function wordWrap(string $text, float $width, float $size, bool $bold = false): array
    {
        $lines = [];
        $current = '';
        foreach (preg_split('/ +/', trim($text)) ?: [] as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($current !== '' && $this->pdf->measure($candidate, $size, $bold) > $width) {
                $lines[] = $current;
                $current = $word;
                continue;
            }
            $current = $candidate;
        }
        if ($current !== '') {
            $lines[] = $current;
        }
        return $lines;
    }

    /** Kürzen in der Schrift dieses Dokuments (siehe fit()). */
    public function clip(string $text, float $width, float $size, bool $bold = false): string
    {
        return self::fit($text, $width, $size, $bold, $this->pdf->font());
    }

    /** @return callable(string,float,bool):float Breitenmessung in der angegebenen Schrift (Standard: Helvetica) */
    private static function measurer(?PdfFont $font): callable
    {
        return $font === null
            ? static fn (string $text, float $size, bool $bold): float => SimplePdf::width($text, $size, $bold)
            : static fn (string $text, float $size, bool $bold): float => $font->width(SimplePdf::encode($text), $size, $bold);
    }

    private static function color(string $hex): string
    {
        $hex = ltrim($hex, '#');
        if (preg_match('/^[0-9a-fA-F]{6}$/', $hex) !== 1) {
            return '0.08 0.35 0.54';
        }
        return implode(' ', array_map(static fn (string $part): string => (string) round(hexdec($part) / 255, 3), str_split($hex, 2)));
    }
}
