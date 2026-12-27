<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Application\InvoicePdf;
use App\Application\InvoiceService;
use App\Application\PdfSampleDocument;
use App\Application\PdfTemplates;
use App\Domain\Billing\InvoiceDocument;
use App\Tests\TestCase;

/** Phase 5.7.3: Umsatzsteuer, Rechnungsabschluss und Pflichthinweise eigener Rechnungen (ohne Datenbank). */
final class InvoiceDocumentTest extends TestCase
{
    private const COMPANY = ['companyName' => 'Muster Elektro GmbH', 'street' => 'Werkstraße', 'houseNumber' => '1', 'postalCode' => '12345', 'city' => 'Musterstadt',
        'taxNumber' => '12/345/67890', 'vatId' => 'DE123456789', 'bankName' => 'Musterbank', 'iban' => 'DE02120300000000202051', 'bic' => 'BYLADEM1001',
        'accentColor' => '#1f4e79', 'showHeader' => false, 'showFooter' => false];

    public function testPracticeExampleFinalInvoice(): void
    {
        // Gesamtleistung 5.753,34 netto, Abschläge 1.000 + 1.500 netto (vereinnahmt), 19 %.
        $closing = InvoiceDocument::closing('final', 'standard', '19', '5753.34', [], [
            ['label' => 'Abschlag RE1', 'net' => '1000.00'], ['label' => 'Abschlag RE2', 'net' => '1500.00'],
        ]);
        $this->assertSame(['5753.34', '1093.13', '6846.47'], [$closing['rows'][0]['net'], $closing['rows'][0]['tax'], $closing['rows'][0]['gross']], 'Gesamtleistung.');
        $this->assertSame(['-1000.00', '-190.00', '-1190.00'], [$closing['rows'][1]['net'], $closing['rows'][1]['tax'], $closing['rows'][1]['gross']]);
        $this->assertSame(['-1500.00', '-285.00', '-1785.00'], [$closing['rows'][2]['net'], $closing['rows'][2]['tax'], $closing['rows'][2]['gross']]);
        $this->assertSame(['3253.34', '618.13', '3871.47'], [$closing['net'], $closing['tax'], $closing['gross']], 'Zahlbetrag.');
        $this->assertSame('Zahlbetrag', end($closing['rows'])['label']);
    }

    public function testRoundingDifferenceIsAbsorbedExactly(): void
    {
        // 100,03 × 19 % = 19,0057 → 19,01; Abschlag 50,01 → 9,5019 → 9,50; Rest 50,02 × 19 % wäre 9,50,
        // abgesetzt wird aber exakt: 19,01 − 9,50 = 9,51. Gesamtleistung brutto − Abzug brutto = Zahlbetrag.
        $closing = InvoiceDocument::closing('final', 'standard', '19', '100.03', [], [['label' => 'Abschlag', 'net' => '50.01']]);
        $this->assertSame(['50.02', '9.51', '59.53'], [$closing['net'], $closing['tax'], $closing['gross']]);
        $this->assertSame('59.53', number_format((float) $closing['rows'][0]['gross'] + (float) $closing['rows'][1]['gross'], 2, '.', ''));
        // Kaufmännische Rundung je Betrag (0,5 Cent aufwärts).
        $this->assertSame(['0.10', '0.09', '1.90'], [(string) InvoiceDocument::tax('0.50', 'standard', '19'), (string) InvoiceDocument::tax('0.47', 'standard', '19'), (string) InvoiceDocument::tax('10.00', 'standard', '19')]);
        $this->assertSame('0.70', (string) InvoiceDocument::tax('10.00', 'standard', '7'));
    }

    public function testFinalWithPreviousInvoiceAndZeroFinal(): void
    {
        $closing = InvoiceDocument::closing('final', 'standard', '19', '3000.00', [['label' => 'Teilrechnung RE1', 'net' => '1200.00']], [['label' => 'Abschlag RE2', 'net' => '800.00']]);
        $this->assertSame(['1000.00', '190.00', '1190.00'], [$closing['net'], $closing['tax'], $closing['gross']]);
        $this->assertSame(4, count($closing['rows']), 'Gesamtleistung, Teilrechnung, Abschlag, Zahlbetrag.');
        $zero = InvoiceDocument::closing('final', 'standard', '19', '1000.00', [], [['label' => 'Abschlag', 'net' => '1000.00']]);
        $this->assertSame(['0.00', '0.00', '0.00'], [$zero['net'], $zero['tax'], $zero['gross']], 'Schlussrechnung über 0,00 €.');
    }

    public function testReverseChargeAndSmallBusinessAreNoZeroRate(): void
    {
        foreach (['reverse_charge', 'small_business'] as $mode) {
            $closing = InvoiceDocument::closing('invoice', $mode, '19', '1234.56');
            $this->assertSame(['1234.56', '0.00', '1234.56'], [$closing['net'], $closing['tax'], $closing['gross']], $mode);
            $this->assertSame('Umsatzsteuer', InvoiceDocument::taxLabel($mode, '19'), 'Keine Satzangabe „0 %“.');
            $this->assertTrue(InvoiceDocument::taxNote($mode) !== '', 'Pflichthinweis.');
        }
        $this->assertTrue(str_contains(InvoiceDocument::taxNote('reverse_charge'), 'Steuerschuldnerschaft des Leistungsempfängers'));
        $this->assertTrue(str_contains(InvoiceDocument::taxNote('small_business'), '§ 19 UStG'));
        $this->assertSame('', InvoiceDocument::taxNote('standard'));
        $this->assertSame(['Umsatzsteuer 19 %', 'Umsatzsteuer 7 %', 'Umsatzsteuer 10,7 %'], [InvoiceDocument::taxLabel('standard', '19.00'), InvoiceDocument::taxLabel('standard', '7'), InvoiceDocument::taxLabel('standard', '10.70')]);
    }

    public function testCorrectionAmounts(): void
    {
        // Vollständiges Storno übernimmt die Steuer des Originals exakt, Teilkorrektur rechnet Netto × Satz.
        $this->assertSame(['net' => '-100.03', 'tax' => '-19.01', 'gross' => '-119.04'], InvoiceDocument::correctionAmounts('100.03', 'standard', '19', -1, ['net' => '100.03', 'tax' => '19.01']));
        $this->assertSame(['net' => '-50.00', 'tax' => '-9.50', 'gross' => '-59.50'], InvoiceDocument::correctionAmounts('50.00', 'standard', '19', -1, ['net' => '100.03', 'tax' => '19.01']));
        $this->assertSame(['net' => '119.04', 'tax' => '0.00', 'gross' => '119.04'], InvoiceDocument::correctionAmounts('119.04', 'small_business', '0', 1));
        $this->assertSame('2027-01-10', InvoiceDocument::dueDate('2026-12-27', 14));
        $this->assertSame(['Rechnungskorrektur', 'Stornorechnung'], array_values(InvoiceDocument::CORRECTION_LABELS), 'Nie „Gutschrift“.');
    }

    public function testInvoicePdfShowsMandatoryDataInBothTemplates(): void
    {
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            foreach ([false, true] as $final) {
                $data = PdfSampleDocument::invoiceData(self::COMPANY, $template, ['Musterkunde GmbH', 'Kundenweg 2', '54321 Kundenstadt'], $final);
                $pdf = InvoicePdf::document($data, self::COMPANY);
                $this->assertTrue(str_starts_with($pdf, '%PDF-'), 'PDF erzeugt.');
                // Kopf und Fuß werden für Rechnungen unabhängig von „ausblenden“ gezeigt (Steuernummer, Bank).
                $this->assertTrue(str_contains($pdf, 'St.-Nr. 12/345/67890'), 'Steuernummer im Fuß (' . $template . ').');
                $this->assertTrue(str_contains($pdf, 'DE02 1203 0000 0000 2020 51'), 'Bankverbindung, IBAN in Vierergruppen.');
                $this->assertTrue(str_contains($pdf, $data['number']), 'Rechnungsnummer.');
            }
            $small = PdfSampleDocument::invoiceData(self::COMPANY, $template, ['Musterkunde GmbH', 'Kundenweg 2', '54321 Kundenstadt'], false, 'small_business', '0');
            $this->assertSame('0.00', $small['totals']['tax']);
            $correction = InvoicePdf::document(PdfSampleDocument::correctionData(self::COMPANY, $template, ['Musterkunde GmbH', 'Kundenweg 2', '54321 Kundenstadt']), self::COMPANY);
            $this->assertTrue(!str_contains($correction, 'Gutschrift'), 'Korrekturbeleg ohne „Gutschrift“.');
        }
    }

    /** Phase 5.7.3.1: festgeschriebene Steuer früherer Belege wird exakt abgesetzt, nicht neu gerechnet. */
    public function testFrozenTaxOfEarlierDocumentsIsDeductedExactly(): void
    {
        // Eigene Rechnung 100,03 (19,01) mit Korrektur −50,01 (−9,50): wirksam 50,02 netto mit 9,51 Steuer;
        // neu gerechnet wären es 9,50. Abgesetzt wird der festgeschriebene Betrag.
        $closing = InvoiceDocument::closing('final', 'standard', '19', '1000.00', [], [['label' => 'Abschlag', 'net' => '50.02', 'tax' => '9.51']]);
        $this->assertSame(['-50.02', '-9.51', '-59.53'], [$closing['rows'][1]['net'], $closing['rows'][1]['tax'], $closing['rows'][1]['gross']]);
        $this->assertSame(['949.98', '180.49', '1130.47'], [$closing['net'], $closing['tax'], $closing['gross']]);
        $computed = InvoiceDocument::closing('final', 'standard', '19', '1000.00', [], [['label' => 'Abschlag', 'net' => '50.02', 'tax' => null]]);
        $this->assertSame('180.50', $computed['tax'], 'Ohne Festschreibung: Netto × Satz.');
        $exempt = InvoiceDocument::closing('final', 'small_business', '0', '1000.00', [], [['label' => 'Abschlag', 'net' => '50.02', 'tax' => '9.51']]);
        $this->assertSame('0.00', $exempt['tax'], 'Ohne Steuerausweis wird keine Steuer abgesetzt.');
    }

    public function testCompactTotalsAndIban(): void
    {
        $this->assertSame(false, InvoiceDocument::hasSettlement(InvoiceDocument::closing('invoice', 'standard', '19', '100.00')));
        $this->assertSame(false, InvoiceDocument::hasSettlement(InvoiceDocument::closing('final', 'standard', '19', '100.00')), 'Schlussrechnung ohne Abzüge: kompakter Block.');
        $this->assertSame(true, InvoiceDocument::hasSettlement(InvoiceDocument::closing('final', 'standard', '19', '100.00', [], [['label' => 'Abschlag', 'net' => '10.00']])));
        $this->assertSame('DE02 1203 0000 0000 2020 51', InvoiceDocument::formatIban('de02120300000000202051'));
        $this->assertSame('DE02 1203 0000 0000 2020 51', InvoiceDocument::formatIban('DE02 1203 0000 0000 2020 51'));
        $this->assertSame('keine IBAN', InvoiceDocument::formatIban('keine IBAN'), 'Andere Angaben bleiben unverändert.');

        $recipient = ['Musterkunde GmbH', 'Kundenweg 2', '54321 Kundenstadt'];
        foreach ([PdfTemplates::CLASSIC, PdfTemplates::COMPACT] as $template) {
            $simple = InvoicePdf::document(PdfSampleDocument::invoiceData(self::COMPANY, $template, $recipient, false), self::COMPANY);
            $this->assertTrue(str_contains($simple, 'Summe netto') && str_contains($simple, 'Gesamtbetrag brutto'), 'Kompakter Summenblock (' . $template . ').');
            $this->assertTrue(!str_contains($simple, 'Rechnungsabschluss') && !str_contains($simple, '(Verrechnung)'), 'Keine Verrechnungstabelle ohne Verrechnung.');
            $final = InvoicePdf::document(PdfSampleDocument::invoiceData(self::COMPANY, $template, $recipient, true), self::COMPANY);
            $this->assertTrue(str_contains($final, 'Zahlbetrag brutto') && !str_contains($final, 'Rechnungsabschluss'), 'Schlussrechnung mit Verrechnung, ohne doppelte Überschrift.');
        }
    }

    /** Phase 5.7.3.1: Leistungszeitraum aus allen Quellen; Aufmaßdatum ist kein Leistungsdatum. */
    public function testServicePeriodFromSources(): void
    {
        $row = ['kind' => 'invoice', 'period_from' => '2026-12-22', 'period_to' => '2026-12-22'];
        $withPeriod = InvoiceService::derivePeriod($row, [['measurement_number' => 'AM1', 'measurement_date' => '2026-12-20', 'service_from' => '2026-12-18', 'service_to' => '2026-12-20']],
            [['number' => 'RP1', 'from' => '2026-12-22', 'to' => '2026-12-22']]);
        $this->assertSame(['2026-12-18', '2026-12-22', []], [$withPeriod['from'], $withPeriod['to'], $withPeriod['hints']], 'Aufmaß- und Rapportzeiträume zusammen.');
        $this->assertSame(2, count($withPeriod['sources']));

        $without = InvoiceService::derivePeriod($row, [['measurement_number' => 'AM1', 'measurement_date' => '2026-12-20', 'service_from' => null, 'service_to' => null]],
            [['number' => 'RP1', 'from' => '2026-12-22', 'to' => null]]);
        $this->assertSame(['2026-12-22', '2026-12-22'], [$without['from'], $without['to']], 'Kein Datum aus dem Aufmaßdatum erfunden.');
        $this->assertTrue(count($without['hints']) === 1 && str_contains($without['hints'][0], 'AM1') && str_contains($without['hints'][0], 'Aufmaßdatum 20.12.2026'), 'Fehlender Zeitraum kenntlich.');

        $none = InvoiceService::derivePeriod(['kind' => 'invoice', 'period_from' => null, 'period_to' => null], [], []);
        $this->assertSame([null, null, 1], [$none['from'], $none['to'], count($none['hints'])], 'Ohne Angaben leer mit Hinweis.');
        $final = InvoiceService::derivePeriod(['kind' => 'final', 'period_from' => '2026-12-01', 'period_to' => '2026-12-22'], [], [['number' => 'RP1', 'from' => '2026-12-05', 'to' => '2026-12-05']]);
        $this->assertSame(['2026-12-01', '2026-12-22'], [$final['from'], $final['to']], 'Schlussrechnung: Zeitraum des Gesamtauftrags.');
    }
}
