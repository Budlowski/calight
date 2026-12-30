<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Document\DocumentValidationException;
use App\Domain\NumberRangeConflictException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Support\Clock;
use App\Support\Uuid;
use DateTimeImmutable;
use JsonException;
use PDO;
use Throwable;

final readonly class NumberRangeService
{
    /** @var array<string,array{label:string,codes:array<string,string>}> */
    private const GROUPS = [
        'business' => ['label' => 'Geschäftsvorgänge', 'codes' => [
            'offer' => 'Angebote', 'order' => 'Aufträge', 'change_order' => 'Nachträge',
            'measurement' => 'Aufmaße', 'work_report' => 'Rapporte', 'purchase_order' => 'Bestellungen', 'billing' => 'Abrechnungen',
            'invoice' => 'Rechnungen', 'invoice_correction' => 'Rechnungskorrekturen',
        ]],
        'master_data' => ['label' => 'Stammdaten', 'codes' => [
            'customer' => 'Kunden', 'object' => 'Objekte', 'service_template' => 'Leistungspositionen',
        ]],
    ];

    private const MAX_PREFIX_LENGTH = 30;
    private const MAX_FORMAT_LENGTH = 100;

    /** Nummernkreise optionaler Funktionen erscheinen nur, solange die Funktion aktiv ist (Daten bleiben). */
    private const MODULE_CODES = ['invoice' => 'invoicing', 'invoice_correction' => 'invoicing'];

    public function __construct(private PDO $pdo, private NumberRangeRepository $ranges, private ?ModuleService $modules = null)
    {
    }

    /** @param array<string,mixed> $actor @return list<array{key:string,label:string,items:list<array<string,mixed>>}> */
    public function overview(array $actor): array
    {
        $this->requireAdmin($actor);
        $rows = [];
        foreach ($this->ranges->all() as $row) $rows[(string) $row['code']] = $row;
        $now = $this->now();
        $result = [];
        foreach (self::GROUPS as $key => $group) {
            $items = [];
            foreach ($group['codes'] as $code => $label) {
                if (isset(self::MODULE_CODES[$code]) && ($this->modules === null || !$this->modules->isEnabled(self::MODULE_CODES[$code]))) continue;
                if (isset($rows[$code])) $items[] = $this->present($rows[$code], $label, $now);
            }
            $result[] = ['key' => $key, 'label' => $group['label'], 'items' => $items];
        }
        return $result;
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function preview(string $code, array $input, array $actor): array
    {
        $this->requireAdmin($actor);
        $current = $this->activeRange($code);
        $configuration = $this->validatedConfiguration($current, $input);
        $proposal = array_replace($current, $configuration);
        return $this->ranges->preview($proposal, $this->now());
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $actor @return array<string,mixed> */
    public function update(string $code, array $input, array $actor): array
    {
        $this->requireAdmin($actor);
        $expected = trim((string) ($input['expectedUpdatedAt'] ?? ''));
        if ($expected === '') throw new DocumentValidationException(['Der Versionsstand des Nummernkreises fehlt.']);

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $current = $this->activeRange($code);
            if (!hash_equals((string) $current['updated_at'], $expected)) {
                throw new NumberRangeConflictException('Der Nummernkreis wurde zwischenzeitlich geändert. Bitte laden Sie die Seite neu.');
            }
            $configuration = $this->validatedConfiguration($current, $input);
            $old = $this->snapshot($current);
            $new = $this->snapshot(array_replace($current, $configuration));
            if ($old === $new) {
                $this->pdo->commit();
                return $this->present($current, $this->label($code), $this->now());
            }

            $updatedAt = Clock::now();
            if (strcmp($updatedAt, $expected) <= 0) {
                $updatedAt = (new DateTimeImmutable($expected))->modify('+1 second')->format('Y-m-d\TH:i:s\Z');
            }
            $saved = $this->ranges->updateConfiguration((string) $current['id'], $expected, $configuration + ['updated_at' => $updatedAt]);
            if (!$saved) throw new NumberRangeConflictException('Der Nummernkreis wurde zwischenzeitlich geändert. Bitte laden Sie die Seite neu.');

            $statement = $this->pdo->prepare(
                'INSERT INTO number_range_history
                 (id, number_range_id, changed_by_user_id, previous_config_json, new_config_json, changed_at)
                 VALUES (:id, :range_id, :user_id, :previous, :new, :changed_at)'
            );
            $statement->execute([
                'id' => Uuid::v4(), 'range_id' => $current['id'], 'user_id' => (string) $actor['id'],
                'previous' => $this->json($old), 'new' => $this->json($new), 'changed_at' => $updatedAt,
            ]);
            $this->pdo->commit();
            return $this->present($this->ranges->range($code), $this->label($code), $this->now());
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @param array<string,mixed> $current @param array<string,mixed> $input @return array<string,mixed> */
    private function validatedConfiguration(array $current, array $input): array
    {
        $prefix = trim((string) ($input['prefix'] ?? $current['prefix']));
        $format = trim((string) ($input['format'] ?? $current['format']));
        $minimumLength = filter_var($input['minimumLength'] ?? $current['minimum_length'], FILTER_VALIDATE_INT);
        $nextCounter = filter_var($input['nextCounter'] ?? $current['next_counter'], FILTER_VALIDATE_INT);
        $resetMode = (string) ($input['resetMode'] ?? $current['reset_mode']);
        $errors = [];
        if (mb_strlen($prefix) > self::MAX_PREFIX_LENGTH) $errors[] = 'Das Präfix darf höchstens 30 Zeichen lang sein.';
        if ($format === '' || mb_strlen($format) > self::MAX_FORMAT_LENGTH) $errors[] = 'Das Nummernformat muss 1 bis 100 Zeichen lang sein.';
        if (substr_count($format, '{NR}') !== 1) $errors[] = 'Der Platzhalter {NR} muss genau einmal vorkommen.';
        preg_match_all('/\{[^{}]*\}/u', $format, $matches);
        $unknown = array_values(array_diff(array_unique($matches[0] ?? []), ['{K}', '{JJJJ}', '{JJ}', '{MM}', '{NR}']));
        if ($unknown !== [] || substr_count($format, '{') !== count($matches[0] ?? []) || substr_count($format, '}') !== count($matches[0] ?? [])) {
            $errors[] = 'Das Nummernformat enthält unbekannte oder unvollständige Platzhalter.';
        }
        if ($minimumLength === false || $minimumLength < 1 || $minimumLength > 12) $errors[] = 'Die Mindestlänge muss zwischen 1 und 12 liegen.';
        if ($nextCounter === false || $nextCounter < 1 || $nextCounter > 999999999999) $errors[] = 'Der nächste Zählerstand muss zwischen 1 und 999999999999 liegen.';
        if ($nextCounter !== false && $nextCounter < (int) $current['next_counter']) $errors[] = 'Der nächste Zählerstand darf nicht zurückgesetzt werden.';
        if (!in_array($resetMode, ['none', 'yearly', 'monthly'], true)) $errors[] = 'Das Rückstellungsintervall ist ungültig.';
        $hasYear = str_contains($format, '{JJJJ}') || str_contains($format, '{JJ}');
        if ($resetMode === 'yearly' && !$hasYear) $errors[] = 'Die jährliche Rückstellung benötigt einen Jahresplatzhalter.';
        if ($resetMode === 'monthly' && (!$hasYear || !str_contains($format, '{MM}'))) $errors[] = 'Die monatliche Rückstellung benötigt einen Jahres- und Monatsplatzhalter.';
        if ($minimumLength !== false && mb_strlen(strtr($format, ['{K}' => $prefix, '{JJJJ}' => '2099', '{JJ}' => '99', '{MM}' => '12', '{NR}' => str_repeat('9', 12)])) > 100) {
            $errors[] = 'Die erzeugte Nummer darf höchstens 100 Zeichen lang sein.';
        }
        if ($errors !== []) throw new DocumentValidationException($errors);

        $counterPeriod = $current['counter_period'];
        if ($resetMode !== (string) $current['reset_mode']) {
            $counterPeriod = match ($resetMode) {
                'yearly' => $this->now()->format('Y'), 'monthly' => $this->now()->format('Y-m'), default => null,
            };
        }
        return [
            'prefix' => $prefix, 'format' => $format, 'minimum_length' => $minimumLength,
            'next_counter' => $nextCounter, 'reset_mode' => $resetMode, 'counter_period' => $counterPeriod,
        ];
    }

    /** @param array<string,mixed> $range @return array<string,mixed> */
    private function present(array $range, string $label, DateTimeImmutable $now): array
    {
        $next = $this->ranges->preview($range, $now);
        return [
            'code' => (string) $range['code'], 'label' => $label, 'prefix' => (string) $range['prefix'],
            'format' => (string) $range['format'], 'minimumLength' => (int) $range['minimum_length'],
            'nextCounter' => (int) $range['next_counter'], 'nextNumber' => $next['number'],
            'effectiveNextCounter' => $next['counter'], 'resetMode' => (string) $range['reset_mode'],
            'updatedAt' => (string) $range['updated_at'],
        ];
    }

    /** @return array<string,mixed> */
    private function activeRange(string $code): array
    {
        $this->label($code);
        return $this->ranges->range($code);
    }

    private function label(string $code): string
    {
        foreach (self::GROUPS as $group) if (isset($group['codes'][$code])) return $group['codes'][$code];
        throw new DocumentValidationException(['Dieser Nummernkreis kann nicht administrativ bearbeitet werden.']);
    }

    /**
     * Konfigurationsstand für number_range_history (auch für den Zähler-Reset der Datenbereinigung).
     *
     * @param array<string,mixed> $range
     * @return array<string,mixed>
     */
    public static function snapshot(array $range): array
    {
        return [
            'prefix' => (string) $range['prefix'], 'format' => (string) $range['format'],
            'minimumLength' => (int) $range['minimum_length'], 'nextCounter' => (int) $range['next_counter'],
            'resetMode' => (string) $range['reset_mode'], 'counterPeriod' => $range['counter_period'],
        ];
    }

    /** @param array<string,mixed> $actor */
    private function requireAdmin(array $actor): void
    {
        if (($actor['role'] ?? '') !== 'admin') throw new AccessDeniedException('number_ranges.manage');
    }

    private function now(): DateTimeImmutable
    {
        // Perioden (Jahres-/Monatswechsel) gelten in der Zeitzone der Installation, wie bei der Vergabe.
        return new DateTimeImmutable('now');
    }

    /** @param array<string,mixed> $value */
    private function json(array $value): string
    {
        try { return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
        catch (JsonException $exception) { throw new \RuntimeException('Historieneintrag konnte nicht erzeugt werden.', 0, $exception); }
    }
}
