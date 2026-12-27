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
        // IBAN lesefreundlich in Vierergruppen, auch im Fuß (nur Darstellung; festgeschrieben bleibt die Eingabe).
        if (is_string($settings['iban'] ?? null)) {
            $settings['iban'] = InvoiceDocument::formatIban($settings['iban']);
        }
        $correction = ($data['documentKind'] ?? 'invoice') === 'correction';
        $pdf = new LetterheadPdf($settings, $watermark, $correction ? 'invoice_correction' : 'invoice', (string) ($data['layout'] ?? '') ?: null);
        $pdf->reference((string) $data['number']);
        $pdf->begin((string) $data['label'], (string) $data['title'], array_map('strval', $data['recipient']['lines'] ?? []), $data['meta']);
        $facts = array_values(array_filter($data['facts'] ?? [], static fn (array $pair): bool => trim((string) $pair[1]) !== '' && trim((string) $pair[1]) !== trim((string) $data['title'])));
        if ($facts !== []) {
            $pdf->facts($facts, true);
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

        if ($correction) {
            $label = (string) $data['kind'] === 'cancellation' ? 'Stornobetrag' : 'Korrekturbetrag';
            $amounts = self::amountRows($totals, $mode, $taxLabel, $label . ' netto', $label . ' brutto', $label);
            $pdf->ensure($pdf->totalsHeight($amounts, 100));
            $pdf->totals($amounts, 100);
        } elseif ($data['kind'] === 'final' && InvoiceDocument::hasSettlement($totals)) {
            // Schlussrechnung mit Verrechnung: Gesamtleistung, frühere Rechnungen und vereinnahmte Abschläge mit
            // Netto, Steuer und Brutto; darunter der Zahlbetrag. Ohne Verrechnung genügt der kompakte Summenblock.
            $rows = array_slice($totals['rows'], 0, -1);
            $columns = $mode === 'standard'
                ? [['label' => '', 'width' => 235, 'wrap' => 60], ['label' => 'Netto', 'width' => 90, 'align' => 'right'],
                    ['label' => $taxLabel, 'width' => 90, 'align' => 'right'], ['label' => 'Brutto', 'width' => 90, 'align' => 'right']]
                : [['label' => '', 'width' => 415, 'wrap' => 90], ['label' => 'Betrag', 'width' => 90, 'align' => 'right']];
            $tableRows = array_map(static fn (array $row): array => [
                'cells' => $mode === 'standard'
                    ? [(string) $row['label'], ServiceStatement::money($row['net']), ServiceStatement::money($row['tax']), ServiceStatement::money($row['gross'])]
                    : [(string) $row['label'], ServiceStatement::money($row['net'])],
                'bold' => $row['style'] === 'subtotal',
            ], $rows);
            $amounts = self::amountRows($totals, $mode, $taxLabel, 'Zahlbetrag netto', 'Zahlbetrag brutto', 'Zahlbetrag');
            $pdf->section('Verrechnung', $pdf->tableKeep($columns, $tableRows));
            $pdf->table($columns, $tableRows, $pdf->totalsHeight($amounts, 100));
            $pdf->totals($amounts, 100);
        } else {
            $amounts = self::amountRows($totals, $mode, $taxLabel, 'Summe netto', 'Gesamtbetrag brutto', 'Gesamtbetrag');
            $pdf->ensure($pdf->totalsHeight($amounts, 100));
            $pdf->totals($amounts, 100);
        }

        foreach (array_values($data['taxNotes'] ?? []) as $index => $note) {
            // Steuerhinweis (§ 13b/§ 19) deutlich; der Aufbewahrungshinweis lesbar, aber zurückhaltend.
            $retention = str_contains((string) $note, '14b');
            $pdf->paragraph((string) $note, $retention ? $pdf->fontSize() - .5 : $pdf->fontSize(), !$retention, $retention ? $pdf->mutedColor() : '0 0 0');
        }

        $payment = $data['payment'] ?? null;
        if (is_array($payment)) {
            foreach ($payment['lines'] ?? [] as $line) {
                $pdf->paragraph((string) $line, $pdf->fontSize() + .5);
            }
            // Bankverbindung kompakt in einer Zeile, IBAN in Vierergruppen, Verwendungszweck = Rechnungsnummer.
            $parts = [];
            foreach ($payment['bank'] ?? [] as $pair) {
                $value = trim((string) $pair[1]);
                if ($value === '') {
                    continue;
                }
                $parts[] = (string) $pair[0] === 'IBAN' ? 'IBAN ' . InvoiceDocument::formatIban($value) : ((string) $pair[0] === 'Bank' ? $value : $pair[0] . ' ' . $value);
            }
            if ($parts !== []) {
                $pdf->paragraph(implode('  ·  ', $parts), $pdf->fontSize());
            }
        }
        if (trim((string) ($data['notes'] ?? '')) !== '') {
            $pdf->paragraph((string) $data['notes'], $pdf->fontSize(), false, $pdf->mutedColor());
        }
        if (trim((string) ($data['closingText'] ?? '')) !== '') {
            $pdf->paragraph((string) $data['closingText']);
        }
        if (($data['evidence'] ?? []) !== []) {
            // Nachweise knapp als Fußnote (die Abschnitte nennen Aufmaße und Rapporte bereits).
            $pdf->paragraph('Nachweise: ' . implode('; ', array_map(static fn (array $pair): string => trim((string) $pair[0] . ' ' . (string) $pair[1]), $data['evidence'])),
                $pdf->fontSize() - .5, false, $pdf->mutedColor());
        }
        return $pdf->output();
    }

    /**
     * Netto, Steuer und Endbetrag; ohne Steuerausweis nur der Endbetrag.
     *
     * @param array<string,mixed> $totals
     * @return list<array{0:string,1:string,2:string}>
     */
    private static function amountRows(array $totals, string $mode, string $taxLabel, string $netLabel, string $grossLabel, string $plainLabel): array
    {
        if ($mode !== 'standard') {
            return [[$plainLabel, ServiceStatement::money((string) $totals['net']), 'total']];
        }
        return [
            [$netLabel, ServiceStatement::money((string) $totals['net']), 'normal'],
            [$taxLabel, ServiceStatement::money((string) $totals['tax']), 'normal'],
            [$grossLabel, ServiceStatement::money((string) $totals['gross']), 'total'],
        ];
    }
}
