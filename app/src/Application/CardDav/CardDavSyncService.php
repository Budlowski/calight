<?php

declare(strict_types=1);

namespace App\Application\CardDav;

use App\Application\ContactPhotoService;
use App\Application\ModuleService;
use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactValidationException;
use App\Domain\Contact\VCardDocument;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\ContactRepository;
use App\Infrastructure\Security\SecretBox;
use App\Infrastructure\Security\SecretKeyException;
use App\Infrastructure\WebDav\WebDavClient;
use App\Infrastructure\WebDav\WebDavException;
use App\Security\ContactBookAccess;
use App\Security\RolePermissions;
use App\Support\Clock;
use App\Support\Uuid;
use PDO;
use Throwable;

/**
 * Lesender Abgleich externer CardDAV-Adressbücher (Phase 4.4.2, CONTACTS_CONCEPT 6.2, 6.6).
 *
 * Grundsätze:
 * - Der Server ist führend; Calight hält einen Lesecache (contacts + contact_remote). Dieser Dienst
 *   schreibt nie auf den Server; Schreibvorgänge (Phase 4.4.3) führt CardDavContactWriter aus und
 *   nutzt dafür Zustand, Sperre und Einzelabruf dieses Dienstes.
 * - Kommunikation nur im wirksamen Zustand „aktiv“ (Modul an, Verbindung und Buch nicht pausiert,
 *   Zugangsdaten lesbar). Nach Modulaktivierung oder Fortsetzen ist zuerst ein manueller Abgleich nötig.
 * - Je Buch höchstens ein Abgleich gleichzeitig (atomare Sperre sync_locked_until).
 * - Löschungen nur nach vollständiger Auflistung bzw. ausdrücklicher Löschmeldung des Servers;
 *   referenzierte Kontakte werden „Quelle fehlt“, nicht gelöscht.
 * - sync-token und ctag werden erst nach vollständiger, konsistenter Verarbeitung fortgeschrieben.
 * - Die vollständige Original-vCard des Servers wird unverändert gespeichert.
 * - Keine Zugangsdaten und keine vCard-Inhalte in Fehlermeldungen oder Protokoll.
 */
final class CardDavSyncService
{
    public const DEFAULT_INTERVAL_MINUTES = 15;
    public const INTERVAL_SETTING = 'carddav.sync_interval_minutes';
    /** Zeitbudget je Aufruf aus dem Browser (Sekunden); Konsole und manueller Abgleich länger. */
    public const DUE_BUDGET_SECONDS = 10;
    public const MANUAL_BUDGET_SECONDS = 120;
    private const LOCK_GRACE_SECONDS = 120;
    /** Sperre eines Buchs während eines Schreibvorgangs (Sekunden; Zeitlimit des Clients plus Reserve). */
    public const WRITE_LOCK_SECONDS = 90;
    private const MAX_ERRORS = 20;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ContactRepository $contacts,
        private readonly ContactBookAccess $access,
        private readonly ContactPhotoService $photos,
        private readonly ModuleService $modules,
        private readonly SecretBox $secrets,
        private readonly WebDavClient $http,
    ) {
    }

    // ---------------------------------------------------------------------
    // Zustand
    // ---------------------------------------------------------------------

    /**
     * Wirksamer Zustand eines Kontaktbuchs (erste zutreffende Zeile gewinnt, CONTACTS_CONCEPT 6.6):
     * local, disabled, connection_paused, paused, credentials_missing, pending, sonst Gesundheit
     * (never, ok, error, unreachable).
     *
     * @param array<string,mixed> $book
     * @param array<string,mixed>|null $connection
     */
    public function state(array $book, ?array $connection = null): string
    {
        if ($book['kind'] !== 'carddav') {
            return 'local';
        }
        $connection ??= $this->connectionRow((string) $book['connection_id']);
        return match (true) {
            !$this->modules->isEnabled('carddav') => 'disabled',
            $connection['paused_at'] !== null => 'connection_paused',
            $book['paused_at'] !== null => 'paused',
            $this->credentialsMissing($connection) => 'credentials_missing',
            $this->pending($book, $connection) => 'pending',
            $book['last_sync_success_at'] === null && $book['sync_health'] === 'unknown' => 'never',
            default => (string) $book['sync_health'],
        };
    }

    /** Verständliche Bezeichnung eines Zustands. */
    public static function stateLabel(string $state): string
    {
        return match ($state) {
            'local' => 'Lokal',
            'disabled' => 'Modul CardDAV deaktiviert',
            'connection_paused' => 'Verbindung pausiert',
            'paused' => 'Pausiert',
            'credentials_missing' => 'Zugangsdaten nicht lesbar',
            'pending' => 'Abgleich ausstehend (manuell starten)',
            'never' => 'Noch nicht abgeglichen',
            'ok' => 'Aktuell',
            'unreachable' => 'Server nicht erreichbar',
            'error' => 'Fehler beim Abgleich',
            default => 'Unbekannt',
        };
    }

    // ---------------------------------------------------------------------
    // Abgleich
    // ---------------------------------------------------------------------

    /**
     * Manueller Abgleich eines Buchs („Jetzt aktualisieren“, nur Administratoren). Auch im Zustand
     * „Abgleich ausstehend“ erlaubt (kontrollierte Wiederaufnahme).
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function syncManually(string $bookId, array $actor): array
    {
        $this->requireManage($actor);
        return $this->sync($bookId, true, self::MANUAL_BUDGET_SECONDS, (string) ($actor['id'] ?? '') ?: null);
    }

    /**
     * Abgleich bei Bedarf: alle für den Benutzer lesbaren, aktiven und fälligen Bücher (älter als das
     * Intervall). Kurzes Zeitbudget; Fehler einzelner Bücher werden im Buch vermerkt.
     *
     * @param array<string,mixed> $actor
     * @return array{synced:int,books:list<array<string,mixed>>}
     */
    public function syncDue(array $actor, int $budgetSeconds = self::DUE_BUDGET_SECONDS): array
    {
        $role = (string) ($actor['role'] ?? '');
        if (!RolePermissions::allows($role, 'contacts.read') && !RolePermissions::allows($role, 'contact_books.manage')) {
            throw new AccessDeniedException();
        }
        return $this->runDue(fn (array $book): bool => $this->access->canRead($role, (string) $book['id']), $budgetSeconds, false);
    }

    /**
     * Konsole (contacts:sync, z. B. OMV-Zeitplan): fällige Bücher, mit $force alle aktiven Bücher
     * ohne Intervall; mit Buch-ID und $force auch im Zustand „Abgleich ausstehend“ (wie manuell).
     *
     * @return array{synced:int,books:list<array<string,mixed>>}
     */
    public function syncFromConsole(?string $bookId, bool $force, int $budgetSeconds = 600): array
    {
        if ($bookId !== null) {
            $book = $this->book($bookId);
            if ($book['kind'] !== 'carddav') {
                throw new ContactValidationException(['Das Kontaktbuch ist kein CardDAV-Buch.']);
            }
            return ['synced' => 1, 'books' => [$this->sync($bookId, $force, $budgetSeconds, null)]];
        }
        return $this->runDue(static fn (): bool => true, $budgetSeconds, $force);
    }

    /**
     * Ein Buch abgleichen. $manual erlaubt den Zustand „ausstehend“.
     *
     * @return array{bookId:string,status:string,ok:bool,message:string,summary:array<string,mixed>}
     */
    public function sync(string $bookId, bool $manual, int $budgetSeconds, ?string $userId): array
    {
        $book = $this->book($bookId);
        if ($book['kind'] !== 'carddav') {
            throw new ContactValidationException(['Das Kontaktbuch ist kein CardDAV-Buch.']);
        }
        if ($book['archived_at'] !== null) {
            throw new ContactConflictException('Das Kontaktbuch ist archiviert.');
        }
        $connection = $this->connectionRow((string) $book['connection_id']);
        $state = $this->state($book, $connection);
        $allowed = $manual ? ['pending', 'never', 'ok', 'error', 'unreachable', 'unknown'] : ['never', 'ok', 'error', 'unreachable', 'unknown'];
        if (!in_array($state, $allowed, true)) {
            return ['bookId' => $bookId, 'status' => 'skipped', 'ok' => false, 'message' => self::stateLabel($state) . ' – kein Serverzugriff.', 'summary' => []];
        }
        $started = microtime(true);
        $now = Clock::now();
        if (!$this->lock($bookId, $now, $budgetSeconds)) {
            return ['bookId' => $bookId, 'status' => 'locked', 'ok' => false, 'message' => 'Für dieses Kontaktbuch läuft bereits ein Abgleich.', 'summary' => []];
        }
        try {
            $options = $this->requestOptions($connection);
            $summary = $this->run($book, $options, $started + max(5, $budgetSeconds), $userId);
            $message = self::summaryText($summary);
            return ['bookId' => $bookId, 'status' => $summary['complete'] ? 'done' : 'partial', 'ok' => true, 'message' => $message, 'summary' => $summary];
        } catch (SecretKeyException $exception) {
            $this->fail($bookId, 'error', 'Zugangsdaten nicht lesbar: ' . $exception->getMessage());
            return ['bookId' => $bookId, 'status' => 'failed', 'ok' => false, 'message' => 'Zugangsdaten nicht lesbar: ' . $exception->getMessage(), 'summary' => []];
        } catch (WebDavException $exception) {
            $this->fail($bookId, $exception->health(), $exception->getMessage());
            return ['bookId' => $bookId, 'status' => 'failed', 'ok' => false, 'message' => $exception->getMessage(), 'summary' => []];
        } catch (Throwable $exception) {
            $this->fail($bookId, 'error', 'Der Abgleich wurde abgebrochen. Der bisherige Stand bleibt erhalten.');
            error_log('Calight CardDAV-Abgleich Buch ' . $bookId . ' abgebrochen: ' . $exception::class);
            return ['bookId' => $bookId, 'status' => 'failed', 'ok' => false, 'message' => 'Der Abgleich wurde abgebrochen. Der bisherige Stand bleibt erhalten.', 'summary' => []];
        } finally {
            $this->unlock($bookId);
        }
    }

    /**
     * Kernablauf: Änderungen ermitteln, Karten holen, Cache aktualisieren, Löschungen, Stand speichern.
     *
     * @param array<string,mixed> $book
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function run(array $book, array $options, float $deadline, ?string $userId): array
    {
        $client = new CardDavSyncClient($this->http);
        $url = (string) $book['remote_url'];
        $bookId = (string) $book['id'];
        $summary = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'missing' => 0, 'restored' => 0, 'failed' => 0,
            'mode' => 'incremental', 'complete' => true, 'errors' => []];
        $known = $this->remoteIndex($bookId);

        $token = (string) ($book['sync_token'] ?? '');
        $changes = null;
        $full = false;
        $newToken = '';
        $newCtag = (string) ($book['ctag'] ?? '');
        try {
            $changes = $client->syncCollection($url, $token, $options);
            if ($changes !== null && $token === '') {
                $full = true;
            }
        } catch (CardDavSyncTokenException) {
            // Kontrollierter Neuabgleich: vollständige Auflistung ohne Token.
            $summary['mode'] = 'resync';
            $changes = $client->syncCollection($url, '', $options);
            $full = true;
        }

        if ($changes !== null) {
            $newToken = $changes['token'];
            $listing = $changes['changed'];
            $removed = $full ? array_values(array_diff(array_keys($known), array_keys($listing))) : $changes['removed'];
            $summary['mode'] = $full ? ($summary['mode'] === 'resync' ? 'resync' : 'full') : 'incremental';
        } else {
            // Rückfallweg ohne sync-collection: ctag, dann PROPFIND mit ETag-Vergleich.
            $summary['mode'] = 'etag';
            if ($newCtag !== '' && $book['last_sync_success_at'] !== null) {
                $ctag = $client->ctag($url, $options);
                if ($ctag !== '' && $ctag === $newCtag) {
                    $this->finish($bookId, '', $ctag, $summary);
                    return $summary;
                }
            }
            $result = $client->listing($url, $options);
            $listing = $result['items'];
            $newCtag = $result['ctag'];
            $removed = array_values(array_diff(array_keys($known), array_keys($listing)));
            $full = true;
            // Vollständige Auflistung: Vormerkungen für nicht mehr vorhandene Ressourcen erledigen.
            $tombstones = $this->pdo->prepare('SELECT href FROM carddav_tombstones WHERE book_id = :book');
            $tombstones->execute(['book' => $bookId]);
            foreach ($tombstones->fetchAll(PDO::FETCH_COLUMN) as $href) {
                if (!isset($listing[$href])) {
                    $this->pdo->prepare('DELETE FROM carddav_tombstones WHERE book_id = :book AND href = :href')->execute(['book' => $bookId, 'href' => $href]);
                }
            }
        }

        // Nur neue oder geänderte Ressourcen laden (ETag-Vergleich).
        $fetch = [];
        foreach ($listing as $href => $etag) {
            $current = $known[$href] ?? null;
            if ($current !== null && $etag !== '' && $current['etag'] === $etag && $current['issue'] === '' && $current['status'] !== 'source_missing') {
                $summary['unchanged']++;
                $this->touch((string) $current['contact_id']);
                continue;
            }
            $fetch[] = $href;
        }

        // Verschobene Ressourcen: alte Adresse verschwindet, neue taucht mit gleicher UID auf.
        $vanished = array_fill_keys($removed, true);
        foreach (array_chunk($fetch, CardDavSyncClient::MULTIGET_BLOCK) as $block) {
            if (microtime(true) > $deadline) {
                $summary['complete'] = false;
                break;
            }
            $result = $client->fetch($url, $block, $options);
            $this->transaction(function () use ($result, $bookId, $userId, &$summary, &$vanished, $listing, $full): void {
                foreach ($result['cards'] as $href => $card) {
                    $this->apply($bookId, $href, $card['etag'] !== '' ? $card['etag'] : (string) ($listing[$href] ?? ''), $card['data'], $userId, $summary, $vanished, $full);
                }
            });
        }

        if ($summary['complete']) {
            // Löschungen erst nach vollständiger Verarbeitung; verschobene Ressourcen sind bereits umgehängt.
            $this->transaction(function () use ($bookId, $vanished, $userId, &$summary): void {
                $deleted = 0;
                foreach (array_keys($vanished) as $href) {
                    $deleted += $this->vanish($bookId, (string) $href, $userId, $summary);
                }
                if ($deleted > 0) {
                    $this->contacts->insertEvent(Uuid::v4(), null, $bookId, 'deleted_remote', ['count' => $deleted], $userId, Clock::now());
                }
            });
            $this->finish($bookId, $newToken, $newCtag, $summary);
        } else {
            // Teilstand: Cache ist konsistent, Token bleibt (nächster Lauf setzt fort, ohne Duplikate).
            $this->finish($bookId, null, null, $summary);
        }
        return $summary;
    }

    /**
     * Eine Serverkarte in den Cache übernehmen.
     *
     * @param array<string,mixed> $summary
     * @param array<string,bool> $vanished
     */
    private function apply(string $bookId, string $href, string $etag, string $raw, ?string $userId, array &$summary, array &$vanished, bool $full): void
    {
        $now = Clock::now();
        $mapping = $this->mappingByHref($bookId, $href);
        try {
            if (strlen($raw) > VCardDocument::MAX_BYTES) {
                throw new ContactValidationException(['Die vCard ist größer als 10 MiB.']);
            }
            $card = VCardDocument::parse($raw);
            $problems = $card->problems();
            if ($problems !== []) {
                throw new ContactValidationException($problems);
            }
            $index = $card->index();
        } catch (ContactValidationException $exception) {
            $this->failed($summary, $href, implode(' ', $exception->errors));
            if ($mapping !== null) {
                $this->flag((string) $mapping['contact_id'], $bookId, 'Ungültige vCard auf dem Server: ' . implode(' ', $exception->errors), $userId, $etag);
            }
            return;
        }
        $uid = $index['uid'];

        if ($mapping === null) {
            $existing = $this->contactByUid($bookId, $uid);
            if ($existing !== null) {
                $other = $this->mappingByContact((string) $existing['id']);
                if ($other !== null && $other['href'] !== $href) {
                    $oldGone = isset($vanished[$other['href']]) || ($full && $existing['status'] === 'source_missing');
                    if (!$oldGone && $existing['status'] !== 'source_missing') {
                        $this->failed($summary, $href, 'UID-Konflikt: Die UID ist im Adressbuch bereits einer anderen Ressource zugeordnet.');
                        $this->flag((string) $existing['id'], $bookId, 'UID-Konflikt: Zwei Serverkontakte verwenden dieselbe UID. Bitte auf dem Server bereinigen.', $userId, null);
                        return;
                    }
                    // Verschoben bzw. unter neuer Adresse wieder aufgetaucht: Identität bleibt erhalten.
                    $this->pdo->prepare('UPDATE contact_remote SET href = :href WHERE contact_id = :id')->execute(['href' => $href, 'id' => $existing['id']]);
                    unset($vanished[$other['href']]);
                }
                $mapping = $this->mappingByContact((string) $existing['id']) ?? $this->insertMapping((string) $existing['id'], $bookId, $href, $now);
            }
        }

        if ($mapping === null && $this->tombstoned($bookId, $href, $uid)) {
            // Bereits in ein lokales Buch übernommen, Löschung auf dem Server blieb unklar: keine Dublette.
            $this->failed($summary, $href, 'Bereits in ein lokales Kontaktbuch übernommen; die Ressource ist noch auf dem Server. Bitte dort löschen.');
            return;
        }
        if ($mapping === null) {
            $id = Uuid::v4();
            $this->contacts->insert($index + [
                'vcard' => $raw, 'vcard_sha256' => VCardDocument::sha256($raw), 'id' => $id, 'book_id' => $bookId, 'status' => 'active',
                'source_missing_since' => null, 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->insertMapping($id, $bookId, $href, $now, $etag, hash('sha256', $raw));
            $this->contacts->insertEvent(Uuid::v4(), $id, $bookId, 'created', ['source' => 'carddav'], $userId, $now);
            $this->photos->refresh($id, $card);
            $summary['created']++;
            return;
        }

        $contactId = (string) $mapping['contact_id'];
        $current = $this->contacts->find($contactId) ?? throw new ContactConflictException('Kontakt fehlt im Cache.');
        unset($vanished[$href]);
        $references = $this->contacts->references($contactId);
        // Vorgänge (Ansprechpartner in Angeboten, Aufträgen, Rapporten, Bestellungen) verlangen Personen;
        // auch sie verhindern den Artwechsel (seit 0063 auch ohne Beziehung über Objektansprechpartner).
        if ($current['kind'] !== $index['kind'] && $references['roles'] + $references['relations'] + $references['processes'] > 0) {
            $this->failed($summary, $href, 'Kontaktart auf dem Server geändert (Person/Organisation) – bestehende Rollen, Beziehungen oder Vorgänge.');
            $this->flag($contactId, $bookId, 'Kontaktart wurde auf dem Server geändert (Person ↔ Organisation). Bestehende Rollen, Beziehungen bzw. Vorgänge verhindern die Übernahme.', $userId, $etag);
            return;
        }
        if ($current['uid'] !== $uid && $this->contactByUid($bookId, $uid) !== null) {
            $this->failed($summary, $href, 'UID-Konflikt: Die neue UID ist bereits einem anderen Kontakt zugeordnet.');
            $this->flag($contactId, $bookId, 'UID-Konflikt: Die UID wurde auf dem Server geändert und ist bereits vergeben.', $userId, $etag);
            return;
        }
        $restored = $current['status'] === 'source_missing';
        $sha = hash('sha256', $raw);
        if (!$restored && $mapping['raw_sha256'] === $sha) {
            $this->pdo->prepare("UPDATE contact_remote SET etag = :etag, last_seen_at = :now, issue = '' WHERE contact_id = :id")
                ->execute(['etag' => $etag, 'now' => $now, 'id' => $contactId]);
            $summary['unchanged']++;
            return;
        }
        $row = $index + ['vcard' => $raw, 'vcard_sha256' => VCardDocument::sha256($raw), 'updated_at' => $now];
        if ($restored) {
            $row += ['status' => 'active', 'source_missing_since' => null];
        }
        if (!$this->contacts->update($contactId, (int) $current['version'], $row)) {
            throw new ContactConflictException('Kontakt wurde während des Abgleichs geändert.');
        }
        $this->pdo->prepare("UPDATE contact_remote SET etag = :etag, raw_sha256 = :sha, last_seen_at = :now, issue = '' WHERE contact_id = :id")
            ->execute(['etag' => $etag, 'sha' => $sha, 'now' => $now, 'id' => $contactId]);
        $this->contacts->insertEvent(Uuid::v4(), $contactId, $bookId, $restored ? 'source_restored' : 'updated', ['source' => 'carddav'], $userId, $now);
        $this->photos->refresh($contactId, $card);
        $summary[$restored ? 'restored' : 'updated']++;
    }

    /**
     * Auf dem Server gelöschte Ressource: referenzierte Kontakte bleiben als „Quelle fehlt“ mit
     * letztem Stand, unreferenzierte werden aus dem Cache entfernt.
     *
     * @param array<string,mixed> $summary
     * @return int 1 wenn aus dem Cache entfernt
     */
    private function vanish(string $bookId, string $href, ?string $userId, array &$summary): int
    {
        // Auf dem Server gelöscht: eine Vormerkung nach unklarer Übernahme ist damit erledigt.
        $this->pdo->prepare('DELETE FROM carddav_tombstones WHERE book_id = :book AND href = :href')->execute(['book' => $bookId, 'href' => $href]);
        $mapping = $this->mappingByHref($bookId, $href);
        if ($mapping === null) {
            return 0;
        }
        $contactId = (string) $mapping['contact_id'];
        $current = $this->contacts->find($contactId);
        if ($current === null || $current['status'] === 'source_missing') {
            return 0;
        }
        $references = $this->contacts->references($contactId);
        $now = Clock::now();
        if (array_sum($references) > 0) {
            $this->pdo->prepare("UPDATE contacts SET status = 'source_missing', source_missing_since = :now, updated_at = :now, version = version + 1 WHERE id = :id")
                ->execute(['now' => $now, 'id' => $contactId]);
            $this->pdo->prepare("UPDATE contact_remote SET etag = '' WHERE contact_id = :id")->execute(['id' => $contactId]);
            $this->contacts->insertEvent(Uuid::v4(), $contactId, $bookId, 'source_missing', ['source' => 'carddav'], $userId, $now);
            $summary['missing']++;
            return 0;
        }
        $photo = $this->contacts->photo($contactId);
        $this->pdo->prepare('DELETE FROM contact_remote WHERE contact_id = :id')->execute(['id' => $contactId]);
        $this->contacts->delete($contactId);
        if ($photo !== null) {
            $this->photos->discard((string) $photo['storage_path']);
        }
        $summary['removed']++;
        return 1;
    }

    // ---------------------------------------------------------------------
    // Schreibzugriff (Phase 4.4.3): Zustand, Sperre, Einzelabruf
    // ---------------------------------------------------------------------

    /**
     * Anfrageoptionen einer Verbindung (Zugangsdaten entschlüsselt, nur im Speicher).
     *
     * @param array<string,mixed> $connection
     * @return array<string,mixed>
     * @throws SecretKeyException
     */
    public function requestOptions(array $connection): array
    {
        $password = $connection['secret_ciphertext'] !== null ? $this->secrets->decrypt((string) $connection['secret_ciphertext']) : '';
        return ['username' => (string) $connection['username'], 'password' => $password, 'auth' => (string) $connection['auth_scheme'],
            'tlsVerify' => (int) $connection['tls_verify'] === 1, 'caBundle' => $connection['ca_bundle_path'] ?? null,
            'allowPrivate' => $connection['network_scope'] === 'private'];
    }

    /**
     * Warum in ein externes Buch derzeit nicht geschrieben werden kann; null = beschreibbar.
     * Verlangt: Modul aktiv, Verbindung und Buch nicht pausiert, Zugangsdaten lesbar, kein
     * ausstehender Abgleich, mindestens ein vollständiger Abgleich und kein reines Leserecht auf
     * dem Server. „Server nicht erreichbar“ oder ein Abgleichsfehler sperren nicht: Der
     * Schreibversuch meldet dann selbst verständlich, dass nichts gespeichert wurde.
     *
     * @param array<string,mixed> $book
     */
    public function writeBlocker(array $book): ?string
    {
        if ($book['kind'] !== 'carddav') {
            return null;
        }
        if ($book['archived_at'] !== null) {
            return 'Das Kontaktbuch wurde entfernt.';
        }
        if (in_array($book['remote_access'] ?? 'unknown', ['read', 'none'], true)) {
            return 'Der CardDAV-Server erlaubt für dieses Adressbuch nur das Lesen.';
        }
        try {
            $state = $this->state($book);
        } catch (ContactValidationException) {
            return 'Die Verbindung des Kontaktbuchs fehlt.';
        }
        if (in_array($state, ['ok', 'error', 'unreachable'], true)) {
            return $book['last_sync_success_at'] === null ? 'Das Kontaktbuch wurde noch nicht vollständig abgeglichen.' : null;
        }
        return match ($state) {
            'never' => 'Das Kontaktbuch wurde noch nicht vollständig abgeglichen.',
            'pending' => 'Abgleich ausstehend: Bitte das Kontaktbuch zuerst aktualisieren.',
            default => self::stateLabel($state) . '.',
        };
    }

    /**
     * Sperrt ein Buch für einen Schreibvorgang (dieselbe Sperre wie der Abgleich): Abgleich und
     * Schreiben laufen nie gleichzeitig, ein neu angelegter Kontakt kann daher nicht vor seiner
     * Zuordnung als fremder Kontakt importiert werden. Setzt keinen Abgleichsversuch.
     */
    public function lockForWrite(string $bookId): bool
    {
        $now = Clock::now();
        $statement = $this->pdo->prepare('UPDATE contact_books SET sync_locked_until = :until
            WHERE id = :id AND (sync_locked_until IS NULL OR sync_locked_until < :now)');
        $statement->execute(['until' => gmdate('Y-m-d\TH:i:s\Z', time() + self::WRITE_LOCK_SECONDS), 'now' => $now, 'id' => $bookId]);
        return $statement->rowCount() === 1;
    }

    public function unlockWrite(string $bookId): void
    {
        $this->unlock($bookId);
    }

    /**
     * Einen Kontakt einzeln vom Server neu laden (Konfliktauflösung, unklares Schreibergebnis,
     * „Serverstand laden“). Nutzt dieselbe Übernahme wie der Abgleich; nur im wirksamen Zustand
     * „aktiv“. Mit $locked hält der Aufrufer die Buchsperre bereits.
     *
     * @return string updated|unchanged|restored|missing|removed|failed
     */
    public function refreshContact(string $contactId, ?string $userId, bool $locked = false): string
    {
        $mapping = $this->mappingByContact($contactId) ?? throw new ContactConflictException('Der Kontakt hat keine Zuordnung zu einem CardDAV-Server.');
        $bookId = (string) $mapping['book_id'];
        $book = $this->book($bookId);
        $connection = $this->connectionRow((string) $book['connection_id']);
        $state = $this->state($book, $connection);
        if (!in_array($state, ['ok', 'error', 'unreachable', 'never'], true)) {
            throw new \App\Domain\Contact\ContactRemoteException('unreachable', self::stateLabel($state) . ' – der Serverstand kann derzeit nicht geladen werden.', $contactId);
        }
        if (!$locked && !$this->lockForWrite($bookId)) {
            throw new ContactConflictException('Für dieses Kontaktbuch läuft gerade ein Abgleich oder eine Änderung. Bitte in einigen Sekunden erneut versuchen.');
        }
        try {
            $client = new CardDavSyncClient($this->http);
            $href = (string) $mapping['href'];
            $result = $client->fetch((string) $book['remote_url'], [$href], $this->requestOptions($connection));
            $summary = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'missing' => 0, 'restored' => 0, 'failed' => 0, 'errors' => []];
            $vanished = [];
            if (isset($result['cards'][$href])) {
                $card = $result['cards'][$href];
                $this->transaction(function () use ($bookId, $href, $card, $userId, &$summary, &$vanished): void {
                    $this->apply($bookId, $href, $card['etag'], $card['data'], $userId, $summary, $vanished, false);
                });
            } else {
                $this->transaction(function () use ($bookId, $href, $userId, &$summary): void {
                    $this->vanish($bookId, $href, $userId, $summary);
                });
            }
            foreach (['updated', 'restored', 'removed', 'missing', 'failed'] as $key) {
                if ($summary[$key] > 0) {
                    return $key;
                }
            }
            return 'unchanged';
        } catch (SecretKeyException $exception) {
            throw new \App\Domain\Contact\ContactRemoteException('unreachable', 'Zugangsdaten nicht lesbar: ' . $exception->getMessage(), $contactId);
        } catch (WebDavException $exception) {
            throw new \App\Domain\Contact\ContactRemoteException('unreachable', $exception->getMessage() . ' Der Serverstand konnte nicht geladen werden.', $contactId);
        } finally {
            if (!$locked) {
                $this->unlock($bookId);
            }
        }
    }

    // ---------------------------------------------------------------------
    // Hilfen
    // ---------------------------------------------------------------------

    /**
     * @return array{synced:int,books:list<array<string,mixed>>}
     */
    private function runDue(callable $filter, int $budgetSeconds, bool $force): array
    {
        $result = ['synced' => 0, 'books' => []];
        $deadline = microtime(true) + $budgetSeconds;
        $threshold = gmdate('Y-m-d\TH:i:s\Z', time() - 60 * $this->intervalMinutes());
        foreach ($this->pdo->query("SELECT * FROM contact_books WHERE kind = 'carddav' AND archived_at IS NULL ORDER BY COALESCE(last_sync_attempt_at, '') , name")->fetchAll(PDO::FETCH_ASSOC) as $book) {
            if (!$filter($book)) {
                continue;
            }
            if (!$force && $book['last_sync_attempt_at'] !== null && $book['last_sync_attempt_at'] > $threshold) {
                continue;
            }
            $remaining = (int) floor($deadline - microtime(true));
            if ($remaining < 2) {
                break;
            }
            $outcome = $this->sync((string) $book['id'], false, $remaining, null);
            if ($outcome['status'] !== 'skipped') {
                $result['synced']++;
            }
            $result['books'][] = $outcome;
        }
        return $result;
    }

    public function intervalMinutes(): int
    {
        $statement = $this->pdo->prepare('SELECT setting_value FROM operational_settings WHERE setting_key = :key');
        $statement->execute(['key' => self::INTERVAL_SETTING]);
        $value = (int) $statement->fetchColumn();
        return $value >= 1 && $value <= 1440 ? $value : self::DEFAULT_INTERVAL_MINUTES;
    }

    private function lock(string $bookId, string $now, int $budgetSeconds): bool
    {
        $until = gmdate('Y-m-d\TH:i:s\Z', time() + $budgetSeconds + self::LOCK_GRACE_SECONDS);
        $statement = $this->pdo->prepare('UPDATE contact_books SET sync_locked_until = :until, last_sync_attempt_at = :now
            WHERE id = :id AND (sync_locked_until IS NULL OR sync_locked_until < :now)');
        $statement->execute(['until' => $until, 'now' => $now, 'id' => $bookId]);
        return $statement->rowCount() === 1;
    }

    private function unlock(string $bookId): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->exec('ROLLBACK');
        }
        $this->pdo->prepare('UPDATE contact_books SET sync_locked_until = NULL WHERE id = :id')->execute(['id' => $bookId]);
    }

    /** @param array<string,mixed> $summary */
    private function finish(string $bookId, ?string $token, ?string $ctag, array $summary): void
    {
        $now = Clock::now();
        $summary['finishedAt'] = $now;
        $json = json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($token === null) {
            $this->pdo->prepare("UPDATE contact_books SET sync_health = 'ok', last_error = :error, last_sync_summary_json = :summary, updated_at = :now WHERE id = :id")
                ->execute(['error' => 'Abgleich wegen Zeitlimit unterbrochen; er wird beim nächsten Abgleich fortgesetzt.', 'summary' => $json, 'now' => $now, 'id' => $bookId]);
            return;
        }
        $this->pdo->prepare("UPDATE contact_books SET sync_token = CASE WHEN :token = '' THEN sync_token ELSE :token END, ctag = :ctag, sync_health = 'ok',
                last_error = '', last_sync_success_at = :now, last_sync_summary_json = :summary, updated_at = :now WHERE id = :id")
            ->execute(['token' => $token, 'ctag' => $ctag, 'now' => $now, 'summary' => $json, 'id' => $bookId]);
    }

    private function fail(string $bookId, string $health, string $message): void
    {
        $summary = json_encode(['error' => mb_substr($message, 0, 300), 'finishedAt' => Clock::now()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->pdo->prepare('UPDATE contact_books SET sync_health = :health, last_error = :error, last_sync_summary_json = :summary WHERE id = :id')
            ->execute(['health' => in_array($health, ['ok', 'error', 'unreachable'], true) ? $health : 'error', 'error' => mb_substr($message, 0, 500), 'summary' => $summary, 'id' => $bookId]);
    }

    /** @param array<string,mixed> $summary */
    private function failed(array &$summary, string $href, string $message): void
    {
        $summary['failed']++;
        if (count($summary['errors']) < self::MAX_ERRORS) {
            $summary['errors'][] = rawurldecode(basename($href)) . ': ' . mb_substr($message, 0, 200);
        }
    }

    /** Prüfhinweis am Kontakt; Protokoll nur bei neuem Hinweis. */
    private function flag(string $contactId, string $bookId, string $issue, ?string $userId, ?string $etag): void
    {
        $mapping = $this->mappingByContact($contactId);
        if ($mapping === null || $mapping['issue'] === $issue) {
            return;
        }
        // ETag bewusst nicht übernehmen: die Karte wird beim nächsten Abgleich erneut geprüft.
        $this->pdo->prepare('UPDATE contact_remote SET issue = :issue, last_seen_at = :now WHERE contact_id = :id')
            ->execute(['issue' => mb_substr($issue, 0, 300), 'now' => Clock::now(), 'id' => $contactId]);
        $this->contacts->insertEvent(Uuid::v4(), $contactId, $bookId, 'needs_review', ['reason' => mb_substr($issue, 0, 200)], $userId, Clock::now());
    }

    private function touch(string $contactId): void
    {
        $this->pdo->prepare('UPDATE contact_remote SET last_seen_at = :now WHERE contact_id = :id')->execute(['now' => Clock::now(), 'id' => $contactId]);
    }

    /** @return array<string,array<string,mixed>> href ⇒ Zuordnung mit Kontaktstatus */
    private function remoteIndex(string $bookId): array
    {
        $statement = $this->pdo->prepare('SELECT r.contact_id, r.href, r.etag, r.issue, c.status FROM contact_remote r JOIN contacts c ON c.id = r.contact_id WHERE r.book_id = :book');
        $statement->execute(['book' => $bookId]);
        $index = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $index[(string) $row['href']] = $row;
        }
        return $index;
    }

    /** @return array<string,mixed>|null */
    private function mappingByHref(string $bookId, string $href): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM contact_remote WHERE book_id = :book AND href = :href');
        $statement->execute(['book' => $bookId, 'href' => $href]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private function mappingByContact(string $contactId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM contact_remote WHERE contact_id = :id');
        $statement->execute(['id' => $contactId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed> */
    private function insertMapping(string $contactId, string $bookId, string $href, string $now, string $etag = '', string $sha = ''): array
    {
        $this->pdo->prepare("INSERT INTO contact_remote (contact_id, book_id, href, etag, raw_sha256, last_seen_at, issue) VALUES (:id, :book, :href, :etag, :sha, :now, '')")
            ->execute(['id' => $contactId, 'book' => $bookId, 'href' => $href, 'etag' => $etag, 'sha' => $sha, 'now' => $now]);
        return $this->mappingByContact($contactId) ?? [];
    }

    /** @return array<string,mixed>|null */
    private function contactByUid(string $bookId, string $uid): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM contacts WHERE book_id = :book AND uid = :uid');
        $statement->execute(['book' => $bookId, 'uid' => $uid]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed> */
    public function book(string $id): array
    {
        return $this->contacts->book($id) ?? throw new ContactValidationException(['Kontaktbuch wurde nicht gefunden.']);
    }

    /** @return array<string,mixed> */
    public function connectionRow(string $id): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM carddav_connections WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ContactValidationException(['Verbindung wurde nicht gefunden.']);
        }
        return $row;
    }

    /** @param array<string,mixed> $connection */
    private function credentialsMissing(array $connection): bool
    {
        if ($connection['health'] === 'credentials_missing') {
            return true;
        }
        return $connection['secret_ciphertext'] !== null && !$this->secrets->available();
    }

    /**
     * „Abgleich ausstehend“: letzter Versuch liegt vor der Modulaktivierung oder vor dem Fortsetzen
     * von Verbindung bzw. Buch – automatische Abgleiche warten auf einen manuellen Start.
     *
     * @param array<string,mixed> $book
     * @param array<string,mixed> $connection
     */
    private function pending(array $book, array $connection): bool
    {
        $statement = $this->pdo->prepare("SELECT updated_at FROM operational_settings WHERE setting_key = 'modules.carddav'");
        $statement->execute();
        $marks = array_filter([(string) ($statement->fetchColumn() ?: ''), (string) ($connection['resumed_at'] ?? ''), (string) ($book['resumed_at'] ?? '')]);
        if ($marks === [] || $book['last_sync_success_at'] === null && $book['last_sync_attempt_at'] === null) {
            return false;
        }
        // Ein Versuch oder Erfolg nach Aktivierung/Fortsetzen löst den Zustand auf.
        $latest = max((string) ($book['last_sync_attempt_at'] ?? ''), (string) ($book['last_sync_success_at'] ?? ''));
        return $latest === '' || $latest < max($marks);
    }

    private function tombstoned(string $bookId, string $href, string $uid): bool
    {
        $statement = $this->pdo->prepare("SELECT 1 FROM carddav_tombstones WHERE book_id = :book AND (href = :href OR (uid <> '' AND uid = :uid))");
        $statement->execute(['book' => $bookId, 'href' => $href, 'uid' => $uid]);
        return $statement->fetchColumn() !== false;
    }

    private function transaction(callable $operation): void
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $operation();
            $this->pdo->exec('COMMIT');
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }
            throw $exception;
        }
    }

    /** @param array<string,mixed> $actor */
    private function requireManage(array $actor): void
    {
        if (!RolePermissions::allows((string) ($actor['role'] ?? ''), 'contact_books.manage')) {
            throw new AccessDeniedException();
        }
    }

    /** Knappe Zusammenfassung für Statusmeldungen. @param array<string,mixed> $summary */
    public static function summaryText(array $summary): string
    {
        if (isset($summary['error'])) {
            return (string) $summary['error'];
        }
        $parts = [];
        foreach (['created' => 'neu', 'updated' => 'aktualisiert', 'restored' => 'wieder vorhanden', 'removed' => 'entfernt', 'missing' => 'Quelle fehlt', 'failed' => 'fehlerhaft'] as $key => $label) {
            if ((int) ($summary[$key] ?? 0) > 0) {
                $parts[] = (int) $summary[$key] . ' ' . $label;
            }
        }
        $text = $parts === [] ? 'Keine Änderungen.' : implode(', ', $parts) . '.';
        return ($summary['complete'] ?? true) ? 'Abgleich abgeschlossen: ' . $text : 'Abgleich teilweise (Zeitlimit): ' . $text . ' Wird beim nächsten Abgleich fortgesetzt.';
    }
}
