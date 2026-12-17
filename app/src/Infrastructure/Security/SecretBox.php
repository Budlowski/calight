<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Support\Clock;
use PDO;
use RuntimeException;

/**
 * Verschlüsselung von Zugangsdaten externer Anbindungen (CardDAV, später CalDAV) mit einem
 * dauerhaften 256-Bit-Schlüssel außerhalb von Datenbank und Datenverzeichnissen
 * (docs/CONTACTS_CONCEPT.md 15.1). Basisinfrastruktur ohne Fachbezug.
 *
 * - Schlüsselquelle: Datei `APP_SECRET_KEY_FILE` (eine Zeile Base64, 32 Byte) oder `APP_SECRET_KEY`.
 * - Ein fehlender Schlüssel wird nie automatisch erzeugt; Calight läuft ohne Schlüssel normal weiter.
 * - Die Datenbank speichert nur einen Fingerabdruck (`secrets.key_fingerprint`), um einen falschen
 *   Schlüssel sofort zu erkennen. Chiffrate enthalten Nonce und Versionskennung (`v1:`).
 * - Klartexte und Schlüssel erscheinen nie in Ausnahmetexten.
 */
final class SecretBox
{
    public const FINGERPRINT_SETTING = 'secrets.key_fingerprint';
    private const PREFIX = 'v1:';

    private ?string $key = null;
    /** @var array{state:string,message:string}|null */
    private ?array $status = null;

    /**
     * @param list<string> $forbiddenDirectories Datenverzeichnisse und öffentliches Webverzeichnis
     */
    public function __construct(
        private readonly string $keyFile,
        private readonly string $keyValue,
        private readonly array $forbiddenDirectories = [],
        private readonly ?PDO $pdo = null,
    ) {
    }

    /** Für Bootstrap und Konsole: Pfade aus der Konfiguration. */
    public static function fromConfig(\App\Application\Config $config, string $applicationRoot, ?PDO $pdo): self
    {
        return new self($config->secretKeyFile, $config->secretKey, array_values(array_filter([
            dirname($config->databasePath), $config->offersPath, $config->documentsPath, $config->templatesPath,
            $config->backupsPath, $applicationRoot . '/public',
        ])), $pdo);
    }

    /**
     * Zustand ohne geheime Werte: ok, unconfigured, unavailable, invalid, forbidden_location,
     * no_sodium, mismatch (Schlüssel passt nicht zu gespeicherten Zugangsdaten).
     *
     * @return array{state:string,message:string}
     */
    public function status(): array
    {
        if ($this->status !== null) {
            return $this->status;
        }
        $this->status = $this->load();
        if ($this->status['state'] === 'ok' && $this->pdo !== null) {
            $stored = $this->storedFingerprint();
            if ($stored !== null && !hash_equals($stored, $this->fingerprint())) {
                $this->status = ['state' => 'mismatch', 'message' => 'Der Schlüssel passt nicht zu den gespeicherten Zugangsdaten (anderer Schlüssel als bei der Einrichtung). Bitte die ursprüngliche Schlüsseldatei bereitstellen oder nach „php bin/console secrets:reset --confirm“ die Zugangsdaten neu eingeben.'];
                $this->key = null;
            }
        }
        return $this->status;
    }

    public function available(): bool
    {
        return $this->status()['state'] === 'ok';
    }

    /** Verschlüsselt einen Klartext; legt beim ersten Mal den Fingerabdruck ab. */
    public function encrypt(string $plaintext): string
    {
        $key = $this->requireKey();
        $this->rememberFingerprint();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plaintext, $nonce, $key));
    }

    public function decrypt(string $ciphertext): string
    {
        $key = $this->requireKey();
        if (!str_starts_with($ciphertext, self::PREFIX)) {
            throw new SecretKeyException('Gespeicherte Zugangsdaten haben ein unbekanntes Format.');
        }
        $raw = base64_decode(substr($ciphertext, strlen(self::PREFIX)), true);
        if (!is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new SecretKeyException('Gespeicherte Zugangsdaten sind beschädigt.');
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        if ($plain === false) {
            throw new SecretKeyException('Gespeicherte Zugangsdaten lassen sich mit dem vorhandenen Schlüssel nicht entschlüsseln.');
        }
        return $plain;
    }

    /** Fingerabdruck des Schlüssels (BLAKE2b, nicht umkehrbar), Hex. */
    public function fingerprint(): string
    {
        $key = $this->key ?? $this->requireKey();
        return bin2hex(sodium_crypto_generichash('calight-secret-key-fingerprint-v1', $key, 16));
    }

    /**
     * Erzeugt eine neue Schlüsseldatei (0600). Überschreibt nie eine vorhandene Datei.
     */
    public static function generateKeyFile(string $path): void
    {
        if ($path === '' || !str_starts_with($path, '/')) {
            throw new RuntimeException('Bitte einen absoluten Pfad für APP_SECRET_KEY_FILE angeben.');
        }
        if (file_exists($path)) {
            throw new RuntimeException('Die Schlüsseldatei existiert bereits und wird nicht überschrieben: ' . $path);
        }
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException('Die PHP-Erweiterung sodium fehlt.');
        }
        $directory = dirname($path);
        if (!is_dir($directory) || !is_writable($directory)) {
            throw new RuntimeException('Das Verzeichnis der Schlüsseldatei existiert nicht oder ist nicht beschreibbar: ' . $directory);
        }
        $previous = umask(0077);
        try {
            $handle = @fopen($path, 'x');
            if ($handle === false) {
                throw new RuntimeException('Die Schlüsseldatei konnte nicht angelegt werden: ' . $path);
            }
            fwrite($handle, base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)) . "\n");
            fclose($handle);
            chmod($path, 0600);
        } finally {
            umask($previous);
        }
    }

    private function requireKey(): string
    {
        $status = $this->status();
        if ($status['state'] !== 'ok' || $this->key === null) {
            throw new SecretKeyException($status['message']);
        }
        return $this->key;
    }

    /** @return array{state:string,message:string} */
    private function load(): array
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            return ['state' => 'no_sodium', 'message' => 'Die PHP-Erweiterung sodium fehlt; Zugangsdaten können nicht verschlüsselt werden.'];
        }
        if ($this->keyFile === '' && $this->keyValue === '') {
            return ['state' => 'unconfigured', 'message' => 'Kein Schlüssel für Zugangsdaten eingerichtet (APP_SECRET_KEY_FILE). Siehe docs/carddav.md.'];
        }
        $encoded = $this->keyValue;
        if ($this->keyFile !== '') {
            if (!str_starts_with($this->keyFile, '/')) {
                return ['state' => 'invalid', 'message' => 'APP_SECRET_KEY_FILE muss ein absoluter Pfad sein.'];
            }
            foreach ($this->forbiddenDirectories as $directory) {
                if ($this->within($this->keyFile, $directory)) {
                    return ['state' => 'forbidden_location', 'message' => 'Die Schlüsseldatei liegt in einem Daten- oder Webverzeichnis und wird deshalb nicht verwendet. Bitte außerhalb einbinden (siehe docs/carddav.md).'];
                }
            }
            if (!is_file($this->keyFile) || !is_readable($this->keyFile)) {
                return ['state' => 'unavailable', 'message' => 'Die Schlüsseldatei ist nicht vorhanden oder nicht lesbar. Ein Schlüssel wird nicht automatisch neu erzeugt.'];
            }
            $encoded = (string) file_get_contents($this->keyFile, false, null, 0, 1024);
        }
        $raw = base64_decode(trim($encoded), true);
        if (!is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return ['state' => 'invalid', 'message' => 'Der Schlüssel hat ein ungültiges Format (erwartet: 32 Byte, Base64).'];
        }
        $this->key = $raw;
        return ['state' => 'ok', 'message' => 'Schlüssel vorhanden.'];
    }

    private function storedFingerprint(): ?string
    {
        $statement = $this->pdo?->prepare('SELECT setting_value FROM operational_settings WHERE setting_key = :key');
        $statement?->execute(['key' => self::FINGERPRINT_SETTING]);
        $value = $statement?->fetchColumn();
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function rememberFingerprint(): void
    {
        if ($this->pdo === null || $this->storedFingerprint() !== null) {
            return;
        }
        $this->pdo->prepare('INSERT INTO operational_settings (setting_key, setting_value, updated_by_user_id, updated_at) VALUES (:key, :value, NULL, :now)
            ON CONFLICT(setting_key) DO NOTHING')->execute(['key' => self::FINGERPRINT_SETTING, 'value' => $this->fingerprint(), 'now' => Clock::now()]);
    }

    private function within(string $path, string $directory): bool
    {
        $normalize = static function (string $value): string {
            $real = realpath($value);
            return rtrim(str_replace('\\', '/', $real !== false ? $real : $value), '/');
        };
        $directory = $normalize($directory);
        $candidate = $normalize(dirname($path)) . '/' . basename($path);
        return $directory !== '' && ($candidate === $directory || str_starts_with($candidate, $directory . '/'));
    }
}
