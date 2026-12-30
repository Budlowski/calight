<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Pdf\PdfNumberFormatter;
use DateTimeImmutable;

/**
 * PDF-Stundennachweis (Woche oder Monat) auf dem gemeinsamen Briefbogen. Wird ausschließlich
 * aus dem gespeicherten Datenstand (snapshot_json) erzeugt und bei der Festschreibung einmalig
 * archiviert. Enthält keine Kostensätze.
 */
final readonly class TimeStatementPdf
{
    /** @param array<string,mixed> $documentSettings */
    public function __construct(private array $documentSettings)
    {
    }

    /** @param array<string,mixed> $snapshot */
    public function render(array $snapshot): string
    {
        $numbers = new PdfNumberFormatter();
        $period = $snapshot['period'];
        $employee = $snapshot['employee'];
        $pdf = new LetterheadPdf($this->documentSettings, null, 'time_statement');
        $last = $snapshot['submissions'] !== [] ? $snapshot['submissions'][count($snapshot['submissions']) - 1] : [];
        // RC-068: Folgeseiten nennen ab Revision 2 auch die Revision (Ausdrucke verschiedener Fassungen unterscheidbar).
        if ((int) $snapshot['revision'] > 1) {
            $pdf->reference(self::date($period['from']) . ' – ' . self::date($period['to']) . ' · Revision ' . (int) $snapshot['revision']);
        }
        // RC-058: Zeitpunkt und Person getrennt (keine ungünstig umbrochenen Namen), Revision nur im Informationsblock.
        $pdf->begin(
            'Stundennachweis',
            ($period['type'] === 'week' ? '' : 'Monat ') . $period['label'],
            array_values(array_filter([(string) $employee['name'], $employee['personnelNumber'] ? 'Personal-Nr. ' . $employee['personnelNumber'] : ''])),
            [
                ['Zeitraum', self::date($period['from']) . ' – ' . self::date($period['to'])],
                ['Revision', (string) $snapshot['revision']],
                ['Eingereicht', isset($last['submittedAt']) ? self::dateTime((string) $last['submittedAt']) : ''],
                ['von', (string) ($last['submittedBy'] ?? '')],
                ['Festgeschrieben', self::dateTime((string) $snapshot['createdAt'])],
                ['von', (string) $snapshot['createdBy']],
            ],
        );
        $hasTravel = (int) ($snapshot['totals']['travelMinutes'] ?? 0) > 0;

        $rows = [];
        foreach ($snapshot['days'] as $day) {
            $label = self::weekday($day['date']) . ' ' . self::date($day['date']);
            // Abwesenheiten getrennt von der Arbeitszeit (nie in Netto/Summen).
            $absences = $day['absences'] ?? [];
            foreach ($absences as $index => $absence) {
                $rows[] = ['cells' => [$index === 0 ? $label : '', $absence['fullDay'] ? 'ganztägig' : self::hours((int) $absence['minutes']), '', '', '',
                    'Abwesenheit: ' . $absence['label'] . ($absence['notes'] !== '' ? ' · ' . $absence['notes'] : ''), ''], 'muted' => true];
            }
            if ($absences !== []) {
                $label = '';
            }
            if ($day['entries'] === [] && $absences !== [] && $day['netMinutes'] === 0) {
                continue;
            }
            if ($day['entries'] === []) {
                // Feiertag, Fortsetzung, Wochenende und Werktag ohne Erfassung unterscheidbar (keine Annahme zum Arbeitszeitmodell).
                $weekend = (int) (new DateTimeImmutable($day['date']))->format('N') >= 6;
                $state = $day['holiday'] ?? ($day['netMinutes'] > 0 ? 'Fortsetzung vom Vortag' : ($weekend ? 'Keine Arbeitszeit (Wochenende)' : 'Keine Arbeitszeit erfasst'));
                $rows[] = ['cells' => [$label, '–', '', $day['netMinutes'] > 0 ? self::hours($day['netMinutes']) : '', '', $state, ''], 'muted' => true];
                continue;
            }
            foreach ($day['entries'] as $index => $entry) {
                $rows[] = ['cells' => [
                    $index === 0 ? $label : '',
                    $entry['start'] !== null ? $entry['start'] . '–' . $entry['end'] . ($entry['endsNextDay'] ? ' (+1)' : '') : 'ohne Uhrzeit',
                    $entry['breakMinutes'] > 0 ? $entry['breakMinutes'] . ' min' : '',
                    self::hours($entry['netMinutes']),
                    $entry['travelMinutes'] > 0 ? self::hours($entry['travelMinutes']) : '',
                    self::origin($entry),
                    // Nur die Nummer von Auftrag bzw. Kostenstelle; die Bezeichnung steht im jeweiligen Vorgang.
                    explode(' · ', (string) ($entry['target'] ?? '–'), 2)[0],
                ]];
            }
            $sum = array_sum(array_column($day['entries'], 'netMinutes'));
            if (count($day['entries']) > 1 || $sum !== $day['netMinutes']) {
                $rows[] = ['cells' => ['', 'Tagessumme', '', self::hours($day['netMinutes']), $day['travelMinutes'] > 0 ? self::hours($day['travelMinutes']) : '', $sum !== $day['netMinutes'] ? 'anteilig nach Kalendertag' : '', ''], 'bold' => true];
            }
        }
        $columns = [
            ['label' => 'Datum', 'width' => 60],
            ['label' => 'Zeit', 'width' => 62],
            ['label' => 'Pause', 'width' => 36, 'align' => 'right'],
            ['label' => 'Netto', 'width' => 40, 'align' => 'right'],
            ['label' => 'Reise', 'width' => 36, 'align' => 'right'],
            ['label' => 'Herkunft / Tätigkeit', 'width' => 186, 'wrap' => 30],
            ['label' => 'Auftrag / Kostenstelle', 'width' => 85, 'wrap' => 34],
        ];
        // Ohne Reisezeiten im Zeitraum entfällt die leere Reisespalte; ihr Platz geht an die Textspalten.
        if (!$hasTravel) {
            unset($columns[4]);
            $columns[5]['width'] += 18;
            $columns[6]['width'] += 18;
            $columns = array_values($columns);
            $rows = array_map(static function (array $row): array {
                unset($row['cells'][4]);
                $row['cells'] = array_values($row['cells']);
                return $row;
            }, $rows);
        }
        $pdf->section('Arbeitszeiten');
        $pdf->table($columns, $rows);

        $totals = $snapshot['totals'];
        // Summenblock rechtsbündig (RC-058): Gesamtarbeitszeit hervorgehoben, Anteile gedämpft darunter.
        $pdf->totals(array_values(array_filter([
            ['Arbeitszeit gesamt', self::hours((int) $totals['netMinutes']), 'subtotal'],
            ['davon Reisezeit', self::hours((int) $totals['travelMinutes']), 'muted'],
            ['davon übrige Arbeitszeit', self::hours((int) $totals['workMinutes']), 'muted'],
            (int) $totals['untimedMinutes'] > 0 ? ['davon ohne Uhrzeit', self::hours((int) $totals['untimedMinutes']), 'muted'] : null,
            ($totals['mealAllowance'] ?? null) !== null && $totals['mealAllowance'] !== '0.00' ? ['Verpflegung (rechnerisch)', $numbers->money((string) $totals['mealAllowance'])] : null,
            ($totals['privateKm'] ?? '0.0') !== '0.0' ? ['Privat-Pkw ' . $numbers->quantity((string) $totals['privateKm']) . ' km' . (isset($totals['kmAmount']) ? ' (rechnerisch)' : ''), isset($totals['kmAmount']) ? $numbers->money((string) $totals['kmAmount']) : $numbers->quantity((string) $totals['privateKm']) . ' km'] : null,
            ['Auslagen', $numbers->money((string) $totals['expenseTotal'])],
            ...array_values(array_map(static fn (array $absence): array => [$absence['label'], trim(($absence['days'] > 0 ? $absence['days'] . ($absence['days'] === 1 ? ' Tag' : ' Tage') : '')
                . ($absence['days'] > 0 && $absence['minutes'] > 0 ? ', ' : '') . ($absence['minutes'] > 0 ? self::hours((int) $absence['minutes']) : ''))],
                array_filter($totals['absences'] ?? [], static fn (array $absence): bool => $absence['days'] > 0 || $absence['minutes'] > 0))),
        ])), 100);

        $travel = [];
        foreach ($snapshot['days'] as $day) {
            $details = $day['details'];
            if ($details === null && $day['expenses'] === []) {
                continue;
            }
            $expenses = array_map(static fn (array $expense): string => $expense['purpose'] . ' ' . $numbers->money((string) $expense['amount']) . ($expense['target'] ? ' (' . $expense['target'] . ')' : '') . ($expense['hasReceipt'] ? ' · Beleg' : ''), $day['expenses']);
            $travel[] = ['cells' => [
                self::date($day['date']),
                (string) ($details['summary'] ?? ''),
                isset($details['allowance']) && $details['allowance'] !== null ? $numbers->money((string) $details['allowance']) : '',
                isset($details['privateKm']) && $details['privateKm'] !== null ? $numbers->quantity((string) $details['privateKm']) . ' km' : '',
                implode('; ', $expenses),
            ]];
        }
        if ($travel !== []) {
            $pdf->section('Reisekosten und Auslagen');
            $pdf->table([
                ['label' => 'Datum', 'width' => 55],
                ['label' => 'Auswärtstätigkeit / Fahrten', 'width' => 190, 'wrap' => 44],
                ['label' => 'Verpflegung', 'width' => 60, 'align' => 'right'],
                ['label' => 'Privat-Pkw', 'width' => 55, 'align' => 'right'],
                ['label' => 'Auslagen', 'width' => 145],
            ], $travel);
        }

        if ($snapshot['warnings'] !== []) {
            $pdf->section('Bestätigte Prüfhinweise');
            $pdf->bulletList(array_map(static fn (array $warning): string => (string) $warning['message'], $snapshot['warnings']));
        }
        // Nur wenn der Abschnitt mehr enthält als die Kopfangaben (mehrere Einreichungen, Kommentar, abweichende Festschreibung).
        $single = count($snapshot['submissions']) === 1 ? $snapshot['submissions'][0] : null;
        $redundant = $single !== null && ($single['comment'] ?? '') === '' && ($single['approvedBy'] ?? '') === $snapshot['createdBy']
            && $single['approvedAt'] !== null && self::dateTime((string) $single['approvedAt']) === self::dateTime((string) $snapshot['createdAt']);
        if ($redundant && ($single['warningsAcknowledged'] ?? false) && $snapshot['warnings'] === []) {
            $redundant = false;
        }
        if ($snapshot['submissions'] !== [] && !$redundant) {
            $pdf->section('Einreichung und Festschreibung');
            foreach ($snapshot['submissions'] as $submission) {
                $pdf->paragraph(sprintf('%s: eingereicht %s von %s, festgeschrieben %s von %s%s%s', $submission['periodLabel'], self::dateTime((string) $submission['submittedAt']), $submission['submittedBy'],
                    $submission['approvedAt'] ? self::dateTime((string) $submission['approvedAt']) : '–', $submission['approvedBy'] ?? '–',
                    $submission['warningsAcknowledged'] ? ', Hinweise bestätigt' : '', ($submission['comment'] ?? '') !== '' ? ' – ' . $submission['comment'] : ''));
            }
        }
        $pdf->paragraph('Dieser Nachweis dokumentiert die erfassten Arbeitszeiten, Reiseangaben und Auslagen. Er ist keine Lohn-, Steuer- oder Reisekostenabrechnung; '
            . 'Beträge sind rechnerische Referenzwerte nach den betrieblichen Einstellungen. Prüfhinweise ersetzen keine arbeitsrechtliche Prüfung.', $pdf->fontSize() - .5, false, '.35 .4 .45');
        return $pdf->output();
    }

    /**
     * Herkunft und Tätigkeit ohne Dopplung („Rapport · Rapport RP…“ → „Rapport RP…“).
     *
     * @param array<string,mixed> $entry
     */
    private static function origin(array $entry): string
    {
        $source = trim((string) $entry['source']);
        $reference = trim((string) $entry['reference']);
        $parts = $source !== '' && str_starts_with($reference, $source) ? [$reference] : [$source, $reference];
        $parts[] = trim((string) $entry['notes']);
        return implode(' · ', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    private static function hours(int $minutes): string
    {
        return sprintf('%d:%02d h', intdiv($minutes, 60), $minutes % 60);
    }

    private static function date(string $date): string
    {
        return (new DateTimeImmutable($date))->format('d.m.Y');
    }

    private static function weekday(string $date): string
    {
        return ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'][(int) (new DateTimeImmutable($date))->format('N') - 1];
    }

    private static function dateTime(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i');
    }
}
