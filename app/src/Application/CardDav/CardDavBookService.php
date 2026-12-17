<?php

declare(strict_types=1);

namespace App\Application\CardDav;

use App\Application\ContactPhotoService;
use App\Application\ModuleService;
use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\ContactRepository;
use App\Security\RolePermissions;
use App\Support\Clock;
use App\Support\Uuid;
use PDO;
use Throwable;

/**
 * Externe Kontaktbücher (Phase 4.4.2): Einbinden, Pausieren, Umwandeln in ein lokales Buch und
 * Entfernen. Nur Administratoren (contact_books.manage). Keine Änderungen auf dem Server.
 *
 * - Einbinden nur für ermittelte Adressbücher der Verbindung, je Verbindung höchstens einmal.
 * - Pausieren/Fortsetzen, Umwandeln und Entfernen sind ohne Serverzugriff in jedem Modulzustand möglich.
 * - Umwandeln (CONTACTS_CONCEPT 11.1) behält IDs, vCards, Rollen, Beziehungen, Dokumente und Rechte.
 * - Entfernen nur ohne Verweise auf Kontakte des Buchs; löscht den Cache und archiviert das Buch.
 */
final class CardDavBookService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ContactRepository $contacts,
        private readonly ContactPhotoService $photos,
        private readonly CardDavSyncService $sync,
        private readonly ModuleService $modules,
    ) {
    }

    /**
     * Ermitteltes Adressbuch einbinden und den ersten vollständigen Abgleich starten.
     *
     * @param array<string,mixed> $input url, name, office_access (none|read)
     * @param array<string,mixed> $actor
     * @return array{bookId:string,sync:array<string,mixed>}
     */
    public function integrate(string $connectionId, array $input, array $actor): array
    {
        $this->require($actor);
        if (!$this->modules->isEnabled('carddav')) {
            throw new ContactConflictException('Das Modul CardDAV ist deaktiviert.');
        }
        $connection = $this->sync->connectionRow($connectionId);
        if ($connection['paused_at'] !== null) {
            throw new ContactConflictException('Die Verbindung ist pausiert. Bitte zuerst fortsetzen.');
        }
        $name = trim(preg_replace('/\s+/u', ' ', (string) ($input['name'] ?? '')) ?? '');
        if ($name === '' || mb_strlen($name) > 100) {
            throw new ContactValidationException(['Bitte einen Namen mit höchstens 100 Zeichen angeben.']);
        }
        $access = (string) ($input['office_access'] ?? 'read');
        if (!in_array($access, ['none', 'read'], true)) {
            throw new ContactValidationException(['Beim Einbinden ist nur „Lesen“ oder „Kein Zugriff“ möglich. Schreiben lässt sich danach unter „Kontaktbücher → Bearbeiten“ freigeben.']);
        }
        $url = trim((string) ($input['url'] ?? ''));
        $discovered = null;
        foreach (json_decode((string) $connection['discovery_json'], true) ?: [] as $book) {
            if (is_array($book) && ($book['url'] ?? null) === $url) {
                $discovered = $book;
            }
        }
        if ($discovered === null) {
            throw new ContactValidationException(['Dieses Adressbuch wurde bei der letzten Prüfung der Verbindung nicht gefunden. Bitte die Verbindung erneut prüfen.']);
        }
        $statement = $this->pdo->prepare('SELECT id, name FROM contact_books WHERE connection_id = :connection AND remote_url = :url');
        $statement->execute(['connection' => $connectionId, 'url' => $url]);
        $existing = $statement->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            throw new ContactConflictException('Dieses Adressbuch ist bereits als „' . $existing['name'] . '“ eingebunden.');
        }
        $versions = is_array($discovered['vcardVersions'] ?? null) ? $discovered['vcardVersions'] : [];
        $version = in_array('4.0', $versions, true) ? '4.0' : (in_array('3.0', $versions, true) ? '3.0' : null);
        $remoteAccess = in_array($discovered['access'] ?? '', ['read', 'write', 'none'], true) ? (string) $discovered['access'] : 'unknown';
        $id = Uuid::v4();
        $this->write(function () use ($id, $name, $connectionId, $url, $version, $discovered, $remoteAccess, $access, $actor): void {
            $now = Clock::now();
            $this->pdo->prepare("INSERT INTO contact_books (id, kind, name, connection_id, remote_url, vcard_version, remote_name, remote_access, is_default, created_at, updated_at)
                VALUES (:id, 'carddav', :name, :connection, :url, :version, :remote_name, :remote_access, 0, :now, :now)")
                ->execute(['id' => $id, 'name' => $name, 'connection' => $connectionId, 'url' => $url, 'version' => $version,
                    'remote_name' => mb_substr((string) ($discovered['name'] ?? ''), 0, 200), 'remote_access' => $remoteAccess, 'now' => $now]);
            $this->contacts->setBookPermission($id, 'office', $access === 'none' ? null : $access);
            $this->contacts->insertEvent(Uuid::v4(), null, $id, 'created', ['book' => $name, 'source' => 'carddav'], $this->userId($actor), $now);
        });
        return ['bookId' => $id, 'sync' => $this->sync->sync($id, true, CardDavSyncService::MANUAL_BUDGET_SECONDS, $this->userId($actor))];
    }

    /**
     * Buch pausieren bzw. fortsetzen (ohne Serverzugriff, in jedem Modulzustand). Nach dem
     * Fortsetzen startet erst ein manueller Abgleich wieder die Kommunikation.
     *
     * @param array<string,mixed> $actor
     */
    public function setPaused(string $id, bool $paused, array $actor): void
    {
        $this->require($actor);
        $this->external($id);
        $now = Clock::now();
        $this->pdo->prepare($paused
            ? 'UPDATE contact_books SET paused_at = COALESCE(paused_at, :now), updated_at = :now WHERE id = :id'
            : 'UPDATE contact_books SET paused_at = NULL, resumed_at = CASE WHEN paused_at IS NULL THEN resumed_at ELSE :now END, updated_at = :now WHERE id = :id')
            ->execute(['now' => $now, 'id' => $id]);
    }

    /**
     * Vorschau für Umwandeln/Entfernen.
     *
     * @param array<string,mixed> $actor
     * @return array{name:string,contacts:int,sourceMissing:int,referenced:int,needsReview:int}
     */
    public function preview(string $id, array $actor): array
    {
        $this->require($actor);
        $book = $this->external($id);
        $count = fn (string $sql): int => (int) $this->scalar($sql, ['book' => $id]);
        return [
            'name' => (string) $book['name'],
            'contacts' => $count('SELECT COUNT(*) FROM contacts WHERE book_id = :book'),
            'sourceMissing' => $count("SELECT COUNT(*) FROM contacts WHERE book_id = :book AND status = 'source_missing'"),
            'referenced' => count($this->referenced($id)),
            'needsReview' => $count("SELECT COUNT(*) FROM contact_remote WHERE book_id = :book AND issue <> ''"),
        ];
    }

    /**
     * In ein lokales Buch umwandeln (CONTACTS_CONCEPT 11.1): eine Transaktion, ohne Netzwerk.
     * Bestätigung durch Eingabe des Buchnamens.
     *
     * @param array<string,mixed> $actor
     */
    public function convert(string $id, string $confirmation, array $actor): void
    {
        $this->require($actor);
        $this->write(function () use ($id, $confirmation, $actor): void {
            $book = $this->external($id);
            if (mb_strtolower(trim($confirmation)) !== mb_strtolower((string) $book['name'])) {
                throw new ContactValidationException(['Zur Bestätigung bitte den Namen des Kontaktbuchs genau eingeben.']);
            }
            $this->assertNotSyncing($book);
            $now = Clock::now();
            $this->pdo->prepare('DELETE FROM carddav_tombstones WHERE book_id = :book')->execute(['book' => $id]);
            $restored = (int) $this->scalar("SELECT COUNT(*) FROM contacts WHERE book_id = :book AND status = 'source_missing'", ['book' => $id]);
            $this->pdo->prepare("UPDATE contacts SET status = 'active', source_missing_since = NULL, updated_at = :now, version = version + 1
                WHERE book_id = :book AND status = 'source_missing'")->execute(['now' => $now, 'book' => $id]);
            $this->pdo->prepare('DELETE FROM contact_remote WHERE book_id = :book')->execute(['book' => $id]);
            $this->toLocal($id, $now, false);
            $this->contacts->insertEvent(Uuid::v4(), null, $id, 'book_converted', ['book' => $book['name'], 'restored' => $restored], $this->userId($actor), $now);
        });
    }

    /**
     * Externes Buch entfernen: nur wenn kein Kontakt des Buchs verwendet wird. Der Cache wird
     * gelöscht, das Buch archiviert (ohne Verbindung), der Server bleibt unverändert.
     *
     * @param array<string,mixed> $actor
     */
    public function remove(string $id, array $actor): void
    {
        $this->require($actor);
        $paths = [];
        $this->write(function () use ($id, $actor, &$paths): void {
            $book = $this->external($id);
            $this->assertNotSyncing($book);
            if ($this->scalar("SELECT 1 FROM operational_settings WHERE setting_key = 'contacts.new_contact_book' AND setting_value = :book", ['book' => $id]) !== false) {
                throw new ContactConflictException('Das Buch ist Standardbuch für neue Kontakte. Bitte zuerst ein anderes Standardbuch festlegen.');
            }
            $referenced = $this->referenced($id);
            if ($referenced !== []) {
                throw new ContactConflictException(count($referenced) . ' Kontakt(e) dieses Buchs werden als Kunde, Lieferant, Ansprechpartner, in Dokumenten oder Vorgängen verwendet. '
                    . 'Bitte das Buch stattdessen in ein lokales Kontaktbuch umwandeln.');
            }
            $statement = $this->pdo->prepare('SELECT c.id, p.storage_path FROM contacts c LEFT JOIN contact_photos p ON p.contact_id = c.id WHERE c.book_id = :book');
            $statement->execute(['book' => $id]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            $this->pdo->prepare('DELETE FROM contact_remote WHERE book_id = :book')->execute(['book' => $id]);
            $this->pdo->prepare('DELETE FROM carddav_tombstones WHERE book_id = :book')->execute(['book' => $id]);
            foreach ($rows as $row) {
                $this->contacts->delete((string) $row['id']);
                if ($row['storage_path'] !== null) {
                    $paths[] = (string) $row['storage_path'];
                }
            }
            $now = Clock::now();
            $this->toLocal($id, $now, true);
            $this->contacts->setBookPermission($id, 'office', null);
            $this->contacts->setBookPermission($id, 'technician', null);
            $this->contacts->insertEvent(Uuid::v4(), null, $id, 'archived', ['book' => $book['name'], 'source' => 'carddav', 'removed' => count($rows)], $this->userId($actor), $now);
        });
        foreach ($paths as $path) {
            $this->photos->discard($path);
        }
    }

    /** @return list<string> IDs verwendeter Kontakte des Buchs */
    private function referenced(string $bookId): array
    {
        $statement = $this->pdo->prepare('SELECT id FROM contacts WHERE book_id = :book');
        $statement->execute(['book' => $bookId]);
        $ids = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $contactId) {
            if (array_sum($this->contacts->references((string) $contactId)) > 0) {
                $ids[] = (string) $contactId;
            }
        }
        return $ids;
    }

    private function toLocal(string $id, string $now, bool $archive): void
    {
        $this->pdo->prepare("UPDATE contact_books SET kind = 'local', connection_id = NULL, remote_url = NULL, sync_token = NULL, ctag = NULL,
                paused_at = NULL, resumed_at = NULL, sync_locked_until = NULL, sync_health = 'unknown', last_error = '', remote_name = '',
                remote_access = 'unknown', last_sync_summary_json = '{}', "
                // Entfernen archiviert, Umwandeln setzt converted_at (Spalte fest im SQL, kein gebundener Vergleich).
                . ($archive ? 'archived_at = :now' : 'converted_at = :now') . ', updated_at = :now WHERE id = :id')
            ->execute(['now' => $now, 'id' => $id]);
    }

    /** @param array<string,mixed> $book */
    private function assertNotSyncing(array $book): void
    {
        if ($book['sync_locked_until'] !== null && (string) $book['sync_locked_until'] > Clock::now()) {
            throw new ContactConflictException('Für dieses Kontaktbuch läuft gerade ein Abgleich. Bitte kurz warten.');
        }
    }

    /** @return array<string,mixed> */
    private function external(string $id): array
    {
        $book = $this->contacts->book($id) ?? throw new ContactValidationException(['Kontaktbuch wurde nicht gefunden.']);
        if ($book['kind'] !== 'carddav') {
            throw new ContactConflictException('Das Kontaktbuch ist kein externes CardDAV-Buch.');
        }
        if ($book['archived_at'] !== null) {
            throw new ContactConflictException('Das Kontaktbuch wurde entfernt.');
        }
        return $book;
    }

    /** @param array<string,mixed> $parameters */
    private function scalar(string $sql, array $parameters): mixed
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        return $statement->fetchColumn();
    }

    /** @param array<string,mixed> $actor */
    private function require(array $actor): void
    {
        if (!RolePermissions::allows((string) ($actor['role'] ?? ''), 'contact_books.manage')) {
            throw new AccessDeniedException('contact_books.manage');
        }
    }

    /** @param array<string,mixed> $actor */
    private function userId(array $actor): ?string
    {
        $id = (string) ($actor['id'] ?? '');
        return $id === '' ? null : $id;
    }

    private function write(callable $operation): void
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $operation();
            $this->pdo->exec('COMMIT');
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }
            if ($exception instanceof \PDOException && str_contains(strtolower($exception->getMessage()), 'unique')) {
                throw new ContactValidationException(['Ein Kontaktbuch mit diesem Namen existiert bereits.']);
            }
            throw $exception;
        }
    }
}
