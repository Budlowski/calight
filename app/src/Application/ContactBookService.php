<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactValidationException;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\ContactRepository;
use App\Security\RolePermissions;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * Verwaltung der Kontaktbücher – lokal und extern (CardDAV, Phase 4.4.2: Zustand, Abgleich; Entfernen
 * externer Bücher über CardDavBookService) (docs/CONTACTS_CONCEPT.md, Abschnitte 4.2, 7.2, 11.1, 12.6).
 *
 * Nur Administratoren (contact_books.manage). Rechte werden je Buch und Rolle vergeben; in dieser
 * Ausbaustufe nur für das Büro – Monteure haben kein contacts.read, ein Buchrecht wäre wirkungslos
 * und bleibt daher unverändert (spätere Lesefreigabe ohne Umbau möglich). Entfernt werden nur
 * leere Bücher (auch ohne archivierte Kontakte); entfernte Bücher werden archiviert, nicht
 * gelöscht. Das lokale Standardbuch bleibt immer ein aktives lokales Buch; zusätzlich kann ein
 * beschreibbares externes Buch Standardbuch für Neuanlagen sein (operational_settings).
 */
final readonly class ContactBookService
{
    private const ACCESS = ['none', 'read', 'write'];

    public function __construct(
        private ContactRepository $repository,
        private ?CardDav\CardDavSyncService $sync = null,
        private ?CardDav\CardDavBookService $external = null,
    ) {
    }

    /**
     * @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    public function all(array $actor): array
    {
        $this->require($actor);
        $connections = [];
        foreach ($this->repository->pdo()->query('SELECT * FROM carddav_connections')->fetchAll(\PDO::FETCH_ASSOC) as $connection) {
            $connections[(string) $connection['id']] = $connection;
        }
        $newContactBook = $this->repository->newContactBookId();
        return array_map(function (array $book) use ($connections, $newContactBook): array {
            $connection = $book['connection_id'] !== null ? ($connections[(string) $book['connection_id']] ?? null) : null;
            $state = $book['kind'] === 'carddav' && $connection !== null && $this->sync !== null ? $this->sync->state($book, $connection) : ($book['kind'] === 'carddav' ? 'unknown' : 'local');
            $summary = json_decode((string) ($book['last_sync_summary_json'] ?? '{}'), true);
            return [
                'id' => $book['id'], 'name' => $book['name'], 'kind' => $book['kind'], 'isDefault' => $book['id'] === $newContactBook,
                'writeEnabled' => $book['kind'] === 'carddav' ? (int) ($book['write_enabled'] ?? 0) === 1 : true,
                'archivedAt' => $book['archived_at'], 'contactCount' => (int) $book['contact_count'],
                'officeAccess' => $book['office_access'] ?? 'none', 'technicianAccess' => $book['technician_access'] ?? 'none',
                'convertedAt' => $book['converted_at'] ?? null,
                'external' => $book['kind'] !== 'carddav' ? null : [
                    'connectionId' => $book['connection_id'], 'connectionName' => (string) ($connection['name'] ?? ''),
                    'remoteName' => (string) ($book['remote_name'] ?? ''), 'remoteAccess' => (string) ($book['remote_access'] ?? 'unknown'),
                    'remoteUrl' => (string) $book['remote_url'], 'pausedAt' => $book['paused_at'], 'state' => $state,
                    'stateLabel' => CardDav\CardDavSyncService::stateLabel($state), 'lastSyncSuccessAt' => $book['last_sync_success_at'],
                    'lastSyncAttemptAt' => $book['last_sync_attempt_at'], 'lastError' => (string) $book['last_error'],
                    'syncing' => $book['sync_locked_until'] !== null && (string) $book['sync_locked_until'] > Clock::now(),
                    'summary' => is_array($summary) ? $summary : [],
                ],
            ];
        }, $this->repository->books());
    }

    /**
     * @param array<string,mixed> $input name, office_access
     * @param array<string,mixed> $actor
     */
    public function create(array $input, array $actor): string
    {
        $this->require($actor);
        $name = $this->name($input);
        $access = $this->access($input['office_access'] ?? 'write');
        $id = Uuid::v4();
        $this->write(function () use ($id, $name, $access, $actor): void {
            $now = Clock::now();
            $this->repository->insertBook(['id' => $id, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
            $this->repository->setBookPermission($id, 'office', $access === 'none' ? null : $access);
            $this->repository->insertEvent(Uuid::v4(), null, $id, 'created', ['book' => $name], $this->userId($actor), $now);
        });
        return $id;
    }

    /**
     * @param array<string,mixed> $input name, office_access
     * @param array<string,mixed> $actor
     */
    public function update(string $id, array $input, array $actor): void
    {
        $this->require($actor);
        $book = $this->book($id);
        $name = $this->name($input);
        $access = $this->access($input['office_access'] ?? 'none');
        $external = $book['kind'] === 'carddav';
        // Schreibfreigabe des externen Buchs (Administratorentscheidung) getrennt vom Bürozugriff.
        // Ohne Angabe bleibt die bisherige Freigabe unverändert.
        $writeEnabled = $external ? (array_key_exists('write_enabled', $input) ? (bool) $input['write_enabled'] : (int) ($book['write_enabled'] ?? 0) === 1) : true;
        if ($external && $writeEnabled && in_array($book['remote_access'] ?? 'unknown', ['read', 'none'], true)) {
            throw new ContactValidationException(['Der CardDAV-Server erlaubt für dieses Adressbuch nur das Lesen. Schreiben kann nicht freigegeben werden.']);
        }
        if ($external && !$writeEnabled && $access === 'write') {
            throw new ContactValidationException(['Das Büro kann nur schreiben, wenn das Schreiben auf dem Server für dieses Buch freigegeben ist.']);
        }
        if ($external && !$writeEnabled && $this->repository->newContactBookId() === $id) {
            throw new ContactConflictException('Das Buch ist Standardbuch für neue Kontakte. Bitte zuerst ein anderes Standardbuch festlegen.');
        }
        $this->write(function () use ($id, $book, $name, $access, $actor, $external, $writeEnabled): void {
            $now = Clock::now();
            if ($name !== $book['name']) {
                $this->repository->renameBook($id, $name, $now);
            }
            if ($external) {
                $this->repository->pdo()->prepare('UPDATE contact_books SET write_enabled = :enabled, updated_at = :now WHERE id = :id')
                    ->execute(['enabled' => $writeEnabled ? 1 : 0, 'now' => $now, 'id' => $id]);
            }
            $this->repository->setBookPermission($id, 'office', $access === 'none' ? null : $access);
            $this->repository->insertEvent(Uuid::v4(), null, $id, 'updated', ['book' => $name, 'office' => $access] + ($external ? ['write' => $writeEnabled] : []), $this->userId($actor), $now);
        });
    }

    /**
     * Standardbuch für neue Kontakte. Lokale Bücher werden Standardbuch (is_default); ein
     * beschreibbares externes Buch wird ausdrücklich als Standardbuch für Neuanlagen der
     * Kontaktverwaltung gewählt – das lokale Standardbuch bleibt für ältere Formulare bestehen.
     *
     * @param array<string,mixed> $actor
     */
    public function makeDefault(string $id, array $actor): void
    {
        $this->require($actor);
        $book = $this->book($id);
        $userId = (string) ($actor['id'] ?? '');
        if ($book['kind'] === 'carddav') {
            if ((int) ($book['write_enabled'] ?? 0) !== 1) {
                throw new ContactConflictException('Externe Kontaktbücher können erst nach der Schreibfreigabe Standardbuch werden.');
            }
            $this->write(fn () => $this->repository->setNewContactBook($id, $userId, Clock::now()));
            return;
        }
        if ($book['kind'] !== 'local') {
            throw new ContactConflictException('Nur aktive Kontaktbücher können Standardbuch sein.');
        }
        $this->write(function () use ($id, $userId): void {
            $now = Clock::now();
            $this->repository->setDefaultBook($id, $now);
            $this->repository->setNewContactBook(null, $userId, $now);
        });
    }

    /**
     * Entfernt ein leeres Buch (archiviert es). Bücher mit Kontakten – auch archivierten – bleiben;
     * Kontakte müssen zuvor in ein anderes Buch verschoben werden.
     *
     * @param array<string,mixed> $actor
     */
    public function remove(string $id, array $actor): void
    {
        $this->require($actor);
        if (($this->repository->book($id)['kind'] ?? 'local') === 'carddav' && $this->external !== null) {
            $this->external->remove($id, $actor);
            return;
        }
        $this->write(function () use ($id, $actor): void {
            $book = $this->book($id);
            if ((int) $book['is_default'] === 1 || $this->repository->newContactBookId() === $id) {
                throw new ContactConflictException('Das Standardbuch kann nicht entfernt werden. Bitte zuerst ein anderes Buch als Standard festlegen.');
            }
            if ($book['kind'] !== 'local') {
                throw new ContactConflictException('CardDAV-Bücher werden über das Modul CardDAV verwaltet.');
            }
            $count = $this->repository->bookContactCount($id);
            if ($count > 0) {
                throw new ContactConflictException("Das Kontaktbuch enthält noch {$count} Kontakt(e) (einschließlich archivierter). Bitte zuerst verschieben.");
            }
            $now = Clock::now();
            $this->repository->archiveBook($id, $now);
            $this->repository->setBookPermission($id, 'office', null);
            $this->repository->insertEvent(Uuid::v4(), null, $id, 'archived', ['book' => $book['name']], $this->userId($actor), $now);
        });
    }

    /** @return array<string,mixed> */
    private function book(string $id): array
    {
        $book = $this->repository->book($id) ?? throw new ContactValidationException(['Kontaktbuch wurde nicht gefunden.']);
        if ($book['archived_at'] !== null) {
            throw new ContactConflictException('Das Kontaktbuch wurde entfernt.');
        }
        return $book;
    }

    /** @param array<string,mixed> $input */
    private function name(array $input): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) ($input['name'] ?? '')) ?? '');
        if ($name === '' || mb_strlen($name) > 100) {
            throw new ContactValidationException(['Bitte einen Namen mit höchstens 100 Zeichen angeben.']);
        }
        return $name;
    }

    private function access(mixed $value): string
    {
        $value = is_string($value) ? $value : '';
        if (!in_array($value, self::ACCESS, true)) {
            throw new ContactValidationException(['Ungültiges Buchrecht.']);
        }
        return $value;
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
        $pdo = $this->repository->pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $operation();
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($exception instanceof \PDOException && str_contains(strtolower($exception->getMessage()), 'unique')) {
                throw new ContactValidationException(['Ein Kontaktbuch mit diesem Namen existiert bereits.']);
            }
            throw $exception;
        }
    }
}
