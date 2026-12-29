<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\ArchiveIntegrityService;
use App\Application\DocumentArchive;
use App\Application\DocumentService;
use App\Domain\Document\DocumentIntegrity;
use App\Domain\Document\DocumentIntegrityException;
use App\Domain\Document\DocumentValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\AttachmentRepository;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\DocumentRepository;
use App\Infrastructure\Persistence\GeneratedDocumentRepository;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Phase 5.7.5: Integritätskontrolle archivierter Originale (SHA-256 über die vollständigen Dateibytes).
 * Ausschließlich eigene, isolierte Testdaten (temporäre Datenbank und Ablage).
 */
final class DocumentIntegrityTest extends TestCase
{
    public function testCheckDistinguishesAllStatesWithoutChangingFiles(): void
    {
        $this->withEnvironment(function (array $env): void {
            $path = $env['tmp'] . '/probe.pdf';
            file_put_contents($path, '%PDF-1.4 Original');
            $hash = hash('sha256', '%PDF-1.4 Original');
            $this->assertSame(DocumentIntegrity::VERIFIED, DocumentIntegrity::check($path, $hash));
            $this->assertSame(DocumentIntegrity::VERIFIED, DocumentIntegrity::check($path, strtoupper($hash)), 'Großschreibung der Referenz ist unerheblich');
            $this->assertSame(DocumentIntegrity::NO_REFERENCE, DocumentIntegrity::check($path, null));
            $this->assertSame(DocumentIntegrity::NO_REFERENCE, DocumentIntegrity::check($path, 'kein-hash'));
            $this->assertSame(DocumentIntegrity::MISSING, DocumentIntegrity::check($env['tmp'] . '/fehlt.pdf', $hash));
            file_put_contents($path, '%PDF-1.4 Origina');
            $this->assertSame(DocumentIntegrity::MISMATCH, DocumentIntegrity::check($path, $hash), 'gekürzte Datei');
            file_put_contents($path, '%PDF-1.4 Original manipuliert');
            $this->assertSame(DocumentIntegrity::MISMATCH, DocumentIntegrity::check($path, $hash), 'veränderte Datei');
            $this->assertSame('%PDF-1.4 Original manipuliert', file_get_contents($path), 'die Prüfung verändert nichts');
        });
    }

    public function testReadNeverDeliversMismatchedOrMissingOriginals(): void
    {
        $this->withEnvironment(function (array $env): void {
            $path = $env['tmp'] . '/probe.pdf';
            file_put_contents($path, 'Original');
            $hash = hash('sha256', 'Original');
            $this->assertSame('Original', DocumentIntegrity::read($path, $hash, 'test:1'));
            $this->assertSame([], $env['log'](), 'eine bestätigte Datei wird nicht protokolliert');
            // Altbestand ohne Referenz: auslieferbar, aber nicht als geprüft behandelt.
            $this->assertSame('Original', DocumentIntegrity::read($path, null, 'test:1'));

            file_put_contents($path, 'Manipuliert');
            $exception = $this->caught(fn () => DocumentIntegrity::read($path, $hash, 'test:1'));
            $this->assertSame(DocumentIntegrity::MISMATCH, $exception->status);
            $this->assertSame(409, $exception->httpStatus());
            $this->assertTrue(str_starts_with($exception->getMessage(), 'Dokumentintegrität verletzt. Die archivierte Datei stimmt nicht mit der ursprünglich gespeicherten Prüfsumme überein.'), 'klare Meldung');
            $this->assertTrue(!str_contains($exception->getMessage(), $hash) && !str_contains($exception->getMessage(), $path), 'keine Prüfsumme und kein Pfad in der Meldung');

            unlink($path);
            $missing = $this->caught(fn () => DocumentIntegrity::read($path, $hash, 'test:1'));
            $this->assertSame(DocumentIntegrity::MISSING, $missing->status);
            $this->assertSame(404, $missing->httpStatus());

            $log = $env['log']();
            $this->assertSame(2, count($log), 'jede Auffälligkeit wird protokolliert');
            $this->assertTrue(str_contains($log[0], 'Abweichende Prüfsumme') && str_contains($log[0], 'test:1'), 'Protokoll nennt Art und Archivbezug');
            $this->assertTrue(!str_contains(implode("\n", $log), $hash), 'keine Prüfsummen im Protokoll');
        });
    }

    public function testArchiveKeepsOriginalAndRefusesTamperedFile(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['archive' => $archive, 'office' => $office, 'pdo' => $pdo] = $env;
            $report = Uuid::v4();
            $first = $archive->fetchOrCreate('work_report', $report, 'stand-1', 'Rapport.pdf', static fn (): string => '%PDF Fassung A', $office['id']);
            $this->assertSame('%PDF Fassung A', $first['pdf']);
            $row = $pdo->query("SELECT * FROM generated_documents WHERE entity_id = '$report'")->fetch();
            $this->assertSame(hash('sha256', '%PDF Fassung A'), $row['sha256'], 'Prüfsumme über die vollständigen Dateibytes');
            $this->assertSame(strlen('%PDF Fassung A'), (int) $row['size_bytes']);

            // Geänderte Einstellungen bzw. Vorlage nach der Archivierung: der erneute Abruf liefert das Original.
            $again = $archive->fetchOrCreate('work_report', $report, 'stand-1', 'Rapport.pdf', static fn (): string => '%PDF Neue Vorlage', $office['id']);
            $this->assertSame('%PDF Fassung A', $again['pdf']);
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM generated_documents WHERE entity_id = '$report'")->fetchColumn());

            $file = $env['tmp'] . '/documents/' . $row['storage_path'];
            file_put_contents($file, '%PDF Fassung B');
            $exception = $this->caught(fn () => $archive->fetchOrCreate('work_report', $report, 'stand-1', 'Rapport.pdf', static fn (): string => '%PDF neu', $office['id']));
            $this->assertSame(DocumentIntegrityException::class, $exception::class);
            $this->assertSame(DocumentIntegrity::MISMATCH, $exception->status);
            $this->assertSame('%PDF Fassung B', file_get_contents($file), 'keine automatische Neuberechnung oder Neuerzeugung');
            $this->assertSame((string) $row['sha256'], (string) $pdo->query("SELECT sha256 FROM generated_documents WHERE entity_id = '$report'")->fetchColumn(), 'Referenz unverändert');
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM generated_documents WHERE entity_id = '$report'")->fetchColumn(), 'kein Ersatzdokument');
            $this->assertTrue(str_contains($env['log']()[0] ?? '', 'generated_documents:' . $row['id']), 'Vorfall mit Archivbezug protokolliert');

            unlink($file);
            $this->assertSame(DocumentIntegrity::MISSING, $this->caught(fn () => $archive->byId((string) $row['id']))->status);
        });
    }

    public function testArchiveRowsAndReferenceChecksumsCannotBeChanged(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['archive' => $archive, 'office' => $office, 'pdo' => $pdo] = $env;
            $archive->fetchOrCreate('measurement', Uuid::v4(), 'stand', 'Aufmass.pdf', static fn (): string => '%PDF Aufmaß', $office['id']);
            $other = hash('sha256', 'anderer Inhalt');
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE generated_documents SET sha256 = '$other'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE generated_documents SET storage_path = 'anders.pdf'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec('DELETE FROM generated_documents'));

            $ids = $this->businessRows($env);
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE offers SET submitted_pdf_sha256 = '$other' WHERE id = '{$ids['offer']}'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE offers SET submitted_pdf_relative_path = NULL, submitted_pdf_sha256 = NULL WHERE id = '{$ids['offer']}'"));
            $pdo->exec("UPDATE offers SET updated_at = '2026-12-01T00:00:00Z' WHERE id = '{$ids['offer']}'");
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("DELETE FROM offers WHERE id = '{$ids['offer']}'"));

            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE work_reports SET submitted_sha256 = '$other' WHERE id = '{$ids['report']}'"));
            // Der Bestätigungsnachweis wird einmalig gesetzt, danach nicht mehr ersetzt.
            $pdo->exec("UPDATE work_reports SET confirmation_evidence_path = 'nachweis.pdf', confirmation_evidence_sha256 = '$other' WHERE id = '{$ids['report']}'");
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE work_reports SET confirmation_evidence_sha256 = '" . hash('sha256', 'x') . "' WHERE id = '{$ids['report']}'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE work_reports SET confirmation_evidence_path = NULL WHERE id = '{$ids['report']}'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("DELETE FROM work_reports WHERE id = '{$ids['report']}'"));
            $pdo->exec("DELETE FROM work_reports WHERE id = '{$ids['draftReport']}'");

            $this->assertThrows(PDOException::class, fn () => $pdo->exec("DELETE FROM measurements WHERE id = '{$ids['measurement']}'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE purchase_order_documents SET sha256 = '$other' WHERE id = '{$ids['ownOrder']}'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("DELETE FROM purchase_order_documents WHERE id = '{$ids['ownOrder']}'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("DELETE FROM purchase_orders WHERE id = '{$ids['purchase']}'"), 'keine Kaskade über die Bestellung');
            // Hochgeladene, nicht verwendete Lieferantenbelege bleiben wie bisher entfernbar.
            $pdo->exec("DELETE FROM purchase_order_documents WHERE id = '{$ids['upload']}'");
        });
    }

    public function testAdministrativePurgeStillRemovesProtectedRows(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['archive' => $archive, 'office' => $office, 'pdo' => $pdo] = $env;
            $archive->fetchOrCreate('billing', Uuid::v4(), 'stand', 'Leistung.pdf', static fn (): string => '%PDF', $office['id']);
            $this->businessRows($env);
            $pdo->exec("INSERT INTO system_purge_guard (run_id) VALUES ('test-run')");
            foreach (['generated_documents', 'purchase_order_documents', 'purchase_orders', 'measurements', 'work_reports', 'offers'] as $table) {
                $pdo->exec("DELETE FROM $table");
                $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $table);
            }
            $pdo->exec('DELETE FROM system_purge_guard');
        });
    }

    public function testVerifyAllCountsStatesAndFiltersByType(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['archive' => $archive, 'office' => $office, 'pdo' => $pdo] = $env;
            [$ok, $bad, $gone] = [Uuid::v4(), Uuid::v4(), Uuid::v4()];
            $archive->fetchOrCreate('work_report', $ok, 's', 'A.pdf', static fn (): string => '%PDF ok', $office['id']);
            $archive->fetchOrCreate('work_report', $bad, 's', 'B.pdf', static fn (): string => '%PDF bad', $office['id']);
            $archive->fetchOrCreate('measurement', $gone, 's', 'C.pdf', static fn (): string => '%PDF gone', $office['id']);
            $paths = $pdo->query('SELECT entity_id, storage_path FROM generated_documents')->fetchAll(PDO::FETCH_KEY_PAIR);
            file_put_contents($env['tmp'] . '/documents/' . $paths[$bad], '%PDF verändert');
            unlink($env['tmp'] . '/documents/' . $paths[$gone]);
            $before = $pdo->query('SELECT id, sha256 FROM generated_documents ORDER BY id')->fetchAll();

            $service = new ArchiveIntegrityService($pdo, $env['tmp'] . '/documents', $env['tmp'] . '/offers');
            $issues = [];
            $counts = $service->verifyAll(null, static function (array $entry, string $status) use (&$issues): void {
                $issues[] = $entry['type'] . ':' . $status;
            });
            $this->assertSame(3, $counts['checked']);
            $this->assertSame(1, $counts[DocumentIntegrity::VERIFIED]);
            $this->assertSame(1, $counts[DocumentIntegrity::MISMATCH]);
            $this->assertSame(1, $counts[DocumentIntegrity::MISSING]);
            $this->assertSame(0, $counts[DocumentIntegrity::ERROR]);
            sort($issues);
            $this->assertSame(['measurement:missing', 'work_report:mismatch'], $issues);
            $this->assertSame(2, $service->verifyAll('work_report')['checked'], 'Filter nach Dokumentart');
            $this->assertSame(0, $service->verifyAll('time_statement')['checked']);
            $this->assertSame($before, $pdo->query('SELECT id, sha256 FROM generated_documents ORDER BY id')->fetchAll(), 'Gesamtprüfung ist rein lesend');
            $this->assertSame([], $env['log'](), 'die Gesamtprüfung schreibt nichts ins Protokoll');
        });
    }

    public function testOverviewIntegrityFollowsDocumentPermissions(): void
    {
        $this->withEnvironment(function (array $env): void {
            ['archive' => $archive, 'office' => $office, 'pdo' => $pdo] = $env;
            $ids = $this->businessRows($env);
            $archive->fetchOrCreate('work_report', $ids['report'], 's', 'Rapport_RP-1.pdf', static fn (): string => '%PDF Rapport', $office['id']);
            $documents = new DocumentService($pdo, new AttachmentRepository($pdo), new DocumentRepository($pdo), $env['store'],
                new ArchiveIntegrityService($pdo, $env['tmp'] . '/documents', $env['tmp'] . '/offers'));

            $result = $documents->integrity('work-report:' . $ids['report'], $office);
            $this->assertSame(1, count($result['entries']));
            $entry = $result['entries'][0];
            $this->assertSame(DocumentIntegrity::VERIFIED, $entry['status']);
            $this->assertSame(hash('sha256', '%PDF Rapport'), $entry['sha256']);
            $this->assertSame('Office', $entry['createdBy']);
            $this->assertTrue(!str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'work-reports/'), 'keine Speicherpfade in der Antwort');

            // Fehlende Nachweisdatei: kein positiver Zustand ohne erfolgreichen Vergleich.
            $evidence = 'work-reports/' . $ids['report'] . '/' . Uuid::v4() . '.pdf';
            $pdo->exec("UPDATE work_reports SET confirmation_evidence_path = '$evidence', confirmation_evidence_name = 'n.pdf', confirmation_evidence_mime = 'application/pdf',
                confirmation_evidence_sha256 = '" . hash('sha256', 'x') . "' WHERE id = '{$ids['report']}'");
            $this->assertSame(DocumentIntegrity::MISSING, $documents->integrity('work-report-evidence:' . $ids['report'], $office)['entries'][0]['status']);

            $this->assertThrows(AccessDeniedException::class, fn () => $documents->integrity('work-report:' . $ids['report'], $env['technician']));
            $this->assertThrows(DocumentValidationException::class, fn () => $documents->integrity('work-report:unbekannt', $office));
            $this->assertThrows(DocumentValidationException::class, fn () => $documents->integrity('attachment:' . Uuid::v4(), $office));
        });
    }

    /** @param array<string,mixed> $env @return array<string,string> Geschäftsdatensätze mit Referenzprüfsummen (Testdaten) */
    private function businessRows(array $env): array
    {
        $pdo = $env['pdo'];
        $user = $env['office']['id'];
        $hash = hash('sha256', 'Testinhalt');
        $customer = self::insertCustomer($pdo, ['customer_number' => 'K-INT-' . substr(Uuid::v4(), 0, 6), 'company_name' => 'Integrität Test GmbH']);
        $supplier = self::insertSupplier($pdo, ['supplier_number' => 'L-INT-' . substr(Uuid::v4(), 0, 6), 'name' => 'Lieferant Test']);
        $ids = ['offer' => Uuid::v4(), 'report' => Uuid::v4(), 'draftReport' => Uuid::v4(), 'measurement' => Uuid::v4(), 'purchase' => Uuid::v4(), 'ownOrder' => Uuid::v4(), 'upload' => Uuid::v4()];
        $pdo->prepare("INSERT INTO offers (id, storage_key, draft_relative_path, draft_etag, status, submitted_pdf_relative_path, submitted_pdf_sha256, created_at, updated_at)
            VALUES (:id, :id, 'entwurf.json', 'etag', 'submitted', 'abgabe.pdf', :hash, '2026-11-01T08:00:00Z', '2026-11-01T08:00:00Z')")->execute(['id' => $ids['offer'], 'hash' => $hash]);
        $pdo->prepare("INSERT INTO work_reports (id, customer_id, work_date, status, report_number, submitted_at, submitted_by_user_id, submitted_sha256, created_by_user_id, created_at, updated_at)
            VALUES (:id, :customer, '2026-11-01', 'submitted', 'RP-INT-1', '2026-11-01T08:00:00Z', :user, :hash, :user, '2026-11-01T08:00:00Z', '2026-11-01T08:00:00Z')")
            ->execute(['id' => $ids['report'], 'customer' => $customer, 'user' => $user, 'hash' => $hash]);
        $pdo->prepare("INSERT INTO work_reports (id, customer_id, work_date, created_by_user_id, created_at, updated_at) VALUES (:id, :customer, '2026-11-02', :user, '2026-11-01T08:00:00Z', '2026-11-01T08:00:00Z')")
            ->execute(['id' => $ids['draftReport'], 'customer' => $customer, 'user' => $user]);
        // Aufmaß und Bestellung: Zuordnungen ohne vollständigen Auftrag (nur für die Trigger-Prüfung).
        $pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            $pdo->prepare("INSERT INTO measurements (id, order_id, title, measurement_date, status, measurement_number, completed_at, completed_by_user_id, net_total, created_by_user_id, created_at, updated_at)
                VALUES (:id, 'auftrag-test', 'Test', '2026-11-01', 'completed', 'AM-INT-1', '2026-11-01T08:00:00Z', :user, '10.00', :user, '2026-11-01T08:00:00Z', '2026-11-01T08:00:00Z')")
                ->execute(['id' => $ids['measurement'], 'user' => $user]);
        } finally {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
        $pdo->prepare("INSERT INTO purchase_orders (id, order_number, origin, status, supplier_id, created_by_user_id, created_at, updated_at)
            VALUES (:id, 'B-INT-1', 'internal', 'ordered', :supplier, :user, '2026-11-01T08:00:00Z', '2026-11-01T08:00:00Z')")->execute(['id' => $ids['purchase'], 'supplier' => $supplier, 'user' => $user]);
        $document = $pdo->prepare("INSERT INTO purchase_order_documents (id, purchase_order_id, kind, revision, original_name, mime_type, size_bytes, sha256, storage_path, uploaded_by_user_id, created_at)
            VALUES (:id, :purchase, :kind, :revision, 'beleg.pdf', 'application/pdf', 10, :hash, :path, :user, '2026-11-01T08:00:00Z')");
        $document->execute(['id' => $ids['ownOrder'], 'purchase' => $ids['purchase'], 'kind' => 'own_order', 'revision' => 1, 'hash' => $hash, 'path' => 'bestellung/' . $ids['ownOrder'] . '.pdf', 'user' => $user]);
        $document->execute(['id' => $ids['upload'], 'purchase' => $ids['purchase'], 'kind' => 'delivery_note', 'revision' => null, 'hash' => $hash, 'path' => 'bestellung/' . $ids['upload'] . '.pdf', 'user' => $user]);
        return $ids;
    }

    private function caught(callable $callback): DocumentIntegrityException
    {
        try {
            $callback();
        } catch (DocumentIntegrityException $exception) {
            return $exception;
        }
        throw new \RuntimeException('DocumentIntegrityException erwartet.');
    }

    private function withEnvironment(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-integrity-' . bin2hex(random_bytes(6));
        mkdir($tmp . '/documents', 0770, true);
        mkdir($tmp . '/offers', 0770, true);
        $log = [];
        DocumentIntegrity::$logger = static function (string $message) use (&$log): void {
            $log[] = $message;
        };
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            $store = new AttachmentStore($tmp . '/documents');
            $test([
                'pdo' => $pdo, 'tmp' => $tmp, 'store' => $store, 'archive' => new DocumentArchive(new GeneratedDocumentRepository($pdo), $store),
                'office' => $this->user($pdo, 'office', 'Office'), 'technician' => $this->user($pdo, 'technician', 'Monteur'),
                'log' => static function () use (&$log): array {
                    return $log;
                },
            ]);
        } finally {
            DocumentIntegrity::$logger = null;
            $pdo = null;
            $this->remove($tmp);
        }
    }

    /** @return array{id:string,role:string} */
    private function user(PDO $pdo, string $role, string $name): array
    {
        $id = Uuid::v4();
        $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:username,'hash',:name,:role,1,'2026-11-01T08:00:00Z','2026-11-01T08:00:00Z')")
            ->execute(['id' => $id, 'username' => $role . '-' . substr($id, 0, 8), 'name' => $name, 'role' => $role]);
        return ['id' => $id, 'role' => $role];
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
