<?php

declare(strict_types=1);

namespace App\Application;

/**
 * Beispieldokument für die Vorschau der PDF-Vorlagen (Einstellungen) und die Prüfausgabe auf dem Server.
 *
 * Verwendet ausschließlich erfundene Beispieldaten und die gespeicherten Unternehmensangaben; es wird
 * nichts gespeichert. Mit `long` entsteht ein mehrseitiges Dokument mit langen Beschreibungen, mit
 * `longAddress` eine sehr lange, mehrzeilige Anschrift (Grenzfall des Anschriftfelds).
 */
final class PdfSampleDocument
{
    /**
     * @param array<string,mixed> $settings Dokumenteinstellungen
     * @param array{long?:bool,longAddress?:bool,priced?:bool} $options
     */
    public static function render(array $settings, string $template, array $options = []): string
    {
        $classic = $template === PdfTemplates::CLASSIC;
        $type = $classic ? 'offer' : 'measurement_priced';
        $pdf = new LetterheadPdf($settings, 'MUSTER', $type, $template);
        $recipient = ($options['longAddress'] ?? false)
            ? ['Musterkunde Gebäudetechnik und Facility-Management Gesellschaft mit beschränkter Haftung & Co. KG', 'Abteilung Technischer Einkauf, Gebäude C, 3. Obergeschoss', 'z. Hd. Frau Dr. Maximiliane Musterfrau-Beispielmann', 'Musterstraße 123a, Hinterhaus', '12345 Musterstadt-Beispieldorf', 'Deutschland']
            : ['Musterkunde GmbH', 'z. Hd. Frau Erika Mustermann', 'Musterstraße 1', '12345 Musterstadt'];
        $pdf->begin(
            $classic ? 'Angebot' : 'Aufmaß (bewertet)',
            'Beispielprojekt Elektroinstallation – Musterdokument zur Prüfung der Vorlage „' . PdfTemplates::LABELS[$template] . '“',
            $recipient,
            [
                [$classic ? 'Belegnummer' : 'Aufmaßnummer', $classic ? 'AG-MUSTER-001' : 'AM-MUSTER-001'],
                ['Datum', date('d.m.Y')],
                ['Kundennummer', 'K-0000'],
                ['Objekt', 'Musterobjekt, Beispielweg 5, 12345 Musterstadt'],
                ['Ansprechpartner', 'Max Mustermann'],
            ],
        );
        $pdf->paragraph('Sehr geehrte Damen und Herren, dieses Musterdokument zeigt die Gestaltung der gewählten Vorlage mit erfundenen Beispieldaten. Es enthält Abschnitte, eine Positionstabelle mit Titeln, lange Beschreibungen und einen Summenblock.');

        $columns = [
            ['label' => 'Pos.', 'width' => 40], ['label' => 'Leistung', 'width' => 230, 'wrap' => 1], ['label' => 'Menge', 'width' => 55, 'align' => 'right'],
            ['label' => 'Einheit', 'width' => 40], ['label' => 'Einzelpreis', 'width' => 65, 'align' => 'right'], ['label' => 'Gesamt', 'width' => 75, 'align' => 'right'],
        ];
        $titles = ($options['long'] ?? false) ? 6 : 2;
        $positions = ($options['long'] ?? false) ? 9 : 3;
        $total = 0.0;
        for ($title = 1; $title <= $titles; $title++) {
            $pdf->section($title . ' ' . ['Baustelleneinrichtung', 'Leitungsverlegung', 'Unterverteilung', 'Gebäudeautomation', 'Beleuchtung', 'Dokumentation'][($title - 1) % 6]);
            $rows = [];
            $subtotal = 0.0;
            for ($position = 1; $position <= $positions; $position++) {
                $quantity = 3 * $position + $title;
                $price = 12.5 * $position + 7.35;
                $line = $quantity * $price;
                $subtotal += $line;
                $text = 'Beispielleistung ' . $title . '.' . $position . ' liefern und fachgerecht montieren';
                if ($position === 2 || (($options['long'] ?? false) && $position === 5 && $title === 2)) {
                    $text .= ' – ' . str_repeat('Ausführliche Leistungsbeschreibung mit technischen Angaben, Materialqualität und Ausführungshinweisen. ', ($options['long'] ?? false) && $position === 5 ? 14 : 2);
                }
                $rows[] = ['cells' => [sprintf('%d.%02d', $title, $position), $text, self::number($quantity, 0), 'Stk', self::money($price), self::money($line)]];
            }
            $rows[] = ['cells' => ['', 'Summe Titel ' . $title, '', '', '', self::money($subtotal)], 'bold' => true];
            $pdf->table($columns, $rows);
            $total += $subtotal;
        }
        $tax = round($total * .19, 2);
        $pdf->totals([
            ['Summe netto', self::money($total)],
            ['Umsatzsteuer 19 %', self::money($tax)],
            ['Gesamtbetrag', self::money($total + $tax), 'total'],
        ]);
        $pdf->paragraph('Zahlungsbedingungen: zahlbar innerhalb von 14 Tagen ohne Abzug. Dieses Dokument ist ein Muster und keine Rechnung.', null, false, $pdf->mutedColor());
        return $pdf->output();
    }

    private static function money(float $value): string
    {
        return number_format($value, 2, ',', '.') . ' €';
    }

    private static function number(float $value, int $decimals): string
    {
        return number_format($value, $decimals, ',', '.');
    }
}
