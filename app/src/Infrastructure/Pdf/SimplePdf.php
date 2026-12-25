<?php

declare(strict_types=1);

namespace App\Infrastructure\Pdf;

/**
 * Projekteigene, abhängigkeitsfreie PDF-Erzeugung (A4, WinAnsi).
 *
 * Unterstützt Text, Linien, Rechtecke und beliebig viele Bilder: JPEG unverändert, PNG verlustfrei
 * mit Transparenz (über GD, sofern verfügbar). Schrift: Helvetica (Standard dieser Klasse) oder eine
 * eingebettete Schrift (PdfFont). Das Wasserzeichen ist optional, damit verbindliche Dokumente ohne
 * „ENTWURF“-Aufdruck ausgegeben werden können.
 */
final class SimplePdf
{
    /** DIN A4 in Punkt (210 × 297 mm). */
    public const WIDTH = 595.28;
    public const HEIGHT = 841.89;

    /** @var list<string> */
    private array $pages = [''];
    private int $page = 0;
    /** @var array<string,array{name:string,data:string,width:int,height:int,filter:string,smask:?string}> Bilder nach Inhalts-Hash */
    private array $images = [];
    private readonly PdfFont $font;
    /** @var (callable(int,int):void)|null Abschluss je Seite (z. B. „Seite 1 von 3“); ersetzt die Standardseitenzahl */
    private $finalizer = null;
    /** @var array{title?:string,author?:string} */
    private array $info = [];

    public function __construct(private readonly ?string $watermark = 'ENTWURF', ?PdfFont $font = null)
    {
        $this->font = $font ?? PdfFont::helvetica();
    }

    public function font(): PdfFont
    {
        return $this->font;
    }

    /** Breite eines Texts in Punkt in der Schrift dieses Dokuments. */
    public function measure(string $text, float $size, bool $bold = false): float
    {
        return $this->font->width(self::encode($text), $size, $bold);
    }

    public function page(): void
    {
        $this->pages[] = '';
        $this->page++;
    }

    public function text(float $x, float $y, float $size, string $text, bool $bold = false, string $color = '0 0 0'): void
    {
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::encode($text));
        $this->pages[$this->page] .= "BT /" . ($bold ? 'F2' : 'F1') . " {$size} Tf {$color} rg " . self::n($x) . ' ' . self::n($y) . " Td ({$escaped}) Tj ET\n";
    }

    /** Text in der PDF-Kodierung (Windows-1252); nicht darstellbare Zeichen werden umschrieben. */
    public static function encode(string $text): string
    {
        return iconv('UTF-8', 'Windows-1252//TRANSLIT', $text) ?: $text;
    }

    /** Breite eines Texts in Punkt in Helvetica (für die dokumentbezogene Schrift: measure()). */
    public static function width(string $text, float $size, bool $bold = false): float
    {
        return HelveticaMetrics::width(self::encode($text), $size, $bold);
    }

    public function textCenter(float $center, float $y, float $size, string $text, bool $bold = false, string $color = '0 0 0'): void
    {
        $this->text($center - $this->measure($text, $size, $bold) / 2, $y, $size, $text, $bold, $color);
    }

    /** Linie mit eigener Stärke (Punkt), ohne den Grafikzustand der Seite zu verändern. */
    public function rule(float $x1, float $y1, float $x2, float $y2, float $width, string $color = '.75 .78 .8'): void
    {
        $this->pages[$this->page] .= 'q ' . self::n($width) . " w {$color} RG " . self::n($x1) . ' ' . self::n($y1) . ' m ' . self::n($x2) . ' ' . self::n($y2) . " l S Q\n";
    }

    /** Gefülltes Rechteck (x/y = linke untere Ecke). */
    public function fillRect(float $x, float $y, float $width, float $height, string $color): void
    {
        $this->pages[$this->page] .= "q {$color} rg " . self::n($x) . ' ' . self::n($y) . ' ' . self::n($width) . ' ' . self::n($height) . " re f Q\n";
    }

    /** Anzahl der bisher angelegten Seiten. */
    public function pageCount(): int
    {
        return count($this->pages);
    }

    /** Aktuelle Seite (1-basiert). */
    public function pageNumber(): int
    {
        return $this->page + 1;
    }

    /**
     * Abschluss je Seite bei der Ausgabe, wenn die Gesamtseitenzahl feststeht. Zeichenbefehle im Callback
     * landen auf der jeweiligen Seite; die Standardangabe „Seite x / n“ entfällt dann.
     *
     * @param callable(int,int):void $callback erhält Seitennummer und Gesamtzahl
     */
    public function finalizePages(callable $callback): void
    {
        $this->finalizer = $callback;
    }

    /** Dokumenteigenschaften (Titel, Verfasser) für PDF-Betrachter. */
    public function metadata(string $title, string $author): void
    {
        $this->info = ['title' => $title, 'author' => $author];
    }

    private static function n(float $value): string
    {
        $text = number_format($value, 2, '.', '');
        return str_contains($text, '.') ? (rtrim(rtrim($text, '0'), '.') ?: '0') : $text;
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $color = '.75 .78 .8'): void
    {
        $this->pages[$this->page] .= "{$color} RG {$x1} {$y1} m {$x2} {$y2} l S\n";
    }

    /** Rechteck mit Umriss (x/y = linke untere Ecke). */
    public function rect(float $x, float $y, float $width, float $height, string $color = '.75 .78 .8'): void
    {
        $this->pages[$this->page] .= "{$color} RG {$x} {$y} {$width} {$height} re S\n";
    }

    public function textRight(float $right, float $y, float $size, string $text, bool $bold = false, string $color = '0 0 0'): void
    {
        $this->text($right - $this->measure($text, $size, $bold), $y, $size, $text, $bold, $color);
    }

    public function jpeg(string $data, float $x, float $y, float $width, float $height): bool
    {
        $size = @getimagesizefromstring($data);
        if (!is_array($size) || ($size[2] ?? null) !== IMAGETYPE_JPEG) {
            return false;
        }
        // Gleiche Bilder (z. B. das Logo auf mehreren Seiten) werden nur einmal eingebettet.
        $key = sha1($data);
        $this->images[$key] ??= ['name' => 'Im' . (count($this->images) + 1), 'data' => $data, 'width' => (int) $size[0], 'height' => (int) $size[1], 'filter' => 'DCTDecode', 'smask' => null];
        $this->place($key, $x, $y, $width, $height);
        return true;
    }

    /** JPEG oder PNG (PNG verlustfrei, Transparenz bleibt erhalten). */
    public function image(string $data, float $x, float $y, float $width, float $height): bool
    {
        $size = @getimagesizefromstring($data);
        if (!is_array($size)) {
            return false;
        }
        if (($size[2] ?? null) === IMAGETYPE_JPEG) {
            return $this->jpeg($data, $x, $y, $width, $height);
        }
        if (($size[2] ?? null) !== IMAGETYPE_PNG) {
            return false;
        }
        $key = sha1($data);
        if (!isset($this->images[$key])) {
            $png = self::decodePng($data);
            if ($png === null) {
                return false;
            }
            $this->images[$key] = ['name' => 'Im' . (count($this->images) + 1)] + $png;
        }
        $this->place($key, $x, $y, $width, $height);
        return true;
    }

    /** @return array{x:float,y:float,width:float,height:float}|null JPEG oder PNG proportional im Rahmen zentriert */
    public function imageContained(string $data, float $x, float $y, float $maxWidth, float $maxHeight): ?array
    {
        $size = @getimagesizefromstring($data);
        if (!is_array($size) || $size[0] <= 0 || $size[1] <= 0) {
            return null;
        }
        $dimensions = self::containDimensions((float) $size[0], (float) $size[1], $maxWidth, $maxHeight);
        $placement = ['x' => $x + ($maxWidth - $dimensions['width']) / 2, 'y' => $y + ($maxHeight - $dimensions['height']) / 2] + $dimensions;
        return $this->image($data, $placement['x'], $placement['y'], $dimensions['width'], $dimensions['height']) ? $placement : null;
    }

    private function place(string $key, float $x, float $y, float $width, float $height): void
    {
        $this->pages[$this->page] .= 'q ' . self::n($width) . ' 0 0 ' . self::n($height) . ' ' . self::n($x) . ' ' . self::n($y) . " cm /{$this->images[$key]['name']} Do Q\n";
    }

    /**
     * PNG in RGB-Daten und optionale Alphamaske zerlegen (verlustfrei, Flate-komprimiert).
     *
     * @return array{data:string,width:int,height:int,filter:string,smask:?string}|null
     */
    private static function decodePng(string $data): ?array
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $image = @imagecreatefromstring($data);
        if ($image === false) {
            return null;
        }
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $rgb = '';
        $alpha = '';
        $transparent = false;
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $color = imagecolorat($image, $x, $y);
                // GD: Alpha 0 = deckend … 127 = vollständig transparent.
                $opacity = ($color >> 24) & 0x7F;
                $rgb .= chr(($color >> 16) & 0xFF) . chr(($color >> 8) & 0xFF) . chr($color & 0xFF);
                $alpha .= chr(255 - intdiv($opacity * 255 + 63, 127));
                $transparent = $transparent || $opacity !== 0;
            }
        }
        $compress = static fn (string $raw): string => function_exists('gzcompress') ? (gzcompress($raw, 6) ?: $raw) : $raw;
        $filter = function_exists('gzcompress') ? 'FlateDecode' : '';
        return ['data' => $compress($rgb), 'width' => $width, 'height' => $height, 'filter' => $filter, 'smask' => $transparent ? $compress($alpha) : null];
    }

    /** @return array{x:float,y:float,width:float,height:float}|null */
    public function jpegContained(string $data, float $x, float $y, float $maxWidth, float $maxHeight): ?array
    {
        $size = @getimagesizefromstring($data);
        if (!is_array($size) || ($size[2] ?? null) !== IMAGETYPE_JPEG || $size[0] <= 0 || $size[1] <= 0) {
            return null;
        }
        $dimensions = self::containDimensions((float) $size[0], (float) $size[1], $maxWidth, $maxHeight);
        $width = $dimensions['width'];
        $height = $dimensions['height'];
        $placement = ['x' => $x + ($maxWidth - $width) / 2, 'y' => $y + ($maxHeight - $height) / 2, 'width' => $width, 'height' => $height];
        return $this->jpeg($data, $placement['x'], $placement['y'], $width, $height) ? $placement : null;
    }

    /** @return array{width:float,height:float} */
    public static function containDimensions(float $sourceWidth, float $sourceHeight, float $maxWidth, float $maxHeight): array
    {
        if ($sourceWidth <= 0 || $sourceHeight <= 0 || $maxWidth <= 0 || $maxHeight <= 0) {
            throw new \InvalidArgumentException('Bild- und Rahmenmaße müssen positiv sein.');
        }
        $scale = min($maxWidth / $sourceWidth, $maxHeight / $sourceHeight);
        return ['width' => $sourceWidth * $scale, 'height' => $sourceHeight * $scale];
    }

    public function output(): string
    {
        $total = count($this->pages);
        $current = $this->page;
        foreach (array_keys($this->pages) as $index) {
            $watermark = $this->watermark === null ? ''
                : "q BT /F2 58 Tf .94 .95 .96 rg .707 .707 -.707 .707 155 290 Tm (" . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::encode($this->watermark)) . ") Tj ET Q\n";
            if ($this->finalizer !== null) {
                // Seitenabschluss auf der jeweiligen Seite zeichnen (Gesamtzahl steht erst jetzt fest).
                $this->page = $index;
                $before = $this->pages[$index];
                $this->pages[$index] = '';
                ($this->finalizer)($index + 1, $total);
                $this->pages[$index] = $watermark . $before . $this->pages[$index];
                continue;
            }
            $this->pages[$index] = $watermark . $this->pages[$index] . "BT /F1 7 Tf .35 .4 .45 rg 520 25 Td (Seite " . ($index + 1) . " / {$total}) Tj ET\n";
        }
        $this->page = $current;
        $this->finalizer = null;

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => 'PAGES',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $next = 5;
        if ($this->font->embedded()) {
            foreach ([3 => false, 4 => true] as $fontId => $bold) {
                $descriptor = $next++;
                $file = $next++;
                $font = $this->font->objects($bold, $descriptor, $file);
                $objects[$fontId] = $font['font'];
                $objects[$descriptor] = $font['descriptor'];
                $objects[$file] = $font['file'];
            }
        }
        $xObjects = [];
        foreach ($this->images as $image) {
            $id = $next++;
            $filter = $image['filter'] !== '' ? ' /Filter /' . $image['filter'] : '';
            $mask = '';
            if ($image['smask'] !== null) {
                $maskId = $next++;
                $objects[$maskId] = '<< /Type /XObject /Subtype /Image /Width ' . $image['width'] . ' /Height ' . $image['height']
                    . " /ColorSpace /DeviceGray /BitsPerComponent 8{$filter} /Length " . strlen($image['smask']) . " >>\nstream\n" . $image['smask'] . "\nendstream";
                $mask = " /SMask {$maskId} 0 R";
            }
            $objects[$id] = '<< /Type /XObject /Subtype /Image /Width ' . $image['width'] . ' /Height ' . $image['height']
                . " /ColorSpace /DeviceRGB /BitsPerComponent 8{$filter}{$mask} /Length " . strlen($image['data']) . " >>\nstream\n" . $image['data'] . "\nendstream";
            $xObjects[] = "/{$image['name']} {$id} 0 R";
        }
        $imageResource = $xObjects === [] ? '' : ' /XObject << ' . implode(' ', $xObjects) . ' >>';
        $kids = [];
        foreach ($this->pages as $content) {
            $page = $next++;
            $stream = $next++;
            $kids[] = "{$page} 0 R";
            $objects[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 " . self::WIDTH . ' ' . self::HEIGHT . "] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>{$imageResource} >> /Contents {$stream} 0 R >>";
            $objects[$stream] = "<< /Length " . strlen($content) . " >>\nstream\n{$content}endstream";
        }
        $objects[2] = '<< /Type /Pages /Count ' . count($kids) . ' /Kids [' . implode(' ', $kids) . '] >>';
        $infoId = null;
        if ($this->info !== []) {
            $infoId = $next++;
            $string = static fn (string $value): string => '(' . str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::encode($value)) . ')';
            $objects[$infoId] = '<< /Title ' . $string((string) ($this->info['title'] ?? '')) . ' /Author ' . $string((string) ($this->info['author'] ?? '')) . ' /Creator (Calight) >>';
        }
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . ' /Root 1 0 R' . ($infoId !== null ? " /Info {$infoId} 0 R" : '') . " >>\nstartxref\n{$xref}\n%%EOF";
    }
}
