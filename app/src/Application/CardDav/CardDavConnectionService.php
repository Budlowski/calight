<?php

declare(strict_types=1);

namespace App\Application\CardDav;

use App\Application\ModuleService;
use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Security\SecretBox;
use App\Infrastructure\Security\SecretKeyException;
use App\Infrastructure\WebDav\WebDavClient;
use App\Infrastructure\WebDav\WebDavException;
use App\Security\RolePermissions;
use App\Support\Clock;
use App\Support\Uuid;
use PDO;

/**
 * CardDAV-Verbindungen (Modul `carddav`, Phase 4.4.1/4.4.2): Verwaltung, Verbindungstest und
 * Adressbuchermittlung. Keine Änderungen auf dem Server; der Abgleich liegt in CardDavSyncService.
 *
 * Regeln (CONTACTS_CONCEPT 6.6, 7.5, 15, 15.1):
 * - nur Administratoren (`contact_books.manage`);
 * - externe Kommunikation nur bei aktivem Modul und nicht pausierter Verbindung – auch aus der
 *   Konsole; Entfernen und Lesen sind in jedem Modulzustand möglich;
 * - Passwörter werden verschlüsselt gespeichert (SecretBox) und nie ausgeliefert („gesetzt“);
 * - Zugriffe auf private Netze nur mit ausdrücklicher Freigabe je Verbindung.
 */
final class CardDavConnectionService
{
    private const AUTH_SCHEMES = ['basic', 'digest', 'bearer'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly ModuleService $modules,
        private readonly SecretBox $secrets,
        private readonly WebDavClient $http,
    ) {
    }

    /**
     * Übersicht für Einstellungen → Kontaktbücher (auch bei deaktiviertem Modul lesbar).
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function overview(array $actor): array
    {
        $this->require($actor);
        $connections = array_map($this->map(...), $this->pdo->query('SELECT c.*, (SELECT COUNT(*) FROM contact_books b WHERE b.connection_id = c.id) AS book_count
            FROM carddav_connections c ORDER BY c.name COLLATE NOCASE, c.id')->fetchAll(PDO::FETCH_ASSOC));
        return ['moduleEnabled' => $this->modules->isEnabled('carddav'), 'key' => $this->secrets->status(), 'connections' => $connections];
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $actor
     */
    public function create(array $input, array $actor): array
    {
        $this->require($actor);
        $this->requireModule();
        $data = $this->input($input, null);
        $password = (string) ($input['password'] ?? '');
        $now = Clock::now();
        $id = Uuid::v4();
        $this->pdo->prepare('INSERT INTO carddav_connections (id, name, base_url, username, secret_ciphertext, auth_scheme, tls_verify, ca_bundle_path,
                network_scope, health, last_error, created_by_user_id, created_at, updated_at)
            VALUES (:id, :name, :base_url, :username, :secret, :auth_scheme, :tls_verify, :ca_bundle_path, :network_scope, \'unknown\', \'\', :user, :now, :now)')
            ->execute($data + ['id' => $id, 'secret' => $this->encrypt($password), 'user' => (string) ($actor['id'] ?? ''), 'now' => $now]);
        $this->carryOverTest($id, $data, $password);
        return $this->connection($id);
    }

    /**
     * Bearbeiten: ein leeres Passwortfeld behält das gespeicherte Passwort; `removePassword`
     * entfernt es ausdrücklich. Geänderte Server- oder Anmeldedaten setzen den Status zurück.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $actor
     */
    public function update(string $id, array $input, array $actor): array
    {
        $this->require($actor);
        $this->requireModule();
        $current = $this->row($id);
        $data = $this->input($input, $current);
        $password = (string) ($input['password'] ?? '');
        $secret = $password !== '' ? $this->encrypt($password) : ((bool) ($input['removePassword'] ?? false) ? null : $current['secret_ciphertext']);
        $changed = $data['base_url'] !== $current['base_url'] || $data['username'] !== $current['username'] || $secret !== $current['secret_ciphertext']
            || $data['auth_scheme'] !== $current['auth_scheme'] || $data['network_scope'] !== $current['network_scope'] || (int) $data['tls_verify'] !== (int) $current['tls_verify']
            || $data['ca_bundle_path'] !== $current['ca_bundle_path'];
        $this->pdo->prepare('UPDATE carddav_connections SET name = :name, base_url = :base_url, username = :username, secret_ciphertext = :secret,
                auth_scheme = :auth_scheme, tls_verify = :tls_verify, ca_bundle_path = :ca_bundle_path, network_scope = :network_scope,
                health = CASE WHEN CAST(:changed AS INTEGER) = 1 THEN \'unknown\' ELSE health END, last_error = CASE WHEN CAST(:changed AS INTEGER) = 1 THEN \'\' ELSE last_error END,
                updated_at = :now WHERE id = :id')
            ->execute($data + ['secret' => $secret, 'changed' => $changed ? 1 : 0, 'now' => Clock::now(), 'id' => $id]);
        try {
            $effective = $password !== '' ? $password : ($secret !== null ? $this->secrets->decrypt((string) $secret) : '');
            $this->carryOverTest($id, $data, $effective);
        } catch (SecretKeyException) {
            // Ohne lesbares Passwort keine Übernahme; die Verbindung bleibt „ungeprüft“.
        }
        return $this->connection($id);
    }

    /**
     * Entfernen ist in jedem Modulzustand möglich, aber nur ohne verbundene Kontaktbücher
     * (eingebundene Bücher zuvor umwandeln oder entfernen – keine verwaisten Daten).
     *
     * @param array<string,mixed> $actor
     */
    public function remove(string $id, array $actor): void
    {
        $this->require($actor);
        $this->row($id);
        $books = (int) $this->scalar('SELECT COUNT(*) FROM contact_books WHERE connection_id = :id', ['id' => $id]);
        if ($books > 0) {
            throw new ContactConflictException('Mit dieser Verbindung sind Kontaktbücher verbunden. Bitte diese zuerst in lokale Kontaktbücher umwandeln oder entfernen.');
        }
        $this->pdo->prepare('DELETE FROM carddav_connections WHERE id = :id')->execute(['id' => $id]);
    }

    /** @param array<string,mixed> $actor */
    public function setPaused(string $id, bool $paused, array $actor): array
    {
        $this->require($actor);
        $this->requireModule();
        $this->row($id);
        $now = Clock::now();
        $this->pdo->prepare($paused
            ? 'UPDATE carddav_connections SET paused_at = COALESCE(paused_at, :now), updated_at = :now WHERE id = :id'
            : 'UPDATE carddav_connections SET paused_at = NULL, resumed_at = CASE WHEN paused_at IS NULL THEN resumed_at ELSE :now END, updated_at = :now WHERE id = :id')
            ->execute(['now' => $now, 'id' => $id]);
        return $this->connection($id);
    }

    /**
     * Gespeicherte Verbindung prüfen und Adressbücher ermitteln; Ergebnis wird gespeichert.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed> Verbindung (inkl. books) und Ergebnis
     */
    public function test(string $id, array $actor): array
    {
        $this->require($actor);
        $this->requireModule();
        $row = $this->row($id);
        if ($row['paused_at'] !== null) {
            throw new ContactConflictException('Die Verbindung ist pausiert. Bitte zuerst fortsetzen.');
        }
        $now = Clock::now();
        try {
            $password = $row['secret_ciphertext'] !== null ? $this->secrets->decrypt((string) $row['secret_ciphertext']) : '';
        } catch (SecretKeyException $exception) {
            $this->record($id, 'credentials_missing', $exception->getMessage(), null, $now);
            return ['ok' => false, 'message' => $exception->getMessage(), 'connection' => $this->connection($id)];
        }
        try {
            $result = (new CardDavClient($this->http))->discover((string) $row['base_url'], $this->options($row, $password));
        } catch (WebDavException $exception) {
            $this->record($id, $exception->health(), $exception->getMessage(), null, $now);
            return ['ok' => false, 'message' => $exception->getMessage(), 'connection' => $this->connection($id)];
        }
        $this->record($id, 'ok', '', $result['books'], $now);
        return ['ok' => true, 'message' => self::summary($result['books']), 'connection' => $this->connection($id)];
    }

    /**
     * Ungespeicherte Angaben prüfen (Formular „Verbindung testen“). Ohne Passwort wird bei einer
     * bestehenden Verbindung das gespeicherte verwendet. Speichert nichts.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $actor
     * @return array{ok:bool,message:string,books:list<array<string,mixed>>}
     */
    public function testInput(array $input, array $actor): array
    {
        $this->require($actor);
        $this->requireModule();
        $id = trim((string) ($input['id'] ?? ''));
        $current = $id !== '' ? $this->row($id) : null;
        $data = $this->input($input, $current);
        $password = (string) ($input['password'] ?? '');
        try {
            if ($password === '' && $current !== null && $current['secret_ciphertext'] !== null && !(bool) ($input['removePassword'] ?? false)) {
                $password = $this->secrets->decrypt((string) $current['secret_ciphertext']);
            }
            $result = (new CardDavClient($this->http))->discover($data['base_url'], $this->options($data, $password));
        } catch (WebDavException | SecretKeyException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage(), 'books' => []];
        }
        $this->rememberTest($data, $password, $result['books']);
        return ['ok' => true, 'message' => self::summary($result['books']), 'books' => $result['books']];
    }

    /** @return array<string,mixed> */
    public function connection(string $id): array
    {
        $statement = $this->pdo->prepare('SELECT c.*, (SELECT COUNT(*) FROM contact_books b WHERE b.connection_id = c.id) AS book_count FROM carddav_connections c WHERE c.id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ContactValidationException(['Verbindung wurde nicht gefunden.']);
        }
        return $this->map($row);
    }

    /**
     * Erfolgreichen Formulartest serverseitig merken (Sitzung, 30 Minuten): Beim Speichern mit
     * unveränderten Verbindungsdaten wird das Ergebnis samt Adressbüchern übernommen. Der
     * Schlüssel ist ein HMAC über Verbindungsdaten und Passwort mit sitzungseigenem Salz;
     * Passwort und Klartextdaten werden nicht gespeichert.
     *
     * @param array<string,mixed> $data geprüfte Formularwerte aus input()
     * @param list<array<string,mixed>> $books
     */
    private function rememberTest(array $data, string $password, array $books): void
    {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            return;
        }
        $_SESSION['carddav_test_salt'] ??= bin2hex(random_bytes(16));
        $_SESSION['carddav_tests'] = array_filter((array) ($_SESSION['carddav_tests'] ?? []), static fn (mixed $entry): bool => is_array($entry) && ($entry['at'] ?? 0) > time() - 1800);
        $_SESSION['carddav_tests'][$this->testKey($data, $password)] = ['at' => time(), 'checkedAt' => Clock::now(), 'books' => $books];
    }

    /** @param array<string,mixed> $data */
    private function carryOverTest(string $id, array $data, string $password): void
    {
        if (!isset($_SESSION['carddav_test_salt'], $_SESSION['carddav_tests']) || !is_array($_SESSION['carddav_tests'])) {
            return;
        }
        $key = $this->testKey($data, $password);
        $entry = $_SESSION['carddav_tests'][$key] ?? null;
        unset($_SESSION['carddav_tests'][$key]);
        if (!is_array($entry) || ($entry['at'] ?? 0) <= time() - 1800 || !is_array($entry['books'] ?? null)) {
            return;
        }
        $this->record($id, 'ok', '', $entry['books'], (string) $entry['checkedAt']);
    }

    /** @param array<string,mixed> $data */
    private function testKey(array $data, string $password): string
    {
        $fields = [$data['base_url'], $data['username'], $data['auth_scheme'], (int) $data['tls_verify'], $data['ca_bundle_path'], $data['network_scope'], $password];
        return hash_hmac('sha256', json_encode($fields, JSON_THROW_ON_ERROR), (string) $_SESSION['carddav_test_salt']);
    }

    /** @param list<array<string,mixed>> $books */
    private static function summary(array $books): string
    {
        $count = count($books);
        return $count === 0 ? 'Verbindung erfolgreich, aber keine Adressbücher gefunden.'
            : sprintf('Verbindung erfolgreich: %d %s gefunden.', $count, $count === 1 ? 'Adressbuch' : 'Adressbücher');
    }

    /**
     * Wirksamer Zustand (berechnet, CONTACTS_CONCEPT 6.6) und Anzeige ohne Geheimnisse.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function map(array $row): array
    {
        $secretSet = $row['secret_ciphertext'] !== null;
        $state = match (true) {
            !$this->modules->isEnabled('carddav') => 'disabled',
            $row['paused_at'] !== null => 'paused',
            ($secretSet && !$this->secrets->available()) || $row['health'] === 'credentials_missing' => 'credentials_missing',
            default => (string) $row['health'],
        };
        $books = json_decode((string) ($row['discovery_json'] ?? '[]'), true);
        $integrated = $this->pdo->prepare('SELECT id, name, remote_url, last_sync_success_at FROM contact_books WHERE connection_id = :id ORDER BY name COLLATE NOCASE');
        $integrated->execute(['id' => $row['id']]);
        return [
            'id' => $row['id'], 'name' => $row['name'], 'baseUrl' => $row['base_url'], 'username' => $row['username'],
            'authScheme' => $row['auth_scheme'], 'tlsVerify' => (int) $row['tls_verify'] === 1, 'caBundlePath' => (string) ($row['ca_bundle_path'] ?? ''),
            'networkScope' => $row['network_scope'], 'secretSet' => $secretSet,
            'pausedAt' => $row['paused_at'], 'resumedAt' => $row['resumed_at'], 'health' => $row['health'], 'state' => $state,
            'lastError' => (string) $row['last_error'], 'lastCheckedAt' => $row['last_checked_at'] ?? null,
            'books' => is_array($books) ? $books : [], 'bookCount' => (int) ($row['book_count'] ?? 0),
            'integrated' => array_map(static fn (array $book): array => ['id' => $book['id'], 'name' => $book['name'], 'url' => $book['remote_url'], 'lastSyncSuccessAt' => $book['last_sync_success_at']],
                $integrated->fetchAll(PDO::FETCH_ASSOC)),
            'createdAt' => $row['created_at'], 'updatedAt' => $row['updated_at'],
        ];
    }

    /**
     * Geprüfte Formularwerte. Private Netze und abgeschaltete Zertifikatsprüfung nur mit
     * ausdrücklicher Bestätigung; die Adresse wird ohne Netzwerkzugriff geprüft.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $current
     * @return array{name:string,base_url:string,username:string,auth_scheme:string,tls_verify:int,ca_bundle_path:?string,network_scope:string}
     */
    private function input(array $input, ?array $current): array
    {
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            $errors[] = 'Bitte eine Bezeichnung mit höchstens 100 Zeichen angeben.';
        }
        $url = trim((string) ($input['baseUrl'] ?? ''));
        if ($url !== '' && preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) !== 1) {
            $url = 'https://' . $url;
        }
        $scope = (string) ($input['networkScope'] ?? 'public');
        if (!in_array($scope, ['public', 'private'], true)) {
            $errors[] = 'Ungültiger Netzbereich.';
        }
        if ($scope === 'private' && ($current['network_scope'] ?? 'public') !== 'private' && !(bool) ($input['privateConfirmed'] ?? false)) {
            $errors[] = 'Bitte bestätigen, dass Calight diesen Server im lokalen Netz erreichen darf.';
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($url === '' || mb_strlen($url) > 500 || !is_array($parts) || !in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            $errors[] = 'Bitte die Adresse des CardDAV-Servers vollständig angeben (z. B. https://dav.example.de/).';
        } elseif (isset($parts['user']) || isset($parts['pass'])) {
            $errors[] = 'Zugangsdaten gehören nicht in die Adresse, sondern in die Felder Benutzername und Passwort.';
        } elseif ($scheme === 'http' && $scope !== 'private') {
            $errors[] = 'Unverschlüsseltes http ist nur für ausdrücklich freigegebene Server im lokalen Netz erlaubt.';
        }
        $username = trim((string) ($input['username'] ?? ''));
        if (mb_strlen($username) > 200) {
            $errors[] = 'Der Benutzername ist zu lang.';
        }
        if (mb_strlen((string) ($input['password'] ?? '')) > 1000) {
            $errors[] = 'Das Passwort ist zu lang.';
        }
        $auth = (string) ($input['authScheme'] ?? 'basic');
        if (!in_array($auth, self::AUTH_SCHEMES, true)) {
            $errors[] = 'Ungültiges Anmeldeverfahren.';
        }
        $tls = !array_key_exists('tlsVerify', $input) || (bool) $input['tlsVerify'];
        if (!$tls && (int) ($current['tls_verify'] ?? 1) === 1 && !(bool) ($input['tlsConfirmed'] ?? false)) {
            $errors[] = 'Bitte bestätigen, dass die Zertifikatsprüfung abgeschaltet werden soll (nicht empfohlen).';
        }
        $ca = trim((string) ($input['caBundlePath'] ?? ''));
        if ($ca !== '' && (!str_starts_with($ca, '/') || !is_file($ca) || !is_readable($ca))) {
            $errors[] = 'Die CA-Zertifikatsdatei ist nicht vorhanden oder nicht lesbar (absoluter Pfad im Container).';
        }
        if ($errors !== []) {
            throw new ContactValidationException($errors);
        }
        return ['name' => $name, 'base_url' => $url, 'username' => $username, 'auth_scheme' => $auth, 'tls_verify' => $tls ? 1 : 0,
            'ca_bundle_path' => $ca !== '' ? $ca : null, 'network_scope' => $scope];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function options(array $row, string $password): array
    {
        return ['username' => (string) $row['username'], 'password' => $password, 'auth' => (string) $row['auth_scheme'],
            'tlsVerify' => (int) $row['tls_verify'] === 1, 'caBundle' => $row['ca_bundle_path'] ?? null, 'allowPrivate' => $row['network_scope'] === 'private'];
    }

    private function encrypt(string $password): ?string
    {
        if ($password === '') {
            return null;
        }
        try {
            return $this->secrets->encrypt($password);
        } catch (SecretKeyException $exception) {
            throw new ContactConflictException('Zugangsdaten können nicht gespeichert werden: ' . $exception->getMessage());
        }
    }

    /** @param list<array<string,mixed>>|null $books */
    private function record(string $id, string $health, string $error, ?array $books, string $now): void
    {
        $this->pdo->prepare('UPDATE carddav_connections SET health = :health, last_error = :error, last_checked_at = :now,
                discovery_json = COALESCE(:books, discovery_json) WHERE id = :id')
            ->execute(['health' => $health, 'error' => mb_substr($error, 0, 500), 'now' => $now,
                'books' => $books !== null ? json_encode($books, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null, 'id' => $id]);
        // Phase 4.4.3: Serverrechte eingebundener Bücher aktuell halten (Schreiben nur bei „write“/„unknown“).
        // Interne Buchrechte und Kontaktdaten bleiben unberührt.
        $update = $this->pdo->prepare("UPDATE contact_books SET remote_access = :access WHERE connection_id = :connection AND remote_url = :url AND kind = 'carddav'");
        foreach ($books ?? [] as $book) {
            if (is_array($book) && is_string($book['url'] ?? null)) {
                $access = in_array($book['access'] ?? '', ['read', 'write', 'none'], true) ? (string) $book['access'] : 'unknown';
                $update->execute(['access' => $access, 'connection' => $id, 'url' => $book['url']]);
            }
        }
    }

    /** @return array<string,mixed> */
    private function row(string $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM carddav_connections WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ContactValidationException(['Verbindung wurde nicht gefunden.']);
        }
        return $row;
    }

    /** @param array<string,string> $parameters */
    private function scalar(string $sql, array $parameters): mixed
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchColumn();
    }

    /** Externe Kommunikation und Änderungen nur bei aktivem Modul (auch Konsole, nicht nur Routen). */
    private function requireModule(): void
    {
        if (!$this->modules->isEnabled('carddav')) {
            throw new ContactConflictException(ModuleService::disabledMessage('carddav'));
        }
    }

    /** @param array<string,mixed> $actor */
    private function require(array $actor): void
    {
        if (!RolePermissions::allows((string) ($actor['role'] ?? ''), 'contact_books.manage')) {
            throw new AccessDeniedException('contact_books.manage');
        }
    }
}
