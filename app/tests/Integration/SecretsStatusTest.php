<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Security\SecretBox;
use App\Tests\TestCase;

/**
 * Konsolenbefehl secrets:status vor und nach der Einrichtung der Datenbank (z. B. Wiederherstellungsprobe vor
 * backup:restore). Eigener Prozess mit ausschließlich temporären Verzeichnissen.
 */
final class SecretsStatusTest extends TestCase
{
    public function testStatusOnAnEmptyDatabaseChecksOnlyTheKeyFileAndWritesNothing(): void
    {
        $base = sys_get_temp_dir() . '/calight-secrets-status-' . bin2hex(random_bytes(6));
        foreach (['data/database', 'data/offers', 'data/documents', 'data/backups', 'secrets'] as $directory) {
            mkdir($base . '/' . $directory, 0700, true);
        }
        $database = $base . '/data/database/app.sqlite';
        try {
            // Ohne Schlüssel: verständlicher Zustand, kein SQL-Fehler.
            [$code, $output] = $this->console($base, '');
            $this->assertSame(1, $code);
            $this->assertTrue(str_contains($output, 'Schluessel: unconfigured') && !str_contains($output, 'no such table'), $output);

            // Mit Schlüssel, leere Datenbank: Schlüsseldatei ok, Hinweis, nichts geschrieben.
            SecretBox::generateKeyFile($base . '/secrets/calight.key');
            [$code, $output] = $this->console($base, $base . '/secrets/calight.key');
            $this->assertSame(0, $code, $output);
            $this->assertTrue(str_contains($output, 'Schluessel: ok') && str_contains($output, 'Fingerabdruck:'), $output);
            $this->assertTrue(str_contains($output, 'Datenbank noch nicht eingerichtet'), $output);
            $this->assertTrue(!str_contains($output, 'Fehler') && !str_contains($output, 'no such table'), $output);
            $pdo = ConnectionFactory::create($database);
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn(), 'Leere Datenbank bleibt leer.');

            // Nach der Einrichtung: Abgleich mit dem gespeicherten Fingerabdruck wie bisher.
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            [$code, $output] = $this->console($base, $base . '/secrets/calight.key');
            $this->assertSame(0, $code, $output);
            $this->assertTrue(!str_contains($output, 'Datenbank noch nicht eingerichtet'), $output);
            $pdo->prepare('INSERT INTO operational_settings (setting_key, setting_value, updated_by_user_id, updated_at) VALUES (:key, :value, NULL, :now)')
                ->execute(['key' => SecretBox::FINGERPRINT_SETTING, 'value' => str_repeat('0', 32), 'now' => '2026-12-30T08:00:00Z']);
            [$code, $output] = $this->console($base, $base . '/secrets/calight.key');
            $this->assertSame(1, $code);
            $this->assertTrue(str_contains($output, 'Schluessel: mismatch'), 'Abweichender Schlüssel wird weiterhin erkannt.');
            unset($pdo);
        } finally {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($base);
        }
    }

    /** @return array{0:int,1:string} Exitcode und gesamte Ausgabe von „php bin/console secrets:status“. */
    private function console(string $base, string $keyFile): array
    {
        $environment = [
            'APP_DATABASE_PATH' => $base . '/data/database/app.sqlite',
            'APP_OFFERS_PATH' => $base . '/data/offers',
            'APP_DOCUMENTS_PATH' => $base . '/data/documents',
            'APP_BACKUPS_PATH' => $base . '/data/backups',
            'APP_SECRET_KEY_FILE' => $keyFile,
            'PATH' => (string) getenv('PATH'),
        ];
        $pipes = [];
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/console', 'secrets:status'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $output];
    }
}
