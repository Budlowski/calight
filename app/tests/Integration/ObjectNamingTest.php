<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Bootstrap;
use App\Application\Config;
use App\Application\OfferService;
use App\Domain\Offer\OfferNormalizer;
use App\Domain\Offer\OfferValidator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Calculation\PriceCalculator;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Security\AuthorizationPolicy;
use App\Security\RolePermissions;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Migration 0085: durchgängige Bezeichnung „Objekte“ (Tabellen, Spalten, Schlüssel, Routen, Rechte).
 * Vor der Umbenennung gespeicherte, unveränderliche Angebotsdateien werden weiterhin gelesen.
 */
final class ObjectNamingTest extends TestCase
{
    public function testFreshInstallationEndsWithObjectNamingThroughout(): void
    {
        $this->withDatabase(function (PDO $pdo, string $tmp): void {
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE '%project%'")->fetchColumn(),
                'Keine Tabelle, kein Index und kein Trigger mit altem Namen.');
            foreach (['orders', 'offers', 'work_reports', 'daily_reports', 'object_contacts', 'object_legacy_customers'] as $table) {
                $columns = array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(), 'name');
                $this->assertTrue(in_array('object_id', $columns, true) && !in_array('project_id', $columns, true), 'object_id in ' . $table);
            }
            $this->assertSame(['object'], $pdo->query("SELECT code FROM number_ranges WHERE code IN ('object', 'project')")->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
            $this->assertSame('ok', (string) $pdo->query('PRAGMA integrity_check')->fetchColumn());

            // Dokumentzuordnungen kennen nur noch den Zieltyp „object“.
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $pdo->exec("INSERT INTO attachment_links VALUES ('a', 'object', 'o', 'u', '2026-12-29T00:00:00Z')");
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("INSERT INTO attachment_links VALUES ('a', 'project', 'p', 'u', '2026-12-29T00:00:00Z')"));
            $pdo->exec("DELETE FROM attachment_links");
            $pdo->exec('PRAGMA foreign_keys = ON');

            // Routen und Rechte: nur noch /objects, /api/objects und objects.read/objects.write.
            $config = new Config($tmp . '/unused.sqlite', $tmp . '/offers', $tmp . '/documents', $tmp . '/templates', 'calight_test', false, 'Europe/Berlin', '', $tmp . '/backups');
            $routes = (new Bootstrap($config, $pdo))->application(dirname(__DIR__, 2))->routes();
            $patterns = array_column($routes, 'pattern');
            $this->assertSame([], array_values(array_filter($patterns, static fn (string $pattern): bool => str_contains($pattern, 'project'))));
            foreach (['/objects', '/objects/{id}', '/api/objects'] as $pattern) {
                $this->assertTrue(in_array($pattern, $patterns, true), 'Route ' . $pattern);
            }
            $this->assertSame(['objects.read'], AuthorizationPolicy::required(new Request('GET', '/api/objects', [], [], [], '')));
            $this->assertSame(['objects.write'], AuthorizationPolicy::required(new Request('POST', '/api/objects', [], [], [], '')));
            $this->assertSame([AuthorizationPolicy::UNREGISTERED], AuthorizationPolicy::required(new Request('GET', '/api/projects', [], [], [], '')));
            foreach (array_keys(RolePermissions::ROLES) as $role) {
                $this->assertSame([], array_values(array_filter(RolePermissions::forRole($role), static fn (string $permission): bool => str_contains($permission, 'project'))));
            }
            // Rollentrennung unverändert: Büro pflegt Objekte, Monteure haben keinen Objektzugriff.
            $this->assertSame([true, true, false, false], [RolePermissions::allows('office', 'objects.read'), RolePermissions::allows('office', 'objects.write'),
                RolePermissions::allows('technician', 'objects.read'), RolePermissions::allows('technician', 'objects.write')]);
        });
    }

    public function testOfferDocumentsFromBeforeTheRenamingAreReadWithObjectId(): void
    {
        $this->assertSame(['objectId' => 'x', 'title' => 'T'], OfferNormalizer::withObjectId(['projectId' => 'x', 'title' => 'T']));
        $this->assertSame(['objectId' => 'neu'], OfferNormalizer::withObjectId(['objectId' => 'neu', 'projectId' => 'alt']), 'objectId hat Vorrang.');
        $this->assertSame(['objectId' => null], OfferNormalizer::withObjectId(['projectId' => null]));

        $this->withDatabase(function (PDO $pdo, string $tmp): void {
            $store = new OfferJsonStore($tmp . '/offers', new OfferValidator());
            $service = new OfferService($pdo, new ObjectLookupRepository($pdo), new OfferRepository($pdo), $store, new OfferCalculator(new PriceCalculator()));
            [$objectId, $customerId] = self::objectAndCustomer($pdo, 'Altobjekt', 'Altkunde', 'Altstraße 1');
            $offerId = $service->createDraft($objectId, 'Altangebot', $customerId);
            $storageKey = (string) $pdo->query('SELECT storage_key FROM offers WHERE id = ' . $pdo->quote($offerId))->fetchColumn();
            $directory = $tmp . '/offers/' . $storageKey . '/' . $offerId;

            // Entwurf im Format vor Migration 0085.
            $legacy = str_replace('"objectId"', '"projectId"', (string) file_get_contents($directory . '/draft.json'));
            $this->assertTrue(str_contains($legacy, '"projectId"'));
            file_put_contents($directory . '/draft.json', $legacy);
            // Ein echter Altbestand führt die Prüfsumme genau dieser Datei.
            $pdo->prepare('UPDATE offers SET draft_etag = :etag WHERE id = :id')->execute(['etag' => hash('sha256', $legacy), 'id' => $offerId]);
            $loaded = $service->loadDraft($offerId);
            $this->assertSame($objectId, $loaded['offer']['objectId']);
            $this->assertTrue(!array_key_exists('projectId', $loaded['offer']));
            $service->saveDraft($offerId, $loaded['offer'], $loaded['etag']);
            $saved = (string) file_get_contents($directory . '/draft.json');
            $this->assertTrue(str_contains($saved, '"objectId"') && !str_contains($saved, '"projectId"'), 'Gespeichert wird nur noch objectId.');

            // Unveränderlicher Abgabe-Snapshot im alten Format: Datei bleibt byte-gleich, gelesen wird objectId.
            file_put_contents($directory . '/snapshot.json', $legacy);
            $hash = hash_file('sha256', $directory . '/snapshot.json');
            $snapshot = $store->loadSnapshot($storageKey, $offerId, (string) $hash);
            $this->assertSame($objectId, $snapshot['objectId']);
            $this->assertSame($hash, hash_file('sha256', $directory . '/snapshot.json'), 'Snapshot unverändert.');
        });
    }

    /** @param callable(PDO,string):void $test */
    private function withDatabase(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-object-naming-' . bin2hex(random_bytes(6));
        foreach (['offers', 'documents', 'templates', 'backups'] as $directory) {
            mkdir($tmp . '/' . $directory, 0770, true);
        }
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            $test($pdo, $tmp);
        } finally {
            $pdo = null;
            $_SESSION = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($tmp);
        }
    }
}
