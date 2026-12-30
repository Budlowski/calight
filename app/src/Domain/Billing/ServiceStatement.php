<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;

/**
 * Leistungsaufstellung als Anlage zu einer extern erstellten Rechnung (Phase 5.7.2).
 *
 * Baut aus der Datengrundlage (BillingService::statementSource) das Dokumentmodell: Gliederung nach
 * Leistungsgrundlage und Titeln, Rapporte, weitere Leistungen, Zusammenfassung, Nachweise und den
 * Vorschlag für den Rechnungstext. Reine Darstellung: Es werden ausschließlich gespeicherte Zeilenbeträge
 * addiert bzw. die Werte der Schlussrechnungsübersicht (finalView) übernommen – keine eigene
 * Abrechnungslogik, keine Umsatzsteuer, keine Zahlungsaufforderung.
 *
 * Schlussrechnung in zwei Varianten: „total“ (Gesamtleistungsaufstellung, Standard) zeigt alle mit den
 * früheren wirksamen Rechnungen und dieser Rechnung abgerechneten Leistungen und zieht das bereits
 * Abgerechnete ab; „remaining“ (Restleistungsaufstellung) zeigt nur die Leistungen dieser Rechnung.
 */
final class ServiceStatement
{
    public const TOTAL = 'total';
    public const REMAINING = 'remaining';
    public const VARIANT_LABELS = [self::TOTAL => 'Gesamtleistungsaufstellung', self::REMAINING => 'Restleistungsaufstellung'];

    /** Wirksame Variante: nur Schlussrechnungen haben Varianten; Standard ist die Gesamtleistungsaufstellung. */
    public static function variant(string $kind, mixed $requested): ?string
    {
        if ($kind !== 'final') {
            return null;
        }
        return is_string($requested) && isset(self::VARIANT_LABELS[$requested]) ? $requested : self::TOTAL;
    }

    /**
     * @param array<string,mixed> $source Datengrundlage (BillingService::statementSource)
     * @param bool $withInvoice externe Rechnungsnummer und -datum aufnehmen (sofern erfasst)
     * @return array<string,mixed>
     */
    public static function build(array $source, ?string $variant = null, bool $withInvoice = true): array
    {
        $billing = $source['billing'];
        $kind = (string) $billing['kind'];
        $variant = self::variant($kind, $variant);
        $total = $variant === self::TOTAL;
        $own = $source['lines'];
        $current = array_values(array_filter($own, static fn (array $line): bool => !in_array($line['kind'], ['progress_deduction', 'progress_amount'], true)));
        $deductions = array_values(array_filter($own, static fn (array $line): bool => $line['kind'] === 'progress_deduction'));
        $previousLines = [];
        if ($total) {
            foreach ($source['previous'] ?? [] as $document) {
                array_push($previousLines, ...$document['lines']);
            }
        }
        $included = [...$previousLines, ...$current];
        $measurementNumbers = [];
        $reportIds = [];
        foreach ($included as $line) {
            foreach ($line['position']['measurements'] ?? [] as $number) {
                $measurementNumbers[(string) $number] = true;
            }
            if (($line['reportId'] ?? null) !== null) {
                $reportIds[(string) $line['reportId']] = true;
            }
        }

        $sections = $kind === 'progress'
            ? self::progressSections($own)
            : self::sections(array_values(array_filter($included, static fn (array $line): bool => $line['kind'] !== 'amount_correction')), $source);
        $summary = self::summary($kind, $total, $own, $current, $deductions, $previousLines, $source);

        $order = $source['order'];
        $recipient = $source['recipient'] ?? null;
        $booked = $withInvoice && $billing['status'] === 'booked' && trim((string) ($billing['externalNumber'] ?? '')) !== '';
        $date = $billing['preparedAt'] !== null ? \App\Support\Clock::localDate((string) $billing['preparedAt']) : (new DateTimeImmutable())->format('Y-m-d');
        $variantLabel = $variant !== null ? self::VARIANT_LABELS[$variant] : null;
        $meta = [
            ['Abrechnung', (string) ($billing['number'] ?? '') !== '' ? (string) $billing['number'] : 'Entwurf'],
            ['Datum', self::date($date)],
            ['Abrechnungsart', (string) $billing['kindLabel'] . ($variant === self::REMAINING ? ' (Restleistung)' : '')],
            ['Auftrag', (string) $order['number']],
            ['Objekt', trim((string) ($order['objectNumber'] ?? ''))],
            ['Kunden-Nr.', (string) (($recipient['number'] ?? '') !== '' ? $recipient['number'] : $order['customerNumber'])],
            ['Leistungszeitraum', self::period($billing['periodFrom'] ?? null, $billing['periodTo'] ?? null)],
        ];
        if ($booked) {
            $meta[] = ['Rechnung', trim((string) $billing['externalNumber'] . ($billing['externalDate'] ? ' vom ' . self::date((string) $billing['externalDate']) : ''))];
        }
        // Nummern im Informationsblock, Bezeichnungen im Angabenblock (Phase 5.7.4).
        $object = trim((string) $order['objectName']);
        $facts = [['Auftrag', (string) $order['title']], ['Objekt', $object], ['Ausführungsort', (string) ($order['site'] ?? '')]];

        $notes = [self::intro($kind, $variant, (string) $billing['kindLabel'])];
        if ($kind === 'final' && !$total) {
            $previous = BigDecimal::of((string) ($source['final']['summary']['previousPerformance'] ?? '0'));
            if ($previous->isPositive()) {
                $notes[] = 'Bereits mit früheren Rechnungen abgerechnet: ' . self::money($previous) . ' netto (nicht enthalten).';
            }
        }
        $warnings = [];
        if ((int) ($source['conflicts'] ?? 0) > 0) {
            $warnings[] = 'Entwurf mit ungeklärten Aufmaßzuordnungen – vor dem Vorbereiten klären. Diese Vorschau ist keine vollständige Leistungsaufstellung.';
        }
        if ($kind === 'final' && BigDecimal::of((string) ($source['final']['summary']['preparedPerformance'] ?? '0'))->isPositive()) {
            $warnings[] = 'Weitere vorbereitete Abrechnungen dieses Auftrags sind noch nicht als Rechnung erfasst und in dieser Vorschau nicht enthalten.';
        }
        if ($booked && ($billing['hasDifference'] ?? false)) {
            $kindLabel = trim((string) ($billing['differenceKindLabel'] ?? ''));
            $warnings[] = 'Der erfasste Rechnungsbetrag (' . self::money((string) $billing['externalNetTotal']) . ' netto) weicht von dieser Aufstellung ab: '
                . self::money((string) $billing['difference']) . ($kindLabel !== '' ? ' (' . $kindLabel . ')' : '') . '.';
        }

        $model = [
            'label' => 'Leistungsaufstellung',
            'subtitle' => trim((string) $billing['title']) !== '' ? (string) $billing['title'] : (string) $order['title'],
            'variant' => $variant, 'variantLabel' => $variantLabel,
            'kind' => $kind,
            'reference' => (string) ($billing['number'] ?? ''),
            'recipient' => array_values(array_filter([(string) ($recipient['name'] ?? ''), ...array_map('strval', $recipient['addressLines'] ?? [])], static fn (string $line): bool => trim($line) !== '')),
            'meta' => $meta,
            'facts' => $facts,
            'notes' => $notes,
            'warnings' => $warnings,
            'sections' => $sections,
            'summary' => $summary['rows'],
            'amount' => $summary['amount'],
            'evidence' => self::evidence($source, $measurementNumbers, $reportIds, $total),
        ];
        $model['text'] = self::text($model, $source, $summary);
        return $model;
    }

    // --- Gliederung ----------------------------------------------------------------------------

    /**
     * @param list<array<string,mixed>> $lines
     * @param array<string,mixed> $source
     * @return list<array<string,mixed>>
     */
    private static function sections(array $lines, array $source): array
    {
        $sections = [];
        // 1. Positionen des Leistungsverzeichnisses je Grundlage (Auftragsgrundlage, Nachträge) in LV-Reihenfolge.
        $bySource = [];
        $other = [];
        $reports = [];
        foreach ($lines as $line) {
            if ($line['kind'] === 'position' && ($line['position'] ?? null) !== null) {
                $bySource[(string) $line['sourceKey']][] = $line;
            } elseif ($line['kind'] === 'work_report_item' && ($line['reportId'] ?? null) !== null) {
                $reports[(string) $line['reportId']][] = $line;
            } else {
                $other[] = $line;
            }
        }
        uasort($bySource, static fn (array $a, array $b): int => min(array_map(static fn (array $l): int => (int) $l['position']['lvOrder'], $a))
            <=> min(array_map(static fn (array $l): int => (int) $l['position']['lvOrder'], $b)));
        $measurementInfo = [];
        foreach ($source['measurements'] ?? [] as $measurement) {
            $measurementInfo[(string) $measurement['number']] = $measurement;
        }
        foreach ($bySource as $sourceLines) {
            $merged = [];
            foreach ($sourceLines as $line) {
                $position = $line['position'];
                // Gleiche Position, gleiche Preisgrundlage und gleicher Preis werden zusammengefasst (mehrere Aufmaße).
                $key = $position['key'] . '|' . BigDecimal::of((string) ($line['unitPrice'] ?? '0'))->toScale(4, RoundingMode::HalfUp) . '|' . ($position['decisionId'] ?? '') . '|' . ($position['basis'] ?? '');
                if (!isset($merged[$key])) {
                    $merged[$key] = $line + ['measurementNumbers' => []];
                    $merged[$key]['quantity'] = BigDecimal::zero();
                    $merged[$key]['total'] = BigDecimal::zero();
                }
                $merged[$key]['quantity'] = $merged[$key]['quantity']->plus((string) ($line['quantity'] ?? '0'));
                $merged[$key]['total'] = $merged[$key]['total']->plus((string) $line['total']);
                $merged[$key]['measurementNumbers'] = array_values(array_unique([...$merged[$key]['measurementNumbers'], ...($position['measurements'] ?? [])]));
            }
            // Vollständig freigegebene Leistungen früherer Rechnungen (Menge und Betrag 0) entfallen.
            $merged = array_values(array_filter($merged, static fn (array $line): bool => !($line['quantity']->isZero() && $line['total']->isZero())));
            if ($merged === []) {
                continue;
            }
            usort($merged, static fn (array $a, array $b): int => [(int) $a['position']['lvOrder'], (string) ($a['position']['decisionId'] ?? '')]
                <=> [(int) $b['position']['lvOrder'], (string) ($b['position']['decisionId'] ?? '')]);
            $rows = [];
            $open = [];
            $sum = BigDecimal::zero();
            $numbers = [];
            $previousKey = null;
            $previousPrice = null;
            foreach ($merged as $line) {
                $titles = array_values(array_map('strval', $line['position']['titles'] ?? []));
                $common = 0;
                while ($common < count($open) && $common < count($titles) && $open[$common]['name'] === $titles[$common]) {
                    $common++;
                }
                self::closeTitles($rows, $open, $common);
                for ($depth = $common; $depth < count($titles); $depth++) {
                    [$number, $name] = self::splitTitle($titles[$depth]);
                    $rows[] = ['type' => 'title', 'depth' => $depth, 'number' => $number, 'text' => $name];
                    $open[] = ['name' => $titles[$depth], 'number' => $number, 'text' => $name, 'total' => BigDecimal::zero(), 'depth' => $depth];
                }
                $value = $line['total'];
                foreach ($open as $index => $title) {
                    $open[$index]['total'] = $title['total']->plus($value);
                }
                $sum = $sum->plus($value);
                foreach ($line['measurementNumbers'] as $number) {
                    $numbers[$number] = true;
                }
                // Anerkannte Mehrmenge bzw. abweichende Preisgrundlage derselben Position: eigene, nachvollziehbare
                // Zeile direkt unter der Position, ohne Nummer, Kurz- und Langtext zu wiederholen (5.7.2.1).
                $key = (string) $line['position']['key'];
                $price = self::price($line['unitPrice']);
                $label = match (true) {
                    ($line['position']['decisionId'] ?? null) !== null => 'Anerkannte Mehrmenge',
                    ($line['position']['basis'] ?? null) === 'contract' => 'Abrechnung nach Vertragsmenge',
                    default => '',
                };
                if ($key === $previousKey) {
                    $text = $label !== '' ? $label : 'Weitere Menge';
                    if ($price !== $previousPrice) {
                        $text .= ' zu abweichendem Einheitspreis';
                    }
                    $rows[] = ['type' => 'position', 'continuation' => true, 'depth' => count($titles), 'number' => '', 'text' => $text, 'detail' => '', 'note' => '',
                        'quantity' => self::quantity($line['quantity']), 'unit' => (string) $line['unit'], 'unitPrice' => $price, 'total' => self::amount($value)];
                } else {
                    $rows[] = ['type' => 'position', 'continuation' => false, 'depth' => count($titles), 'number' => (string) $line['position']['number'], 'text' => (string) $line['position']['shortText'],
                        'detail' => trim((string) ($line['position']['longText'] ?? '')), 'note' => $label,
                        'quantity' => self::quantity($line['quantity']), 'unit' => (string) $line['unit'], 'unitPrice' => $price, 'total' => self::amount($value)];
                }
                $previousKey = $key;
                $previousPrice = $price;
            }
            self::closeTitles($rows, $open, 0);
            $numbers = array_keys($numbers);
            usort($numbers, static fn (string $a, string $b): int => [(string) ($measurementInfo[$a]['date'] ?? ''), $a] <=> [(string) ($measurementInfo[$b]['date'] ?? ''), $b]);
            $basis = array_map(static fn (string $number): string => $number . (($measurementInfo[$number]['date'] ?? null) ? ' vom ' . self::date((string) $measurementInfo[$number]['date']) : ''), $numbers);
            $label = (string) ($sourceLines[0]['sourceLabel'] ?: 'Leistungen');
            $sections[] = ['kind' => 'positions', 'label' => $label,
                // „Summe Auftragsgrundlage“ genügt: Die Angebotsnummer steht bereits in der Überschrift.
                'sumLabel' => 'Summe ' . trim(explode(' · ', $label)[0]),
                'intro' => $basis !== [] ? (count($basis) === 1 ? 'Aufmaß ' : 'Aufmaße ') . self::join($basis) . '.' : '',
                'rows' => $rows, 'total' => self::amount($sum)];
        }

        // 2. Rapporte (Regieleistungen) je Rapport mit Leistungsdatum.
        $reportInfo = $source['reports'] ?? [];
        uksort($reports, static fn (string $a, string $b): int => [(string) ($reportInfo[$a]['from'] ?? ''), (string) ($reportInfo[$a]['number'] ?? '')]
            <=> [(string) ($reportInfo[$b]['from'] ?? ''), (string) ($reportInfo[$b]['number'] ?? '')]);
        foreach ($reports as $reportId => $reportLines) {
            $info = $reportInfo[$reportId] ?? ['number' => '', 'from' => null, 'to' => null, 'description' => ''];
            $merged = [];
            foreach ($reportLines as $line) {
                $key = $line['description'] . '|' . $line['unit'] . '|' . BigDecimal::of((string) ($line['unitPrice'] ?? '0'))->toScale(4, RoundingMode::HalfUp);
                $merged[$key] ??= $line + ['sumQuantity' => BigDecimal::zero(), 'sumTotal' => BigDecimal::zero()];
                $merged[$key]['sumQuantity'] = $merged[$key]['sumQuantity']->plus((string) ($line['quantity'] ?? '0'));
                $merged[$key]['sumTotal'] = $merged[$key]['sumTotal']->plus((string) $line['total']);
            }
            $merged = array_filter($merged, static fn (array $line): bool => !($line['sumQuantity']->isZero() && $line['sumTotal']->isZero()));
            if ($merged === []) {
                continue;
            }
            $rows = [];
            $sum = BigDecimal::zero();
            $index = 0;
            foreach ($merged as $line) {
                $sum = $sum->plus($line['sumTotal']);
                $rows[] = ['type' => 'position', 'depth' => 0, 'number' => (string) ++$index, 'text' => (string) $line['description'], 'detail' => '', 'note' => '',
                    'quantity' => $line['quantity'] !== null ? self::quantity($line['sumQuantity']) : '', 'unit' => (string) $line['unit'],
                    'unitPrice' => self::price($line['unitPrice']), 'total' => self::amount($line['sumTotal'])];
            }
            $period = self::period($info['from'] ?? null, $info['to'] ?? null);
            $sections[] = ['kind' => 'report', 'label' => trim('Rapport ' . $info['number'] . ($period !== '' ? ' · ' . $period : '')), 'sumLabel' => trim('Summe Rapport ' . $info['number']),
                'intro' => trim((string) ($info['description'] ?? '')), 'rows' => $rows, 'total' => self::amount($sum)];
        }

        // 3. Freie Positionen und Pauschalen.
        if ($other !== []) {
            $rows = [];
            $sum = BigDecimal::zero();
            foreach ($other as $index => $line) {
                $sum = $sum->plus((string) $line['total']);
                $rows[] = ['type' => 'position', 'depth' => 0, 'number' => (string) ($index + 1), 'text' => (string) $line['description'], 'detail' => '', 'note' => '',
                    'quantity' => $line['quantity'] !== null ? self::quantity($line['quantity']) : '', 'unit' => (string) $line['unit'],
                    'unitPrice' => self::price($line['unitPrice']), 'total' => self::amount((string) $line['total'])];
            }
            $sections[] = ['kind' => 'other', 'label' => 'Weitere Leistungen', 'sumLabel' => 'Summe weitere Leistungen', 'intro' => '', 'rows' => $rows, 'total' => self::amount($sum)];
        }
        return $sections;
    }

    /** @param list<array<string,mixed>> $own @return list<array<string,mixed>> */
    private static function progressSections(array $own): array
    {
        $rows = [];
        $sum = BigDecimal::zero();
        foreach ($own as $line) {
            if ($line['kind'] !== 'progress_amount') {
                continue;
            }
            $sum = $sum->plus((string) $line['total']);
            $rows[] = ['type' => 'position', 'depth' => 0, 'number' => (string) (count($rows) + 1), 'text' => trim((string) $line['description']) !== '' ? (string) $line['description'] : 'Abschlag',
                'detail' => '', 'note' => '', 'quantity' => '', 'unit' => '', 'unitPrice' => '', 'total' => self::amount((string) $line['total'])];
        }
        return $rows === [] ? [] : [['kind' => 'progress', 'label' => 'Abschlag', 'sumLabel' => 'Summe Abschlag', 'intro' => '', 'rows' => $rows, 'total' => self::amount($sum)]];
    }

    /** @param list<array<string,mixed>> $rows @param list<array<string,mixed>> $open */
    private static function closeTitles(array &$rows, array &$open, int $keep): void
    {
        while (count($open) > $keep) {
            $title = array_pop($open);
            $rows[] = ['type' => 'subtotal', 'depth' => $title['depth'], 'text' => trim($title['number'] !== '' ? 'Summe Titel ' . $title['number'] . ': ' . $title['text'] : 'Summe ' . $title['text']), 'total' => self::amount($title['total'])];
        }
    }

    /** @return array{0:string,1:string} */
    private static function splitTitle(string $title): array
    {
        return preg_match('/^(\d+(?:\.\d+)*)\s+(.+)$/u', $title, $match) === 1 ? [$match[1], $match[2]] : ['', $title];
    }

    // --- Zusammenfassung -----------------------------------------------------------------------

    /**
     * @param list<array<string,mixed>> $own
     * @param list<array<string,mixed>> $current
     * @param list<array<string,mixed>> $deductions
     * @param list<array<string,mixed>> $previousLines
     * @param array<string,mixed> $source
     * @return array{rows:list<array{0:string,1:string,2:string}>,amount:string,previous:string,current:string,totalPerformance:string}
     */
    private static function summary(string $kind, bool $total, array $own, array $current, array $deductions, array $previousLines, array $source): array
    {
        $sum = static fn (array $lines): BigDecimal => array_reduce($lines, static fn (BigDecimal $carry, array $line): BigDecimal => $carry->plus((string) $line['total']), BigDecimal::zero());
        $isAdjustment = static fn (array $line): bool => $line['kind'] === 'amount_correction';
        $rows = [];
        if ($kind === 'progress') {
            $amount = $sum(array_filter($own, static fn (array $line): bool => $line['kind'] === 'progress_amount'));
            return ['rows' => [['Abschlag netto', self::amount($amount), 'total']], 'amount' => self::amount($amount), 'previous' => '0.00', 'current' => self::amount($amount), 'totalPerformance' => self::amount($amount)];
        }
        $included = [...$previousLines, ...$current];
        $services = $sum(array_filter($included, static fn (array $line): bool => !$isAdjustment($line)));
        $adjustments = array_values(array_filter($included, $isAdjustment));
        $currentValue = $sum($current);
        if ($adjustments !== []) {
            $rows[] = ['Summe der Leistungen', self::amount($services), 'normal'];
            foreach ($adjustments as $adjustment) {
                $rows[] = [trim((string) $adjustment['description']) !== '' ? (string) $adjustment['description'] : 'Nachlass', self::amount((string) $adjustment['total']), 'muted'];
            }
        }
        if ($kind !== 'final') {
            $rows[] = ['Summe der Leistungen netto', self::amount($currentValue), 'total'];
            return ['rows' => $rows, 'amount' => self::amount($currentValue), 'previous' => '0.00', 'current' => self::amount($currentValue), 'totalPerformance' => self::amount($currentValue)];
        }
        $final = $source['final']['summary'] ?? [];
        // Werte der Schlussrechnungsübersicht (finalView); ohne sie die gespeicherten Zeilen.
        $previous = BigDecimal::of((string) ($final['previousPerformance'] ?? '0'));
        $currentValue = BigDecimal::of((string) ($final['currentServices'] ?? $currentValue));
        $remaining = BigDecimal::of((string) ($final['remaining'] ?? $sum($own)));
        $totalPerformance = $previous->plus($currentValue);
        if ($total) {
            // Gesamtleistung, dann jede berücksichtigte frühere Rechnung einzeln mit Nummer, Datum und wirksamem
            // Betrag (nach Korrekturen); ein nicht einzeln zuordenbarer Rest bleibt als eigene Zeile sichtbar.
            $documents = array_values(array_filter($source['previous'] ?? [], static fn (array $document): bool => !BigDecimal::of((string) ($document['amount'] ?? '0'))->isZero()));
            $listed = BigDecimal::zero();
            $itemized = BigDecimal::zero();
            foreach ($source['previous'] ?? [] as $document) {
                $listed = $listed->plus((string) ($document['amount'] ?? $sum($document['lines'])));
                $itemized = $itemized->plus($sum($document['lines']));
            }
            // Anteile früherer Rechnungen ohne Einzelzeilen (z. B. zugeordnete Rapportleistungen, nicht eindeutig
            // zuordenbare Korrekturen): sichtbar vor der Gesamtleistung, damit Abschnitte + Zeile = Gesamtleistung.
            $unlisted = $previous->minus($itemized);
            if (!$unlisted->isZero()) {
                $rows[] = [$unlisted->isPositive() ? 'Leistungen früherer Rechnungen ohne Einzelaufstellung' : 'Korrekturen früherer Rechnungen', self::amount($unlisted), 'muted'];
            }
            $rows[] = ['Gesamtleistung netto', self::amount($totalPerformance), 'subtotal'];
            // Jede berücksichtigte frühere Rechnung einzeln mit Nummer, Datum und wirksamem Betrag (nach Korrekturen).
            foreach ($documents as $document) {
                $rows[] = [self::documentLabel($document['document'] ?? null, (string) ($document['label'] ?? 'Rechnung'), $document['date'] ?? null),
                    self::amount(BigDecimal::of((string) $document['amount'])->negated()), 'normal'];
            }
            $other = $previous->minus($listed);
            if (!$other->isZero()) {
                $rows[] = ['Weitere Korrekturen früherer Rechnungen', self::amount($other->negated()), 'normal'];
            }
            if (!$previous->isZero()) {
                $rows[] = ['Verbleibende Leistung netto', self::amount($currentValue), 'subtotal'];
            }
        } else {
            $rows[] = ['Leistungen dieser Rechnung netto', self::amount($currentValue), 'subtotal'];
        }
        $deducted = BigDecimal::zero();
        foreach ($deductions as $deduction) {
            $deducted = $deducted->plus((string) $deduction['total']);
            $rows[] = [self::documentLabel($deduction['document'] ?? null, trim((string) $deduction['description']) !== '' ? (string) $deduction['description'] : 'Abschlag', null, 'Abschlag'),
                self::amount((string) $deduction['total']), 'normal'];
        }
        if (count($deductions) > 1) {
            $rows[] = ['Summe verrechneter Abschläge', self::amount($deducted), 'muted'];
        }
        $rows[] = ['Verbleibender Rechnungsbetrag netto', self::amount($remaining), 'total'];
        return ['rows' => $rows, 'amount' => self::amount($remaining), 'previous' => self::amount($previous), 'current' => self::amount($currentValue), 'totalPerformance' => self::amount($totalPerformance)];
    }

    /**
     * Beleg in der Zusammenfassung, vollständig: „Teilrechnung RE-2026-0398 vom 11.12.2026“.
     *
     * @param array{kindLabel?:string,number?:string,date?:?string}|null $document
     */
    private static function documentLabel(?array $document, string $fallback, mixed $fallbackDate, ?string $kindLabel = null): string
    {
        if ($document === null || trim((string) ($document['number'] ?? '')) === '') {
            return trim($fallback . (is_string($fallbackDate) && $fallbackDate !== '' ? ' vom ' . self::date($fallbackDate) : ''));
        }
        $date = $document['date'] ?? null;
        return trim(($kindLabel ?? (string) ($document['kindLabel'] ?? 'Rechnung')) . ' ' . $document['number'] . (is_string($date) && $date !== '' ? ' vom ' . self::date($date) : ''));
    }

    /**
     * @param array<string,mixed> $source
     * @param array<string,bool> $measurementNumbers
     * @param array<string,bool> $reportIds
     * @return list<array{0:string,1:string}> Beschriftung und Belege (chronologisch)
     */
    private static function evidence(array $source, array $measurementNumbers, array $reportIds, bool $total): array
    {
        $result = [];
        $measurements = array_values(array_filter($source['measurements'] ?? [], static fn (array $m): bool => isset($measurementNumbers[(string) $m['number']])));
        usort($measurements, static fn (array $a, array $b): int => [(string) $a['date'], (string) $a['number']] <=> [(string) $b['date'], (string) $b['number']]);
        $unique = [];
        foreach ($measurements as $measurement) {
            $unique[(string) $measurement['number']] ??= trim($measurement['number'] . (($measurement['date'] ?? null) ? ' vom ' . self::date((string) $measurement['date']) : ''));
        }
        if ($unique !== []) {
            $result[] = [count($unique) === 1 ? 'Aufmaß' : 'Aufmaße', implode(', ', $unique)];
        }
        $reports = array_intersect_key($source['reports'] ?? [], $reportIds);
        uasort($reports, static fn (array $a, array $b): int => [(string) $a['from'], (string) $a['number']] <=> [(string) $b['from'], (string) $b['number']]);
        if ($reports !== []) {
            $result[] = [count($reports) === 1 ? 'Rapport' : 'Rapporte', implode(', ', array_map(static function (array $report): string {
                $period = self::period($report['from'] ?? null, $report['to'] ?? null);
                return trim($report['number'] . ($period !== '' ? ' vom ' . $period : ''));
            }, $reports))];
        }
        if ($total && ($source['previous'] ?? []) !== []) {
            $result[] = ['Berücksichtigt', implode(', ', array_map(static fn (array $document): string => self::documentLabel($document['document'] ?? null,
                (string) $document['label'], $document['date'] ?? null)
                . ($document['number'] && $document['number'] !== ($document['document']['number'] ?? null) ? ' (' . $document['number'] . ')' : ''), $source['previous']))];
        }
        return $result;
    }

    private static function intro(string $kind, ?string $variant, string $kindLabel): string
    {
        return match (true) {
            $kind === 'progress' => 'Anlage zur Abschlagsrechnung. Der Abschlag wird mit der Schlussrechnung verrechnet. Alle Beträge netto.',
            $kind === 'final' && $variant === self::TOTAL => 'Anlage zur Schlussrechnung: alle erbrachten Leistungen; bereits Abgerechnetes und Abschläge werden abgezogen. Alle Beträge netto.',
            $kind === 'final' => 'Anlage zur Schlussrechnung: noch nicht abgerechnete Leistungen. Alle Beträge netto.',
            default => 'Anlage zur ' . $kindLabel . ' mit den abgerechneten Leistungen. Alle Beträge netto.',
        };
    }

    // --- Rechnungstext -------------------------------------------------------------------------

    /**
     * Vorschlag für die externe Rechnung: Bezeichnung, Beschreibung und Nettobetrag – ausschließlich aus
     * den vorhandenen Daten (keine erfundenen Leistungen, keine externe Dienste).
     *
     * @param array<string,mixed> $model
     * @param array<string,mixed> $source
     * @param array<string,mixed> $summary
     * @return array{title:string,description:string,amount:string,amountPlain:string}
     */
    private static function text(array $model, array $source, array $summary): array
    {
        $billing = $source['billing'];
        $order = $source['order'];
        $kind = (string) $billing['kind'];
        $orderRef = 'Auftrag ' . $order['number'];
        $object = trim((string) $order['objectName']);
        $scope = [];
        $titles = [];
        $addenda = [];
        $hasBasis = false;
        foreach ($model['sections'] as $section) {
            if ($section['kind'] === 'positions') {
                if (str_starts_with((string) $section['label'], 'Nachtrag')) {
                    $addenda[] = (string) $section['label'];
                } else {
                    $hasBasis = true;
                }
                foreach ($section['rows'] as $row) {
                    if ($row['type'] === 'title' && $row['depth'] === 0) {
                        $titles[$row['text']] = true;
                    }
                }
            }
        }
        $reports = array_values(array_filter($model['sections'], static fn (array $section): bool => $section['kind'] === 'report'));
        $others = array_values(array_filter($model['sections'], static fn (array $section): bool => $section['kind'] === 'other'));
        if ($titles !== []) {
            $scope[] = self::join(array_map(static fn (string $title): string => '„' . $title . '“', array_keys($titles)));
        } elseif ($hasBasis) {
            $scope[] = 'Leistungen nach Leistungsverzeichnis';
        }
        if ($addenda !== []) {
            $scope[] = 'Nachtragsleistungen (' . self::join(array_map(static fn (string $label): string => trim(preg_replace('/^Nachtrag\s*/u', '', $label) ?? $label), $addenda)) . ')';
        }
        if ($reports !== []) {
            $numbers = array_map(static fn (array $section): string => trim(preg_replace('/^Rapport\s+(\S+).*$/u', '$1', (string) $section['label']) ?? ''), $reports);
            $scope[] = 'zusätzliche Regieleistungen (' . (count($numbers) === 1 ? 'Rapport ' : 'Rapporte ') . self::join($numbers) . ')';
        }
        if ($others !== []) {
            $scope[] = 'weitere Leistungen';
        }
        $sentences = [];
        $lead = match ($kind) {
            'progress' => 'Abschlagsrechnung zu ' . $orderRef,
            'partial' => 'Teilleistungen gemäß ' . $orderRef,
            'final' => 'Schlussrechnung zu ' . $orderRef,
            default => 'Leistungen gemäß ' . $orderRef,
        };
        $sentences[] = $lead . ($object !== '' ? ', Objekt ' . $object : '') . ($scope !== [] ? ', umfassend ' . self::join($scope) : '') . '.';
        $from = $billing['periodFrom'] ?? null;
        $to = $billing['periodTo'] ?? null;
        if ($from && $to) {
            $sentences[] = $from === $to ? 'Leistungsdatum: ' . self::date((string) $from) . '.' : 'Leistungszeitraum: ' . self::date((string) $from) . ' bis ' . self::date((string) $to) . '.';
        }
        if ($kind === 'final') {
            $previous = BigDecimal::of((string) $summary['previous']);
            if ($previous->isPositive()) {
                $sentences[] = 'Gesamtleistung ' . self::money((string) $summary['totalPerformance']) . ' netto, davon bereits abgerechnet ' . self::money($previous) . ' netto.';
            }
            $deductions = array_values(array_filter($source['lines'], static fn (array $line): bool => $line['kind'] === 'progress_deduction'));
            if ($deductions !== []) {
                $sentences[] = 'Abzüglich verrechneter Abschläge: ' . self::join(array_map(static fn (array $line): string => self::documentLabel($line['document'] ?? null,
                    trim((string) $line['description']) !== '' ? trim((string) $line['description']) : 'Abschlag', null, 'Abschlag') . ' ('
                    . self::money(BigDecimal::of((string) $line['total'])->abs()) . ')', $deductions)) . '.';
            }
        }
        if ($kind === 'progress') {
            $sentences[] = 'Der Abschlag wird mit der Schlussrechnung verrechnet.';
        }
        $reference = (string) ($billing['number'] ?? '');
        $sentences[] = $kind === 'progress'
            ? 'Einzelheiten gemäß beigefügter Anlage' . ($reference !== '' ? ' ' . $reference : '') . '.'
            : 'Detaillierte Leistungs- und Mengenaufstellung gemäß beigefügter Anlage' . ($reference !== '' ? ' ' . $reference : '') . '.';
        $amount = BigDecimal::of((string) $model['amount']);
        return [
            'title' => (string) $model['subtitle'],
            'description' => implode("\n\n", $sentences),
            'amount' => self::money($amount),
            // Für die direkte Eingabe: ohne Währungszeichen und Tausendertrennzeichen, deutsches Komma.
            'amountPlain' => str_replace('.', ',', (string) $amount->toScale(2, RoundingMode::HalfUp)),
        ];
    }

    // --- Formate ---------------------------------------------------------------------------------

    public static function money(BigDecimal|string $value): string
    {
        $decimal = BigDecimal::of((string) $value)->toScale(2, RoundingMode::HalfUp);
        $negative = $decimal->isNegative();
        [$whole, $cents] = explode('.', (string) $decimal->abs());
        return ($negative ? '−' : '') . number_format((int) $whole, 0, ',', '.') . ',' . $cents . ' €';
    }

    private static function amount(BigDecimal|string $value): string
    {
        return (string) BigDecimal::of((string) $value)->toScale(2, RoundingMode::HalfUp);
    }

    private static function price(mixed $value): string
    {
        return $value === null || $value === '' ? '' : (string) BigDecimal::of((string) $value)->toScale(2, RoundingMode::HalfUp);
    }

    private static function quantity(mixed $value): string
    {
        return $value === null || $value === '' ? '' : (string) BigDecimal::of((string) $value)->toScale(3, RoundingMode::HalfUp);
    }

    public static function date(string $date): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $match) === 1 ? $match[3] . '.' . $match[2] . '.' . $match[1] : $date;
    }

    public static function period(mixed $from, mixed $to): string
    {
        $from = is_string($from) && $from !== '' ? $from : null;
        $to = is_string($to) && $to !== '' ? $to : null;
        if ($from === null && $to === null) {
            return '';
        }
        if ($from === null || $to === null || $from === $to) {
            return self::date((string) ($from ?? $to));
        }
        return self::date($from) . ' bis ' . self::date($to);
    }

    /** @param list<string> $items */
    private static function join(array $items): string
    {
        $items = array_values(array_filter($items, static fn (string $item): bool => trim($item) !== ''));
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $last = array_pop($items);
        return implode(', ', $items) . ' und ' . $last;
    }
}
