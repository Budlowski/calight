<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Domain\Billing\ServiceStatement;
use App\Tests\TestCase;

/** Phase 5.7.2: Dokumentmodell der Leistungsaufstellung ohne Datenbank (Gliederung, Summen, Formate, Rechnungstext). */
final class ServiceStatementModelTest extends TestCase
{
    public function testFormatsAndVariants(): void
    {
        $this->assertSame(['5.753,34 €', '−454,20 €', '0,00 €'], [ServiceStatement::money('5753.34'), ServiceStatement::money('-454.2'), ServiceStatement::money('0')]);
        $this->assertSame(['01.12.2026 bis 22.12.2026', '21.12.2026', ''], [ServiceStatement::period('2026-12-01', '2026-12-22'), ServiceStatement::period('2026-12-21', '2026-12-21'), ServiceStatement::period(null, '')]);
        $this->assertSame([null, 'total', 'remaining', 'total'], [ServiceStatement::variant('partial', 'total'), ServiceStatement::variant('final', null),
            ServiceStatement::variant('final', 'remaining'), ServiceStatement::variant('final', 'unbekannt')]);
    }

    public function testFinalSummaryHidesZeroRowsAndKeepsZeroTotal(): void
    {
        $source = self::source('final', [self::line('position', '100.00', '1.01', 'Leistung A'), self::line('progress_deduction', '-100.00')],
            ['previousPerformance' => '0.00', 'currentServices' => '100.00', 'remaining' => '0.00']);
        $model = ServiceStatement::build($source, 'total');
        $labels = array_column($model['summary'], 0);
        $this->assertSame(false, in_array('Verbleibende Leistung netto', $labels, true), 'Keine Nullzeile ohne frühere Rechnung.');
        $this->assertSame(['Verbleibender Rechnungsbetrag netto', '0.00', 'total'], end($model['summary']), 'Endsumme 0,00 € bleibt.');
        $this->assertSame(['0,00 €', '0,00'], [$model['text']['amount'], $model['text']['amountPlain']]);
    }

    public function testMergedPositionsTitlesAndPlainAmount(): void
    {
        $lines = [self::line('position', '482.50', '1.02', 'Schlitze', '50.000', '9.65', ['AM1']), self::line('position', '482.50', '1.02', 'Schlitze', '50.000', '9.65', ['AM2']),
            self::line('position', '1234.56', '2.01', 'Leitung', '375.246', '3.29', ['AM2'])];
        $model = ServiceStatement::build(self::source('invoice', $lines, null));
        $rows = $model['sections'][0]['rows'];
        $this->assertSame(['title', 'position', 'subtotal', 'title', 'position', 'subtotal'], array_column($rows, 'type'));
        $this->assertSame(['100.000', '965.00'], [$rows[1]['quantity'], $rows[1]['total']], 'Gleiche Position aus zwei Aufmaßen zusammengefasst.');
        $this->assertSame('Aufmaße AM1 und AM2.', $model['sections'][0]['intro']);
        $this->assertSame(['2.199,56 €', '2199,56'], [$model['text']['amount'], $model['text']['amountPlain']], 'Betrag ohne Tausendertrennzeichen und Währung.');
        $this->assertTrue(str_contains($model['text']['description'], 'Leistungszeitraum: 01.12.2026 bis 22.12.2026.'), $model['text']['description']);
    }

    /** 5.7.2.1: anerkannte Mehrmenge als zugehörige Folgezeile; Langtext nur einmal; Belege vollständig in der Zusammenfassung. */
    public function testOverrunRowsAndDocumentsInSummary(): void
    {
        $base = self::line('position', '987.00', '2.01', 'NYM-J 3×1,5 mm²', '300.000', '3.29', ['AM2']);
        $base['position']['longText'] = 'Leitung verlegen';
        $extra = $base;
        $extra['quantity'] = '50.000';
        $extra['total'] = '164.50';
        $extra['position']['decisionId'] = 'd1';
        $deduction = self::line('progress_deduction', '-1000.00') + ['document' => ['kindLabel' => 'Abschlagsrechnung', 'number' => 'RE-2026-0412', 'date' => '2026-12-12']];
        $previous = self::line('position', '500.00', '1.01', 'Vorarbeiten', '10.000', '50.00', ['AM1']);
        $source = self::source('final', [$base, $extra, $deduction], ['previousPerformance' => '500.00', 'currentServices' => '1151.50', 'remaining' => '151.50']);
        $source['measurements'] = [['number' => 'AM2', 'date' => '2026-12-17', 'title' => ''], ['number' => 'AM1', 'date' => '2026-12-10', 'title' => '']];
        $source['previous'] = [['id' => 'p', 'label' => 'Teilrechnung RE-2026-0398', 'number' => 'ABR0', 'date' => '2026-12-11', 'amount' => '500.00', 'lines' => [$previous],
            'document' => ['kindLabel' => 'Teilrechnung', 'number' => 'RE-2026-0398', 'date' => '2026-12-11']]];
        $model = ServiceStatement::build($source, 'total');
        $rows = array_values(array_filter(array_merge(...array_column($model['sections'], 'rows')), static fn (array $row): bool => $row['type'] === 'position'));
        $this->assertSame(['1.01', '2.01', ''], array_column($rows, 'number'));
        $this->assertSame(['Anerkannte Mehrmenge', '', '50.000'], [$rows[2]['text'], $rows[2]['detail'], $rows[2]['quantity']], 'Mehrmenge eigene Zeile, Langtext nur einmal.');
        $this->assertSame('Leitung verlegen', $rows[1]['detail']);
        $this->assertSame([
            ['Gesamtleistung netto', '1651.50', 'subtotal'],
            ['Teilrechnung RE-2026-0398 vom 11.12.2026', '-500.00', 'normal'],
            ['Verbleibende Leistung netto', '1151.50', 'subtotal'],
            ['Abschlag RE-2026-0412 vom 12.12.2026', '-1000.00', 'normal'],
            ['Verbleibender Rechnungsbetrag netto', '151.50', 'total'],
        ], $model['summary']);
        $this->assertSame(['Aufmaße', 'AM1 vom 10.12.2026, AM2 vom 17.12.2026'], $model['evidence'][0], 'Nachweise chronologisch und kompakt.');
        $this->assertSame('Summe Auftragsgrundlage', $model['sections'][0]['sumLabel']);
        $remaining = ServiceStatement::build($source, 'remaining');
        $this->assertSame('151.50', end($remaining['summary'])[1], 'Gesamt- und Restleistungsaufstellung: gleicher Rechnungsbetrag.');
        $this->assertSame('Anerkannte Mehrmenge', array_values(array_filter(array_merge(...array_column($remaining['sections'], 'rows')), static fn (array $row): bool => $row['type'] === 'position'))[1]['text']);
    }

    /** @param list<array<string,mixed>> $lines @param array<string,string>|null $final @return array<string,mixed> */
    private static function source(string $kind, array $lines, ?array $final): array
    {
        return [
            'billing' => ['id' => 'b', 'number' => 'ABR1', 'kind' => $kind, 'kindLabel' => $kind === 'final' ? 'Schlussrechnung' : 'Rechnung', 'status' => 'prepared', 'cancelled' => false,
                'title' => 'Test', 'periodFrom' => '2026-12-01', 'periodTo' => '2026-12-22', 'preparedAt' => '2026-12-22T08:00:00Z', 'createdAt' => null, 'externalNumber' => null,
                'externalDate' => null, 'externalNetTotal' => null, 'preparedNetTotal' => null, 'hasDifference' => false, 'difference' => '0.00', 'differenceKindLabel' => null],
            'recipient' => ['name' => 'Kunde', 'number' => 'K1', 'addressLines' => ['Weg 1', '12345 Ort']],
            'order' => ['number' => 'AU1', 'title' => 'Auftrag', 'customerNumber' => 'K1', 'projectNumber' => '', 'projectName' => '', 'site' => ''],
            'lines' => $lines, 'previous' => [], 'reports' => [], 'measurements' => [['number' => 'AM1', 'date' => null, 'title' => ''], ['number' => 'AM2', 'date' => null, 'title' => '']],
            'final' => $final !== null ? ['summary' => $final + ['preparedPerformance' => '0.00']] : null, 'conflicts' => 0,
        ];
    }

    /** @param list<string> $measurements @return array<string,mixed> */
    private static function line(string $kind, string $total, string $number = '', string $text = '', ?string $quantity = null, ?string $price = null, array $measurements = []): array
    {
        $title = str_starts_with($number, '2') ? '2 Leitungen' : '1 Vorarbeiten';
        return ['kind' => $kind, 'description' => $kind === 'progress_deduction' ? 'Abschlagsrechnung AB-1' : $text, 'quantity' => $quantity, 'unit' => 'm', 'unitPrice' => $price,
            'total' => $total, 'reportId' => null, 'sourceKey' => $kind === 'position' ? 'order:x' : null, 'sourceLabel' => 'Auftragsgrundlage',
            'position' => $kind === 'position' ? ['key' => 'order:x:' . $number, 'number' => $number, 'shortText' => $text, 'longText' => '', 'titles' => [$title],
                'lvOrder' => (int) str_replace('.', '', $number), 'basis' => 'measured', 'decision' => null, 'decisionId' => null, 'measurements' => $measurements] : null];
    }
}
