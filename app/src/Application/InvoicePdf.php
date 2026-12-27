<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Billing\InvoiceDocument;
use App\Domain\Billing\ServiceStatement;

/**
 * PDF einer eigenen Rechnung bzw. eines eigenen Korrekturbelegs (Phase 5.7.3).
 *
 * Gemeinsamer Briefbogen (LetterheadPdf, Klassisch/Kompakt) und dieselben Leistungsabschnitte wie die
 * Leistungsaufstellung (ServiceStatementPdfService::renderSections). Eingabe sind ausschließlich die
 * festgeschriebenen Rechnungsangaben (InvoiceService); es wird nichts nachgeladen oder neu berechnet.
 * Kopf- und Fußbereich mit den Angaben des Ausstellers (Name, Anschrift, Steuernummer bzw. USt-IdNr.,
 * Bankverbindung) sind Pflicht und werden unabhängig von den allgemeinen Ausblendeinstellungen gezeigt.
 */
final class InvoicePdf
{
    /**
     * @param array<string,mixed> $data festgeschriebene Rechnungsangaben
     * @param array<string,mixed> $settings Dokumenteinstellungen (Logo, Farbe, Schrift)
     */
    public static function document(array $data, array $settings, ?string $watermark = null): string
    {
        $settings['showHeader'] = true;
        $settings['showFooter'] = true;
        // Ausstellerangaben aus der Festschreibung (spätere Änderungen der Firmendaten wirken nicht).
        foreach ((array) ($data['issuer'] ?? []) as $key => $value) {
            if (is_string($value)) {
                $settings[$key] = $value;
            }
        }
        $correction = ($data['documentKind'] ?? 'invoice') === 'correction';
        $pdf = new LetterheadPdf($settings, $watermark, $correction ? 'invoice_correction' : 'invoice', (string) ($data['layout'] ?? '') ?: null);
        $pdf->reference((string) $data['number']);
        $pdf->begin((string) $data['label'], (string) $data['title'], array_map('strval', $data['recipient']['lines'] ?? []), $data['meta']);
        $facts = array_values(array_filter($data['facts'] ?? [], static fn (array $pair): bool => trim((string) $pair[1]) !== '' && trim((string) $pair[1]) !== trim((string) $data['title'])));
        if ($facts !== []) {
            $pdf->facts($facts);
        }
        if (trim((string) ($data['intro'] ?? '')) !== '') {
            $pdf->paragraph((string) $data['intro']);
        }

        $totals = $data['totals'];
        $mode = (string) $data['taxMode'];
        $taxLabel = InvoiceDocument::taxLabel($mode, (string) $data['vatRate']);
        if ($correction) {
            $pdf->section('Korrektur', 50);
            foreach ($data['correction']['lines'] ?? [] as $line) {
                $pdf->paragraph((string) $line, $pdf->fontSize() + .5);
            }
        } else {
            $model = $data['statement'];
            ServiceStatementPdfService::renderSections($pdf, $model);
            $lead = array_map(static fn (array $row): array => [(string) $row[0], ServiceStatement::money((string) $row[1]), (string) $row[2]], $data['leadSummary'] ?? []);
            if ($lead !== []) {
                $pdf->totals($lead, 120);
            }
        }

        $amountLabel = $correction ? ((string) $data['kind'] === 'cancellation' ? 'Stornobetrag' : 'Korrekturbetrag') : 'Rechnungsbetrag';
        if (!$correction && $data['kind'] === 'final') {
            // Schlussrechnung: Gesamtleistung, frühere Rechnungen und vereinnahmte Abschläge mit Netto, Steuer, Brutto.
            $rows = array_slice($totals['rows'], 0, -1);
            $columns = $mode === 'standard'
                ? [['label' => 'Rechnungsabschluss', 'width' => 235, 'wrap' => 60], ['label' => 'Netto', 'width' => 90, 'align' => 'right'],
                    ['label' => $taxLabel, 'width' => 90, 'align' => 'right'], ['label' => 'Brutto', 'width' => 90, 'align' => 'right']]
                : [['label' => 'Rechnungsabschluss', 'width' => 415, 'wrap' => 90], ['label' => 'Betrag', 'width' => 90, 'align' => 'right']];
            $tableRows = array_map(static fn (array $row): array => [
                'cells' => $mode === 'standard'
                    ? [(string) $row['label'], ServiceStatement::money($row['net']), ServiceStatement::money($row['tax']), ServiceStatement::money($row['gross'])]
                    : [(string) $row['label'], ServiceStatement::money($row['net'])],
                'bold' => $row['style'] === 'subtotal' && $mode === 'standard',
            ], $rows);
            $pdf->section('Rechnungsabschluss', $pdf->tableKeep($columns, $tableRows));
            $pdf->table($columns, $tableRows, $pdf->totalsHeight(self::amountRows($totals, $mode, $taxLabel, 'Zahlbetrag'), 100));
            $pdf->totals(self::amountRows($totals, $mode, $taxLabel, 'Zahlbetrag'), 100);
        } else {
            $amounts = self::amountRows($totals, $mode, $taxLabel, $amountLabel);
            $pdf->section($correction ? $amountLabel : 'Rechnungsbetrag', $pdf->totalsHeight($amounts, 100) + 10);
            $pdf->totals($amounts, 100);
        }

        foreach ($data['taxNotes'] ?? [] as $note) {
            $pdf->paragraph((string) $note, $pdf->fontSize(), true);
        }

        $payment = $data['payment'] ?? null;
        if (is_array($payment)) {
            $pdf->section('Zahlung', 50);
            foreach ($payment['lines'] ?? [] as $line) {
                $pdf->paragraph((string) $line);
            }
            $bank = array_values(array_filter($payment['bank'] ?? [], static fn (array $pair): bool => trim((string) $pair[1]) !== ''));
            if ($bank !== []) {
                $pdf->facts($bank);
            }
        }
        if (trim((string) ($data['notes'] ?? '')) !== '') {
            $pdf->paragraph((string) $data['notes'], $pdf->fontSize(), false, $pdf->mutedColor());
        }
        if (trim((string) ($data['closingText'] ?? '')) !== '') {
            $pdf->paragraph((string) $data['closingText']);
        }
        if (($data['evidence'] ?? []) !== []) {
            $pdf->section('Nachweise', 40);
            $pdf->facts(array_map(static fn (array $pair): array => [(string) $pair[0], (string) $pair[1]], $data['evidence']));
        }
        return $pdf->output();
    }

    /**
     * Netto, Steuer und Endbetrag; ohne Steuerausweis nur der Endbetrag.
     *
     * @param array<string,mixed> $totals
     * @return list<array{0:string,1:string,2:string}>
     */
    private static function amountRows(array $totals, string $mode, string $taxLabel, string $label): array
    {
        if ($mode !== 'standard') {
            return [[$label, ServiceStatement::money((string) $totals['net']), 'total']];
        }
        return [
            [$label . ' netto', ServiceStatement::money((string) $totals['net']), 'normal'],
            [$taxLabel, ServiceStatement::money((string) $totals['tax']), 'normal'],
            [$label . ' brutto', ServiceStatement::money((string) $totals['gross']), 'total'],
        ];
    }
}
