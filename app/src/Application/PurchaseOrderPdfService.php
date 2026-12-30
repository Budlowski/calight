<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Pdf\PdfNumberFormatter;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use DateTimeImmutable;

/**
 * Bestell-PDF an den Lieferanten über den gemeinsamen Briefbogen.
 *
 * Grundlage ist ausschließlich der übergebene Bestellstand (inkl. Lieferanten-Snapshot);
 * ausgegebene Fassungen werden vom PurchaseOrderService unveränderlich archiviert.
 * Entwürfe erscheinen nur als Vorschau mit Wasserzeichen.
 */
final readonly class PurchaseOrderPdfService
{
    public function __construct(private DocumentSettingsRepository $settings)
    {
    }

    /**
     * @param array<string,mixed> $order Bestellkopf (Datenbankzeile, inkl. supplier_snapshot)
     * @param list<array<string,mixed>> $items
     */
    public function render(array $order, array $items, bool $preview, ?string $layout = null): string
    {
        $numbers = new PdfNumberFormatter();
        $supplier = json_decode((string) ($order['supplier_snapshot'] ?? ''), true);
        if (!is_array($supplier)) {
            $supplier = ['name' => (string) ($order['supplier_name'] ?? ''), 'number' => (string) ($order['supplier_number'] ?? ''), 'contact' => ''];
        }
        $revision = (int) $order['revision'];
        $pdf = new LetterheadPdf($this->settings->get(), $preview ? 'ENTWURF' : null, 'purchase_order', $layout);
        // RC-059: Die Bestellnummer steht im Informationsblock; als Betreff dient die Bezeichnung der Bestellung.
        $subject = trim((string) $order['title']);
        if ($revision > 1) {
            $subject = trim($subject . ' · Fassung ' . $revision . ' (ersetzt frühere Fassungen)', ' ·');
        }
        $pdf->begin(
            'Bestellung',
            $subject,
            self::recipient($supplier),
            [
                ['Bestell-Nr.', (string) $order['order_number']],
                ['Bestelldatum', self::date((string) ($order['order_date'] ?? ''))],
                // Eigene Kundennummer beim Lieferanten, damit er die Bestellung zuordnen kann.
                ['Unsere Kunden-Nr.', (string) ($supplier['customerNumber'] ?? '')],
                ['Lieferanten-Nr.', (string) ($supplier['number'] ?? '')],
                ['Liefertermin', self::date((string) ($order['expected_delivery_date'] ?? ''))],
                // Nur die Auftragsnummer (Phase 5.7.4); die Bezeichnung steht in Calight beim Auftrag.
                ['Auftrag', ($order['order_id'] ?? null) !== null ? trim((string) ($order['job_number'] ?? '')) : ''],
            ],
        );

        $pdf->paragraph('Wir bestellen zu den vereinbarten Bedingungen wie folgt:');

        $priced = array_filter($items, static fn (array $item): bool => $item['unit_price'] !== null && $item['unit_price'] !== '');
        $rows = [];
        foreach ($items as $item) {
            $description = (string) $item['description'] . (trim((string) $item['notes']) !== '' ? ' – ' . $item['notes'] : '');
            $cells = [
                (string) $item['position'],
                $item['quantity'] !== null ? $numbers->quantity((string) $item['quantity']) : '',
                (string) $item['unit'],
                (string) $item['article_number'],
                $description,
            ];
            if ($priced !== []) {
                $cells[] = $item['unit_price'] !== null ? $numbers->unitPrice((string) $item['unit_price']) : '';
                $cells[] = $item['line_total'] !== null ? $numbers->money((string) $item['line_total']) : '';
            }
            $rows[] = ['cells' => $cells];
        }
        $columns = $priced !== []
            ? [
                // RC-059: kompakte Nummern-, Mengen- und Einheitenspalten; die Bezeichnung erhält den Rest. Einzeilige
                // Spalten werden bei längeren Werten automatisch verbreitert (Artikelnummern bleiben vollständig).
                ['label' => 'Pos.', 'width' => 26],
                ['label' => 'Menge', 'width' => 40, 'align' => 'right'],
                ['label' => 'Einheit', 'width' => 36],
                ['label' => 'Artikel-Nr.', 'width' => 62],
                ['label' => 'Bezeichnung', 'width' => 205, 'wrap' => 38],
                ['label' => 'Einzelpreis', 'width' => 60, 'align' => 'right'],
                ['label' => 'Gesamt', 'width' => 66, 'align' => 'right'],
            ]
            : [
                ['label' => 'Pos.', 'width' => 26],
                ['label' => 'Menge', 'width' => 44, 'align' => 'right'],
                ['label' => 'Einheit', 'width' => 40],
                ['label' => 'Artikel-Nr.', 'width' => 80],
                ['label' => 'Bezeichnung', 'width' => 315, 'wrap' => 60],
            ];
        if ($priced !== [] && ($order['items_total'] ?? null) !== null) {
            $rows[] = ['cells' => ['', '', '', '', 'Summe netto', '', $numbers->money((string) $order['items_total'])], 'bold' => true];
        }
        $pdf->section('Positionen');
        $pdf->table($columns, $rows);

        if (trim((string) $order['delivery_address']) !== '') {
            $pdf->section('Lieferanschrift');
            $pdf->paragraph((string) $order['delivery_address']);
        }
        if (trim((string) $order['notes']) !== '') {
            $pdf->section('Hinweise');
            $pdf->paragraph((string) $order['notes']);
        }
        // Standardhinweis nur, wenn der individuelle Hinweis die Bestellnummer nicht bereits anspricht (RC-059).
        $notes = (string) $order['notes'];
        if (stripos($notes, 'Bestellnummer') === false && !str_contains($notes, (string) $order['order_number'])) {
            $pdf->paragraph('Bitte geben Sie bei Auftragsbestätigung, Lieferschein und Rechnung unsere Bestellnummer ' . $order['order_number'] . ' an.', null, false, '.35 .4 .45');
        }
        return $pdf->output();
    }

    /**
     * Empfängerzeilen aus dem Snapshot: strukturierte Anschrift; ältere Snapshots ohne Anschrift
     * verwenden wie bisher das Kontaktfeld.
     *
     * @param array<string,mixed> $supplier
     * @return list<string>
     */
    private static function recipient(array $supplier): array
    {
        $street = trim((string) ($supplier['street'] ?? '') . ' ' . (string) ($supplier['houseNumber'] ?? ''));
        $place = trim((string) ($supplier['postalCode'] ?? '') . ' ' . (string) ($supplier['city'] ?? ''));
        // Phase 4.3: Ansprechpartner und Adresszusatz aus dem festgehaltenen Datenstand.
        $person = is_array($supplier['contactPerson'] ?? null) && ($supplier['contactPerson']['name'] ?? '') !== '' ? 'z. Hd. ' . $supplier['contactPerson']['name'] : '';
        $lines = $street !== '' || $place !== ''
            ? [(string) $supplier['name'], $person, (string) ($supplier['extension'] ?? ''), $street, $place, (string) ($supplier['country'] ?? '')]
            : [(string) $supplier['name'], $person, ...(preg_split('/\R/u', (string) ($supplier['contact'] ?? '')) ?: [])];
        return array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== ''));
    }

    private static function date(string $value): string
    {
        return $value !== '' ? (new DateTimeImmutable($value))->format('d.m.Y') : '';
    }
}
