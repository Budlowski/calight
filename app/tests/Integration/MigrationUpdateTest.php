<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\AppVersion;
use App\Application\BackupException;
use App\Application\BackupRestore;
use App\Application\BackupVerifier;
use App\Application\Config;
use App\Application\FullBackup;
use App\Application\MigrationBusyException;
use App\Application\MigrationUpdate;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Tests\TestCase;
use PDO;

/**
 * Sicherung vor Migrationen (BAK-002), Schutz von Updatesicherungen in der Aufbewahrung und Rückweg nach einem
 * fehlgeschlagenen Update. Ausschließlich temporäre Installationen.
 */
final class MigrationUpdateTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../../migrations';

    public function testNewInstallationAndUpToDateInstallationsAreMigratedWithoutBackup(): void
    {
        $this->withTemp(function (string $tmp): void {
            $config = $this->config($tmp . '/a');
            $pdo = ConnectionFactory::create($config->databasePath);
            $result = $this->update($pdo, $config, self::MIGRATIONS);
            $this->assertSame(['0001_initial', '0002_cleanup', '0003_time_entries_dst', '0004_offer_handover_date'], $result['applied']);
            $this->assertSame(null, $result['backup'], 'Neuinstallation: keine Sicherung.');
            $this->assertSame(true, $result['newInstallation']);
            $this->assertSame([], $this->backups($config));

            $again = $this->update($pdo, $config, self::MIGRATIONS);
            $this->assertSame([], $again['applied']);
            $this->assertSame(null, $again['backup'], 'Keine offenen Migrationen: keine Sicherung.');
            $this->assertSame([], $this->backups($config));
        });
    }

    public function testPendingMigrationsOfAnExistingInstallationAreBackedUpFirst(): void
    {
        $this->withTemp(function (string $tmp): void {
            $config = $this->config($tmp . '/a');
            $pdo = $this->existingInstallation($config);
            $result = $this->update($pdo, $config, self::MIGRATIONS, '1.0.0-rc.2');
            $this->assertSame(['0002_cleanup', '0003_time_entries_dst', '0004_offer_handover_date'], $result['applied']);
            $this->assertTrue($result['backup'] !== null, 'Sicherung vor der Migration erstellt.');
            $manifest = json_decode((string) file_get_contents($result['backup']['path'] . '/manifest.json'), true);
            $this->assertSame('vor-migration', $manifest['reason']);
            $this->assertSame('0001_initial', $manifest['database']['latestMigration'], 'Sicherung zeigt den Stand vor der Migration.');
            $this->assertSame('1.0.0-rc.2', $manifest['application']['version']);
            $this->assertSame([], (new BackupVerifier(self::MIGRATIONS))->verify($result['backup']['path'])['errors']);
            $this->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM users WHERE username = 'chef'")->fetchColumn(), 'Daten bleiben erhalten.');
        });
    }

    public function testFailedBackupOrParallelRunPreventsAnyMigration(): void
    {
        $this->withTemp(function (string $tmp): void {
            // Sicherungsziel ist eine Datei: Sicherung scheitert, es wird nicht migriert.
            $config = $this->config($tmp . '/a', $tmp . '/a/backups-is-a-file');
            $pdo = $this->existingInstallation($config);
            file_put_contents($config->backupsPath, 'x');
            $this->assertThrows(BackupException::class, fn () => $this->update($pdo, $config, self::MIGRATIONS));
            $this->assertSame(['0002_cleanup', '0003_time_entries_dst', '0004_offer_handover_date'], (new Migrator($pdo, self::MIGRATIONS))->pending(), 'Ohne Sicherung keine Migration.');

            // Parallel laufender Migrationslauf hält die Sperre.
            $config = $this->config($tmp . '/b');
            $pdo = $this->existingInstallation($config);
            $lock = fopen(dirname($config->databasePath) . '/.calight-migrate.lock', 'c');
            $this->assertTrue($lock !== false && flock($lock, LOCK_EX | LOCK_NB));
            try {
                $this->assertThrows(MigrationBusyException::class, fn () => $this->update($pdo, $config, self::MIGRATIONS));
                $this->assertSame([], $this->backups($config), 'Kein zweiter Lauf, keine Sicherung.');
                $this->assertSame(['0002_cleanup', '0003_time_entries_dst', '0004_offer_handover_date'], (new Migrator($pdo, self::MIGRATIONS))->pending());
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        });
    }

    public function testFailedUpdateIsRolledBackAndTheUpdateBackupRestoresThePreviousState(): void
    {
        $this->withTemp(function (string $tmp): void {
            // Neue Version mit einer fehlerhaften Migration 0003.
            $newVersion = $tmp . '/migrations-new';
            mkdir($newVersion, 0700);
            foreach (glob(self::MIGRATIONS . '/*.sql') ?: [] as $file) {
                copy($file, $newVersion . '/' . basename($file));
            }
            file_put_contents($newVersion . '/0099_broken.sql', "CREATE TABLE calight_update_probe (id INTEGER);\nINSERT INTO table_that_does_not_exist VALUES (1);\n");

            $config = $this->config($tmp . '/a');
            $pdo = ConnectionFactory::create($config->databasePath);
            (new Migrator($pdo, self::MIGRATIONS))->migrate();
            $this->seed($pdo);
            $before = self::tableRows($pdo);

            $this->assertThrows(\Throwable::class, fn () => $this->update($pdo, $config, $newVersion, '1.1.0'));
            $this->assertSame(['0099_broken'], (new Migrator($pdo, $newVersion))->pending(), 'Fehlgeschlagene Migration ist nicht eingetragen.');
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'calight_update_probe'")->fetchColumn(), 'Teiländerungen zurückgerollt.');
            $this->assertSame($before, self::tableRows($pdo), 'Datenbestand unverändert.');

            $backups = FullBackup::list(FullBackup::directory($config));
            $this->assertSame(1, count($backups));
            $this->assertSame(['vor-migration', true], [$backups[0]['reason'], $backups[0]['protected']]);

            // Rückweg: bisherige Version, Wiederherstellung der Updatesicherung in eine neue, leere Installation.
            $target = $this->config($tmp . '/restored');
            $restore = (new BackupRestore($target, dirname(__DIR__, 2), self::MIGRATIONS))->restore($backups[0]['path']);
            $this->assertSame(false, $restore['pendingMigrations']);
            $this->assertSame($before, self::tableRows(ConnectionFactory::create($target->databasePath)), 'Stand vor dem Update wiederhergestellt.');
        });
    }

    public function testPreviousImageRestoresTheUpdateBackupDespiteTheNewerVersionInTheManifest(): void
    {
        $this->withTemp(function (string $tmp): void {
            // Neue Version 1.1.0 mit erfolgreicher Migration 0003; die vorherige Version kennt nur die bisherigen Migrationen.
            $newVersion = $tmp . '/migrations-new';
            mkdir($newVersion, 0700);
            foreach (glob(self::MIGRATIONS . '/*.sql') ?: [] as $file) {
                copy($file, $newVersion . '/' . basename($file));
            }
            file_put_contents($newVersion . '/0099_probe.sql', "CREATE TABLE calight_update_probe (id INTEGER);\n");

            $config = $this->config($tmp . '/a');
            $pdo = ConnectionFactory::create($config->databasePath);
            (new Migrator($pdo, self::MIGRATIONS))->migrate();
            $this->seed($pdo);
            $before = self::tableRows($pdo);

            $result = $this->update($pdo, $config, $newVersion, '1.1.0');
            $this->assertSame(['0099_probe'], $result['applied']);
            $manifest = json_decode((string) file_get_contents($result['backup']['path'] . '/manifest.json'), true);
            // Das Manifest trägt die Version des Images, das die Sicherung erstellt hat …
            $this->assertSame('1.1.0', $manifest['application']['version']);
            // … die Datenbank darin aber den Migrationsstand vor dem Update. Maßgeblich für die Kompatibilität ist allein dieser.
            $this->assertSame(false, in_array('0099_probe', $manifest['database']['migrations'], true));
            $this->assertSame([], (new BackupVerifier(self::MIGRATIONS))->verify($result['backup']['path'])['errors'], 'Vorheriges Image akzeptiert die Updatesicherung.');

            $target = $this->config($tmp . '/restored');
            $restore = (new BackupRestore($target, dirname(__DIR__, 2), self::MIGRATIONS))->restore($result['backup']['path']);
            $this->assertSame(false, $restore['pendingMigrations']);
            $this->assertSame($before, self::tableRows(ConnectionFactory::create($target->databasePath)), 'Stand vor dem Update mit dem vorherigen Image wiederhergestellt.');

            // Eine Sicherung NACH dem Update lehnt das vorherige Image ab (neuerer Migrationsstand), Ziel bleibt leer.
            $after = (new FullBackup($pdo, $config, $newVersion, '1.1.0'))->create('scheduled');
            $other = $this->config($tmp . '/refused');
            try {
                (new BackupRestore($other, dirname(__DIR__, 2), self::MIGRATIONS))->restore($after['path']);
                $this->assertTrue(false, 'Sicherung mit neuerem Migrationsstand darf nicht wiederhergestellt werden.');
            } catch (BackupException $exception) {
                $this->assertSame(BackupException::REFUSED, $exception->getCode());
            }
            $this->assertTrue(!is_file($other->databasePath), 'Abgelehnte Wiederherstellung legt keine Datenbank an.');
        });
    }

    public function testExistingBackupsWithEarlierUpdateReasonsAreProtectedUntilReleased(): void
    {
        $this->withTemp(function (string $tmp): void {
            $config = $this->config($tmp . '/a');
            $pdo = $this->existingInstallation($config);
            $backup = new FullBackup($pdo, $config, self::MIGRATIONS, 'dev');
            $old = [];
            foreach (['vor-baseline', 'vor-0002', 'vor-containerumstellung'] as $reason) {
                $old[$reason] = $backup->create($reason)['name'];
                usleep(1_100_000);
            }
            for ($i = 0; $i < 3; $i++) {
                $backup->create('scheduled', 1);
                usleep(1_100_000);
            }
            $list = FullBackup::list(FullBackup::directory($config));
            $byName = array_column($list, null, 'name');
            foreach ($old as $reason => $name) {
                $this->assertTrue(isset($byName[$name]), $reason . ' bleibt trotz --keep=1 erhalten.');
                $this->assertSame([$reason, true], [$byName[$name]['reason'], $byName[$name]['protected']], $reason);
            }
            $this->assertSame(4, count($list), 'Drei geschützte und die neueste reguläre Sicherung.');
            FullBackup::release($config, $old['vor-baseline']);
            $backup->create('scheduled', 1);
            $names = array_column(FullBackup::list(FullBackup::directory($config)), 'name');
            $this->assertTrue(!in_array($old['vor-baseline'], $names, true), 'Freigegebene Altsicherung fällt unter die Aufbewahrung.');
            $this->assertTrue(in_array($old['vor-0002'], $names, true) && in_array($old['vor-containerumstellung'], $names, true));
        });
    }

    public function testUpdateBackupsSurviveRetentionUntilReleased(): void
    {
        $this->withTemp(function (string $tmp): void {
            $config = $this->config($tmp . '/a');
            $pdo = $this->existingInstallation($config);
            $update = $this->update($pdo, $config, self::MIGRATIONS)['backup'];
            $backup = new FullBackup($pdo, $config, self::MIGRATIONS, 'dev');
            $daily = [];
            for ($i = 0; $i < 3; $i++) {
                usleep(1_100_000); // Namen enthalten die Sekunde.
                $daily[] = $backup->create('scheduled', 2);
            }
            $names = array_column(FullBackup::list(FullBackup::directory($config)), 'name');
            $this->assertTrue(in_array($update['name'], $names, true), 'Updatesicherung trotz --keep=2 erhalten.');
            $this->assertSame([$daily[1]['name'], $daily[2]['name']], array_values(array_diff($names, [$update['name']])), 'Von den regulären bleiben die neuesten zwei.');

            // Andere Sicherungen lassen sich nicht „freigeben“; Freigabe löscht selbst nichts.
            $this->assertThrows(BackupException::class, fn () => FullBackup::release($config, $daily[2]['name']));
            $this->assertSame(false, FullBackup::release($config, $update['name'])['alreadyReleased']);
            $this->assertSame(true, FullBackup::release($config, $update['name'])['alreadyReleased']);
            $this->assertTrue(is_dir($update['path']), 'Freigabe löscht nichts.');
            $this->assertSame([], (new BackupVerifier(self::MIGRATIONS))->verify($update['path'])['errors'], 'Sicherung nach Freigabe unverändert gültig.');

            usleep(1_100_000);
            $backup->create('scheduled', 2);
            $remaining = array_column(FullBackup::list(FullBackup::directory($config)), 'name');
            $this->assertTrue(!in_array($update['name'], $remaining, true), 'Nach der Freigabe reguläre Aufbewahrung.');
            $this->assertTrue(!is_file(FullBackup::directory($config) . '/' . $update['name'] . FullBackup::RELEASE_SUFFIX), 'Markierung mit entfernt.');
            $this->assertSame(2, count($remaining));
        });
    }

    /** @return array{applied:list<string>,pending:list<string>,backup:array<string,mixed>|null,newInstallation:bool} */
    private function update(PDO $pdo, Config $config, string $migrations, string $version = 'dev'): array
    {
        return (new MigrationUpdate($pdo, $config, $migrations, AppVersion::fromString($version)))->run();
    }

    /** Bestehende Installation auf Stand 0001_initial mit Daten. */
    private function existingInstallation(Config $config): PDO
    {
        $pdo = ConnectionFactory::create($config->databasePath);
        (new Migrator($pdo, self::baselineOnlyMigrations()))->migrate();
        $this->seed($pdo);
        return $pdo;
    }

    private function seed(PDO $pdo): void
    {
        $pdo->exec("INSERT INTO users (id, username, display_name, password_hash, role, active, created_at, updated_at)
            VALUES ('u-chef', 'chef', 'Chef', 'x', 'admin', 1, '2026-12-30T08:00:00Z', '2026-12-30T08:00:00Z')");
    }

    private function config(string $base, ?string $backups = null): Config
    {
        foreach (['database', 'offers', 'documents'] as $directory) {
            @mkdir($base . '/' . $directory, 0700, true);
        }
        return new Config(
            databasePath: $base . '/database/app.sqlite',
            offersPath: $base . '/offers',
            documentsPath: $base . '/documents',
            sessionName: 'test',
            secureCookies: false,
            timezone: 'Europe/Berlin',
            backupsPath: $backups ?? $base . '/backups',
        );
    }

    /** @return list<string> */
    private function backups(Config $config): array
    {
        $directory = FullBackup::directory($config);
        return is_dir($directory) ? array_column(FullBackup::list($directory), 'name') : [];
    }

    /** @param callable(string):void $test */
    private function withTemp(callable $test): void
    {
        $tmp = sys_get_temp_dir() . '/calight-migration-update-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0700);
        try {
            $test($tmp);
        } finally {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($tmp);
        }
    }
}
