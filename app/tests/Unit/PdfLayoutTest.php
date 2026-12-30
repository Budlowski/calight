<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Application\LetterheadPdf;
use App\Application\PdfSampleDocument;
use App\Application\PdfTemplates;
use App\Infrastructure\Pdf\HelveticaMetrics;
use App\Infrastructure\Pdf\PdfFont;
use App\Infrastructure\Pdf\SimplePdf;
use App\Tests\TestCase;
use InvalidArgumentException;

/**
 * Phase 5.7.1/5.7.1.1: Vorlagenauswahl, Seitengeometrie, Schrift, Logo, Fußzeile und Seitenumbrüche,
 * geprüft direkt am erzeugten PDF-Inhalt (unkomprimierte Inhaltsströme: „x y Td (Text) Tj“).
 */
final class PdfLayoutTest extends TestCase
{
    private const MM = 72 / 25.4;

    /** PNG 4 × 2 mit transparenten und halbtransparenten Pixeln. */
    private const PNG_LOGO = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAQAAAACCAYAAAB/qH1jAAAAB3RJTUUH6gwZDgQ7TBNmegAAABxJREFUCNdjEI3q+i8a1fWfAR2IRnU1MDAwMAAAejYFao9sIU4AAAAASUVORK5CYII=';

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

    /** 5.7.1.1: eingebettete Schrift als Standard, Helvetica laut Einstellung; Text bleibt als Text erhalten. */
    public function testEmbeddedFontAndFallbackSetting(): void
    {
        $noto = new LetterheadPdf(self::COMPANY, null, 'offer');
        $noto->begin('Angebot', 'Prüfung', ['Kunde'], []);
        $output = $noto->output();
        $this->assertTrue(str_contains($output, '/Subtype /TrueType /BaseFont /CLGHTA+NotoSans-Regular') && str_contains($output, '/FontFile2 '), 'Noto Sans wird eingebettet.');
        $this->assertTrue(str_contains($output, '/Encoding /WinAnsiEncoding') && str_contains($output, '(Angebot) Tj'), 'WinAnsi-Text bleibt durchsuchbar.');
        $this->assertTrue(!str_contains($output, '/BaseFont /Helvetica'));

        $helvetica = new LetterheadPdf(self::COMPANY + ['pdfFont' => PdfFont::HELVETICA], null, 'offer');
        $helvetica->begin('Angebot', 'Prüfung', ['Kunde'], []);
        $output = $helvetica->output();
        $this->assertTrue(str_contains($output, '/BaseFont /Helvetica ') && !str_contains($output, '/FontFile2'), 'Helvetica ohne Einbettung.');

        // Rechtsbündigkeit folgt den Metriken der eingebetteten Schrift.
        $pdf = new SimplePdf(null, PdfFont::notoSans());
        $pdf->textRight(500, 700, 10, '1.234,50 €');
        $x = 500 - PdfFont::notoSans()->width(SimplePdf::encode('1.234,50 €'), 10);
        $this->assertTrue(abs($x - (500 - SimplePdf::width('1.234,50 €', 10))) > .01, 'Andere Metriken als Helvetica.');
        $this->assertTrue(str_contains($pdf->output(), $this->n($x) . ' 700 Td'));
        $this->assertSame(PdfFont::NOTO_SANS, PdfFont::fromSetting(null)->key);
        $this->assertSame(PdfFont::NOTO_SANS, PdfFont::fromSetting('unbekannt')->key);
    }

    /** 5.7.1.1: lesbare Grundschrift (frühere 8 pt werden auf 9 pt angehoben). */
    public function testBaseFontSizeIsReadable(): void
    {
        $this->assertSame(9.0, LetterheadPdf::baseFontSize(8));
        $this->assertSame(9.0, LetterheadPdf::baseFontSize(null));
        $this->assertSame(9.0, LetterheadPdf::baseFontSize('x'));
        $this->assertSame(9.5, LetterheadPdf::baseFontSize('9.5'));
        $this->assertSame(10.5, LetterheadPdf::baseFontSize(14));
        $pdf = new LetterheadPdf(self::COMPANY, null, 'measurement_proof');
        $this->assertSame(9.0, $pdf->fontSize());
        $this->assertSame(8.25, $pdf->headerSize());
        $pdf->begin('Aufmaßnachweis', 'Test', ['Kunde'], [['Aufmaßnummer', 'AM-1']]);
        $pdf->paragraph('Fließtext');
        $output = $pdf->output();
        $this->assertTrue(str_contains($output, '/F1 10 Tf') && str_contains($output, '(Flie'), 'Fließtext 10 pt.');
        $this->assertTrue(str_contains($output, '/F1 7.5 Tf'), 'Fußzeile 7,5 pt.');
    }

    /** 5.7.1.1: PNG-Logo verlustfrei mit Transparenz (Alphamaske). */
    public function testPngLogoKeepsTransparency(): void
    {
        if (!function_exists('imagecreatefromstring')) {
            $this->assertTrue(true);
            return;
        }
        $pdf = new LetterheadPdf(self::COMPANY + ['logoData' => self::PNG_LOGO], null, 'offer');
        $pdf->begin('Angebot', '', ['Kunde'], []);
        $output = $pdf->output();
        $this->assertSame(1, substr_count($output, '/Im1 Do'));
        $this->assertTrue(str_contains($output, '/Width 4 /Height 2 /ColorSpace /DeviceRGB') && str_contains($output, '/SMask '), 'RGB-Bild mit Alphamaske.');
        $this->assertTrue(str_contains($output, '/ColorSpace /DeviceGray') && !str_contains($output, '/DCTDecode'), 'Keine verlustbehaftete Umwandlung.');
        $this->assertTrue(!str_contains($output, '/F2 15 Tf'), 'Mit PNG-Logo keine zusätzliche Wortmarke.');
    }

    /** 5.7.1.1: Spalten der Fußzeile nach Inhalt – lange Bankangaben bleiben vollständig. */
    public function testFooterKeepsLongValuesComplete(): void
    {
        $settings = ['iban' => 'DE53 1101 0101 5865 6377 48', 'bankName' => 'Volks- und Raiffeisenbank Musterstadt eG', 'owner' => 'Maximiliane Musterfrau-Beispielmann',
            'taxNumber' => '86/368/49672', 'vatId' => 'DE465072552', 'commercialRegister' => 'Amtsgericht Musterstadt HRB 123456', 'website' => 'www.muster-elektro-beispiel.de'] + self::COMPANY;
        $pdf = new LetterheadPdf($settings, null, 'offer');
        $pdf->begin('Angebot', '', ['Kunde'], []);
        $output = $pdf->output();
        foreach (['IBAN DE53 1101 0101 5865 6377 48', 'Volks- und Raiffeisenbank Musterstadt eG', 'Amtsgericht Musterstadt HRB 123456', 'USt-IdNr. DE465072552'] as $text) {
            $this->assertTrue(str_contains($output, '(' . SimplePdf::encode($text) . ') Tj'), 'Vollständig in der Fußzeile: ' . $text);
        }
    }

    /** 5.7.1.1: Der Summenblock steht nie allein auf einer Folgeseite; die letzte Zeile wandert mit. */
    public function testTotalsNeverStandAloneOnFollowPage(): void
    {
        $totals = [['Summe netto', '100,00 €'], ['Umsatzsteuer 19 %', '19,00 €'], ['Gesamtbetrag', '119,00 €', 'total']];
        $columns = [['label' => 'Pos.', 'width' => 40], ['label' => 'Leistung', 'width' => 360, 'wrap' => 1], ['label' => 'Gesamt', 'width' => 100, 'align' => 'right']];
        $build = static function (int $count, bool $keep) use ($totals, $columns): array {
            $pdf = new LetterheadPdf(self::COMPANY, null, 'offer');
            $pdf->begin('Angebot', 'Test', ['Kunde'], [['Belegnummer', 'AG-1']]);
            $rows = array_map(static fn (int $index): array => ['cells' => [(string) $index, 'Leistung Nummer ' . $index, '10,00 €']], range(1, $count));
            $pdf->table($columns, $rows, $keep ? $pdf->totalsHeight($totals) : 0);
            $pagesAfterTable = $pdf->pdf()->pageCount();
            $pdf->totals($totals);
            return [$pagesAfterTable, $pdf->pdf()->pageCount(), $pdf->output()];
        };
        // Zeilenzahl suchen, bei der ohne Zusammenhalten nur der Summenblock auf Seite 2 stünde.
        $count = null;
        for ($candidate = 5; $candidate <= 60; $candidate++) {
            [$afterTable, $afterTotals] = $build($candidate, false);
            if ($afterTable === 1 && $afterTotals === 2) {
                $count = $candidate;
                break;
            }
        }
        $this->assertTrue($count !== null, 'Grenzfall gefunden.');
        [$afterTable, $afterTotals, $output] = $build((int) $count, true);
        $this->assertSame(2, $afterTable, 'Letzte Zeile wechselt mit dem Summenblock auf die Folgeseite.');
        $this->assertSame(2, $afterTotals);
        $reference = strpos($output, '(' . SimplePdf::encode('Angebot · AG-1') . ') Tj');
        $this->assertTrue($reference !== false && strpos($output, '(Leistung Nummer ' . $count . ') Tj') > $reference, 'Letzte Position auf Seite 2.');
        $this->assertTrue(strpos($output, '(Leistung Nummer ' . ($count - 1) . ') Tj') < $reference, 'Vorletzte Position bleibt auf Seite 1.');
    }

    /** 5.7.1.1: Musterdokumente entsprechen der Dokumentart und sind in beiden Vorlagen gleich befüllt (Angebote: PdfTemplateTest). */
    public function testSampleDocumentsMatchDocumentTypes(): void
    {
        foreach (array_keys(PdfSampleDocument::KINDS) as $kind) {
            // Rechnungsmuster (Phase 5.7.3) enthalten Rechnungsangaben; geprüft in InvoiceDocumentTest.
            if (str_starts_with($kind, 'offer') || str_starts_with($kind, 'invoice')) {
                continue;
            }
            foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
                $pdf = PdfSampleDocument::render(self::COMPANY, $template, ['kind' => $kind]);
                $this->assertTrue(str_starts_with($pdf, '%PDF-1.4') && str_contains($pdf, '(MUSTER) Tj'), $kind . ' ' . $template);
                $this->assertTrue(str_contains($pdf, 'Musterbau Projektgesellschaft mbH'), 'Fiktiver Empfänger: ' . $kind);
                $this->assertTrue(!str_contains($pdf, '(Gesamtbetrag) Tj') && !str_contains($pdf, 'Sehr geehrte') && !str_contains($pdf, 'Zahlungsbedingungen'), 'Nachweis ohne Anrede und Rechnungsangaben: ' . $kind);
            }
        }
        $proof = PdfSampleDocument::render(self::COMPANY, PdfTemplates::COMPACT, ['kind' => 'measurement_proof']);
        $priced = PdfSampleDocument::render(self::COMPANY, PdfTemplates::COMPACT, ['kind' => 'measurement_priced']);
        $this->assertTrue(!str_contains($proof, '2,85') && str_contains($priced, '2,85'), 'Aufmaßnachweis ohne Preise, bewertetes Aufmaß mit Preisen.');
        $this->assertThrows(\LogicException::class, fn () => PdfSampleDocument::render(self::COMPANY, PdfTemplates::CLASSIC, ['kind' => 'offer']));
        $this->assertSame(null, PdfSampleDocument::kind('rechnung'));
    }

    /** 5.7.1.2: kurze Titelgruppen werden nie getrennt (Titel, Positionen und Titelsumme auf einer Seite). */
    public function testShortTitleGroupsStayTogether(): void
    {
        $columns = [['label' => 'Pos.', 'width' => 40], ['label' => 'Leistung', 'width' => 360, 'wrap' => 1], ['label' => 'Gesamt', 'width' => 100, 'align' => 'right']];
        $splits = 0;
        for ($filler = 10; $filler <= 60; $filler++) {
            $pdf = new LetterheadPdf(self::COMPANY, null, 'measurement_priced');
            $pdf->begin('Aufmaßnachweis', 'Test', ['Kunde'], [['Aufmaßnummer', 'AM-1']]);
            $rows = array_map(static fn (int $index): array => ['cells' => ['1.' . $index, 'Füllposition ' . $index, '1,00 €']], range(1, $filler));
            $rows[] = ['cells' => ['3', 'Unterverteilung'], 'bold' => true];
            $rows[] = ['cells' => ['3.01', 'Gruppenposition A', '10,00 €'], 'indent' => 1];
            $rows[] = ['cells' => ['3.02', 'Gruppenposition B', '20,00 €'], 'indent' => 1];
            $rows[] = ['cells' => ['', 'Summe 3 Unterverteilung', '30,00 €'], 'bold' => true, 'indent' => 1];
            $pdf->table($columns, $rows);
            $output = $pdf->output();
            $page = static function (string $text) use ($output): int {
                $position = strpos($output, '(' . SimplePdf::encode($text) . ') Tj');
                if ($position === false) {
                    throw new \RuntimeException('Text nicht gefunden: ' . $text);
                }
                $follow = strpos($output, '(' . SimplePdf::encode('Aufmaßnachweis · AM-1') . ') Tj');
                return $follow === false || $position < $follow ? 1 : 2;
            };
            $this->assertSame($page('Unterverteilung'), $page('Summe 3 Unterverteilung'), 'Titelgruppe zusammen bei ' . $filler . ' Füllzeilen.');
            $this->assertSame($page('Gruppenposition A'), $page('Gruppenposition B'), 'Positionen zusammen bei ' . $filler . ' Füllzeilen.');
            $splits += $page('Unterverteilung') === 2 && $page('Füllposition ' . $filler) === 1 ? 1 : 0;
        }
        $this->assertTrue($splits > 0, 'Mindestens ein Fall, in dem die Gruppe geschlossen auf die Folgeseite wechselt.');
    }

    /**
     * 5.7.2.1: Längere Titelgruppen wandern nur dann geschlossen auf die Folgeseite, wenn dabei höchstens 30 %
     * der Seite frei blieben; sonst beginnt die Gruppe auf der aktuellen Seite (kein halb leeres Blatt).
     */
    public function testLongTitleGroupsUseAvailableSpace(): void
    {
        $columns = [['label' => 'Pos.', 'width' => 40], ['label' => 'Leistung', 'width' => 360, 'wrap' => 1], ['label' => 'Gesamt', 'width' => 100, 'align' => 'right']];
        $started = 0;
        for ($filler = 1; $filler <= 40; $filler++) {
            $pdf = new LetterheadPdf(self::COMPANY, null, 'measurement_priced', 'classic');
            $pdf->begin('Aufmaßnachweis', 'Test', ['Kunde'], [['Aufmaßnummer', 'AM-1']]);
            $pdf->table($columns, array_map(static fn (int $index): array => ['cells' => ['1.' . $index, 'Füllposition ' . $index, '1,00 €']], range(1, $filler)));
            if ($pdf->pdf()->pageCount() !== 1) {
                break;
            }
            // Die Schwelle gilt an der Titelzeile, also nach Tabellenkopf (Linie, Abstände) und Blockabstand.
            $free = $pdf->remaining() - 30;
            $rows = [['cells' => ['3', 'Gruppentitel'], 'bold' => true]];
            foreach (range(1, 14) as $index) {
                $rows[] = ['cells' => ['3.' . $index, 'Gruppenposition ' . $index, '10,00 €'], 'indent' => 1];
            }
            $pdf->table($columns, $rows);
            $output = $pdf->output();
            $follow = strpos($output, '(' . SimplePdf::encode('Aufmaßnachweis · AM-1') . ') Tj');
            $title = strpos($output, '(Gruppentitel) Tj');
            $first = strpos($output, '(Gruppenposition 1) Tj');
            $this->assertTrue($title !== false && $first !== false);
            $titlePage = $follow === false || $title < $follow ? 1 : 2;
            $this->assertSame($titlePage, $follow === false || $first < $follow ? 1 : 2, 'Titel bleibt bei der ersten Position (' . $filler . ').');
            if ($titlePage === 2) {
                $this->assertTrue($free <= $pdf->contentHeight() * .3 + 1, 'Verschoben nur bei wenig freiem Platz (' . $filler . ': ' . round($free) . ' pt frei).');
            } elseif ($follow !== false && strpos($output, '(Gruppenposition 14) Tj') > $follow) {
                $started++;
            }
        }
        $this->assertTrue($started > 0, 'Mindestens ein Fall, in dem die Gruppe auf Seite 1 beginnt und fortgesetzt wird.');
    }

    /** 5.7.2.1: Eine kurze Tabelle wird nicht unter Verlust einer halben Seite zusammengehalten. */
    public function testTableKeepDoesNotWastePage(): void
    {
        $columns = [['label' => 'Pos.', 'width' => 40], ['label' => 'Leistung', 'width' => 360, 'wrap' => 1], ['label' => 'Gesamt', 'width' => 100, 'align' => 'right']];
        $rows = [['cells' => ['1', 'Titel'], 'bold' => true]];
        foreach (range(1, 15) as $index) {
            $rows[] = ['cells' => ['1.' . $index, 'Position ' . $index, '10,00 €'], 'indent' => 1];
        }
        $pdf = new LetterheadPdf(self::COMPANY, null, 'measurement_priced', 'classic');
        $pdf->begin('Aufmaßnachweis', 'Test', ['Kunde'], [['Aufmaßnummer', 'AM-1']]);
        $keep = $pdf->tableKeep($columns, $rows);
        $pdf->down(max(0, $pdf->remaining() - $pdf->contentHeight() * .42));
        $partial = $pdf->tableKeep($columns, $rows);
        $this->assertTrue($partial < $keep || $keep < 100, 'Bei großem Restplatz nur Kopf, Titel und erste Position reservieren.');
        $this->assertTrue($partial >= 40 && $partial < $pdf->contentHeight() * .2, 'Anfang der Tabelle: ' . round($partial) . ' pt.');
        $pdf->down(max(0, $pdf->remaining() - $pdf->contentHeight() * .15));
        $this->assertTrue($pdf->tableKeep($columns, $rows) > $partial, 'Bei wenig Restplatz die ganze kurze Tabelle zusammenhalten.');
    }

    /** 5.7.2.1: Belegnummern, Datumsangaben, Nummern und Beträge werden nie gekürzt. */
    public function testLongReferencesAreNeverClipped(): void
    {
        $pdf = new LetterheadPdf(self::COMPANY, null, 'service_statement', 'compact');
        $pdf->begin('Leistungsaufstellung', 'Test', ['Kunde'], [['Abrechnung', 'ABR-1']]);
        $label = 'Abschlag RE-2026-0412-NACHTRAG-17 vom 12.12.2026 (Bauabschnitt Erdgeschoss und Obergeschoss)';
        $short = [['Leistungen netto', '1.000,00 €', 'subtotal']];
        $long = [['Leistungen netto', '1.000,00 €', 'subtotal'], [$label, '−1.000,00 €', 'normal'], ['Verbleibender Rechnungsbetrag netto', '0,00 €', 'total']];
        $this->assertTrue($pdf->totalsHeight($long) - $pdf->totalsHeight($short) > 2 * ($pdf->fontSize() + .5) * 1.6, 'Lange Beschriftung mehrzeilig eingeplant.');
        $pdf->totals($long);
        $pdf->table([['label' => 'Pos.', 'width' => 20], ['label' => 'Leistung', 'width' => 360, 'wrap' => 1], ['label' => 'Menge', 'width' => 30, 'align' => 'right'], ['label' => 'Gesamt', 'width' => 50, 'align' => 'right']],
            [['cells' => ['10.01.03.004', 'Position mit langer Nummer', '12.345,678', '1.234.567,89 €']]]);
        $output = $pdf->output();
        $text = implode(' ', array_map(static fn (string $part): string => stripcslashes($part), preg_match_all('/\(((?:[^()\\\\]|\\\\.)*)\) Tj/', $output, $matches) ? $matches[1] : []));
        foreach (['RE-2026-0412-NACHTRAG-17', '12.12.2026', 'Obergeschoss)', '10.01.03.004', '12.345,678', '1.234.567,89'] as $part) {
            $this->assertTrue(str_contains($text, SimplePdf::encode($part)), 'Vollständig: ' . $part);
        }
        $this->assertTrue(!str_contains($text, SimplePdf::encode('…')), 'Keine Auslassungspunkte.');
    }

    /** 5.7.1.2: Kurztext hervorgehoben, Langtext regulär und etwas kleiner. */
    public function testShortAndLongTextHierarchy(): void
    {
        $pdf = new LetterheadPdf(self::COMPANY, null, 'offer');
        $pdf->begin('Angebot', 'Test', ['Kunde'], []);
        $pdf->table([['label' => 'Pos.', 'width' => 40], ['label' => 'Bezeichnung', 'width' => 360, 'wrap' => 1], ['label' => 'Gesamt', 'width' => 100, 'align' => 'right']], [
            ['cells' => ['1.01', 'Kurztext der Position', '10,00 €'], 'strong' => true, 'detail' => 'Ausführliche Leistungsbeschreibung'],
        ]);
        $output = $pdf->output();
        $this->assertSame(1, preg_match('/\/F2 9 Tf [^\n]*\(Kurztext der Position\) Tj/', $output), 'Kurztext fett.');
        $this->assertSame(1, preg_match('/\/F1 8\.5 Tf [^\n]*\(' . preg_quote(SimplePdf::encode('Ausführliche Leistungsbeschreibung'), '/') . '\) Tj/', $output), 'Langtext regulär, 8,5 pt.');
        $this->assertSame(1, preg_match('/\/F1 9 Tf [^\n]*\(10,00 \x80\) Tj/', $output), 'Beträge regulär.');
    }

    /** @param list<string> $recipient */
    private function classic(array $recipient): LetterheadPdf
    {
        $pdf = new LetterheadPdf(self::COMPANY, null, 'offer', 'classic');
        $pdf->begin('Angebot', '', $recipient, []);
        return $pdf;
    }

    /** @return array{0:float,1:float} */
    /** 5.7.4: Informationsblock rechtsbündig, Dokumentart auf Logounterkante, Abstand zur Projektüberschrift. */
    public function testInfoBlockAlignsRightAndHeaderSpacing(): void
    {
        $value = 'AU202612001 - Elektro-Rohinstallation fuer ein Einfamilienhaus mit sehr langer Auftragsbezeichnung Ende';
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            $pdf = new LetterheadPdf(self::COMPANY + ['logoData' => self::LOGO], null, 'service_statement', $template);
            $pdf->begin('Leistungsaufstellung', 'Regiearbeiten - 22.12.2026 - Rapport RP202612001', ['Musterkunde GmbH', 'Musterstrasse 1', '12345 Musterstadt'],
                [['Abrechnung', 'ABR202612004'], ['Datum', '27.12.2026'], ['Auftrag', $value]]);
            $output = $pdf->output();
            preg_match_all('/([0-9.]+) ([0-9.]+) Td \(((?:[^()\\\\]|\\\\.)*)\) Tj/', $output, $matches, PREG_SET_ORDER);
            $metaLines = [];
            foreach ($matches as [, $x, $y, $text]) {
                // PDF-Text ist Windows-1252; für die Breitenmessung zurück nach UTF-8.
                $text = (string) iconv('Windows-1252', 'UTF-8', stripcslashes($text));
                if (abs((float) $x + $pdf->pdf()->measure($text, $pdf->fontSize()) - $pdf->right()) < .1 && (float) $y < SimplePdf::HEIGHT - 30 * self::MM) {
                    $metaLines[] = [(float) $y, $text];
                }
            }
            $texts = implode(' ', array_column($metaLines, 1));
            foreach (['ABR202612004', '27.12.2026', 'AU202612001', 'Auftragsbezeichnung Ende'] as $part) {
                $this->assertTrue(str_contains($texts, $part), $template . ': Wert rechtsbündig am rechten Inhaltsrand und vollständig: ' . $part);
            }
            $this->assertTrue(count($metaLines) >= 4, $template . ': langer Wert bricht um.');
            [$labelX] = $this->position($output, 'Abrechnung');
            $this->assertTrue($labelX >= ($template === PdfTemplates::CLASSIC ? 125 : 108) * self::MM - .01, $template . ': Block bleibt in seiner Zone.');
            [, $subtitleY] = $this->position($output, 'Regiearbeiten - 22.12.2026 - Rapport RP202612001');
            $lowest = min(array_column($metaLines, 0));
            $this->assertTrue($lowest - $subtitleY >= 8 * self::MM - .01, $template . ': Abstand zur Projektüberschrift ' . round(($lowest - $subtitleY) / self::MM, 1) . ' mm.');
            if ($template === PdfTemplates::COMPACT) {
                [, $labelY] = $this->position($output, 'Leistungsaufstellung');
                preg_match_all('/ ([0-9.]+) m /', $output, $rules);
                $near = array_filter($rules[1], static fn (string $y): bool => abs((float) $y - ($labelY - 3 * self::MM)) < .1);
                $this->assertTrue($near !== [], 'Dokumentart 3 mm über der Trennlinie.');
            }
        }
    }

    /** Phase 5.7.4: Beschriftungsspalte nach der längsten Beschriftung; einzelne Summenzeile ohne Zusammenfassung. */
    public function testFactsLabelWidthAndSingleSumLine(): void
    {
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            $pdf = new LetterheadPdf(self::COMPANY, null, 'service_statement', $template);
            $pdf->begin('Leistungsaufstellung', 'Regiearbeiten', ['Musterkunde GmbH'], [['Abrechnung', 'ABR1']]);
            $pdf->facts([['Auftrag', 'Regiearbeiten - 22.12.2026'], ['Objekt', 'Musterhaus']]);
            $columns = [['label' => 'Pos.', 'width' => 46], ['label' => 'Leistung', 'width' => 300, 'wrap' => 60], ['label' => 'Gesamt netto', 'width' => 78, 'align' => 'right']];
            $pdf->table($columns, [['cells' => ['1', 'Elektroarbeiten', '120,00']]], $pdf->sumLineHeight());
            $pdf->sumLine('Summe der Leistungen netto', '120,00 EUR');
            $output = $pdf->output();
            [$labelX] = $this->position($output, 'Auftrag');
            [$valueX] = $this->position($output, 'Regiearbeiten - 22.12.2026');
            [$objectX] = $this->position($output, 'Musterhaus');
            $gap = $valueX - $labelX - $pdf->pdf()->measure('Auftrag', $pdf->fontSize() - 1);
            $this->assertTrue($gap >= 4 * self::MM && $gap <= 5 * self::MM, $template . ': 4–5 mm nach der längsten Beschriftung, nicht ' . round($gap / self::MM, 1) . ' mm.');
            $this->assertTrue(abs($valueX - $objectX) < .01, $template . ': Werte linksbündig untereinander.');
            $this->assertTrue(!str_contains($output, '(Zusammenfassung)'), $template . ': keine eigene Überschrift.');
            [$sumX, $sumY] = $this->position($output, '120,00 EUR');
            [, $rowY] = $this->position($output, '120,00');
            $this->assertTrue(abs($sumX + $pdf->pdf()->measure('120,00 EUR', $pdf->fontSize() + 2.5, true) - $pdf->right()) < .1, $template . ': Betrag rechtsbündig zur Spalte Gesamt netto.');
            $this->assertTrue($rowY - $sumY < 14 * self::MM, $template . ': Summe direkt unter der letzten Position.');
        }
    }

    /** Phase 5.7.4: Kurze Beschriftungen nie zeichenweise trennen – in beiden Schriften, Vorlagen und Größen. */
    public function testFactsNeverSplitShortLabels(): void
    {
        foreach ([PdfFont::NOTO_SANS, PdfFont::HELVETICA] as $font) {
            foreach ([9, 10.5] as $size) {
                foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
                    $pdf = new LetterheadPdf(self::COMPANY + ['pdfFont' => $font, 'baseFontSize' => $size], null, 'service_statement', $template);
                    $pdf->begin('Leistungsaufstellung', 'Elektroinstallation', ['Kunde'], [['Abrechnung', 'ABR1']]);
                    $pdf->facts([['Auftrag', 'AU202612001 Rohinstallation'], ['Einsatzort', 'Halle 4']]);
                    $pdf->facts([['Auftrag', 'Nur eine Angabe im Block']]);
                    $output = $pdf->output();
                    $context = $font . ' ' . $size . ' ' . $template;
                    $this->assertSame(2, substr_count($output, '(Auftrag) Tj'), $context . ': Beschriftung vollständig.');
                    $this->assertTrue(!str_contains($output, '(Auftra) Tj') && !str_contains($output, '(g) Tj'), $context . ': kein einzelner Buchstabe.');
                    $this->assertTrue(str_contains($output, '(Einsatzort) Tj'), $context);
                }
            }
        }
    }

    /** Phase 5.7.4: Angaben, die die Projektüberschrift schon enthält, erscheinen nicht noch einmal darunter. */
    public function testFactsSkipValuesRepeatedInSubtitle(): void
    {
        $pdf = new LetterheadPdf(self::COMPANY, null, 'service_statement', PdfTemplates::COMPACT);
        $pdf->begin('Leistungsaufstellung', 'Regiearbeiten - 22.12.2026 - Rapport RP202612001', ['Kunde'], [['Auftrag', 'AU202612001']]);
        $pdf->facts([['Auftrag', 'Regiearbeiten - 22.12.2026'], ['Objekt', 'Werkhalle Nord']], true);
        $output = $pdf->output();
        $this->assertSame(1, substr_count($output, '(Regiearbeiten - 22.12.2026) Tj') + substr_count($output, 'Regiearbeiten - 22.12.2026 - Rapport'), 'Bezeichnung nur in der Überschrift.');
        $this->assertTrue(str_contains($output, '(AU202612001) Tj'), 'Auftragsnummer bleibt im Informationsblock.');
        $this->assertTrue(str_contains($output, '(Werkhalle Nord) Tj'), 'Abweichende Angaben bleiben.');

        $pdf = new LetterheadPdf(self::COMPANY, null, 'service_statement', PdfTemplates::COMPACT);
        $pdf->begin('Leistungsaufstellung', 'Regiearbeiten', ['Kunde'], [['Auftrag', 'AU202612001']]);
        $pdf->facts([['Auftrag', 'Elektroinstallation Neubau']], true);
        $this->assertTrue(str_contains($pdf->output(), '(Elektroinstallation Neubau) Tj'), 'Unterschiedliche Bezeichnungen bleiben beide erhalten.');
    }

    /** Phase 5.7.4: Spaltenüberschriften nie abgeschnitten (bei Bedarf zweizeilig), starke Spalten fett. */
    public function testTableHeadersAreNeverClipped(): void
    {
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            $pdf = new LetterheadPdf(self::COMPANY, null, 'measurement_priced', $template);
            $pdf->begin('Aufmaß (bewertet)', 'Test', ['Kunde'], [['Aufmaßnummer', 'AM-1']]);
            $columns = [
                ['label' => 'Pos.', 'width' => 38], ['label' => 'Leistung', 'width' => 142, 'wrap' => 1], ['label' => 'Einh.', 'width' => 30],
                ['label' => 'Vereinbart', 'width' => 50, 'align' => 'right'], ['label' => 'Bisher', 'width' => 45, 'align' => 'right'],
                ['label' => 'Dieses Aufmaß', 'width' => 40, 'align' => 'right', 'strong' => true], ['label' => 'Gesamt', 'width' => 46, 'align' => 'right'],
                ['label' => 'EP netto', 'width' => 50, 'align' => 'right'], ['label' => 'Betrag netto', 'width' => 52, 'align' => 'right'],
            ];
            $pdf->table($columns, [['cells' => ['1.01', 'Leitung', 'm', '100', '30', '45', '75', '2,00 €', '90,00 €']]]);
            $output = $pdf->output();
            $this->assertTrue(!str_contains($this->texts($output), SimplePdf::encode('…')), $template . ': keine Auslassungspunkte im Tabellenkopf.');
            $this->assertTrue(str_contains($output, '(' . SimplePdf::encode('Dieses Aufmaß') . ') Tj')
                || (str_contains($output, '(Dieses) Tj') && str_contains($output, '(' . SimplePdf::encode('Aufmaß') . ') Tj')), $template . ': Überschrift vollständig.');
            $this->assertTrue(preg_match('/F2 [0-9.]+ Tf [^\n]* Td \(45\) Tj/', $output) === 1, $template . ': aktuelle Menge fett.');
        }
    }

    /** Phase 5.7.4: Titel- und Summenzeilen überspannen die leeren Spalten (kein Umbruch im Positionsraster). */
    public function testTitleAndSumRowsSpanEmptyColumns(): void
    {
        $columns = [
            ['label' => 'Pos.', 'width' => 38], ['label' => 'Leistung', 'width' => 100, 'wrap' => 1], ['label' => 'Einh.', 'width' => 30],
            ['label' => 'Vereinbart', 'width' => 60, 'align' => 'right'], ['label' => 'Bisher', 'width' => 60, 'align' => 'right'],
            ['label' => 'Gesamt', 'width' => 60, 'align' => 'right'], ['label' => 'Betrag netto', 'width' => 60, 'align' => 'right'],
        ];
        $pdf = new LetterheadPdf(self::COMPANY, null, 'measurement_priced', PdfTemplates::CLASSIC);
        $pdf->begin('Aufmaß (bewertet)', 'Test', ['Kunde'], [['Aufmaßnummer', 'AM-1']]);
        $pdf->table($columns, [
            ['cells' => ['1', 'Vorbereitung und Leitungswege'], 'bold' => true],
            ['cells' => ['1.01', 'Schlitz', 'm', '10', '2', '5', '50,00 €'], 'indent' => 1],
            ['cells' => ['', 'Summe 1 Vorbereitung und Leitungswege', '', '', '', '', '50,00 €'], 'bold' => true, 'indent' => 1],
        ]);
        $output = $pdf->output();
        $this->assertTrue(str_contains($output, '(Vorbereitung und Leitungswege) Tj'), 'Titel in einer Zeile.');
        $this->assertTrue(str_contains($output, '(Summe 1 Vorbereitung und Leitungswege) Tj'), 'Titelsumme bis zur Betragsspalte in einer Zeile.');
        $this->assertTrue(str_contains($output, '(Schlitz) Tj'), 'Normale Positionen bleiben im Raster.');
    }

    /**
     * Phase 5.7.4: Unterschrift, Name, Zeitpunkt, Hinweis und Prüfsumme bilden einen Block. Bei jeder Füllhöhe
     * stehen Prüfsumme und Unterschriftsfeld auf derselben Seite; die Prüfsumme ist vollständig und eindeutig bezeichnet.
     */
    public function testConfirmationBlockKeepsChecksumWithSignature(): void
    {
        $checksum = hash('sha256', 'Testnachweis');
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            for ($filler = 0; $filler <= 40; $filler++) {
                $pdf = new LetterheadPdf(self::COMPANY, null, 'work_report', $template);
                $pdf->begin('Rapport', 'Test', ['Kunde'], [['Rapportnummer', 'RP-1']]);
                for ($line = 0; $line < $filler; $line++) {
                    $pdf->paragraph('Füllzeile ' . $line);
                }
                $pdf->confirmationBlock(['Bestätigt.'], ['name' => 'Max Muster', 'date' => '22.12.2026 09:37 Uhr', 'note' => 'Digital vor Ort unterschrieben.',
                    'checksum' => $checksum, 'checksumLabel' => 'Prüfsumme der eingereichten Nachweisdaten zu Rapport RP-1 (SHA-256)']);
                $output = $pdf->output();
                $follow = strpos($output, '(' . SimplePdf::encode('Rapport · RP-1') . ') Tj');
                $page = static fn (string $text): int => $follow === false || strpos($output, $text) < $follow ? 1 : 2;
                $this->assertTrue(str_contains($output, $checksum), $template . ': Prüfsumme vollständig.');
                $this->assertTrue(!str_contains($this->texts($output), SimplePdf::encode('…')), $template . ': keine Auslassungspunkte.');
                $this->assertSame($page('(Unterschrift Kunde) Tj'), $page($checksum), $template . ' ' . $filler . ': Prüfsumme bei der Unterschrift.');
                $this->assertSame($page('(' . SimplePdf::encode('Bestätigung durch den Kunden') . ') Tj'), $page($checksum), $template . ' ' . $filler . ': Block zusammen.');
                $this->assertTrue(str_contains($output, 'Nachweisdaten zu Rapport RP-1'), $template . ': eindeutiger Bezug.');
            }
        }
    }

    /** Phase 5.7.4 (Tagesbericht): Informationsblock nur mit Nummern, Auftragstitel als Projektüberschrift, Bezeichnungen im Angabenblock. */
    public function testDailyReportHeaderShowsNumbersOnly(): void
    {
        $report = [
            'id' => 'tb-1', 'report_date' => '2026-12-22', 'title' => '', 'customer_id' => 'k1', 'customer_name' => 'Musterkunde GmbH', 'customer_number' => 'K-100',
            'order_id' => 'a1', 'order_number' => 'AU-7', 'order_title' => 'Elektroinstallation Neubau Halle 3', 'cost_center_id' => null,
            'object_id' => 'p1', 'object_number' => 'PR-9', 'object_name' => 'Gewerbepark Nord', 'creator_name' => 'Max Muster',
            'activities' => 'Leitungen verlegt.', 'entries' => [], 'notes' => '', 'attachments' => [],
        ];
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            $texts = $this->texts(\App\Application\DailyReportPdfService::render($report, self::COMPANY, static fn (): ?string => null, null, null, $template)['pdf']);
            $this->assertSame(1, substr_count($texts, 'Elektroinstallation Neubau Halle 3'), $template . ': Auftragstitel genau einmal (Projektüberschrift).');
            $this->assertTrue(str_contains($texts, 'AU-7') && !str_contains($texts, 'AU-7 ·'), $template . ': Auftragsnummer ohne Titel im Informationsblock.');
            $this->assertTrue(str_contains($texts, 'Gewerbepark Nord') && str_contains($texts, 'PR-9') && !str_contains($texts, 'PR-9 ·'), $template . ': Objekt getrennt nach Nummer und Bezeichnung.');
            $this->assertTrue(str_contains($texts, 'Max Muster'), $template . ': Ersteller im Angabenblock.');
        }
    }

    /** Phase 5.7.4: In allen Musterdokumenten stehen Auftrags- und Objektnummern ohne angehängte Bezeichnung. */
    public function testSampleDocumentsShowNumbersWithoutTitles(): void
    {
        foreach (array_keys(PdfSampleDocument::KINDS) as $kind) {
            if (str_starts_with($kind, 'offer')) {
                continue;
            }
            foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
                $texts = $this->texts(PdfSampleDocument::render(self::COMPANY, $template, ['kind' => $kind]));
                $this->assertTrue(preg_match('/(AU[-0-9]+|OBJ-0042) ' . preg_quote(\App\Infrastructure\Pdf\SimplePdf::encode('·'), '/') . '/', $texts) !== 1, $kind . ' ' . $template . ': Nummer ohne Bezeichnung.');
            }
        }
    }

    /**
     * RC-044/045/051/065: Auch sehr umfangreiche Unternehmensdaten erscheinen vollständig – in Fußzeile, Rücksendezeile
     * und Folgeseitenkopf, in beiden Vorlagen und in beiden Fußzeilenarten. Kein Auslassungszeichen, IBAN in Vierergruppen.
     */
    public function testExtremeCompanyDataIsNeverTruncated(): void
    {
        $settings = [
            'companyName' => 'Elektro- und Gebäudetechnik Mustermann-Beispielhausen Energie- und Kommunikationssysteme', 'legalForm' => 'GmbH & Co. KG',
            'street' => 'Hauptstraße der Ortsgemeinde Musterhausen-Nordwest', 'houseNumber' => '123a', 'postalCode' => '12345', 'city' => 'Musterstadt an der Beispielach',
            'phone' => '+49 1234 567890-100', 'email' => 'auftragsannahme@elektro-gebaeudetechnik-mustermann.example', 'website' => 'https://www.elektro-gebaeudetechnik-mustermann.example',
            'owner' => 'Maximiliane Musterfrau-Beispielmann', 'commercialRegister' => 'Amtsgericht Musterstadt an der Beispielach HRA 123456',
            'taxNumber' => '86/368/49672', 'vatId' => 'DE465072552', 'bankName' => 'Volks- und Raiffeisenbank Musterstadt an der Beispielach eG',
            'iban' => 'DE53110101015865637748', 'bic' => 'GENODEF1XYZ', 'footerText' => 'Muster-Fußzeilentext',
        ] + self::COMPANY;
        foreach (['offer' => true, 'time_statement' => false] as $type => $full) {
            foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
                $pdf = new LetterheadPdf($settings, null, $type, $template);
                $pdf->begin('Angebot', 'Sehr lange Projektbezeichnung', ['Kunde'], [['Angebots-Nr.', 'AG202612345']]);
                $pdf->table([['label' => 'Pos.', 'width' => 40], ['label' => 'Leistung', 'width' => 400, 'wrap' => 1], ['label' => 'Gesamt', 'width' => 100, 'align' => 'right']],
                    array_map(static fn (int $index): array => ['cells' => [(string) $index, 'Leistung ' . $index, '10,00 €']], range(1, 90)));
                $output = $pdf->output();
                $texts = $this->texts($output);
                $label = $type . ' ' . $template;
                $this->assertTrue($pdf->pdf()->pageCount() > 1, $label . ': mehrseitig (Folgeseitenkopf geprüft).');
                $this->assertTrue(!str_contains($texts, SimplePdf::encode('…')), $label . ': kein Auslassungszeichen.');
                foreach (['auftragsannahme@elektro-gebaeudetechnik-mustermann.example', 'https://www.elektro-gebaeudetechnik-mustermann.example', 'Muster-Fußzeilentext', 'AG202612345'] as $part) {
                    $this->assertTrue(str_contains($texts, SimplePdf::encode($part)), $label . ': vollständig ' . $part);
                }
                if ($full) {
                    foreach (['IBAN DE53 1101 0101 5865 6377 48', 'BIC GENODEF1XYZ', 'USt-IdNr. DE465072552', 'St.-Nr. 86/368/49672'] as $part) {
                        $this->assertTrue(str_contains($texts, SimplePdf::encode($part)), $label . ': vollständig in einer Zeile ' . $part);
                    }
                }
                // Firmierung vollständig (ggf. an Wortgrenzen umbrochen): jedes Wort kommt vor.
                foreach (preg_split('/ +/', $settings['companyName'] . ' ' . $settings['legalForm']) ?: [] as $word) {
                    $this->assertTrue(str_contains($texts, SimplePdf::encode($word)), $label . ': Firmierung enthält ' . $word);
                }
            }
        }
    }

    /**
     * RC-064: Extremfälle – lange Kunden-, Mitarbeiter-, Objekt- und Projektbezeichnungen, lange Artikelnummern,
     * mehrzeilige Beschreibungen, sehr große und negative Beträge, mehrseitige Tabellen mit mehreren Titeln und
     * Summen an der Seitengrenze. Alles bleibt vollständig (Umbruch statt Kürzung), keine Schrift unter 7 pt (RC-044).
     *
     * RC-074: Bewusst synthetischer Layout-Grenzfall. Positionen und Summen sind absichtlich NICHT rechnerisch
     * stimmig (positive Nettosumme, negativer Gesamtbetrag): geprüft werden nur Satz und Umbruch maximal breiter
     * positiver und negativer Beträge. Rechnerisch stimmige Großbeträge: testLargeConsistentAmountsFitTheTotals().
     */
    public function testExtremeContentStaysCompleteAndReadable(): void
    {
        $columns = [['label' => 'Pos.', 'width' => 40], ['label' => 'Leistung', 'width' => 250, 'wrap' => 1], ['label' => 'Art.-Nr.', 'width' => 70],
            ['label' => 'Menge', 'width' => 50, 'align' => 'right'], ['label' => 'Gesamt netto', 'width' => 90, 'align' => 'right']];
        $rows = [];
        for ($title = 1; $title <= 3; $title++) {
            $rows[] = ['cells' => [(string) $title, 'Titel ' . $title . ' mit sehr langer Bezeichnung für den Bauabschnitt mit mehreren Gewerken', '', '', ''], 'bold' => true];
            for ($position = 1; $position <= 12; $position++) {
                $rows[] = ['cells' => [$title . '.' . sprintf('%02d', $position), "Leistung {$title}.{$position}\nZweite Zeile der Beschreibung\nDritte Zeile",
                    'ART-1234567890-ABCDEFGH-XYZ', '1.234,567 Stk', $position % 4 === 0 ? '-1.234.567.890,12 €' : '123.456.789.012,34 €'],
                    'detail' => 'Langtext: ' . str_repeat('Kabel verlegen und anschließen. ', 6)];
            }
        }
        $totals = [['Summe netto', '999.999.999.999,99 €'], ['Gesamtbetrag', '-1.189.999.999.999,99 €', 'total']];
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            $pdf = new LetterheadPdf(self::COMPANY, null, 'offer', $template);
            $pdf->begin('Angebot', 'Erweiterung der Elektro- und Kommunikationsinstallation im Verwaltungsgebäude Nord einschließlich Tiefgarage und Außenanlagen',
                ['Gemeinnützige Wohnungsbau- und Siedlungsgenossenschaft Musterhausen-Beispielstadt eG', 'z. Hd. Frau Dr. Maximiliane Musterfrau-Beispielmann', 'Hauptstraße 123a', '12345 Musterstadt'],
                [['Angebots-Nr.', 'AG202612345'], ['Bearbeiter', 'Maximilian-Alexander von Mustermann-Beispielhausen']]);
            $pdf->table($columns, $rows, $pdf->totalsHeight($totals));
            $pages = $pdf->pdf()->pageCount();
            $pdf->totals($totals);
            $output = $pdf->output();
            $texts = $this->texts($output);
            $this->assertTrue($pages > 3, $template . ': mehrseitig.');
            // RC-071: Obergrenze nach der Spaltenbegrenzung; weniger Seiten sind zulässig.
            $limit = $template === PdfTemplates::CLASSIC ? 8 : 7;
            $this->assertTrue($pages <= $limit, $template . ': höchstens ' . $limit . ' Seiten (ist ' . $pages . ').');
            $this->assertSame($pages, $pdf->pdf()->pageCount(), $template . ': Summenblock steht mit der letzten Zeile auf derselben Seite.');
            $this->assertTrue(!str_contains($texts, SimplePdf::encode('…')), $template . ': keine Auslassungspunkte.');
            foreach (['123.456.789.012,34 €', '-1.234.567.890,12 €', '-1.189.999.999.999,99 €', 'Leistung 3.12', 'Dritte Zeile', 'AG202612345', 'Titel 3 mit sehr langer'] as $part) {
                $this->assertTrue(str_contains($texts, SimplePdf::encode($part)), $template . ': vollständig ' . $part);
            }
            foreach (['Maximilian-Alexander', 'Mustermann-', 'Beispielhausen', 'Siedlungsgenossenschaft', 'Musterhausen-Beispielstadt'] as $word) {
                $this->assertTrue(str_contains($texts, SimplePdf::encode($word)), $template . ': Name vollständig (ggf. umbrochen) ' . $word);
            }
            // RC-071: Artikelnummer begrenzt breit, vollständig und an Segmentgrenzen getrennt (kein Einzelzeichen-Rest).
            $this->assertSame(36, substr_count($output, '(ART-1234567890-) Tj'), $template . ': erste Zeile der Artikelnummer bis zur Segmentgrenze.');
            $this->assertSame(36, substr_count($output, '(ABCDEFGH-XYZ) Tj'), $template . ': zweite Zeile mit dem vollständigen Rest.');
            $this->assertSame(0, preg_match('/\((?:[^()\\\\]|\\\\.){1,2}\) Tj/', (string) preg_replace('/\((?:\d+(?:\.\d+)*|–|-)\) Tj/', '', $output)), $template . ': kein ein- oder zweistelliger Zeilenrest.');
            preg_match_all('/\/F\d+ ([0-9.]+) Tf/', $output, $sizes);
            $this->assertTrue(min(array_map('floatval', $sizes[1])) >= 7.0, $template . ': keine Schrift unter 7 pt.');
        }
    }

    /** RC-046/050: Ein Absatz braucht unter der letzten Grundlinie nur die Unterlänge – keine Folgeseite für eine passende Zeile. */
    public function testParagraphUsesRemainingSpaceExactly(): void
    {
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            $pdf = new LetterheadPdf(self::COMPANY, null, 'invoice', $template);
            $pdf->begin('Rechnung', 'Test', ['Kunde'], [['Rechnungs-Nr.', 'RE-1']]);
            $size = $pdf->fontSize() - .5;
            $pdf->down($pdf->remaining() - $size * .7);
            $pdf->paragraph('Nachweise: Aufmaß AM-1', $size);
            $this->assertSame(1, $pdf->pdf()->pageCount(), $template . ': passende Zeile bleibt auf der Seite.');
            $pdf->paragraph('Nächste Zeile', $size);
            $this->assertSame(2, $pdf->pdf()->pageCount(), $template . ': ohne Platz folgt die nächste Seite.');
        }
    }

    /** RC-068: Fehlen einem kurzen Absatz höchstens 4 pt, rückt er in den Blockabstand; bei mehr folgt eine neue Seite. */
    public function testShortParagraphSqueezesOnlySlightly(): void
    {
        foreach ([[2.0, 1], [6.0, 2]] as [$missing, $pages]) {
            $pdf = new LetterheadPdf(self::COMPANY, null, 'time_statement');
            $pdf->begin('Stundennachweis', 'Test', ['Mitarbeiter'], [['Zeitraum', 'KW 1']]);
            $pdf->paragraph('Vorheriger Block');
            $size = $pdf->fontSize() - .5;
            $need = 2 * $size * 1.34 + $size * .3;
            $pdf->down($pdf->remaining() - $need + $missing);
            $pdf->paragraph("Zeile eins\nZeile zwei\nZeile drei", $size);
            $this->assertSame($pages, $pdf->pdf()->pageCount(), "Fehlende {$missing} pt.");
        }
    }

    /**
     * RC-070: Kein Titel allein am Seitenende – auch wenn die Textspalte nicht die zweite ist, bei verschachtelten
     * Titeln und bei einer ersten Position, die höher als eine Seite ist (kein leeres Blatt, keine Endlosschleife).
     */
    public function testTitlesNeverStandAloneAtPageEnd(): void
    {
        $columns = [['label' => 'Pos.', 'width' => 40], ['label' => 'Art.-Nr.', 'width' => 70], ['label' => 'Leistung', 'width' => 250, 'wrap' => 1],
            ['label' => 'Menge', 'width' => 50, 'align' => 'right'], ['label' => 'Gesamt', 'width' => 90, 'align' => 'right']];
        $detail = str_repeat('Kabel verlegen und anschließen. ', 8);
        $rows = [
            ['cells' => ['1', '', 'Titel Eins', '', ''], 'bold' => true],
            ['cells' => ['1.1', '', 'Untertitel Eins', '', ''], 'bold' => true, 'indent' => 1],
            ['cells' => ['1.1.01', 'ART-1', 'Leistung Erste', '1 Stk', '10,00 €'], 'detail' => $detail],
            ['cells' => ['1.1.02', 'ART-2', 'Leistung Zweite', '1 Stk', '10,00 €'], 'detail' => $detail],
            ['cells' => ['2', '', 'Titel Zwei', '', ''], 'bold' => true],
            ['cells' => ['2.01', 'ART-3', 'Leistung Riesig', '1 Stk', '10,00 €'], 'detail' => str_repeat($detail, 14)],
        ];
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            for ($filler = 0; $filler <= 60; $filler += 2) {
                $pdf = new LetterheadPdf(self::COMPANY, null, 'offer', $template);
                $pdf->begin('Angebot', 'Test', ['Kunde'], [['Angebots-Nr.', 'AG-1']]);
                for ($line = 0; $line < $filler; $line++) {
                    $pdf->paragraph('Füllzeile ' . $line);
                }
                $pdf->table($columns, $rows);
                $output = $pdf->output();
                $marker = '(' . SimplePdf::encode('Angebot · AG-1') . ') Tj';
                $page = static function (string $text) use ($output, $marker): int {
                    $at = strpos($output, $text);
                    return 1 + substr_count(substr($output, 0, (int) $at), $marker);
                };
                $label = $template . ' ' . $filler;
                $this->assertSame($page('(Titel Eins) Tj'), $page('(Untertitel Eins) Tj'), $label . ': Titel mit Untertitel.');
                $this->assertSame($page('(Untertitel Eins) Tj'), $page('(Leistung Erste) Tj'), $label . ': Untertitel mit erster Position.');
                $this->assertSame($page('(Titel Zwei) Tj'), $page('(Leistung Riesig) Tj'), $label . ': Titel mit überhoher erster Position.');
                $this->assertSame($pdf->pdf()->pageCount(), substr_count($output, $marker) + 1, $label . ': jede Folgeseite mit Kopf, kein leeres Blatt.');
                $this->assertTrue($pdf->pdf()->pageCount() < 12, $label . ': endliche Seitenzahl.');
            }
        }
    }

    /** RC-047: Einfache Feldbezeichnungen werden nie mitten im Wort getrennt (auch im schmalen Infoblock der klassischen Vorlage). */
    public function testMetaLabelsAreNeverSplitWithinAWord(): void
    {
        $pdf = new LetterheadPdf(self::COMPANY, null, 'purchase_order', PdfTemplates::CLASSIC);
        $pdf->begin('Bestellung', 'Test', ['Lieferant'], [['Lieferantennummerangabe', '70002'], ['Gewünschte Lieferung', '03.12.2026']]);
        $texts = $this->texts($pdf->output());
        $this->assertTrue(str_contains($texts, 'Lieferantennummerangabe'), 'Langes Einzelwort bleibt ganz.');
        $this->assertTrue(str_contains($texts, SimplePdf::encode('Gewünschte')) && str_contains($texts, 'Lieferung'), 'Mehrere Wörter brechen nur an Wortgrenzen um.');
    }

    /** RC-056/057: Optionale Spalten entfallen nur, wenn keine Zeile einen Wert enthält. */
    public function testEmptyOptionalColumnIsDroppedOnlyWithoutValues(): void
    {
        $columns = [['label' => 'Mitarbeiter', 'width' => 120], ['label' => 'Tätigkeitsart', 'width' => 110, 'wrap' => 1, 'optional' => true],
            ['label' => 'Tätigkeit', 'width' => 205, 'wrap' => 1], ['label' => 'Stunden', 'width' => 70, 'align' => 'right']];
        $render = function (string $kind) use ($columns): string {
            $pdf = new LetterheadPdf(self::COMPANY, null, 'work_report');
            $pdf->begin('Rapport', 'Test', ['Kunde'], []);
            $pdf->table($columns, [['cells' => ['Jonas Helmbrecht', $kind, 'Verwaltung', '1 h']], ['cells' => ['Tobias Wendel', '–', 'Wartung', '2 h']]]);
            return $this->texts($pdf->output());
        };
        $this->assertTrue(!str_contains($render('–'), SimplePdf::encode('Tätigkeitsart')), 'Durchgehend leer: Spalte entfällt.');
        $with = $render('Montage');
        $this->assertTrue(str_contains($with, SimplePdf::encode('Tätigkeitsart')) && str_contains($with, 'Montage'), 'Ein Wert vorhanden: Spalte bleibt.');
        $this->assertTrue(str_contains($with, 'Jonas Helmbrecht'), 'Mitarbeitername einzeilig.');
    }

    /**
     * RC-072: Eine digitale Unterschrift wird als Bild im Unterschriftsfeld gesetzt; fehlt die Grafik oder ist sie
     * nicht lesbar, steht kein leeres Feld mit „Digital vor Ort unterschrieben“, sondern ein offener Hinweis.
     */
    public function testSignatureIsEmbeddedOrMissingGraphicIsNamed(): void
    {
        $signature = PdfSampleDocument::sampleSignature();
        $this->assertTrue(is_string($signature), 'GD erzeugt die Musterunterschrift.');
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            foreach (['ok' => $signature, 'missing' => null, 'broken' => 'kein Bild'] as $case => $image) {
                $pdf = new LetterheadPdf(self::COMPANY, null, 'work_report', $template);
                $pdf->begin('Rapport', '', ['Kunde'], [['Rapport-Nr.', 'RP-1']]);
                $pdf->confirmationBlock(['Bestätigt.'], ['name' => 'Max Beispiel', 'date' => '01.12.2026', 'note' => 'Digital vor Ort unterschrieben.', 'signature' => $image, 'signatureExpected' => true]);
                $output = $pdf->output();
                $texts = $this->texts($output);
                $hint = str_contains($texts, SimplePdf::encode('Unterschriftsgrafik ist nicht darstellbar'));
                $this->assertSame($case === 'ok', str_contains($output, '/Subtype /Image'), $template . '/' . $case . ': Bild eingebettet.');
                $this->assertSame($case !== 'ok', $hint, $template . '/' . $case . ': Hinweis nur ohne darstellbare Grafik.');
                $this->assertSame(1, $pdf->pdf()->pageCount(), $template . '/' . $case . ': eine Seite.');
            }
        }
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            $sample = PdfSampleDocument::render(self::COMPANY, $template, ['kind' => 'work_report']);
            $this->assertTrue(str_contains($sample, '/Subtype /Image') && str_contains($sample, '/DCTDecode'), $template . ': Muster-Rapport zeigt die fiktive Unterschrift.');
        }
    }

    /** RC-073: Kabeltyp und Maßangabe (NYM-J 3 × 1,5 mm²) bleiben bei ausreichender Spaltenbreite zusammen. */
    public function testDimensionTermsStayTogether(): void
    {
        $pdf = new LetterheadPdf(self::COMPANY, null, 'measurement', PdfTemplates::CLASSIC);
        $lines = new \ReflectionMethod($pdf, 'lines');
        foreach ([80.0, 110.0, 150.0] as $width) {
            $result = array_map(static fn (string $line): string => str_replace("\u{00A0}", ' ', $line), $lines->invoke($pdf, 'Mantelleitung NYM-J 3 × 1,5 mm² verlegen, Kabelrinne 200 × 60 mm', $width, 9.0));
            $this->assertTrue(array_filter($result, static fn (string $line): bool => str_contains($line, 'NYM-J 3 × 1,5 mm²')) !== [], $width . ' pt: Fachbegriff zusammen.');
            $this->assertTrue(array_filter($result, static fn (string $line): bool => str_contains($line, '200 × 60 mm')) !== [], $width . ' pt: Maßangabe zusammen.');
        }
    }

    /**
     * RC-074: Rechnerisch stimmiger Extremfall – drei Positionen à 333.333.333.333,33 € ergeben die Nettosumme,
     * 19 % Umsatzsteuer (kaufmännisch gerundet) und der Bruttobetrag passen zusammen und stehen vollständig im Summenblock.
     */
    public function testLargeConsistentAmountsFitTheTotals(): void
    {
        $unit = \Brick\Math\BigDecimal::of('333333333333.33');
        $net = $unit->multipliedBy(3);
        $tax = $net->multipliedBy('0.19')->toScale(2, \Brick\Math\RoundingMode::HALF_UP);
        $gross = $net->plus($tax);
        $money = static fn (\Brick\Math\BigDecimal $value): string => number_format((float) (string) $value->toScale(0, \Brick\Math\RoundingMode::DOWN), 0, ',', '.') . ',' . substr((string) $value->toScale(2), -2) . ' €';
        $this->assertSame('999.999.999.999,99 €', $money($net));
        $this->assertSame('1.189.999.999.999,99 €', $money($gross));
        $columns = [['label' => 'Pos.', 'width' => 40], ['label' => 'Leistung', 'width' => 300, 'wrap' => 1], ['label' => 'Gesamt netto', 'width' => 160, 'align' => 'right']];
        $rows = array_map(static fn (int $index): array => ['cells' => ['1.0' . $index, 'Großprojekt Abschnitt ' . $index, $money($unit)]], [1, 2, 3]);
        $totals = [['Summe netto', $money($net)], ['zzgl. 19 % USt.', $money($tax)], ['Gesamtbetrag', $money($gross), 'total']];
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            $pdf = new LetterheadPdf(self::COMPANY, null, 'invoice', $template);
            $pdf->begin('Rechnung', '', ['Kunde'], [['Rechnungs-Nr.', 'RE-1']]);
            $pdf->table($columns, $rows, $pdf->totalsHeight($totals));
            $pdf->totals($totals);
            $texts = $this->texts($pdf->output());
            foreach (['333.333.333.333,33', '999.999.999.999,99', '190.000.000.000,00', '1.189.999.999.999,99'] as $amount) {
                $this->assertTrue(str_contains($texts, $amount), $template . ': vollständig ' . $amount);
            }
            $this->assertSame(1, $pdf->pdf()->pageCount(), $template . ': eine Seite.');
        }
    }

    /**
     * RC-075: Die Überschrift „Fotos“ steht nie allein am Seitenende, auch wenn die erste Fotozeile wegen langer
     * Dateinamen höher ist; Bildunterschrift und Bild bleiben zusammen. Fehlende Bilddateien erhalten einen Platzhalter.
     */
    public function testPhotoHeadingStaysWithFirstPhotoRow(): void
    {
        $long = 'Sehr_langer_Dateiname_der_Baustellendokumentation_Untergeschoss_Technikraum_Nord_2026-12-22_Aufnahme_0001.jpg';
        $moved = 0;
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            for ($repeat = 20; $repeat <= 60; $repeat++) {
                $report = [
                    'id' => 'tb-1', 'report_date' => '2026-12-22', 'title' => '', 'customer_id' => 'k1', 'customer_name' => 'Musterkunde GmbH', 'customer_number' => 'K-100',
                    'order_id' => 'a1', 'order_number' => 'AU-7', 'order_title' => 'Halle 3', 'cost_center_id' => null,
                    'object_id' => null, 'creator_name' => 'Max Muster', 'entries' => [], 'notes' => '',
                    'activities' => str_repeat('Arbeiten im Technikraum ausgeführt, Leitungen verlegt und geprüft. ', $repeat),
                    'attachments' => [['id' => 'f1', 'name' => $long, 'mimeType' => 'image/jpeg'], ['id' => 'f2', 'name' => 'Trasse.jpg', 'mimeType' => 'image/jpeg']],
                ];
                $previous = ini_set('error_log', '/dev/null');
                $output = \App\Application\DailyReportPdfService::render($report, self::COMPANY, static fn (): ?string => null, null, null, $template)['pdf'];
                ini_set('error_log', (string) $previous);
                $follow = strpos($output, '(' . SimplePdf::encode('Tagesbericht · 22.12.2026') . ') Tj');
                $page = static function (string $text) use ($output, $follow): int {
                    $position = strpos($output, '(' . SimplePdf::encode($text) . ') Tj');
                    if ($position === false) {
                        throw new \RuntimeException('Text nicht gefunden: ' . $text);
                    }
                    return $follow === false || $position < $follow ? 1 : 2;
                };
                $this->assertSame($page('Fotos'), $page('Sehr_langer_Dateiname_der_'), $template . ' ' . $repeat . ': Überschrift mit erster Fotozeile.');
                $this->assertSame($page('Sehr_langer_Dateiname_der_'), $page('Bilddatei nicht verfügbar'), $template . ' ' . $repeat . ': Bild und Unterschrift zusammen.');
                $moved += $page('Fotos') === 2 && $page('Tätigkeiten') === 1 ? 1 : 0;
            }
        }
        $this->assertTrue($moved > 0, 'Seitenwechsel vor den Fotos geprüft.');
    }

    /** Nur die gesetzten Texte (Tj), nicht eingebettete Schrift- oder Bilddaten. */
    private function texts(string $pdf): string
    {
        return implode(' ', array_map(static fn (string $part): string => stripcslashes($part), preg_match_all('/\(((?:[^()\\\\]|\\\\.)*)\) Tj/', $pdf, $matches) ? $matches[1] : []));
    }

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
