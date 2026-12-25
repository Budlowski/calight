<?php

declare(strict_types=1);

namespace App\Infrastructure\Pdf;

/**
 * Schrift eines PDF-Dokuments: Metriken für Breitenberechnung und, bei eingebetteten Schriften,
 * die PDF-Objekte (TrueType, WinAnsi, Schriftdatei als FontFile2).
 *
 * - **Noto Sans** (Standard): moderne, gut lesbare Schrift unter der SIL Open Font License 1.1. Die
 *   Teilmengen unter resources/fonts enthalten nur den WinAnsi-Zeichenvorrat (je etwa 17 KB) und werden
 *   vollständig eingebettet; Text bleibt durchsuchbar und kopierbar. Es wird nichts nachgeladen.
 * - **Helvetica**: PDF-Standardschrift ohne Einbettung (Darstellung durch den Betrachter); Rückfall,
 *   falls die Schriftdateien fehlen.
 */
final class PdfFont
{
    public const NOTO_SANS = 'noto-sans';
    public const HELVETICA = 'helvetica';

    /** Auswahl in den Einstellungen. */
    public const OPTIONS = [self::NOTO_SANS => 'Noto Sans (modern, eingebettet)', self::HELVETICA => 'Helvetica (PDF-Standardschrift)'];

    private const FILES = ['regular' => 'NotoSans-Regular.ttf', 'bold' => 'NotoSans-Bold.ttf'];

    /**
     * @param list<int> $regular Breiten je Windows-1252-Code (1/1000 Geviert)
     * @param list<int> $bold
     */
    private function __construct(public readonly string $key, private readonly array $regular, private readonly array $bold)
    {
    }

    public static function helvetica(): self
    {
        return new self(self::HELVETICA, HelveticaMetrics::REGULAR, HelveticaMetrics::BOLD);
    }

    /** Noto Sans, sofern die Schriftdateien lesbar sind; sonst Helvetica. */
    public static function notoSans(): self
    {
        foreach (self::FILES as $file) {
            if (!is_readable(self::directory() . '/' . $file)) {
                return self::helvetica();
            }
        }
        return new self(self::NOTO_SANS, NotoSansMetrics::REGULAR, NotoSansMetrics::BOLD);
    }

    /** Schrift laut Dokumenteinstellung (`pdfFont`); unbekannte oder fehlende Werte ergeben Noto Sans. */
    public static function fromSetting(mixed $value): self
    {
        return $value === self::HELVETICA ? self::helvetica() : self::notoSans();
    }

    public function embedded(): bool
    {
        return $this->key !== self::HELVETICA;
    }

    /** Breite eines bereits in Windows-1252 kodierten Texts in Punkt. */
    public function width(string $encoded, float $size, bool $bold = false): float
    {
        $widths = $bold ? $this->bold : $this->regular;
        $sum = 0;
        $length = strlen($encoded);
        for ($index = 0; $index < $length; $index++) {
            $sum += $widths[ord($encoded[$index])] ?? 0;
        }
        return $sum * $size / 1000;
    }

    /**
     * PDF-Objekte einer Schnittart: Schriftverzeichnis, Deskriptor und Schriftdatei.
     *
     * @return array{font:string,descriptor:string,file:string}
     */
    public function objects(bool $bold, int $descriptorId, int $fileId): array
    {
        if (!$this->embedded()) {
            throw new \LogicException('Standardschriften werden nicht eingebettet.');
        }
        $style = $bold ? 'bold' : 'regular';
        $name = $bold ? 'CLGHTB+NotoSans-Bold' : 'CLGHTA+NotoSans-Regular';
        $descriptor = $bold ? NotoSansMetrics::BOLD_DESCRIPTOR : NotoSansMetrics::REGULAR_DESCRIPTOR;
        $widths = array_slice($bold ? $this->bold : $this->regular, 32);
        $data = (string) file_get_contents(self::directory() . '/' . self::FILES[$style]);
        $compressed = function_exists('gzcompress') ? gzcompress($data, 9) : false;
        $stream = $compressed === false
            ? '<< /Length ' . strlen($data) . ' /Length1 ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream"
            : '<< /Length ' . strlen($compressed) . ' /Length1 ' . strlen($data) . " /Filter /FlateDecode >>\nstream\n" . $compressed . "\nendstream";
        return [
            'font' => "<< /Type /Font /Subtype /TrueType /BaseFont /{$name} /FirstChar 32 /LastChar 255 /Widths [" . implode(' ', $widths) . "] /Encoding /WinAnsiEncoding /FontDescriptor {$descriptorId} 0 R >>",
            // Flags 32: nicht-symbolische Schrift; Zeichen werden über WinAnsi und die Unicode-Tabelle zugeordnet.
            'descriptor' => "<< /Type /FontDescriptor /FontName /{$name} /Flags 32 /FontBBox [" . implode(' ', $descriptor['bbox']) . '] /ItalicAngle 0'
                . " /Ascent {$descriptor['ascent']} /Descent {$descriptor['descent']} /CapHeight {$descriptor['capHeight']} /StemV {$descriptor['stemV']} /FontFile2 {$fileId} 0 R >>",
            'file' => $stream,
        ];
    }

    private static function directory(): string
    {
        return dirname(__DIR__, 3) . '/resources/fonts';
    }
}
