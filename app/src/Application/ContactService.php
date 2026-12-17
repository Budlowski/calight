<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactValidationException;
use App\Domain\Contact\VCardDocument;
use App\Infrastructure\Persistence\ContactRepository;
use App\Security\ContactBookAccess;
use App\Support\Clock;
use App\Support\Uuid;

/**
 * Kontakte des Basissystems (docs/CONTACTS_CONCEPT.md, Abschnitte 3.1, 4.4, 4.7, 4.11).
 *
 * Schreibt ausschließlich lokale Kontaktbücher; CardDAV-Bücher gehören zum optionalen Modul
 * carddav und sind in dieser Ausbaustufe nie beschreibbar (keine externe Kommunikation).
 * Speichert immer die vollständige vCard und den daraus abgeleiteten Index in einem Schritt.
 * Die Methoden laufen in der Transaktion des Aufrufers (z. B. BusinessRoleService) oder öffnen
 * selbst eine (`BEGIN IMMEDIATE`).
 */
final readonly class ContactService
{
    public function __construct(private ContactRepository $contacts, private ContactBookAccess $access)
    {
    }

    public function defaultBookId(): string
    {
        return $this->contacts->defaultBookId();
    }

    /**
     * Wirksames Standardbuch für Neuanlagen (Kontaktverwaltung und Partnerauswahl): ein ausdrücklich
     * gewähltes externes Buch, sonst das lokale Standardbuch. Ob es gerade beschreibbar ist
     * (Schreibfreigabe, Modul, Verbindung, Buchrecht), prüft ContactBookAccess::canWrite().
     */
    public function newContactBookId(): string
    {
        return $this->contacts->newContactBookId();
    }

    /**
     * Legt einen Kontakt mit der vorgegebenen ID an (die ID steckt bereits in der UID der vCard).
     *
     * @param array<string,mixed> $eventDetails
     */
    public function create(string $id, string $bookId, VCardDocument $card, ?string $userId, string $status = 'active', string $eventType = 'created', array $eventDetails = []): void
    {
        $this->transactional(function () use ($id, $bookId, $card, $userId, $status, $eventType, $eventDetails): void {
            $this->assertLocalBook($bookId);
            $row = $this->row($card);
            $now = Clock::now();
            $this->contacts->insert($row + [
                'id' => $id, 'book_id' => $bookId, 'status' => $status, 'source_missing_since' => null,
                'version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->contacts->insertEvent(Uuid::v4(), $id, $bookId, $eventType, $eventDetails, $userId, $now);
        });
    }

    /**
     * Speichert eine geänderte vCard eines lokalen Kontakts. Unveränderte vCards werden nicht neu
     * geschrieben (byte-stabil). Liefert true, wenn sich die vCard geändert hat.
     */
    public function update(string $id, VCardDocument $card, ?int $expectedVersion, ?string $userId): bool
    {
        return $this->transactional(function () use ($id, $card, $expectedVersion, $userId): bool {
            $current = $this->require($id);
            $this->assertLocalBook((string) $current['book_id']);
            if ($current['status'] === 'source_missing') {
                throw new ContactConflictException('Die externe Kontaktquelle ist nicht mehr verfügbar. Der Kontakt ist schreibgeschützt.');
            }
            $version = $expectedVersion ?? (int) $current['version'];
            if ($version !== (int) $current['version']) {
                throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
            }
            $row = $this->row($card);
            if ($row['vcard_sha256'] === $current['vcard_sha256']) {
                return false;
            }
            $now = Clock::now();
            if (!$this->contacts->update($id, $version, $row + ['updated_at' => $now])) {
                throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
            }
            $this->contacts->insertEvent(Uuid::v4(), $id, (string) $current['book_id'], 'updated', [], $userId, $now);
            return true;
        });
    }

    /**
     * Archiviert bzw. reaktiviert einen Kontakt (Daten bleiben unverändert). Der Status ist eine
     * rein lokale Calight-Angabe und wird nie an einen CardDAV-Server übertragen (Phase 4.4.3).
     */
    public function setArchived(string $id, bool $archived, ?string $userId): void
    {
        $this->transactional(function () use ($id, $archived, $userId): void {
            $current = $this->require($id);
            $target = $archived ? 'archived' : 'active';
            if ($current['status'] === $target) {
                return;
            }
            if ($current['status'] === 'source_missing') {
                throw new ContactConflictException('Der Kontakt fehlt auf dem CardDAV-Server und kann nicht archiviert werden.');
            }
            if (($this->contacts->book((string) $current['book_id'])['archived_at'] ?? null) !== null) {
                throw new ContactConflictException('Das Kontaktbuch ist archiviert.');
            }
            $now = Clock::now();
            $this->contacts->setStatus($id, $target, $now);
            $this->contacts->insertEvent(Uuid::v4(), $id, (string) $current['book_id'], $archived ? 'archived' : 'restored', [], $userId, $now);
        });
    }

    /**
     * Protokolleintrag zu einem Kontakt (Rollen, Verschiebungen) ohne vollständige vCard.
     *
     * @param array<string,mixed> $details
     */
    public function event(string $contactId, string $type, array $details, ?string $userId): void
    {
        $contact = $this->require($contactId);
        $this->contacts->insertEvent(Uuid::v4(), $contactId, (string) $contact['book_id'], $type, $details, $userId, Clock::now());
    }

    /** @return array<string,mixed> */
    public function require(string $id): array
    {
        return $this->contacts->find($id) ?? throw new ContactValidationException(['Kontakt wurde nicht gefunden.']);
    }

    public function document(string $id): VCardDocument
    {
        return VCardDocument::parse((string) $this->require($id)['vcard']);
    }

    /**
     * Kontakt für die Kontaktverwaltung mit Buchprüfung (Rollen- und Buchrecht). Ohne Leserecht
     * verhält sich der Kontakt wie nicht vorhanden.
     *
     * @return array<string,mixed>
     */
    public function readable(string $id, string $role): array
    {
        $contact = $this->contacts->find($id);
        if ($contact === null || !$this->access->canRead($role, (string) $contact['book_id'])) {
            throw new ContactValidationException(['Kontakt wurde nicht gefunden.']);
        }
        return $contact;
    }

    public function canWrite(string $role, string $id): bool
    {
        $contact = $this->contacts->find($id);
        return $contact !== null && $contact['status'] !== 'source_missing' && $this->access->canWrite($role, (string) $contact['book_id']);
    }

    /**
     * Pflegt die Beziehung „Person ist Ansprechpartner für Bezugskontakt“. Eine beendete Beziehung
     * wird reaktiviert statt neu angelegt.
     */
    public function relate(string $personId, string $targetId, string $function, int $sortOrder, bool $primary, ?string $userId): string
    {
        return $this->transactional(function () use ($personId, $targetId, $function, $sortOrder, $primary, $userId): string {
            if ($personId === $targetId) {
                throw new ContactValidationException(['Ein Kontakt kann nicht sein eigener Ansprechpartner sein.']);
            }
            $person = $this->require($personId);
            $this->require($targetId);
            if ($person['kind'] !== VCardDocument::KIND_INDIVIDUAL) {
                throw new ContactValidationException(['Ansprechpartner müssen Personen sein.']);
            }
            $now = Clock::now();
            if ($primary) {
                $this->contacts->clearPrimary($targetId, $now);
            }
            $existing = $this->contacts->relationBetween($personId, $targetId);
            if ($existing !== null) {
                $this->contacts->updateRelation((string) $existing['id'], $function, $sortOrder, $primary, $now);
                $relationId = (string) $existing['id'];
            } else {
                $relationId = Uuid::v4();
                $this->contacts->insertRelation([
                    'id' => $relationId, 'person_contact_id' => $personId, 'target_contact_id' => $targetId, 'function' => $function,
                    'department' => '', 'is_primary' => $primary ? 1 : 0, 'sort_order' => $sortOrder,
                    'created_by_user_id' => $userId, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $this->contacts->insertEvent(Uuid::v4(), $targetId, null, 'relation_changed', ['relation' => $relationId, 'action' => 'saved'], $userId, $now);
            return $relationId;
        });
    }

    public function endRelation(string $relationId, string $targetId, ?string $userId): void
    {
        $this->transactional(function () use ($relationId, $targetId, $userId): void {
            $now = Clock::now();
            $this->contacts->endRelation($relationId, $now);
            $this->contacts->insertEvent(Uuid::v4(), $targetId, null, 'relation_changed', ['relation' => $relationId, 'action' => 'ended'], $userId, $now);
        });
    }

    /** @return list<array<string,mixed>> */
    public function activeRelationsFor(string $targetId): array
    {
        return $this->contacts->activeRelationsFor($targetId);
    }

    /**
     * Spalten aus der vCard (vCard ist führend, Index abgeleitet).
     *
     * @return array<string,mixed>
     */
    public static function row(VCardDocument $card): array
    {
        $problems = $card->problems();
        if ($problems !== []) {
            throw new ContactValidationException($problems);
        }
        $vcard = $card->serialize();
        if (strlen($vcard) > VCardDocument::MAX_BYTES) {
            throw new ContactValidationException(['Die vCard ist größer als 10 MiB.']);
        }
        return $card->index() + ['vcard' => $vcard, 'vcard_sha256' => VCardDocument::sha256($vcard)];
    }

    private function assertLocalBook(string $bookId): void
    {
        $book = $this->contacts->book($bookId) ?? throw new ContactValidationException(['Kontaktbuch wurde nicht gefunden.']);
        if ($book['kind'] !== 'local') {
            throw new ContactConflictException('Externe Kontaktbücher (CardDAV) können hier nicht bearbeitet werden. Bitte den Kontakt unter „Kontakte“ bearbeiten bzw. anlegen.');
        }
        if ($book['archived_at'] !== null) {
            throw new ContactConflictException('Das Kontaktbuch ist archiviert.');
        }
    }

    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    private function transactional(callable $operation): mixed
    {
        $pdo = $this->contacts->pdo();
        if ($pdo->inTransaction()) {
            return $operation();
        }
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $operation();
            $pdo->commit();
            return $result;
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}
