<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\BackupException;
use App\Application\BackupFiles;
use App\Application\BackupRestore;
use App\Application\BackupVerifier;
use App\Application\BaselineAdoption;
use App\Application\Config;
use App\Application\FullBackup;
use App\Http\MaintenanceGate;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\LegacyMigrations;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Security\SecretBox;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDO;

/**
 * Gesamtsicherung und Wiederherstellung (BAK-001): ausschließlich temporäre Installationen
 * (Testdaten: fixtures/system-purge.sql plus Dateien). Keine echte Installation wird berührt.
 */
final class BackupTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../../migrations';

    public function testBackupAndRestoreReproduceTheInstallationAndLeaveTheSourceUnchanged(): void
    {
        $this->withTemp(function (string $tmp): void {
            $source = $this->installation($tmp . '/source', true);
            $before = $this->state($source['config'], $source['pdo']);

            $backup = $this->backup($source)->create('test');
            $this->assertTrue(preg_match(FullBackup::NAME_PATTERN, $backup['name']) === 1, 'Eindeutiger Name mit Datum und Uhrzeit.');
            $this->assertSame(dirname($backup['path']), realpath($tmp . '/source/backups/full'), 'Sicherung im konfigurierten Sicherungsverzeichnis.');
            $this->assertSame([], $backup['warnings']);
            $this->assertSame(5, $backup['fileCount'], 'Archiv-PDFs, Anhänge und Angebotsdatei gesichert (kein Vorlagenbereich mehr).');

            $manifest = json_decode((string) file_get_contents($backup['path'] . '/manifest.json'), true);
            $this->assertSame(FullBackup::FORMAT, $manifest['format']);
            $this->assertSame(1, $manifest['formatVersion']);
            $this->assertSame('test', $manifest['reason']);
            $this->assertTrue($manifest['database']['migrations'] !== [] && is_string($manifest['database']['latestMigration']));
            foreach ($manifest['files'] as $file) {
                $this->assertSame(hash_file('sha256', $backup['path'] . '/' . $file['path']), $file['sha256']);
            }
            $this->assertSame(false, $manifest['secrets']['included'], 'Schlüssel nie in der Sicherung.');
            $this->assertSame(0700, fileperms($backup['path']) & 0777, 'Sicherung nur für den Webserver-Benutzer.');
            $this->assertSame(0600, fileperms($backup['path'] . '/database.sqlite') & 0777);

            $report = (new BackupVerifier(self::MIGRATIONS))->verify($backup['path']);
            $this->assertSame([], $report['errors']);
            $this->assertSame([], $report['warnings']);

            // Quelle unverändert (Datenbankinhalt, Dateien), Sicherung durch die Prüfung unverändert.
            $this->assertSame($before, $this->state($source['config'], $source['pdo']), 'Quelldaten unverändert.');
            $backupFiles = $this->hashes($backup['path']);
            (new BackupVerifier(self::MIGRATIONS))->verify($backup['path']);
            $this->assertSame($backupFiles, $this->hashes($backup['path']), 'Prüfung verändert die Sicherung nicht.');

            // Wiederherstellung in eine neue, leere Installation (anderer Pfad = anderer Host).
            $target = $this->config($tmp . '/target');
            $result = (new BackupRestore($target, dirname(__DIR__, 2), self::MIGRATIONS))->restore($backup['path']);
            $this->assertSame([], $result['warnings']);
            $this->assertSame(false, $result['pendingMigrations']);
            $restored = ConnectionFactory::create($target->databasePath);
            $this->assertSame($before, $this->state($target, $restored), 'Datenbank (Beträge, Nummernkreise, Historie) und Dateien identisch.');
            $this->assertSame(
                $source['pdo']->query('SELECT * FROM number_ranges ORDER BY code')->fetchAll(),
                $restored->query('SELECT * FROM number_ranges ORDER BY code')->fetchAll(), 'Nummernkreise mit Zählerstand identisch.');
            $this->assertSame(
                $source['pdo']->query('SELECT * FROM assigned_numbers ORDER BY rowid')->fetchAll(),
                $restored->query('SELECT * FROM assigned_numbers ORDER BY rowid')->fetchAll(), 'Vergebene Nummern identisch.');
            $this->assertSame('ok', (string) $restored->query('PRAGMA integrity_check')->fetchColumn());
            $this->assertSame([], glob($tmp . '/target/data/documents/.calight-restore-*') ?: [], 'Keine Arbeitsverzeichnisse übrig.');
            $this->assertSame([], glob($tmp . '/target/data/database/.calight-restore-*.sqlite') ?: []);
            $restored = null;
        });
    }

    public function testEmptyInstallationCanBeBackedUpAndRestoredIntoAMigratedEmptyInstallation(): void
    {
        $this->withTemp(function (string $tmp): void {
            $source = $this->installation($tmp . '/source', false);
            $backup = $this->backup($source)->create();
            $this->assertSame(0, $backup['fileCount']);
            $target = $this->config($tmp . '/target');
            // Frisch gestartete und bereits migrierte Instanz ohne Benutzer und Daten gilt als leer.
            $pdo = ConnectionFactory::create($target->databasePath);
            (new Migrator($pdo, self::MIGRATIONS))->migrate();
            $pdo = null;
            mkdir($target->documentsPath . '/attachments', 0770, true);
            $result = (new BackupRestore($target, dirname(__DIR__, 2), self::MIGRATIONS))->restore($backup['path']);
            $this->assertSame(0, $result['files']);
            $restored = ConnectionFactory::create($target->databasePath);
            $this->assertSame(BackupFiles::contentHash($source['pdo']), BackupFiles::contentHash($restored));
            $restored = null;
        });
    }

    public function testDamagedOrIncompleteBackupsAreDetectedAndNeverRestored(): void
    {
        $this->withTemp(function (string $tmp): void {
            $source = $this->installation($tmp . '/source', true);
            $original = $this->backup($source)->create()['path'];
            $cases = [
                'fehlende Datei' => static function (string $dir): void {
                    $manifest = json_decode((string) file_get_contents($dir . '/manifest.json'), true);
                    unlink($dir . '/' . $manifest['files'][0]['path']);
                },
                'beschädigte Datei' => static function (string $dir): void {
                    $manifest = json_decode((string) file_get_contents($dir . '/manifest.json'), true);
                    file_put_contents($dir . '/' . $manifest['files'][0]['path'], 'verändert', FILE_APPEND);
                },
                'beschädigte Datenbank' => static function (string $dir): void {
                    $handle = fopen($dir . '/database.sqlite', 'r+b');
                    fseek($handle, 5000);
                    fwrite($handle, str_repeat("\xff", 64));
                    fclose($handle);
                },
                'fehlende Datenbank' => static fn (string $dir): bool => unlink($dir . '/database.sqlite'),
                'beschädigtes Manifest' => static fn (string $dir): int|false => file_put_contents($dir . '/manifest.json', '{"format":'),
                'fehlendes Manifest' => static fn (string $dir): bool => unlink($dir . '/manifest.json'),
                'neueres Format' => static function (string $dir): void {
                    $manifest = json_decode((string) file_get_contents($dir . '/manifest.json'), true);
                    $manifest['formatVersion'] = FullBackup::FORMAT_VERSION + 1;
                    file_put_contents($dir . '/manifest.json', json_encode($manifest));
                },
                'Pfad außerhalb' => static function (string $dir): void {
                    $manifest = json_decode((string) file_get_contents($dir . '/manifest.json'), true);
                    $manifest['files'][0]['path'] = 'documents/../../etc/passwd';
                    file_put_contents($dir . '/manifest.json', json_encode($manifest));
                },
            ];
            foreach ($cases as $label => $damage) {
                $copy = $tmp . '/copies/' . md5($label);
                $this->copyDirectory($original, $copy);
                $damage($copy);
                $report = (new BackupVerifier(self::MIGRATIONS))->verify($copy);
                $this->assertTrue($report['errors'] !== [], 'Prüfung erkennt: ' . $label);
                $target = $this->config($tmp . '/target-' . md5($label));
                try {
                    (new BackupRestore($target, dirname(__DIR__, 2), self::MIGRATIONS))->restore($copy);
                    $this->assertTrue(false, 'Wiederherstellung trotz ' . $label);
                } catch (BackupException $exception) {
                    $this->assertTrue(in_array($exception->getCode(), [BackupException::INVALID, BackupException::REFUSED], true), $label . ': ' . $exception->getMessage());
                }
                $this->assertTrue(!is_file($target->databasePath) || filesize($target->databasePath) === 0, 'Keine Datenbank freigegeben: ' . $label);
                $this->assertSame(false, BackupFiles::containsFiles($target->documentsPath), 'Keine Dateien übernommen: ' . $label);
            }
            // Ein abgebrochener Lauf („.partial-…“) gilt nie als Sicherung.
            $partial = dirname($original) . '/.partial-calight-backup-20260101-000000-abcdef';
            mkdir($partial, 0700);
            $this->assertTrue((new BackupVerifier(self::MIGRATIONS))->verify($partial)['errors'] !== []);
            $this->assertSame([basename($original)], array_column(FullBackup::list(dirname($original)), 'name'));
            $this->backup($source)->create();
            $this->assertSame(false, is_dir($partial), 'Reste abgebrochener Läufe werden beim nächsten Lauf entfernt.');
        });
    }

    public function testExistingInstallationsAreNeverOverwritten(): void
    {
        $this->withTemp(function (string $tmp): void {
            $source = $this->installation($tmp . '/source', true);
            $backup = $this->backup($source)->create()['path'];
            $before = $this->state($source['config'], $source['pdo']);
            try {
                (new BackupRestore($source['config'], dirname(__DIR__, 2), self::MIGRATIONS))->restore($backup);
                $this->assertTrue(false, 'Wiederherstellung in eine bestehende Installation.');
            } catch (BackupException $exception) {
                $this->assertSame(BackupException::REFUSED, $exception->getCode());
            }
            $this->assertSame($before, $this->state($source['config'], $source['pdo']), 'Bestehende Installation unverändert.');

            // Auch eine einzelne Datei im Ziel schützt die Installation.
            $target = $this->config($tmp . '/target');
            mkdir($target->offersPath, 0770, true);
            file_put_contents($target->offersPath . '/fremd.json', '{}');
            try {
                (new BackupRestore($target, dirname(__DIR__, 2), self::MIGRATIONS))->restore($backup);
                $this->assertTrue(false, 'Wiederherstellung über vorhandene Dateien.');
            } catch (BackupException $exception) {
                $this->assertSame(BackupException::REFUSED, $exception->getCode());
            }
            $this->assertSame('{}', file_get_contents($target->offersPath . '/fremd.json'));
            $this->assertSame(false, is_file($target->databasePath));
        });
    }

    public function testEncryptedCredentialsRequireTheOriginalKeyAndNoKeyIsGenerated(): void
    {
        $this->withTemp(function (string $tmp): void {
            mkdir($tmp . '/secrets', 0700);
            SecretBox::generateKeyFile($tmp . '/secrets/calight.key');
            $source = $this->installation($tmp . '/source', true, $tmp . '/secrets/calight.key');
            $box = SecretBox::fromConfig($source['config'], dirname(__DIR__, 2), $source['pdo']);
            $source['pdo']->prepare("INSERT INTO carddav_connections (id, name, base_url, username, secret_ciphertext, created_by_user_id, created_at, updated_at)
                VALUES ('cd1', 'Server', 'https://dav.example.test/', 'nutzer', :secret, 'u-admin', '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z')")
                ->execute(['secret' => $box->encrypt('Geheim-123')]);
            $backup = $this->backup($source)->create()['path'];
            $manifest = (string) file_get_contents($backup . '/manifest.json');
            $this->assertSame(1, json_decode($manifest, true)['secrets']['encryptedCredentials']);
            $this->assertTrue(!str_contains($manifest, 'Geheim-123') && !str_contains($manifest, trim((string) file_get_contents($tmp . '/secrets/calight.key'))), 'Kein Klartext und kein Schlüssel im Manifest.');

            // Ohne Schlüssel: Abbruch, kein Ersatzschlüssel.
            $target = $this->config($tmp . '/target', $tmp . '/target-secrets/calight.key');
            try {
                (new BackupRestore($target, dirname(__DIR__, 2), self::MIGRATIONS))->restore($backup);
                $this->assertTrue(false, 'Wiederherstellung ohne Schlüssel.');
            } catch (BackupException $exception) {
                $this->assertSame(BackupException::REFUSED, $exception->getCode());
                $this->assertTrue(!str_contains($exception->getMessage(), 'Geheim-123'));
            }
            $this->assertSame(false, file_exists($tmp . '/target-secrets/calight.key'), 'Kein Ersatzschlüssel erzeugt.');
            $this->assertSame(false, is_file($target->databasePath));

            // Falscher Schlüssel: ebenfalls Abbruch.
            mkdir($tmp . '/other', 0700);
            SecretBox::generateKeyFile($tmp . '/other/calight.key');
            try {
                (new BackupRestore($this->config($tmp . '/target', $tmp . '/other/calight.key'), dirname(__DIR__, 2), self::MIGRATIONS))->restore($backup);
                $this->assertTrue(false, 'Wiederherstellung mit falschem Schlüssel.');
            } catch (BackupException $exception) {
                $this->assertSame(BackupException::REFUSED, $exception->getCode());
            }

            // Ausdrücklich ohne Schlüssel: wiederhergestellt, mit Warnung.
            $result = (new BackupRestore($target, dirname(__DIR__, 2), self::MIGRATIONS))->restore($backup, true);
            $this->assertTrue($result['warnings'] !== [] && str_contains(implode(' ', $result['warnings']), 'secrets:reset'));
            $this->assertSame(false, file_exists($tmp . '/target-secrets/calight.key'));

            // Mit dem Originalschlüssel: ohne Einschränkung.
            $withKey = $this->config($tmp . '/target2', $tmp . '/secrets/calight.key');
            $this->assertSame([], (new BackupRestore($withKey, dirname(__DIR__, 2), self::MIGRATIONS))->restore($backup)['warnings']);
            $restored = ConnectionFactory::create($withKey->databasePath);
            $this->assertSame('ok', SecretBox::fromConfig($withKey, dirname(__DIR__, 2), $restored)->status()['state']);
            $restored = null;
        });
    }

    public function testParallelRunsArePreventedAndRetentionOnlyDeletesWhenConfigured(): void
    {
        $this->withTemp(function (string $tmp): void {
            $source = $this->installation($tmp . '/source', false);
            $service = $this->backup($source);
            $root = FullBackup::directory($source['config']);
            $service->create();
            $lock = fopen($root . '/.backup.lock', 'c');
            flock($lock, LOCK_EX);
            try {
                $service->create();
                $this->assertTrue(false, 'Paralleler Lauf möglich.');
            } catch (BackupException $exception) {
                $this->assertSame(BackupException::BUSY, $exception->getCode());
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            $this->assertSame(1, count(FullBackup::list($root)), 'Abgewiesener Lauf hinterlässt nichts.');

            $service->create();
            $service->create();
            $this->assertSame(3, count(FullBackup::list($root)), 'Ohne Konfiguration wird nie gelöscht.');
            $newest = $service->create('manual', 2);
            $names = array_column(FullBackup::list($root), 'name');
            $this->assertSame(2, count($names));
            $this->assertTrue(in_array($newest['name'], $names, true), 'Die neue Sicherung bleibt immer erhalten.');
            $this->assertSame(2, count($newest['pruned']));
            // Fremde Dateien im Sicherungsverzeichnis werden nie gelöscht.
            file_put_contents($root . '/notiz.txt', 'x');
            $service->create('manual', 1);
            $this->assertSame(true, is_file($root . '/notiz.txt'));
        });
    }

    public function testInvalidLocationsAndWriteErrorsNeverReportSuccess(): void
    {
        $this->withTemp(function (string $tmp): void {
            $source = $this->installation($tmp . '/source', true);
            $inside = new Config(...['backupsPath' => $source['config']->documentsPath . '/backups'] + $this->configArguments($source['config']));
            try {
                (new FullBackup($source['pdo'], $inside, self::MIGRATIONS))->create();
                $this->assertTrue(false, 'Sicherung innerhalb der Dokumentenablage.');
            } catch (BackupException $exception) {
                $this->assertSame(BackupException::FAILED, $exception->getCode());
            }
            $this->assertSame(false, is_dir($source['config']->documentsPath . '/backups'), 'Keine rekursive Sicherung.');
            $relative = new Config(...['backupsPath' => 'backups'] + $this->configArguments($source['config']));
            try {
                (new FullBackup($source['pdo'], $relative, self::MIGRATIONS))->create();
                $this->assertTrue(false, 'Relativer Sicherungspfad.');
            } catch (BackupException) {
            }
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                return; // Rechteprüfungen sind als root nicht aussagekräftig.
            }
            // Nicht beschreibbares Sicherungsverzeichnis.
            mkdir($tmp . '/readonly', 0500);
            $readonly = new Config(...['backupsPath' => $tmp . '/readonly'] + $this->configArguments($source['config']));
            try {
                (new FullBackup($source['pdo'], $readonly, self::MIGRATIONS))->create();
                $this->assertTrue(false, 'Sicherung ohne Schreibrecht.');
            } catch (BackupException $exception) {
                $this->assertSame(BackupException::FAILED, $exception->getCode());
            }
            // Nicht lesbare Quelldatei: keine Sicherung, keine Reste.
            $file = $source['config']->offersPath . '/angebot.json';
            chmod($file, 0000);
            try {
                $this->backup($source)->create();
                $this->assertTrue(false, 'Sicherung trotz unlesbarer Datei.');
            } catch (BackupException $exception) {
                $this->assertTrue(str_contains($exception->getMessage(), 'offers/angebot.json'));
            } finally {
                chmod($file, 0640);
            }
            $root = FullBackup::directory($source['config']);
            $this->assertSame([], array_values(array_diff(scandir($root) ?: [], ['.', '..', '.backup.lock'])), 'Keine unvollständige Sicherung zurückgelassen.');
            // Nicht beschreibbares Ziel der Wiederherstellung: Abbruch, Ziel bleibt leer.
            $backup = $this->backup($source)->create()['path'];
            $target = $this->config($tmp . '/target');
            mkdir(dirname($target->documentsPath), 0700, true);
            mkdir($target->documentsPath, 0500);
            try {
                (new BackupRestore($target, dirname(__DIR__, 2), self::MIGRATIONS))->restore($backup);
                $this->assertTrue(false, 'Wiederherstellung ohne Schreibrecht.');
            } catch (BackupException) {
            }
            chmod($target->documentsPath, 0770);
            $this->assertTrue(!is_file($target->databasePath), 'Keine teilweise wiederhergestellte Installation freigegeben.');
            $this->assertSame(false, BackupFiles::containsFiles($target->offersPath));
        });
    }

    public function testBackupsOfOlderVersionsAreRestoredAndNewerOnesRefused(): void
    {
        $this->withTemp(function (string $tmp): void {
            // Älterer Programmstand: nur die Grundmigration (Sicherungen vor 0002_cleanup). Neuerer Stand: aktueller Programmstand.
            $older = self::baselineOnlyMigrations();
            $newerMigrations = self::MIGRATIONS;

            $source = $this->installation($tmp . '/source', true, null, $older);
            $backup = (new FullBackup($source['pdo'], $source['config'], $older))->create()['path'];
            $report = (new BackupVerifier($newerMigrations))->verify($backup);
            $this->assertSame([], $report['errors']);
            $this->assertTrue(str_contains(implode(' ', $report['infos']), 'migrate'));
            $target = $this->config($tmp . '/target');
            $result = (new BackupRestore($target, dirname(__DIR__, 2), $newerMigrations))->restore($backup);
            $this->assertSame(true, $result['pendingMigrations']);
            $this->assertSame(false, $result['legacyBaseline']);
            $restored = ConnectionFactory::create($target->databasePath);
            $sourceRows = self::tableRows($source['pdo']);
            $this->assertSame(['0002_cleanup', '0003_time_entries_dst', '0004_offer_handover_date'], (new Migrator($restored, $newerMigrations))->migrate(), 'Ältere Sicherung lässt sich nachmigrieren.');
            $restoredRows = self::tableRows($restored);
            $this->assertSame(self::projectedRows($sourceRows, $restoredRows, $restored), self::projectedRows($restoredRows, $restoredRows, $restored), 'Geschäftsdaten unverändert.');
            $this->assertSame([], (new BackupVerifier($newerMigrations))->verify((new FullBackup($restored, $target, $newerMigrations))->create()['path'])['errors'], 'Sicherung nach 0002 prüfbar.');
            $restored = null;

            // Sicherung einer neueren Programmversion: mit diesem (älteren) Stand abgelehnt.
            $current = $this->installation($tmp . '/current', false, null, $newerMigrations);
            $newer = (new FullBackup($current['pdo'], $current['config'], $newerMigrations))->create()['path'];
            $this->assertTrue((new BackupVerifier($older))->verify($newer)['errors'] !== []);
            try {
                (new BackupRestore($this->config($tmp . '/target-old'), dirname(__DIR__, 2), $older))->restore($newer);
                $this->assertTrue(false, 'Neuere Sicherung in älterer Version wiederhergestellt.');
            } catch (BackupException $exception) {
                $this->assertSame(BackupException::REFUSED, $exception->getCode());
            }
        });
    }

    public function testBackupsWithTheRemovedEmptyTemplatesAreaRemainRestorable(): void
    {
        $this->withTemp(function (string $tmp): void {
            $source = $this->installation($tmp . '/source', true);
            $backup = $this->backup($source)->create()['path'];
            // Manifest wie vor Entfernung von APP_TEMPLATES_PATH: zusätzlicher, leerer Bereich „templates“.
            $manifest = json_decode((string) file_get_contents($backup . '/manifest.json'), true);
            $manifest['directories']['templates'] = ['source' => '/var/www/data/templates', 'files' => 0];
            chmod($backup . '/manifest.json', 0600);
            file_put_contents($backup . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $this->assertSame([], (new BackupVerifier(self::MIGRATIONS))->verify($backup)['errors']);
            $target = $this->config($tmp . '/target');
            (new BackupRestore($target, dirname(__DIR__, 2), self::MIGRATIONS))->restore($backup);
            $this->assertSame($this->state($source['config'], $source['pdo']), $this->state($target, ConnectionFactory::create($target->databasePath)));

            // Mit Dateien im entfallenen Bereich: klar abgelehnt statt stillschweigend unvollständig.
            $manifest['directories']['templates']['files'] = 1;
            file_put_contents($backup . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $this->assertTrue(str_contains(implode(' ', (new BackupVerifier(self::MIGRATIONS))->verify($backup)['errors']), 'templates'));
        });
    }

    public function testDevelopmentBackupsBeforeTheBaselineRemainRestorable(): void
    {
        $this->withTemp(function (string $tmp): void {
            // Entwicklungsinstallation mit Migrationsstand 0001–0085 (Schema identisch mit 0001_initial).
            $source = $this->installation($tmp . '/source', true, null, self::baselineOnlyMigrations());
            self::markAsLegacy($source['pdo'], LegacyMigrations::VERSIONS);
            $backup = $this->backup($source)->create()['path'];
            $report = (new BackupVerifier(self::MIGRATIONS))->verify($backup);
            $this->assertSame([], $report['errors']);
            $this->assertTrue(str_contains(implode(' ', $report['infos']), 'db:adopt-baseline'));

            $target = $this->config($tmp . '/target');
            $result = (new BackupRestore($target, dirname(__DIR__, 2), self::MIGRATIONS))->restore($backup);
            $this->assertSame(true, $result['legacyBaseline']);
            $restored = ConnectionFactory::create($target->databasePath);
            $this->assertTrue(MaintenanceGate::response($restored, '/') !== null, 'Vor der Übernahme: Startsperre.');
            $this->assertThrows(\RuntimeException::class, fn () => (new Migrator($restored, self::MIGRATIONS))->migrate());
            (new BaselineAdoption($restored, self::MIGRATIONS))->adopt();
            $this->assertSame(BackupFiles::contentHash($source['pdo'], ['schema_migrations']), BackupFiles::contentHash($restored, ['schema_migrations']), 'Übernahme ändert keine Daten.');
            $sourceRows = self::tableRows($source['pdo']);
            $this->assertSame(['0002_cleanup', '0003_time_entries_dst', '0004_offer_handover_date'], (new Migrator($restored, self::MIGRATIONS))->migrate());
            $this->assertSame([LegacyMigrations::BASELINE, '0002_cleanup', '0003_time_entries_dst', '0004_offer_handover_date'], FullBackup::migrations($restored));
            $restoredRows = self::tableRows($restored);
            $this->assertSame(self::projectedRows($sourceRows, $restoredRows, $restored), self::projectedRows($restoredRows, $restoredRows, $restored), 'Geschäftsdaten nach 0002 unverändert.');
            $this->assertSame(null, MaintenanceGate::response($restored, '/'), 'Nach Übernahme und Migration: keine Startsperre.');
            $restored = null;

            // Unvollständiger Entwicklungsstand: wird nicht wiederhergestellt (nur mit dem alten Git-Stand).
            $partial = array_slice(LegacyMigrations::VERSIONS, 0, -1);
            $oldProgram = $tmp . '/migrations-partial';
            mkdir($oldProgram);
            foreach ($partial as $version) {
                file_put_contents($oldProgram . '/' . $version . '.sql', "-- Platzhalter\n");
            }
            $incomplete = $this->installation($tmp . '/incomplete', false);
            self::markAsLegacy($incomplete['pdo'], $partial);
            $partialBackup = (new FullBackup($incomplete['pdo'], $incomplete['config'], $oldProgram))->create()['path'];
            $this->assertTrue(str_contains(implode(' ', (new BackupVerifier(self::MIGRATIONS))->verify($partialBackup)['errors']), LegacyMigrations::SOURCE_COMMIT));
            try {
                (new BackupRestore($this->config($tmp . '/target-partial'), dirname(__DIR__, 2), self::MIGRATIONS))->restore($partialBackup);
                $this->assertTrue(false, 'Unvollständiger Entwicklungsstand wiederhergestellt.');
            } catch (BackupException $exception) {
                $this->assertSame(BackupException::REFUSED, $exception->getCode());
            }
        });
    }

    /** @param list<string> $versions */
    private static function markAsLegacy(PDO $pdo, array $versions): void
    {
        $pdo->exec('DELETE FROM schema_migrations');
        $insert = $pdo->prepare("INSERT INTO schema_migrations (version, applied_at) VALUES (:version, '2026-12-01T00:00:00+00:00')");
        foreach ($versions as $version) {
            $insert->execute(['version' => $version]);
        }
    }

    // ---------------------------------------------------------------- Hilfen

    /** @return array{config:Config,pdo:PDO} */
    private function installation(string $base, bool $withData, ?string $keyFile = null, ?string $migrations = null): array
    {
        $config = $this->config($base, $keyFile ?? '');
        foreach ([dirname($config->databasePath), $config->documentsPath, $config->offersPath] as $directory) {
            mkdir($directory, 0770, true);
        }
        $pdo = ConnectionFactory::create($config->databasePath);
        (new Migrator($pdo, $migrations ?? self::MIGRATIONS))->migrate();
        if (!$withData) {
            return ['config' => $config, 'pdo' => $pdo];
        }
        self::useReleasedOrderVisibility($pdo);
        // Archivierte Originale mit echten Pfaden und Prüfsummen (die Archivzeilen sind unveränderlich und werden
        // deshalb bereits in den Testdaten ersetzt), dazu ein allgemeiner Anhang.
        $sql = (string) file_get_contents(__DIR__ . '/fixtures/system-purge.sql');
        $files = [
            ["'daily-report-statements/d1/ds1.pdf', 'x', 10", 'daily-report-statements/' . Uuid::v4() . '/' . Uuid::v4() . '.pdf', "%PDF-1.4 Tagesbericht\n", 'path-first'],
            ["'time-statements/e1/ts1.pdf', 'x', 10", 'time-statements/' . Uuid::v4() . '/' . Uuid::v4() . '.pdf', "%PDF-1.4 Stundennachweis\n", 'path-first'],
            ["10, 'x', 'attachments/a1.pdf'", 'attachments/2026/01/' . Uuid::v4() . '.pdf', "%PDF-1.4 Plan\n", 'size-first'],
            ["10, 'x', 'attachments/a2.pdf'", 'attachments/2026/01/' . Uuid::v4() . '.pdf', "%PDF-1.4 Foto\n", 'size-first'],
        ];
        foreach ($files as [$search, $path, $content, $order]) {
            $sha = hash('sha256', $content);
            $replacement = $order === 'path-first' ? "'{$path}', '{$sha}', " . strlen($content) : strlen($content) . ", '{$sha}', '{$path}'";
            $this->assertTrue(str_contains($sql, $search), 'Testdaten enthalten ' . $search);
            $sql = str_replace($search, $replacement, $sql);
            @mkdir(dirname($config->documentsPath . '/' . $path), 0770, true);
            file_put_contents($config->documentsPath . '/' . $path, $content);
        }
        $pdo->exec($sql);
        file_put_contents($config->offersPath . '/angebot.json', '{"objectId":"p1","positions":[{"price":"1234.56"}]}');
        return ['config' => $config, 'pdo' => $pdo];
    }

    private function config(string $base, string $keyFile = ''): Config
    {
        return new Config(
            databasePath: $base . '/data/database/app.sqlite',
            offersPath: $base . '/data/offers',
            documentsPath: $base . '/data/documents',
            sessionName: 'test',
            secureCookies: false,
            timezone: 'Europe/Berlin',
            backupsPath: $base . '/backups',
            secretKeyFile: $keyFile,
        );
    }

    /** @return array<string,mixed> */
    private function configArguments(Config $config): array
    {
        return get_object_vars($config);
    }

    /** @param array{config:Config,pdo:PDO} $installation */
    private function backup(array $installation): FullBackup
    {
        return new FullBackup($installation['pdo'], $installation['config'], self::MIGRATIONS, 'test');
    }

    /** Inhalt der Datenbank und aller Dateien einer Installation. @return array<string,mixed> */
    private function state(Config $config, PDO $pdo): array
    {
        $files = [];
        foreach (['documents' => $config->documentsPath, 'offers' => $config->offersPath] as $key => $path) {
            foreach ($this->hashes($path) as $relative => $hash) {
                $files[$key . '/' . $relative] = $hash;
            }
        }
        return ['database' => BackupFiles::contentHash($pdo), 'rows' => BackupFiles::rowCounts($pdo), 'files' => $files];
    }

    /** @return array<string,string> */
    private function hashes(string $directory): array
    {
        $hashes = [];
        if (!is_dir($directory)) {
            return $hashes;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $item) {
            if ($item->isFile()) {
                $hashes[substr($item->getPathname(), strlen($directory) + 1)] = (string) hash_file('sha256', $item->getPathname());
            }
        }
        ksort($hashes);
        return $hashes;
    }

    private function copyDirectory(string $from, string $to): void
    {
        mkdir($to, 0700, true);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $item) {
            $destination = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
            $item->isDir() ? mkdir($destination, 0700, true) : copy($item->getPathname(), $destination);
        }
    }

    private function withTemp(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-backup-test-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0700);
        try {
            $test($tmp);
        } finally {
            $this->chmodTree($tmp);
            BackupFiles::removeTree($tmp);
        }
    }

    private function chmodTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        @chmod($path, 0700);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $item) {
            @chmod($item->getPathname(), $item->isDir() ? 0700 : 0600);
        }
    }
}
