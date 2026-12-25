<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Pdf\SimplePdf;

/**
 * Gemeinsame Seitengestaltung aller Geschäftsdokumente (Phase 5.7.1).
 *
 * Zwei Vorlagen mit gemeinsamer Gestaltung (Schrift, Farben, Abstände, Tabellen, Summen, Folgeseiten):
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
    private const MUTED = '.4 .44 .49';
    private const FAINT = '.58 .62 .66';
    private const RULE = '.8 .83 .86';
    private const WARNING = '.7 .16 .1';

    /** Zentrale Abstände in Punkt (über Überschriften stets größer als darunter). */
    private const SPACE_SECTION_BEFORE = 20.0;
    private const SPACE_SECTION_AFTER = 11.0;
    private const SPACE_BLOCK = 8.0;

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
    private bool $addressOverflow = false;
    /** Beginn des Inhalts auf Seite 1 (keine Abstände vor einer ersten Überschrift). */
    private float $contentStart = -1;
    /** @var (callable():void)|null Wiederholter Tabellenkopf nach Seitenumbruch */
    private $repeatHeader = null;

    /**
     * @param array<string,mixed> $settings Dokumenteinstellungen
     * @param string $documentType Dokumentart aus PdfTemplates::TYPES (bestimmt Standardvorlage und Fußzeile)
     * @param string|null $template einmalige Auswahl (classic|compact); null = Einstellung bzw. Standard
     */
    public function __construct(private readonly array $settings, ?string $watermark = null, string $documentType = '', ?string $template = null)
    {
        $this->pdf = new SimplePdf($watermark);
        $this->template = PdfTemplates::resolve($settings, $documentType, $template);
        $this->footerMode = PdfTemplates::footer($documentType);
        $this->accent = self::color((string) ($settings['accentColor'] ?? '#155a8a'));
        $this->font = max(7.0, min(11.0, (float) ($settings['baseFontSize'] ?? 8)));
        if ($this->classic()) {
            // DIN 5008: linker Rand 25 mm, rechter Rand mindestens 20 mm.
            $this->left = 25 * self::MM;
            $this->right = SimplePdf::WIDTH - 20 * self::MM;
        } else {
            $this->left = 18 * self::MM;
            $this->right = SimplePdf::WIDTH - 18 * self::MM;
        }
        $this->bottom = $this->footerHeight() + 5 * self::MM;
        $this->followTop = self::top(25);
        $this->pdf->finalizePages(fn (int $page, int $total) => $this->finishPage($page, $total));
    }

    public function template(): string
    {
        return $this->template;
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
        $this->ensure($before + $size + self::SPACE_SECTION_AFTER + $keepWithNext);
        if (!$this->atPageTop()) {
            $this->y -= $before;
        }
        $lines = self::wrapWidth($title, $this->width(), $size, true);
        foreach ($lines as $index => $line) {
            $this->pdf->text($this->left, $this->y, $size, $line, true, $this->accent);
            if ($index < count($lines) - 1) {
                $this->y -= $size * 1.25;
            }
        }
        $this->y -= 5;
        $this->pdf->rule($this->left, $this->y, $this->right, $this->y, .5, self::RULE);
        $this->y -= self::SPACE_SECTION_AFTER + $this->font * .35;
    }

    /** Mehrzeiliger Text mit Umbruch nach tatsächlicher Breite; Seitenumbrüche zeilenweise. */
    public function paragraph(string $text, ?float $size = null, bool $bold = false, string $color = '0 0 0', int $width = 105): void
    {
        $size ??= $this->font + 1;
        $color = $color === '0 0 0' ? self::TEXT : $color;
        $pitch = $size * 1.36;
        foreach (self::wrapWidth($text, $this->width(), $size, $bold) as $line) {
            $this->ensure($pitch);
            if ($line !== '') {
                $this->pdf->text($this->left, $this->y, $size, $line, $bold, $color);
            }
            $this->y -= $pitch;
        }
        $this->y -= self::SPACE_BLOCK - 2;
    }

    /** @param list<array{0:string,1:string}> $pairs Beschriftung und Wert (leere Werte entfallen) */
    public function facts(array $pairs): void
    {
        $labelWidth = 32 * self::MM;
        $pitch = $this->font * 1.38;
        foreach ($pairs as [$label, $value]) {
            if (trim($value) === '') {
                continue;
            }
            $lines = self::wrapWidth($value, $this->width() - $labelWidth, $this->font);
            $this->ensure($pitch * count($lines));
            $this->pdf->text($this->left, $this->y, $this->font - .5, $label, false, self::MUTED);
            foreach ($lines as $line) {
                $this->pdf->text($this->left + $labelWidth, $this->y, $this->font, $line, false, self::TEXT);
                $this->y -= $pitch;
            }
            $this->y -= 1.5;
        }
        $this->y -= self::SPACE_BLOCK - 2;
    }

    /**
     * Tabelle mit Spaltenkopf, der nach jedem Seitenumbruch wiederholt wird. Spaltenbreiten werden
     * proportional auf den Satzspiegel der Vorlage verteilt. Spalten mit „wrap“ brechen nach Breite um,
     * andere bleiben einzeilig (Beträge werden nie getrennt). Zeilen bleiben zusammen; Zeilen, die höher
     * als eine Seite sind, werden zeilenweise umbrochen.
     *
     * @param list<array{label:string,width:float,align?:string,wrap?:int}> $columns
     * @param list<array{cells:list<string>,bold?:bool,muted?:bool,indent?:int}> $rows
     */
    public function table(array $columns, array $rows): void
    {
        $columns = $this->scaleColumns($columns);
        $size = $this->font;
        $pitch = $size * 1.3;
        $count = count($columns);
        $header = function () use ($columns, $size, $count): void {
            $x = $this->left;
            foreach ($columns as $index => $column) {
                $label = self::fit((string) $column['label'], $column['width'] - $this->padding($index, $count), $size - .8, true);
                $this->cell($x, $column, $index, $count, $label, $size - .8, true, self::MUTED, $this->y);
                $x += $column['width'];
            }
            $this->y -= 4.5;
            $this->pdf->rule($this->left, $this->y, $this->right, $this->y, .8, $this->accent);
            $this->y -= $size * .74 + 5;
        };
        $this->ensure(30 + $this->rowHeight($columns, $rows[0] ?? ['cells' => []], $pitch));
        $header();
        $this->repeatHeader = $header;
        foreach ($rows as $rowIndex => $row) {
            $wrapped = $this->wrapRow($columns, $row);
            $lines = max(array_map('count', $wrapped));
            $bold = (bool) ($row['bold'] ?? false);
            $indent = min((int) ($row['indent'] ?? 0), 4);
            $color = ($row['muted'] ?? false) ? self::MUTED : self::TEXT;
            $lead = $bold && $rowIndex > 0 ? 3.0 : 0.0;
            $height = $lead + ($lines - 1) * $pitch + $size * .3 + 4;
            if ($height <= $this->contentHeight() - 30) {
                $this->ensure($height);
                $this->y -= $lead;
                $last = $this->y;
                for ($line = 0; $line < $lines; $line++) {
                    $last = $this->y;
                    $this->drawRowLine($columns, $wrapped, $line, $bold, $color, $size, $indent);
                    $this->y -= $pitch;
                }
            } else {
                // Sehr lange Zeilen kontrolliert über Seiten fortsetzen (Kopf wird wiederholt).
                $last = $this->y;
                for ($line = 0; $line < $lines; $line++) {
                    $this->ensure($size * .3 + 4);
                    $last = $this->y;
                    $this->drawRowLine($columns, $wrapped, $line, $bold, $color, $size, $indent);
                    $this->y -= $pitch;
                }
            }
            $ruleY = $last - ($size * .28 + 3.8);
            $this->pdf->rule($this->left, $ruleY, $this->right, $ruleY, .35, self::RULE);
            $this->y = $ruleY - ($size * .74 + 4.2);
        }
        $this->repeatHeader = null;
        $this->y -= self::SPACE_BLOCK - 4;
    }

    /**
     * Summenblock rechtsbündig; bleibt zusammen.
     *
     * @param list<array{0:string,1:string,2?:string}> $rows Beschriftung, Betrag, Art (normal|muted|subtotal|total)
     */
    public function totals(array $rows, float $widthMm = 88): void
    {
        $width = min($this->width(), $widthMm * self::MM);
        $x = $this->right - $width;
        $height = 12.0;
        foreach ($rows as $row) {
            $height += ($row[2] ?? 'normal') === 'total' ? $this->font * 2.4 + 6 : $this->font * 1.75;
        }
        $this->ensure($height);
        $this->y -= 4;
        foreach ($rows as $row) {
            [$label, $value] = $row;
            $kind = $row[2] ?? 'normal';
            if ($kind === 'total') {
                $this->y -= 3;
                $this->pdf->rule($x, $this->y + $this->font + 3, $this->right, $this->y + $this->font + 3, .9, $this->accent);
                $this->y -= 5;
                $size = $this->font + 2.5;
                $this->pdf->text($x, $this->y, $size, self::fit($label, $width * .6, $size, true), true, self::TEXT);
                $this->pdf->textRight($this->right, $this->y, $size, $value, true, $this->accent);
                $this->y -= $size * 1.5;
                continue;
            }
            $bold = $kind === 'subtotal';
            $color = $kind === 'muted' ? self::MUTED : self::TEXT;
            $size = $this->font + .5;
            $this->pdf->text($x, $this->y, $size, self::fit($label, $width * .66, $size, $bold), $bold, $color);
            $this->pdf->textRight($this->right, $this->y, $size, $value, $bold, $color);
            $this->y -= $size * 1.65;
        }
        $this->y -= self::SPACE_BLOCK;
    }

    /** JPEG-Bild proportional eingepasst (Originaldaten bleiben unverändert). */
    public function image(string $jpeg, float $maxWidth, float $maxHeight, string $caption = ''): bool
    {
        $this->ensure($maxHeight + ($caption !== '' ? 16 : 6));
        $placed = $this->pdf->jpegContained($jpeg, $this->left, $this->y - $maxHeight, min($maxWidth, $this->width()), $maxHeight);
        if ($placed === null) {
            return false;
        }
        $this->y -= $maxHeight + 4;
        if ($caption !== '') {
            $this->pdf->text($this->left, $this->y - 6, $this->font - 1, self::fit($caption, $this->width(), $this->font - 1), false, self::MUTED);
            $this->y -= 14;
        }
        $this->y -= 6;
        return true;
    }

    /**
     * Bestätigungsbereich: entweder gespeicherte Unterschrift mit Angaben oder leere Felder für eine
     * handschriftliche Unterschrift.
     *
     * @param list<string> $statement Bestätigungstext
     * @param array{signature?:?string,name?:string,date?:string,note?:string,checksum?:string} $confirmation
     */
    public function confirmationBlock(array $statement, array $confirmation): void
    {
        $this->repeatHeader = null;
        $this->ensure(210);
        $this->section('Bestätigung durch den Kunden', 170);
        foreach ($statement as $text) {
            $this->paragraph($text, $this->font, false, '0 0 0');
        }
        $this->y -= 6;
        $lineY = $this->y - 76;
        $width = ($this->width() - 24) / 2;
        $nameX = $this->left + $width + 24;
        $signature = $confirmation['signature'] ?? null;
        if (is_string($signature) && $signature !== '') {
            $this->pdf->jpegContained($signature, $this->left + 6, $lineY + 6, $width - 12, 64);
        }
        $this->pdf->rule($this->left, $lineY, $this->left + $width, $lineY, .6, self::MUTED);
        $this->pdf->rule($nameX, $lineY, $this->right, $lineY, .6, self::MUTED);
        $this->pdf->text($this->left, $lineY - 10, $this->font - 1, 'Unterschrift Kunde', false, self::MUTED);
        $this->pdf->text($nameX, $lineY - 10, $this->font - 1, 'Name in Druckbuchstaben, Datum', false, self::MUTED);
        if (($confirmation['name'] ?? '') !== '') {
            $this->pdf->text($nameX, $lineY + 20, $this->font + 1.5, self::fit((string) $confirmation['name'], $width, $this->font + 1.5, true), true, self::TEXT);
            if (($confirmation['date'] ?? '') !== '') {
                $this->pdf->text($nameX, $lineY + 7, $this->font, (string) $confirmation['date'], false, self::TEXT);
            }
        }
        $this->y = $lineY - 26;
        if (($confirmation['note'] ?? '') !== '') {
            $this->paragraph((string) $confirmation['note'], $this->font - .5, false, self::MUTED);
        }
        // Prüfsumme vollständig, aber dezent und ohne eigene Seite.
        $checksum = (string) ($confirmation['checksum'] ?? '');
        if ($checksum !== '') {
            $this->y -= 2;
            $this->ensure(18);
            $this->pdf->text($this->left, $this->y, 6, 'Prüfsumme des eingereichten Leistungsnachweises (SHA-256):', false, self::FAINT);
            $this->pdf->text($this->left, $this->y - 8, 6, $checksum, false, self::FAINT);
            $this->y -= 16;
        }
    }

    public function output(): string
    {
        return $this->pdf->output();
    }

    /** Sorgt für ausreichend Platz; sonst neue Seite mit Folgekopf, Fuß und ggf. wiederholtem Tabellenkopf. */
    public function ensure(float $height): void
    {
        if ($this->y - $height >= $this->bottom) {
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

    public function moveTo(float $y): void
    {
        $this->y = $y;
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

    public function ruleColor(): string
    {
        return self::RULE;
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
        $infoBottom = $this->infoBlock(125 * self::MM, $this->right, self::top(50), $meta, 27 * self::MM);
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
        // Dokumentart rechts im Kopf; Logo und Firmenname stehen links.
        $labelSize = 14.5;
        $label = self::fit($documentLabel, 85 * self::MM, $labelSize, true);
        $this->pdf->textRight($this->right, self::top(17.5), $labelSize, $label, true, $this->accent);
        $ruleY = $headerBottom - 3 * self::MM;
        $this->pdf->rule($this->left, $ruleY, $this->right, $ruleY, .5, self::RULE);

        $blockTop = $ruleY - 6.5 * self::MM;
        $split = $this->left + 90 * self::MM;
        $recipientBottom = $blockTop + $this->font;
        if ($recipient !== []) {
            $y = $blockTop;
            foreach ($recipient as $index => $line) {
                $size = $index === 0 ? $this->font + 1.5 : $this->font + .5;
                foreach (self::wrapWidth($line, $split - $this->left - 6 * self::MM, $size, $index === 0) as $part) {
                    $this->pdf->text($this->left, $y, $size, $part, $index === 0, self::TEXT);
                    $y -= $size * 1.32;
                }
            }
            $recipientBottom = $y;
        }
        $metaBottom = $this->infoBlock($split, $this->right, $blockTop, $meta, 28 * self::MM);
        $this->y = min($recipientBottom, $metaBottom) - 5 * self::MM;
        if (trim($subtitle) !== '') {
            $size = $this->font + 3;
            foreach (self::wrapWidth($subtitle, $this->width(), $size, true) as $line) {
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
        foreach (self::wrapWidth($documentLabel, $this->width(), $size, true) as $line) {
            $this->pdf->text($this->left, $this->y, $size, $line, true, $this->accent);
            $this->y -= $size * 1.2;
        }
        if (trim($subtitle) !== '') {
            $this->y -= 1;
            $sub = $this->font + 3;
            foreach (self::wrapWidth($subtitle, $this->width(), $sub, true) as $line) {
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
                if ($this->pdf->jpeg($logo, $x, $topY - $dimensions['height'], $dimensions['width'], $dimensions['height'])) {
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
        while ($size > 9 && SimplePdf::width($company, $size, true) > $maxWidth) {
            $size -= .5;
        }
        $lines = self::wrapWidth($company, $maxWidth, $size, true);
        $lines = array_slice($lines, 0, 2);
        $y = $topY - $size;
        foreach ($lines as $line) {
            $line = self::fit($line, $maxWidth, $size, true);
            $alignRight ? $this->pdf->textRight($anchorX, $y, $size, $line, true, $this->accent) : $this->pdf->text($anchorX, $y, $size, $line, true, $this->accent);
            $y -= $size * 1.15;
        }
        $owner = trim((string) ($this->settings['owner'] ?? ''));
        if ($tagline && $owner !== '' && $this->footerMode === 'full') {
            $line = self::fit($owner, $maxWidth, 7);
            $alignRight ? $this->pdf->textRight($anchorX, $y - 1, 7, $line, false, self::MUTED) : $this->pdf->text($anchorX, $y - 1, 7, $line, false, self::MUTED);
            $y -= 9;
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
            $size = 6.5;
            while ($size > 5.5 && SimplePdf::width($sender, $size) > $maxWidth) {
                $size -= .25;
            }
            $sender = self::fit($sender, $maxWidth, $size);
            $baseline = self::top(60.6);
            $this->pdf->text($x, $baseline, $size, $sender, false, self::MUTED);
            $this->pdf->rule($x, $baseline - 1.6, $x + SimplePdf::width($sender, $size), $baseline - 1.6, .3, self::FAINT);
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
                foreach (self::wrapWidth($line, $maxWidth, $size, $index === 0) as $part) {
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
            $this->pdf->text($x, self::top(93.5), 6.5, 'Hinweis: Die Anschrift passt nicht vollständig in das Anschriftfeld (' . count($lines) . ' Zeilen). Bitte prüfen.', true, self::WARNING);
        }
    }

    /**
     * Dokumentangaben als zweispaltiges Raster (Beschriftung, Wert); lange Werte brechen um.
     *
     * @param list<array{0:string,1:string}> $meta
     * @return float untere Kante (PDF-Koordinate)
     */
    private function infoBlock(float $x, float $right, float $topBaseline, array $meta, float $labelWidth): float
    {
        $y = $topBaseline;
        $pitch = $this->font * 1.3;
        foreach ($meta as [$label, $value]) {
            $this->pdf->text($x, $y, $this->font - 1, self::fit((string) $label, $labelWidth - 4, $this->font - 1), false, self::MUTED);
            foreach (self::wrapWidth((string) $value, $right - $x - $labelWidth, $this->font) as $line) {
                $this->pdf->text($x + $labelWidth, $y, $this->font, $line, false, self::TEXT);
                $y -= $pitch;
            }
            $y -= 2.2;
        }
        return $y + $pitch;
    }

    /** Kompakter Kopf der Folgeseiten: Firmenname, Dokumentbezug und Empfänger, Trennlinie. */
    private function decorateFollowPage(): void
    {
        // Firmenname klein als Text (das Logo steht nur auf der ersten Seite; spart Druckfarbe).
        $company = $this->company();
        if (($this->settings['showHeader'] ?? true) && $company !== '') {
            $this->pdf->text($this->left, self::top(12.5), $this->font, self::fit($company, $this->width() * .4, $this->font, true), true, $this->accent);
        }
        $reference = trim($this->documentLabel . ($this->reference !== '' ? ' · ' . $this->reference : ''));
        $width = $this->width() * .55;
        $this->pdf->textRight($this->right, self::top(12.5), $this->font - .5, self::fit($reference, $width, $this->font - .5, true), true, self::TEXT);
        if ($this->recipientName !== '') {
            $this->pdf->textRight($this->right, self::top(16), $this->font - 1, self::fit($this->recipientName, $width, $this->font - 1), false, self::MUTED);
        }
        $this->pdf->rule($this->left, self::top(19.5), $this->right, self::top(19.5), .5, self::RULE);
    }

    private function footerHeight(): float
    {
        if (!($this->settings['showFooter'] ?? true)) {
            return 12 * self::MM;
        }
        return $this->footerMode === 'full' ? 25 * self::MM : 15 * self::MM;
    }

    /** Fußzeile und Seitenzahl; wird bei der Ausgabe je Seite gezeichnet. */
    private function finishPage(int $page, int $total): void
    {
        $s = $this->settings;
        $size = 6.5;
        $pageText = $total > 1 ? 'Seite ' . $page . ' von ' . $total : '';
        if (!($s['showFooter'] ?? true)) {
            if ($pageText !== '') {
                $this->pdf->textRight($this->right, 8 * self::MM, $size + .5, $pageText, false, self::MUTED);
            }
            return;
        }
        $footerText = trim((string) ($s['footerText'] ?? ''));
        if ($this->footerMode === 'contact') {
            // Technische Nachweise: nur Unternehmen und Kontakt in einer Zeile.
            $ruleY = 13.5 * self::MM;
            $this->pdf->rule($this->left, $ruleY, $this->right, $ruleY, .4, self::RULE);
            $parts = array_values(array_filter([
                $this->company(), trim($this->street() . ', ' . $this->city(), ', '),
                ($s['phone'] ?? '') !== '' ? 'Tel. ' . $s['phone'] : '', (string) ($s['email'] ?? ''), (string) ($s['website'] ?? ''),
            ], static fn ($value): bool => trim((string) $value) !== ''));
            $available = $this->width() - ($pageText !== '' ? SimplePdf::width($pageText, $size + .5) + 12 : 0);
            $line = self::fit(implode('  ·  ', $parts), $available, $size);
            $this->pdf->text($this->left, $ruleY - 9, $size, $line, false, self::MUTED);
            if ($pageText !== '') {
                $this->pdf->textRight($this->right, $ruleY - 9, $size + .5, $pageText, false, self::MUTED);
            }
            if ($footerText !== '') {
                $this->pdf->text($this->left, $ruleY - 18, $size - .5, self::fit($footerText, $this->width(), $size - .5), false, self::FAINT);
            }
            return;
        }
        $ruleY = 22 * self::MM;
        if ($pageText !== '') {
            $this->pdf->textRight($this->right, $ruleY + 6, $size + .5, $pageText, false, self::MUTED);
        }
        $this->pdf->rule($this->left, $ruleY, $this->right, $ruleY, .4, self::RULE);
        $columns = [
            [$this->company(), $this->street(), $this->city()],
            [($s['phone'] ?? '') !== '' ? 'Tel. ' . $s['phone'] : '', (string) ($s['email'] ?? ''), (string) ($s['website'] ?? '')],
            [
                ($s['owner'] ?? '') !== '' ? 'Inhaber: ' . $s['owner'] : '', (string) ($s['commercialRegister'] ?? ''),
                ($s['taxNumber'] ?? '') !== '' ? 'St.-Nr. ' . $s['taxNumber'] : '', ($s['vatId'] ?? '') !== '' ? 'USt-IdNr. ' . $s['vatId'] : '',
            ],
            [(string) ($s['bankName'] ?? ''), ($s['iban'] ?? '') !== '' ? 'IBAN ' . $s['iban'] : '', ($s['bic'] ?? '') !== '' ? 'BIC ' . $s['bic'] : ''],
        ];
        $columns = array_values(array_filter(array_map(
            static fn (array $lines): array => array_values(array_filter($lines, static fn ($value): bool => trim((string) $value) !== '')),
            $columns,
        ), static fn (array $lines): bool => $lines !== []));
        if ($columns !== []) {
            $width = $this->width() / count($columns);
            foreach ($columns as $index => $lines) {
                $y = $ruleY - 9;
                foreach (array_slice($lines, 0, 4) as $lineIndex => $line) {
                    $bold = $index === 0 && $lineIndex === 0;
                    $this->pdf->text($this->left + $index * $width, $y, $size, self::fit((string) $line, $width - 6, $size, $bold), $bold, $bold ? self::TEXT : self::MUTED);
                    $y -= 8.2;
                }
            }
        }
        if ($footerText !== '') {
            $this->pdf->text($this->left, 5.5 * self::MM, $size - .5, self::fit($footerText, $this->width(), $size - .5), false, self::FAINT);
        }
    }

    // --- Tabellenhilfen -----------------------------------------------------------------------------

    /**
     * @param list<array<string,mixed>> $columns
     * @return list<array<string,mixed>>
     */
    private function scaleColumns(array $columns): array
    {
        $sum = array_sum(array_map(static fn (array $column): float => (float) $column['width'], $columns));
        $factor = $sum > 0 ? $this->width() / $sum : 1;
        return array_map(static fn (array $column): array => ['width' => (float) $column['width'] * $factor] + $column, $columns);
    }

    /**
     * @param list<array<string,mixed>> $columns
     * @param array<string,mixed> $row
     * @return list<list<string>>
     */
    private function wrapRow(array $columns, array $row): array
    {
        $wrapped = [];
        $bold = (bool) ($row['bold'] ?? false);
        foreach ($columns as $index => $column) {
            $value = (string) ($row['cells'][$index] ?? '');
            $indent = $index === 1 ? min((int) ($row['indent'] ?? 0), 4) * 7 : 0;
            $available = $column['width'] - $this->padding($index, count($columns)) - $indent;
            $wrapped[$index] = isset($column['wrap'])
                ? (self::wrapWidth($value, $available, $this->font, $bold) ?: [''])
                : [self::fit($value, $available, $this->font, $bold)];
        }
        return $wrapped;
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
        return (max(array_map('count', $this->wrapRow($columns, $row))) - 1) * $pitch + $this->font * .3 + 4;
    }

    /**
     * @param list<array<string,mixed>> $columns
     * @param list<list<string>> $wrapped
     */
    private function drawRowLine(array $columns, array $wrapped, int $line, bool $bold, string $color, float $size, int $indent): void
    {
        $x = $this->left;
        foreach ($columns as $index => $column) {
            $text = $wrapped[$index][$line] ?? '';
            if ($text !== '') {
                $this->cell($x, $column, $index, count($columns), $text, $size, $bold, $color, $this->y, $index === 1 ? $indent : 0);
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
        if (!is_string($logo) || !str_starts_with($logo, 'data:image/jpeg;base64,')) {
            return null;
        }
        $data = base64_decode(substr($logo, 23), true);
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
     * Umbruch nach tatsächlicher Breite (Helvetica-Metriken). Beträge und Prozentangaben bleiben mit
     * ihrem Zeichen zusammen; überlange Wörter werden hart getrennt. Leerzeilen bleiben erhalten.
     *
     * @return list<string>
     */
    public static function wrapWidth(string $text, float $width, float $size, bool $bold = false): array
    {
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
            $current = '';
            foreach (preg_split('/ +/', $paragraph) ?: [] as $word) {
                $candidate = $current === '' ? $word : $current . ' ' . $word;
                if (SimplePdf::width($candidate, $size, $bold) <= $width) {
                    $current = $candidate;
                    continue;
                }
                if ($current !== '') {
                    $lines[] = $current;
                }
                // Überlanges Wort zeichenweise aufteilen.
                while (SimplePdf::width($word, $size, $bold) > $width && mb_strlen($word) > 1) {
                    $cut = mb_strlen($word) - 1;
                    while ($cut > 1 && SimplePdf::width(mb_substr($word, 0, $cut), $size, $bold) > $width) {
                        $cut--;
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
    public static function fit(string $text, float $width, float $size, bool $bold = false): string
    {
        if ($width <= 0 || SimplePdf::width($text, $size, $bold) <= $width) {
            return $text;
        }
        $length = mb_strlen($text);
        while ($length > 1 && SimplePdf::width(rtrim(mb_substr($text, 0, $length)) . '…', $size, $bold) > $width) {
            $length--;
        }
        return rtrim(mb_substr($text, 0, $length)) . '…';
    }

    /**
     * Zeichenbasierter Umbruch (frühere Schnittstelle).
     *
     * @return list<string>
     */
    public static function wrap(string $text, int $width): array
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '') {
            return [];
        }
        $lines = [];
        foreach (explode("\n", $text) as $paragraph) {
            if (trim($paragraph) === '') {
                $lines[] = '';
                continue;
            }
            foreach (explode("\n", wordwrap($paragraph, $width, "\n", true)) as $line) {
                $lines[] = $line;
            }
        }
        return $lines;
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
