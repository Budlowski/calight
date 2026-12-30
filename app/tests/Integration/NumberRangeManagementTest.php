<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\NumberRangeService;
use App\Domain\Document\DocumentValidationException;
use App\Domain\NumberRangeConflictException;
use App\Http\AccessDeniedException;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Security\AuthorizationPolicy;
use App\Support\Uuid;
use App\Tests\TestCase;
use DateTimeImmutable;
use PDO;

/** Administrative Konfiguration auf der zentralen, reservierenden Vergabelogik. */
final class NumberRangeManagementTest extends TestCase
{
    public function testOverviewContainsOnlyActiveRangesAndIsAdminOnly(): void
    {
        $this->withDatabase(function (PDO $pdo, array $admin, array $office): void {
            $service = $this->service($pdo);
            $groups = $service->overview($admin);
            $this->assertSame(['Geschäftsvorgänge', 'Stammdaten'], array_column($groups, 'label'));
            $codes = array_column(array_merge(...array_column($groups, 'items')), 'code');
            $this->assertSame(['offer', 'order', 'change_order', 'measurement', 'work_report', 'purchase_order', 'billing', 'customer', 'object', 'service_template'], $codes);
            $this->assertTrue(!in_array('supplement', $codes, true));
            $this->assertThrows(AccessDeniedException::class, fn () => $service->overview($office));
            $this->assertSame(['number_ranges.manage'], AuthorizationPolicy::required(new Request('GET', '/settings/number-ranges', [], [], [], '')));
            $this->assertSame(['number_ranges.manage'], AuthorizationPolicy::required(new Request('PUT', '/api/number-ranges/offer', [], [], [], '')));
        });
    }

    public function testPreviewAndAllocationShareFormattingAndPreserveExistingAssignments(): void
    {
        $this->withDatabase(function (PDO $pdo, array $admin): void {
            $repository = new NumberRangeRepository($pdo);
            $service = new NumberRangeService($pdo, $repository);
            $documentId = Uuid::v4();
            $pdo->prepare("INSERT INTO offers(id,storage_key,offer_number,status,draft_relative_path,draft_etag,draft_version,created_at,updated_at) VALUES(:id,:storage,'AG-ALT-1','submitted','draft.json','etag',1,'2026-01-01T00:00:00Z','2026-01-01T00:00:00Z')")
                ->execute(['id' => $documentId, 'storage' => $documentId]);
            $item = $this->item($service, $admin, 'offer');
            $saved = $service->update('offer', [
                'prefix' => 'AN', 'format' => '{K}-{JJ}-{NR}', 'minimumLength' => 4,
                'nextCounter' => 17, 'resetMode' => 'yearly', 'expectedUpdatedAt' => $item['updatedAt'],
            ], $admin);
            $preview = $service->preview('offer', [
                'prefix' => $saved['prefix'], 'format' => $saved['format'], 'minimumLength' => $saved['minimumLength'],
                'nextCounter' => $saved['nextCounter'], 'resetMode' => $saved['resetMode'],
            ], $admin);
            $now = new DateTimeImmutable('now');
            $number = $repository->allocate('offer', 'test_offer', Uuid::v4(), Uuid::v4(), $now);
            $this->assertSame($preview['number'], $number);

            $old = $number;
            $current = $this->item($service, $admin, 'offer');
            $service->update('offer', [
                'prefix' => 'NEU', 'format' => '{K}{JJJJ}{NR}', 'minimumLength' => 5,
                'nextCounter' => $current['nextCounter'] + 3, 'resetMode' => 'yearly', 'expectedUpdatedAt' => $current['updatedAt'],
            ], $admin);
            $this->assertSame($old, (string) $pdo->query("SELECT business_number FROM assigned_numbers WHERE entity_type = 'test_offer'")->fetchColumn());
            $statement = $pdo->prepare('SELECT offer_number FROM offers WHERE id = :id');
            $statement->execute(['id' => $documentId]);
            $this->assertSame('AG-ALT-1', (string) $statement->fetchColumn(), 'Bestehende Geschäftsdokumente werden nicht geändert.');
        });
    }

    public function testValidationRejectsInvalidFormatsAndBackwardCounters(): void
    {
        $this->withDatabase(function (PDO $pdo, array $admin): void {
            $service = $this->service($pdo);
            $item = $this->item($service, $admin, 'customer');
            foreach ([
                ['format' => '{K}123'],
                ['format' => '{NR}{NR}'],
                ['format' => '{K}{FOO}{NR}'],
                ['format' => '{K}{NR}', 'resetMode' => 'yearly'],
                ['format' => '{K}{JJ}{NR}', 'resetMode' => 'monthly'],
                ['minimumLength' => 13],
                ['nextCounter' => $item['nextCounter'] - 1],
            ] as $change) {
                $this->assertThrows(DocumentValidationException::class, fn () => $service->preview('customer', $change, $admin));
            }
        });
    }

    public function testPeriodResetSkipsReservedNumbers(): void
    {
        $this->withDatabase(function (PDO $pdo): void {
            $repository = new NumberRangeRepository($pdo);
            $range = $repository->range('work_report');
            $range['prefix'] = 'RP';
            $range['format'] = '{K}{JJJJ}{NR}';
            $range['minimum_length'] = 3;
            $range['next_counter'] = 80;
            $range['reset_mode'] = 'yearly';
            $range['counter_period'] = '2026';
            $pdo->prepare('INSERT INTO assigned_numbers(id,number_range_id,business_number,entity_type,entity_id,counter_value,assigned_manually,assigned_at) VALUES(:id,:range,:number,:type,:entity,1,0,:at)')
                ->execute(['id' => Uuid::v4(), 'range' => $range['id'], 'number' => 'RP2027001', 'type' => 'historical_report', 'entity' => Uuid::v4(), 'at' => '2026-12-31T12:00:00Z']);
            $preview = $repository->preview($range, new DateTimeImmutable('2027-01-02T12:00:00Z'));
            $this->assertSame('RP2027002', $preview['number']);
            $this->assertSame(2, $preview['counter']);
        });
    }

    public function testYearlyResetFollowsTheLocalYearAtNewYearsEve(): void
    {
        $this->withDatabase(function (PDO $pdo): void {
            $repository = new NumberRangeRepository($pdo);
            $range = $repository->range('work_report');
            $range['prefix'] = 'RP';
            $range['format'] = '{K}{JJJJ}{NR}';
            $range['minimum_length'] = 3;
            $range['next_counter'] = 57;
            $range['reset_mode'] = 'yearly';
            $range['counter_period'] = '2026';
            $berlin = new \DateTimeZone('Europe/Berlin');
            // 31.12.2026 23:30Z ist in Berlin bereits Neujahr 00:30 Uhr: neues Jahr, Zähler beginnt bei 1 (OPS-014).
            $newYear = $repository->preview($range, (new DateTimeImmutable('2026-12-31T23:30:00Z'))->setTimezone($berlin));
            $this->assertSame(['RP2027001', 1, '2027'], [$newYear['number'], $newYear['counter'], $newYear['period']]);
            $lastEvening = $repository->preview($range, (new DateTimeImmutable('2026-12-31T22:59:00Z'))->setTimezone($berlin));
            $this->assertSame(['RP2026057', 57, '2026'], [$lastEvening['number'], $lastEvening['counter'], $lastEvening['period']]);
            $range['reset_mode'] = 'monthly';
            $range['format'] = '{K}{JJJJ}{MM}{NR}';
            $range['counter_period'] = '2026-06';
            $july = $repository->preview($range, (new DateTimeImmutable('2026-06-30T22:30:00Z'))->setTimezone($berlin));
            $this->assertSame(['2026-07', 1], [$july['period'], $july['counter']]);
        });
    }

    public function testConcurrentUpdateConflictsAndHistoryStoresBothConfigurations(): void
    {
        $this->withDatabase(function (PDO $pdo, array $admin): void {
            $service = $this->service($pdo);
            $item = $this->item($service, $admin, 'object');
            $saved = $service->update('object', [
                'prefix' => 'PJ', 'format' => '{K}-{NR}', 'minimumLength' => 4,
                'nextCounter' => $item['nextCounter'] + 1, 'resetMode' => 'none', 'expectedUpdatedAt' => $item['updatedAt'],
            ], $admin);
            $this->assertSame('PJ', $saved['prefix']);
            $this->assertThrows(NumberRangeConflictException::class, fn () => $service->update('object', [
                'prefix' => 'X', 'expectedUpdatedAt' => $item['updatedAt'],
            ], $admin));
            $history = $pdo->query("SELECT previous_config_json,new_config_json,changed_by_user_id FROM number_range_history h JOIN number_ranges n ON n.id=h.number_range_id WHERE n.code='object'")->fetch();
            $this->assertSame($admin['id'], $history['changed_by_user_id']);
            $this->assertSame('OB', json_decode((string) $history['previous_config_json'], true)['prefix'], 'Standardpräfix neuer Installationen (0002_cleanup).');
            $this->assertSame('PJ', json_decode((string) $history['new_config_json'], true)['prefix']);
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM number_range_history')->fetchColumn());
        });
    }

    /** @return array<string,mixed> */
    private function item(NumberRangeService $service, array $admin, string $code): array
    {
        foreach ($service->overview($admin) as $group) foreach ($group['items'] as $item) if ($item['code'] === $code) return $item;
        throw new \RuntimeException('Nummernkreis fehlt im Test: ' . $code);
    }

    private function service(PDO $pdo): NumberRangeService
    {
        return new NumberRangeService($pdo, new NumberRangeRepository($pdo));
    }

    private function withDatabase(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-number-ranges-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            $test($pdo, $this->user($pdo, 'admin'), $this->user($pdo, 'office'));
        } finally {
            $pdo = null;
            foreach (glob($tmp . '/*') ?: [] as $file) unlink($file);
            rmdir($tmp);
        }
    }

    /** @return array{id:string,role:string} */
    private function user(PDO $pdo, string $role): array
    {
        $id = Uuid::v4();
        $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:username,'hash',:name,:role,1,'2026-11-22T08:00:00Z','2026-11-22T08:00:00Z')")
            ->execute(['id' => $id, 'username' => $role . '-' . substr($id, 0, 8), 'name' => ucfirst($role), 'role' => $role]);
        return ['id' => $id, 'role' => $role];
    }
}
