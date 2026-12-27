<?php

declare(strict_types=1);

namespace App\Tests\Integration;

require_once __DIR__ . '/MeasurementPractice.php';

use App\Application\DocumentArchive;
use App\Application\DocumentSettingsService;
use App\Application\MeasurementPdfService;
use App\Application\OfferPdfService;
use App\Application\PdfSampleDocument;
use App\Infrastructure\Pdf\SimplePdf;
use App\Application\PdfTemplates;
use App\Application\WorkReportPdfService;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\GeneratedDocumentRepository;
use App\Infrastructure\Persistence\MeasurementRepository;
use App\Support\Uuid;
use App\Tests\TestCase;
use InvalidArgumentException;

/** Phase 5.7.1: Standardvorlagen, einmalige Exportwahl, unveränderte Archive und Vertraulichkeit (nur Testdaten). */
final class PdfTemplateTest extends TestCase
{
    use MeasurementPractice;

    /** Archivierte Originale bleiben bei geänderter Standardvorlage unverändert; die Exportwahl archiviert nichts. */
    public function testArchivedOriginalWinsAndOneTimeChoiceIsNotArchived(): void
    {
        $this->withPractice(function (array $env): void {
            [$pdf, $settings] = $this->services($env);
            $id = (string) $env['pdo']->query("SELECT id FROM measurements WHERE status = 'completed' ORDER BY measurement_number LIMIT 1")->fetchColumn();
            $original = $pdf->pdf($id, $env['office']);
            $this->assertSame(1, $this->archived($env));

            $settings->save(['pdfTemplates' => ['measurement_priced' => 'classic', 'measurement_proof' => 'classic']]);
            $this->assertSame(['measurement_priced' => 'classic', 'measurement_proof' => 'classic'], array_intersect_key((new DocumentSettingsRepository($env['pdo']))->get()['pdfTemplates'], ['measurement_priced' => 1, 'measurement_proof' => 1]));
            $again = $pdf->pdf($id, $env['office']);
            $this->assertSame($original['pdf'], $again['pdf'], 'Späterer Wechsel der Standardvorlage verändert das Original nicht.');
            $this->assertSame(1, $this->archived($env));

            $variant = $pdf->pdf($id, $env['office'], 'classic');
            $this->assertTrue($variant['pdf'] !== $original['pdf'] && str_ends_with($variant['fileName'], '_Klassisch.pdf'), 'Einmalige Ausgabe in abweichender Vorlage.');
            $this->assertSame(1, $this->archived($env), 'Einmalige Ausgabe wird nicht archiviert.');
            $this->assertSame($original['pdf'], $pdf->pdf($id, $env['office'])['pdf'], 'Danach weiterhin das Original.');

            // Neuer Nachweis-Stand wird in der jetzt eingestellten Vorlage (Klassisch, mit Falzmarke) archiviert.
            $proof = $pdf->proof($id, $env['office']);
            $this->assertSame(2, $this->archived($env));
            $this->assertTrue(str_contains($proof['pdf'], ' 544.25 m '), 'Klassische Vorlage mit Falzmarke bei 105 mm.');
        });
    }

    /** Beide Vorlagen enthalten dieselben Inhalte und Summen; ohne Preisrecht bzw. im Nachweis keine Preise. */
    public function testContentsTotalsAndConfidentialityInBothTemplates(): void
    {
        $this->withPractice(function (array $env): void {
            [$pdf] = $this->services($env);
            $id = (string) $env['pdo']->query("SELECT id FROM measurements WHERE status = 'completed' ORDER BY measurement_number LIMIT 1")->fetchColumn();
            $measurement = $env['service']->detail($id, $env['office']);
            foreach (PdfTemplates::LABELS as $template => $label) {
                $proof = $pdf->render($measurement, null, false, $template);
                $priced = $pdf->render($measurement, null, true, $template);
                // Die Leistung bricht in der Spalte um; geprüft wird der Zeilenanfang.
                $this->assertTrue(str_contains($proof, '(Baustelleneinrichtung') && str_contains($priced, '(Baustelleneinrichtung'), $label . ': Leistung enthalten.');
                $this->assertTrue(!str_contains($proof, '375,00') && str_contains($priced, '375,00'), $label . ': Nachweis ohne Preise, bewertet mit Preisen.');
                $this->assertTrue(str_contains($priced, (string) $this->money((string) $measurement['netTotal'])), $label . ': Nettosumme unverändert.');
            }

            $report = $this->evaluatedReport($env, '2026-12-21', [['Arbeitszeit Monteur', '5', 'h', '87.65']]);
            $reports = new WorkReportPdfService($env['reports'], new DocumentSettingsRepository($env['pdo']), $this->archive($env));
            foreach (PdfTemplates::LABELS as $template => $label) {
                $document = $reports->render($env['reports']->detail((string) $report['id'], $env['office']), null, null, $template);
                $this->assertTrue(!str_contains($document, '87,65') && !str_contains($document, '438,25'), $label . ': Rapport ohne kaufmännische Werte.');
            }

            // Angebot: gleiche Summen in beiden Vorlagen, keine internen Kalkulationswerte.
            $repository = new DocumentSettingsRepository($env['pdo']);
            [$project, $customer] = self::objectAndCustomer($env['pdo'], 'Vorlagenobjekt', 'Vorlagenkunde', 'Ort');
            $offer = ['schemaVersion' => 1, 'id' => Uuid::v4(), 'projectId' => $project, 'customerId' => $customer, 'offerNumber' => null, 'revision' => 0, 'status' => 'draft',
                'title' => 'Vorlagenprüfung', 'createdAt' => '2026-12-01T08:00:00Z', 'updatedAt' => '2026-12-01T08:00:00Z', 'nodes' => [
                    ['id' => Uuid::v4(), 'type' => 'position', 'positionType' => 'normal', 'shortText' => 'Montage', 'longText' => 'Kundentext', 'quantity' => '4.000', 'unit' => 'Stk.', 'manualUnitPrice' => '25.00', 'components' => []],
                ]];
            $offers = new OfferPdfService($env['pdo'], $repository, new OfferValidator(), new OfferCalculator(new PriceCalculator()));
            foreach (PdfTemplates::LABELS as $template => $label) {
                $document = $offers->render($offer, $template);
                $this->assertTrue(str_contains($document, '100,00') && str_contains($document, '119,00') && str_contains($document, '4 Stk.'), $label . ': Summen unverändert.');
                $this->assertTrue(str_contains($document, 'Vorlagenkunde') && str_contains($document, 'ENTWURF'), $label);
                $this->assertTrue(!str_contains($document, 'costPrice') && !str_contains($document, 'markupPercent') && !str_contains($document, 'Kostenpreis'), $label);
            }
            $this->assertTrue(str_contains($offers->render($offer), ' 544.25 m '), 'Angebot standardmäßig Klassisch (Falzmarke).');

            // 5.7.1.2: Firmenname nach einer Grußformel, ohne Doppelung; Titelübersicht erst ab zwei Titeln.
            $settings = new DocumentSettingsService($repository);
            $count = static fn (string $pdf): int => substr_count($pdf, '(Signatur Elektro) Tj');
            $settings->save(['companyName' => 'Signatur Elektro', 'legalForm' => '', 'closingText' => 'Wir freuen uns auf Ihren Auftrag.']);
            $plain = $count($offers->render($offer));
            $settings->save(['closingText' => "Wir freuen uns auf Ihren Auftrag.\n\nMit freundlichen Grüßen"]);
            $this->assertSame($plain + 1, $count($offers->render($offer)), 'Firmenname als Unterzeichner nach der Grußformel.');
            $settings->save(['closingText' => "Mit freundlichen Grüßen\nSignatur Elektro"]);
            $this->assertSame($plain + 1, $count($offers->render($offer)), 'Kein doppelter Firmenname, wenn der Schlusstext ihn enthält.');
            $title = static fn (string $name, array $children): array => ['id' => Uuid::v4(), 'type' => 'title', 'name' => $name, 'description' => '', 'children' => $children];
            $position = $offer['nodes'][0];
            $overview = SimplePdf::encode('Titelübersicht');
            $this->assertTrue(!str_contains($offers->render(['nodes' => [$title('Einziger Titel', [$position])]] + $offer), $overview), 'Ein Titel: keine redundante Übersicht.');
            $two = $offers->render(['nodes' => [$title('Titel Eins', [$position]), $title('Titel Zwei', [['id' => Uuid::v4()] + $position])]] + $offer);
            $this->assertTrue(str_contains($two, $overview) && str_contains($two, 'Titel Zwei'), 'Mehrere Titel: Titelübersicht mit Nettosummen.');
            // 5.7.1.3: Musterangebot über den echten Renderer mit den gespeicherten Angebotsbedingungen.
            $settings->save(['introText' => 'Einleitung aus den Einstellungen', 'paymentTerms' => 'Zahlungsbedingung aus den Einstellungen', 'additionalTerms' => 'Hinweis aus den Einstellungen', 'validityMode' => 'duration', 'validityDays' => 21]);
            foreach (PdfTemplates::LABELS as $template => $label) {
                $sample = PdfSampleDocument::render($repository->get(), $template, ['kind' => 'offer'], $offers);
                foreach (['Einleitung aus den Einstellungen', 'Zahlungsbedingung aus den Einstellungen', 'Hinweis aus den Einstellungen', '21 Tage ab Angebotsdatum', '(MUSTER) Tj', 'Musterbau Projektgesellschaft mbH', 'AG-2026-0815', '(Signatur Elektro) Tj'] as $expected) {
                    $this->assertTrue(str_contains($sample, SimplePdf::encode($expected)), $label . ': ' . $expected);
                }
                $this->assertTrue(str_contains($sample, $overview) && !str_contains($sample, 'ENTWURF') && !str_contains($sample, 'Vorlagenkunde'), $label . ': Titelübersicht, kein Entwurf, keine Kundendaten.');
            }
            $this->assertTrue(substr_count(PdfSampleDocument::render($repository->get(), PdfTemplates::CLASSIC, ['kind' => 'offer_long'], $offers), '/Type /Page ') >= 3, 'Mehrseitiges Musterangebot.');
            $settings->save(['showTitleSummary' => false]);
            $this->assertTrue(!str_contains($offers->render(['nodes' => [$title('Titel Eins', [$position]), $title('Titel Zwei', [['id' => Uuid::v4()] + $position])]] + $offer), $overview), 'Exportoption ohne Titelübersicht bleibt wirksam.');
        });
    }

    /** Einstellungen: Auswahl wird geprüft, unvollständige Angaben behalten bisherige Werte, Unternehmensdaten erscheinen. */
    public function testSettingsValidationAndCompanyData(): void
    {
        $this->withPractice(function (array $env): void {
            $settings = new DocumentSettingsService(new DocumentSettingsRepository($env['pdo']));
            $settings->save(['pdfTemplates' => ['offer' => 'compact'], 'companyName' => 'Vorlagen Elektro', 'iban' => 'DE99 0000']);
            $settings->save(['pdfTemplates' => ['work_report' => 'classic']]);
            $saved = $settings->get();
            $this->assertSame('compact', $saved['pdfTemplates']['offer'], 'Nicht übermittelte Dokumentarten behalten ihren Wert.');
            $this->assertSame('classic', $saved['pdfTemplates']['work_report']);
            $this->assertThrows(InvalidArgumentException::class, fn () => $settings->save(['pdfTemplates' => ['offer' => 'modern']]));
            $this->assertThrows(InvalidArgumentException::class, fn () => $settings->save(['pdfTemplates' => ['rechnung' => 'classic']]));
            $this->assertSame('compact', $settings->get()['pdfTemplates']['offer'], 'Abgewiesene Auswahl ändert nichts.');
            // 5.7.1.1: Schriftart und Schriftgröße; wirkungslose Layoutwerte sind entfernt.
            $this->assertThrows(InvalidArgumentException::class, fn () => $settings->save(['pdfFont' => 'comic-sans']));
            $this->assertThrows(InvalidArgumentException::class, fn () => $settings->save(['baseFontSize' => '8']));
            $this->assertThrows(InvalidArgumentException::class, fn () => $settings->save(['baseFontSize' => '12']));
            $settings->save(['pdfFont' => 'helvetica', 'baseFontSize' => '10']);
            $saved = $settings->get();
            $this->assertSame('helvetica', $saved['pdfFont']);
            $this->assertSame(10.0, $saved['baseFontSize']);
            $this->assertTrue(!array_key_exists('marginLeft', $saved) && !array_key_exists('logoPosition', $saved) && !array_key_exists('addressMode', $saved), 'Frühere Seitenlayout-Werte sind entfernt.');
            $settings->save(['pdfFont' => 'noto-sans', 'baseFontSize' => '9']);

            [$pdf] = $this->services($env);
            $id = (string) $env['pdo']->query("SELECT id FROM measurements WHERE status = 'completed' ORDER BY measurement_number LIMIT 1")->fetchColumn();
            $document = $pdf->render($env['service']->detail($id, $env['office']), null, true);
            $this->assertTrue(str_contains($document, 'Vorlagen Elektro') && !str_contains($document, 'DE99 0000'), 'Aufmaß: Firmendaten aus den Einstellungen, ohne Bankangaben.');
            $offerSettings = (new DocumentSettingsRepository($env['pdo']))->get();
            $this->assertSame(PdfTemplates::COMPACT, PdfTemplates::resolve($offerSettings, 'offer'));
        });
    }

    /** @param array<string,mixed> $env @return array{0:MeasurementPdfService,1:DocumentSettingsService} */
    private function services(array $env): array
    {
        $repository = new DocumentSettingsRepository($env['pdo']);
        return [new MeasurementPdfService($env['service'], new MeasurementRepository($env['pdo']), $repository, $this->archive($env)), new DocumentSettingsService($repository)];
    }

    /** @param array<string,mixed> $env */
    private function archive(array $env): DocumentArchive
    {
        $path = dirname((string) $env['pdo']->query('PRAGMA database_list')->fetch()['file']) . '/documents';
        return new DocumentArchive(new GeneratedDocumentRepository($env['pdo']), new AttachmentStore($path));
    }

    /** @param array<string,mixed> $env */
    private function archived(array $env): int
    {
        return (int) $env['pdo']->query('SELECT COUNT(*) FROM generated_documents')->fetchColumn();
    }

    private function money(string $value): string
    {
        return number_format((float) $value, 2, ',', '.');
    }
}
