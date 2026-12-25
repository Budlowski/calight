<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Application\LetterheadPdf;
use App\Application\PdfTemplates;
use App\Infrastructure\Pdf\HelveticaMetrics;
use App\Infrastructure\Pdf\SimplePdf;
use App\Tests\TestCase;
use InvalidArgumentException;

/**
 * Phase 5.7.1: Vorlagenauswahl und Seitengeometrie, geprüft direkt am erzeugten PDF-Inhalt
 * (unkomprimierte Inhaltsströme: „x y Td (Text) Tj“).
 */
final class PdfLayoutTest extends TestCase
{
    private const MM = 72 / 25.4;

    /** Kleines Test-Logo (JPEG 20 × 10). */
    private const LOGO = 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAYEBQYFBAYGBQYHBwYIChAKCgkJChQODwwQFxQYGBcUFhYaHSUfGhsjHBYWICwgIyYnKSopGR8tMC0oMCUoKSj/2wBDAQcHBwoIChMKChMoGhYaKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCj/wAARCAAKABQDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAj/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFgEBAQEAAAAAAAAAAAAAAAAAAAUI/8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAwDAQACEQMRAD8AnsBpFHAAf//Z';

    private const COMPANY = [
        'companyName' => 'Muster Elektro', 'legalForm' => 'GmbH', 'street' => 'Beispielweg', 'houseNumber' => '1', 'postalCode' => '12345', 'city' => 'Musterstadt',
        'phone' => '0123 456', 'email' => 'info@example.com', 'iban' => 'DE00 1234', 'bic' => 'MUSTDEXXX', 'bankName' => 'Musterbank', 'vatId' => 'DE123',
        'accentColor' => '#155a8a', 'baseFontSize' => 8, 'showHeader' => true, 'showFooter' => true,
    ];

    public function testTemplateSelectionDefaultsSettingsAndOneTimeChoice(): void
    {
        $this->assertSame(PdfTemplates::CLASSIC, PdfTemplates::resolve([], 'offer'));
        $this->assertSame(PdfTemplates::CLASSIC, PdfTemplates::resolve([], 'change_order'));
        $this->assertSame(PdfTemplates::CLASSIC, PdfTemplates::resolve([], 'purchase_order'));
        foreach (['measurement_proof', 'measurement_priced', 'measurement_summary', 'work_report', 'daily_report', 'time_statement'] as $type) {
            $this->assertSame(PdfTemplates::COMPACT, PdfTemplates::resolve([], $type), $type);
        }
        $this->assertSame(PdfTemplates::CLASSIC, PdfTemplates::resolve([], 'invoice'), 'Vorgesehene Rechnung: Klassisch.');
        $this->assertSame(PdfTemplates::COMPACT, PdfTemplates::resolve([], 'service_statement'), 'Vorgesehene Leistungsaufstellung: Kompakt.');

        $settings = ['pdfTemplates' => ['offer' => 'compact', 'work_report' => 'unbekannt']];
        $this->assertSame(PdfTemplates::COMPACT, PdfTemplates::resolve($settings, 'offer'), 'Einstellung gilt.');
        $this->assertSame(PdfTemplates::COMPACT, PdfTemplates::resolve($settings, 'work_report'), 'Ungültiger Wert fällt auf den Standard zurück.');
        $this->assertSame(PdfTemplates::CLASSIC, PdfTemplates::resolve($settings, 'offer', 'classic'), 'Einmalige Auswahl hat Vorrang.');
        $this->assertSame(null, PdfTemplates::requested('quer'));
        $this->assertSame(null, PdfTemplates::requested(['classic']));
        $this->assertSame('compact', PdfTemplates::requested('compact'));

        $this->assertSame(['offer' => 'compact'], PdfTemplates::validate(['offer' => 'compact']));
        $this->assertThrows(InvalidArgumentException::class, fn () => PdfTemplates::validate(['rechnung' => 'classic']));
        $this->assertThrows(InvalidArgumentException::class, fn () => PdfTemplates::validate(['offer' => 'modern']));
        $this->assertSame('Aufmass_AM1_Kompakt.pdf', PdfTemplates::variantFileName('Aufmass_AM1.pdf', 'compact'));
        $this->assertSame('full', PdfTemplates::footer('offer'));
        $this->assertSame('contact', PdfTemplates::footer('measurement_proof'));
    }

    public function testMetricsAndExactRightAlignment(): void
    {
        $this->assertSame(9.44, round(HelveticaMetrics::width('W', 10), 2));
        $this->assertSame(5.56, round(SimplePdf::width('€', 10), 2), 'Euro-Zeichen mit Ziffernbreite.');
        $this->assertTrue(SimplePdf::width('Summe', 10, true) > SimplePdf::width('Summe', 10), 'Fett ist breiter.');
        $pdf = new SimplePdf(null);
        $pdf->textRight(500, 700, 10, '1.234,50 €');
        $x = 500 - SimplePdf::width('1.234,50 €', 10);
        $this->assertTrue(str_contains($pdf->output(), $this->n($x) . ' 700 Td'), 'Rechtsbündig nach tatsächlicher Breite.');
        $this->assertSame(['Betrag 1.234,50' . "\u{00A0}" . '€'], LetterheadPdf::wrapWidth('Betrag 1.234,50 €', 1000, 8), 'Betrag und Währung bleiben zusammen.');
        $this->assertTrue(count(LetterheadPdf::wrapWidth(str_repeat('Leistung ', 40), 200, 8)) > 1);
        $this->assertTrue(SimplePdf::width(LetterheadPdf::fit(str_repeat('x', 200), 50, 8), 8) <= 50);
    }

    /** Klassisch: Anschrift und Marken liegen unabhängig von Logo und Firmenname an derselben Stelle. */
    public function testClassicWindowGeometryIsFixed(): void
    {
        $positions = [];
        foreach ([self::COMPANY + ['logoData' => self::LOGO], ['companyName' => str_repeat('Sehr lange Firmenbezeichnung ', 4)] + self::COMPANY, self::COMPANY] as $settings) {
            $pdf = new LetterheadPdf($settings, null, 'offer');
            $this->assertSame(PdfTemplates::CLASSIC, $pdf->template());
            $pdf->begin('Angebot', 'Testprojekt', ['Musterkunde GmbH', 'z. Hd. Frau Muster', 'Musterstraße 1', '12345 Musterstadt'], [['Belegnummer', 'AG-1'], ['Datum', '01.12.2026']]);
            $output = $pdf->output();
            $positions[] = $this->position($output, 'Musterkunde GmbH');
            // Falzmarken 105/210 mm, Lochmarke 148,5 mm (y von unten).
            foreach ([105.0, 210.0, 148.5] as $millimetres) {
                $this->assertTrue(str_contains($output, ' ' . $this->n(SimplePdf::HEIGHT - $millimetres * self::MM) . ' m '), 'Marke bei ' . $millimetres . ' mm.');
            }
            [, $metaY] = $this->position($output, 'AG-1');
            $this->assertTrue($metaY <= SimplePdf::HEIGHT - 50 * self::MM + .01, 'Informationsblock beginnt bei 50 mm.');
        }
        $this->assertSame($positions[0], $positions[1]);
        $this->assertSame($positions[0], $positions[2]);
        [$x, $y] = $positions[0];
        $this->assertSame(round(25 * self::MM, 2), round($x, 2), 'Anschrift 5 mm im Anschriftfeld (25 mm vom Blattrand).');
        $top = SimplePdf::HEIGHT - 62.7 * self::MM;
        $bottom = SimplePdf::HEIGHT - 90 * self::MM;
        $this->assertTrue($y < $top && $y > $bottom, 'Erste Anschriftzeile in der Anschriftzone (62,7–90 mm).');
        [, $last] = $this->position($this->classic(['Musterkunde GmbH', 'z. Hd. Frau Muster', 'Musterstraße 1', '12345 Musterstadt'])->output(), '12345 Musterstadt');
        $this->assertTrue($last - 2.2 > $bottom, 'Letzte Zeile endet oberhalb der Feldunterkante.');
    }

    public function testClassicAddressOverflowIsVisible(): void
    {
        $fits = $this->classic(['Firma', 'Abteilung', 'z. Hd. Person', 'Zusatz', 'Straße 1', '12345 Ort', 'Deutschland']);
        $this->assertSame(false, $fits->addressOverflow(), 'Sieben Zeilen passen verkleinert.');
        $tooLong = $this->classic(array_map(static fn (int $line): string => 'Zeile ' . $line, range(1, 11)));
        $this->assertSame(true, $tooLong->addressOverflow());
        $this->assertTrue(str_contains($tooLong->output(), 'Anschrift passt nicht vollst'), 'Deutlicher Hinweis außerhalb des Fensters.');
    }

    public function testLogoWordmarkFooterAndPageNumbers(): void
    {
        $withLogo = new LetterheadPdf(self::COMPANY + ['logoData' => self::LOGO], null, 'offer');
        $withLogo->begin('Angebot', '', ['Kunde'], []);
        $output = $withLogo->output();
        $this->assertSame(1, substr_count($output, '/Subtype /Image'));
        $this->assertTrue(!str_contains($output, '/F2 15 Tf'), 'Mit Logo keine zusätzliche Wortmarke (kein doppelter Firmenname).');

        $without = new LetterheadPdf(self::COMPANY, null, 'offer');
        $without->begin('Angebot', '', ['Kunde'], []);
        $output = $without->output();
        $this->assertSame(0, substr_count($output, '/Subtype /Image'));
        $this->assertTrue(str_contains($output, '/F2 15 Tf') && str_contains($output, '(Muster Elektro GmbH) Tj'), 'Ohne Logo Wortmarke aus den Stammdaten.');
        $this->assertTrue(str_contains($output, 'IBAN DE00 1234') && !str_contains($output, 'Seite 1 von'), 'Volle Fußzeile; einseitig ohne Seitenzahl.');

        $technical = new LetterheadPdf(self::COMPANY, null, 'measurement_proof');
        $this->assertSame(PdfTemplates::COMPACT, $technical->template());
        $technical->begin('Aufmaßnachweis', 'Test', ['Kunde'], [['Aufmaßnummer', 'AM-1']]);
        $rows = array_map(static fn (int $index): array => ['cells' => [(string) $index, 'Leistung ' . $index, '1']], range(1, 90));
        $technical->section('Positionen');
        $technical->table([['label' => 'Pos.', 'width' => 40], ['label' => 'Leistung', 'width' => 300, 'wrap' => 1], ['label' => 'Menge', 'width' => 60, 'align' => 'right']], $rows);
        $output = $technical->output();
        $this->assertTrue(!str_contains($output, 'IBAN'), 'Technische Nachweise ohne Bankangaben.');
        $this->assertTrue(str_contains($output, 'Seite 1 von ') && str_contains($output, 'Leistung 90'), 'Mehrseitig mit „Seite x von y“.');
        $this->assertTrue(substr_count($output, '(Menge) Tj') >= 2, 'Tabellenkopf wird auf Folgeseiten wiederholt.');
        $this->assertTrue(str_contains($output, '(Aufma') && str_contains($output, ' AM-1) Tj'), 'Folgeseiten mit Dokumentbezug.');
    }

    /** Kompakt: Inhalt beginnt bei üblichen Daten innerhalb der ersten 70 mm. */
    public function testCompactContentStartsEarly(): void
    {
        $pdf = new LetterheadPdf(self::COMPANY + ['logoData' => self::LOGO], null, 'work_report');
        $pdf->begin('Rapport – Leistungsnachweis', 'Nr. RP-1', ['Musterkunde GmbH', 'Musterstraße 1', '12345 Musterstadt'], [
            ['Rapportnummer', 'RP-1'], ['Leistungsdatum', '01.12.2026'], ['Kundennummer', 'K-1'], ['Auftrag', 'AU-1 · Elektroinstallation'],
        ]);
        $this->assertTrue($pdf->y() >= SimplePdf::HEIGHT - 70 * self::MM, 'Inhalt beginnt spätestens bei 70 mm (y ' . $pdf->y() . ').');
        $this->assertTrue(!str_contains($pdf->output(), ' ' . $this->n(SimplePdf::HEIGHT - 105 * self::MM) . ' m '), 'Keine Falzmarken in der kompakten Vorlage.');
    }

    /** @param list<string> $recipient */
    private function classic(array $recipient): LetterheadPdf
    {
        $pdf = new LetterheadPdf(self::COMPANY, null, 'offer', 'classic');
        $pdf->begin('Angebot', '', $recipient, []);
        return $pdf;
    }

    /** @return array{0:float,1:float} */
    private function position(string $pdf, string $text): array
    {
        if (preg_match('/([0-9.]+) ([0-9.]+) Td \(' . preg_quote($text, '/') . '\) Tj/', $pdf, $match) !== 1) {
            throw new \RuntimeException('Text nicht gefunden: ' . $text);
        }
        return [(float) $match[1], (float) $match[2]];
    }

    private function n(float $value): string
    {
        $text = number_format($value, 2, '.', '');
        return rtrim(rtrim($text, '0'), '.');
    }
}
