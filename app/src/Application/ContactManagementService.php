<?php

declare(strict_types=1);

namespace App\Application;

use App\Application\CardDav\CardDavContactWriter;
use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactRemoteException;
use App\Domain\Contact\ContactValidationException;
use App\Domain\Contact\VCardDocument;
use App\Http\AccessDeniedException;
use App\Infrastructure\Persistence\ContactRepository;
use App\Security\ContactBookAccess;
use App\Security\RolePermissions;
use App\Support\Clock;
use App\Support\ListQuery;
use App\Support\Uuid;

/**
 * Kontaktverwaltung der Oberfläche (docs/CONTACTS_CONCEPT.md, Abschnitte 7–9, 11, 12; Phase 4.2).
 *
 * Jede Methode prüft Rollenrecht UND Buchrecht des konkreten Kontakts (ContactBookAccess). Ohne
 * Leserecht verhält sich ein Kontakt wie nicht vorhanden. Fachlogik für vCards liegt in
 * ContactService/VCardDocument, für Rollen in BusinessRoleService; dieser Dienst verbindet sie
 * nur mit den Rechten des Benutzers und hält jede Aktion in einer Transaktion.
 *
 * Geschäftsvorgänge (Angebote, Aufträge, Rapporte, Bestellungen) lesen Kunden- und Lieferanten-
 * angaben weiterhin über BusinessPartnerInfo ohne Buchprüfung (Abschnitt 7.3); Monteure erhalten
 * hier keinen Zugriff, solange ihre Rolle kein contacts.read hat.
 *
 * Phase 4.4.3: Kontakte beschreibbarer CardDAV-Bücher werden über CardDavContactWriter direkt auf
 * dem Server geändert; der lokale Stand folgt erst nach bestätigtem Erfolg. Geschäftsrollen,
 * Beziehungen und Archivstatus bleiben reine Calight-Daten und gelangen nie in eine vCard.
 */
final readonly class ContactManagementService
{
    private const MAX_LIST_ENTRIES = 20;
    private const MAX_TEXT = 200;
    private const MAX_NOTE = 5000;

    public function __construct(
        private ContactRepository $repository,
        private ContactService $contacts,
        private BusinessRoleService $roles,
        private ContactBookAccess $access,
        private ?ContactPhotoService $photos = null,
        private ?CardDavContactWriter $remote = null,
    ) {
    }

    // ---------------------------------------------------------------------
    // Lesen
    // ---------------------------------------------------------------------

    /**
     * @param array<string,mixed> $parameters URL-Parameter (q, role, kind, book, status, sort, dir, page, per_page)
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function page(array $parameters, array $actor): array
    {
        $role = $this->requirePermission($actor, 'contacts.read');
        $query = ListQuery::fromArray($parameters, ContactRepository::SORTS, 'name', ContactRepository::FILTERS);
        $page = $this->repository->page($query, ContactBookAccess::condition($role), ContactBookAccess::condition($role, 'o.book_id')[0]);
        $page['items'] = array_map(static fn (array $row): array => [
            'id' => $row['id'], 'kind' => $row['kind'], 'displayName' => $row['display_name'], 'organization' => $row['organization'],
            'linkedOrganization' => $row['linked_organization'] ?? null,
            'email' => $row['primary_email'], 'phone' => $row['primary_phone'], 'postalCode' => $row['primary_postal_code'],
            'city' => $row['primary_city'], 'status' => $row['status'], 'updatedAt' => $row['updated_at'],
            'bookId' => $row['book_id'], 'bookName' => $row['book_name'], 'hasPhoto' => (int) $row['has_photo'] === 1,
            'customer' => $row['customer_id'] === null ? null : ['id' => $row['customer_id'], 'number' => $row['customer_number'],
                'state' => BusinessRoleService::state(['active' => $row['customer_active'], 'role_ended_at' => $row['customer_ended_at']])],
            'supplier' => $row['supplier_id'] === null ? null : ['id' => $row['supplier_id'], 'number' => $row['supplier_number'],
                'state' => BusinessRoleService::state(['active' => $row['supplier_active'], 'role_ended_at' => $row['supplier_ended_at']])],
        ], $page['items']);
        return $page;
    }

    /**
     * Kontakt-ID einer Kunden- bzw. Lieferantenrolle, sofern der Benutzer den Kontakt in der
     * Kontaktverwaltung lesen darf (Weiterleitung bisheriger Links); sonst null.
     *
     * @param array<string,mixed> $actor
     */
    public function contactForRole(string $type, string $roleId, array $actor): ?string
    {
        $role = (string) ($actor['role'] ?? '');
        if (!RolePermissions::allows($role, 'contacts.read')) {
            return null;
        }
        $table = $type === 'supplier' ? 'suppliers' : 'customers';
        $statement = $this->repository->pdo()->prepare("SELECT c.book_id, c.id FROM {$table} r JOIN contacts c ON c.id = r.contact_id WHERE r.id = :id");
        $statement->execute(['id' => $roleId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) && $this->access->canRead($role, (string) $row['book_id']) ? (string) $row['id'] : null;
    }

    /**
     * Kurzsuche zum Verknüpfen bestehender Kontakte (nur aktive, lesbare Kontakte).
     *
     * @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    public function search(string $term, ?string $kind, array $actor): array
    {
        $role = $this->requirePermission($actor, 'contacts.read');
        if ($kind !== null && !in_array($kind, [VCardDocument::KIND_INDIVIDUAL, VCardDocument::KIND_ORG], true)) {
            $kind = null;
        }
        return array_map(static fn (array $row): array => [
            'id' => $row['id'], 'kind' => $row['kind'], 'displayName' => $row['display_name'], 'organization' => $row['organization'],
            'city' => $row['primary_city'], 'email' => $row['primary_email'], 'phone' => $row['primary_phone'],
        ], $this->repository->search(mb_substr($term, 0, 100), $kind, ContactBookAccess::condition($role)));
    }

    /**
     * Lesbare Kontaktbücher für Filter, Anlage und Verschieben.
     *
     * @param array<string,mixed> $actor
     * @return list<array{id:string,name:string,kind:string,isDefault:bool,canWrite:bool,readOnlyReason:?string}>
     */
    public function books(array $actor): array
    {
        $role = $this->requirePermission($actor, 'contacts.read');
        $result = [];
        $default = $this->repository->newContactBookId();
        foreach ($this->repository->books() as $book) {
            if ($book['archived_at'] !== null || !$this->access->canRead($role, (string) $book['id'])) {
                continue;
            }
            $canWrite = RolePermissions::allows($role, 'contacts.write') && $this->access->canWrite($role, (string) $book['id']);
            $result[] = ['id' => (string) $book['id'], 'name' => (string) $book['name'], 'kind' => (string) $book['kind'],
                'isDefault' => $book['id'] === $default, 'canWrite' => $canWrite,
                'readOnlyReason' => $canWrite ? null : $this->readOnlyReason($book, $role)];
        }
        return $result;
    }

    /**
     * Detailansicht und Editorgrundlage eines Kontakts.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    /**
     * Vorgänge, in denen dieser Personenkontakt Ansprechpartner ist – nur Module mit Leserecht,
     * Aufträge zusätzlich nach OrderVisibility.
     *
     * @param array<string,mixed> $actor
     * @param array{offers:bool,orders:bool,purchases:bool} $allowed
     * @return array{offers:list<array<string,mixed>>,orders:list<array<string,mixed>>,purchaseOrders:list<array<string,mixed>>}
     */
    public function personProcesses(string $id, array $actor, array $allowed): array
    {
        $role = $this->requirePermission($actor, 'contacts.read');
        $contact = $this->contacts->readable($id, $role);
        $empty = ['offers' => [], 'orders' => [], 'purchaseOrders' => []];
        if ($contact['kind'] !== VCardDocument::KIND_INDIVIDUAL) {
            return $empty;
        }
        $result = $this->repository->personProcesses($id);
        if (!$allowed['offers']) {
            $result['offers'] = [];
        }
        if (!$allowed['purchases']) {
            $result['purchaseOrders'] = [];
        }
        if (!$allowed['orders']) {
            $result['orders'] = [];
        } else {
            $visible = \App\Infrastructure\Persistence\OrderVisibility::visibleIds($this->repository->pdo(), $actor, array_map(static fn (array $o): string => (string) $o['id'], $result['orders']));
            $result['orders'] = array_values(array_filter($result['orders'], static fn (array $o): bool => isset($visible[(string) $o['id']])));
        }
        return $result;
    }

    public function detail(string $id, array $actor): array
    {
        $role = $this->requirePermission($actor, 'contacts.read');
        $contact = $this->contacts->readable($id, $role);
        $card = VCardDocument::parse((string) $contact['vcard']);
        $book = $this->repository->book((string) $contact['book_id']) ?? [];
        $canWrite = $this->writable($contact, $role);
        $external = ($book['kind'] ?? 'local') === 'carddav';
        $canRoles = ($canWrite || $external) && RolePermissions::allows($role, 'contacts.roles');
        $writeBooks = array_filter($this->books($actor), static fn (array $b): bool => $b['canWrite'] && $b['id'] !== $contact['book_id']);
        $localTargets = array_filter($writeBooks, static fn (array $b): bool => $b['kind'] === 'local');
        $roles = $this->roles->rolesOf($id);
        $references = $this->repository->references($id);
        $referenced = array_sum($references) > 0;
        $canArchive = $external ? RolePermissions::allows($role, 'contacts.write') && $contact['status'] !== 'source_missing'
            && $this->access->hasWriteRight($role, (string) $contact['book_id']) : $canWrite;

        $relations = [];
        $hidden = 0;
        foreach ($this->repository->relationsOf($id) as $relation) {
            if (!$this->access->canRead($role, (string) $relation['other_book_id'])) {
                $hidden += $relation['ended_at'] === null ? 1 : 0;
                continue;
            }
            $other = ['id' => $relation['other_id'], 'kind' => $relation['other_kind'], 'displayName' => $relation['other_name'],
                'status' => $relation['other_status'], 'email' => $relation['other_email'], 'phone' => $relation['other_phone']];
            // Geschäftsrollen der Organisation eines Ansprechpartners (Vorauswahl der Schnellanlage).
            if ($relation['direction'] === 'contact_person_for' && $relation['ended_at'] === null) {
                $otherRoles = $this->roles->rolesOf((string) $relation['other_id']);
                $other += ['customer' => $this->roleSummary($otherRoles['customer'], 'customer_number'),
                    'supplier' => $this->roleSummary($otherRoles['supplier'], 'supplier_number')];
            }
            $relations[] = [
                'id' => $relation['id'], 'direction' => $relation['direction'], 'function' => $relation['function'],
                'primary' => (int) $relation['is_primary'] === 1, 'endedAt' => $relation['ended_at'], 'other' => $other,
            ];
        }

        return [
            'id' => $contact['id'], 'version' => (int) $contact['version'], 'status' => $contact['status'], 'kind' => $contact['kind'],
            'displayName' => $contact['display_name'], 'updatedAt' => $contact['updated_at'], 'createdAt' => $contact['created_at'],
            'book' => ['id' => $contact['book_id'], 'name' => (string) ($book['name'] ?? ''), 'kind' => (string) ($book['kind'] ?? 'local')],
            'remote' => $external ? $this->remoteInfo($id, $book) : null,
            'card' => $card->editable(),
            'communication' => $card->communication(),
            'hasThumbnail' => $this->repository->photo($id) !== null || $card->photoData() !== null,
            'customer' => $this->customerShape($roles['customer']),
            'supplier' => $this->supplierShape($roles['supplier']),
            'relations' => $relations, 'hiddenRelations' => $hidden,
            // Objektbezogene Rollen (Migration 0063) nur mit Leserecht für Objekte.
            'objects' => RolePermissions::allows($role, 'objects.read') ? (new ObjectContacts($this->repository->pdo()))->forContact($id) : null,
            'references' => $references,
            'permissions' => [
                'write' => $canWrite, 'roles' => $canRoles, 'archive' => $canArchive,
                // Extern → extern ist nicht vorgesehen (Folgeschritt); extern → lokal = Übernahme.
                'move' => $canWrite && ($external ? $localTargets !== [] : $writeBooks !== []),
                'takeOver' => $canWrite && $external && $localTargets !== [],
                'copy' => RolePermissions::allows($role, 'contacts.write') && array_filter($this->books($actor), static fn (array $b): bool => $b['canWrite']) !== [],
                'delete' => $canWrite && !$referenced,
                'serverDelete' => $external,
                'photo' => $canWrite && ContactPhotoService::available(),
                'remoteRefresh' => $external && RolePermissions::allows($role, 'contacts.write'),
                'readOnlyReason' => $canWrite || $contact['status'] === 'archived' ? null : $this->readOnlyReason($book, $role, (string) $contact['status']),
            ],
        ];
    }

    /**
     * Protokoll (knapp, ohne vCard-Inhalte).
     *
     * @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    public function events(string $id, array $actor): array
    {
        $role = $this->requirePermission($actor, 'contacts.read');
        $this->contacts->readable($id, $role);
        return array_map(static fn (array $row): array => ['type' => $row['event_type'], 'createdAt' => $row['created_at'],
            'user' => $row['user_name'], 'details' => json_decode((string) $row['details_json'], true) ?: []], $this->repository->events($id));
    }

    // ---------------------------------------------------------------------
    // Anlegen, Bearbeiten, Archivieren, Löschen, Verschieben
    // ---------------------------------------------------------------------

    /**
     * Neuer Kontakt. Optional direkt als Kunde/Lieferant führen (contacts.roles) und als
     * Ansprechpartner eines bestehenden Kontakts verknüpfen.
     *
     * @param array<string,mixed> $input card, book_id, customer_role, supplier_role, relate_to, relation_function, relation_primary
     * @param array<string,mixed> $actor
     */
    public function create(array $input, array $actor): string
    {
        $role = $this->requirePermission($actor, 'contacts.write');
        $userId = $this->userId($actor);
        $chosen = trim((string) ($input['book_id'] ?? ''));
        $bookId = $chosen !== '' ? $chosen : $this->repository->newContactBookId();
        if (!$this->access->canWrite($role, $bookId)) {
            if ($chosen === '' && $this->access->canRead($role, $bookId)) {
                // Standardbuch derzeit nicht beschreibbar: nie still in ein anderes Buch ausweichen.
                $default = $this->repository->book($bookId) ?? [];
                throw new ContactConflictException('Das Standardkontaktbuch „' . ($default['name'] ?? '') . '“ ist derzeit nicht beschreibbar ('
                    . rtrim((string) ($this->readOnlyReason($default, $role) ?? 'kein Schreibrecht'), '.') . '). '
                    . 'Bitte den Kontakt unter „Kontakte“ anlegen und dort ein anderes Kontaktbuch wählen.');
            }
            throw new AccessDeniedException('contacts.write');
        }
        $book = $this->repository->book($bookId) ?? throw new ContactValidationException(['Kontaktbuch wurde nicht gefunden.']);
        $data = $this->cardInput($input['card'] ?? null);
        $wantsCustomer = (bool) ($input['customer_role'] ?? false);
        $wantsSupplier = (bool) ($input['supplier_role'] ?? false);
        $relateTo = trim((string) ($input['relate_to'] ?? ''));
        if (($wantsCustomer || $wantsSupplier || $relateTo !== '') && !RolePermissions::allows($role, 'contacts.roles')) {
            throw new AccessDeniedException('contacts.roles');
        }
        if ($relateTo !== '') {
            // Vor jedem Serverzugriff prüfen, damit eine Ablehnung nichts extern anlegt.
            $target = $this->businessContact($relateTo, $role);
            if ($target['status'] !== 'active') {
                throw new ContactConflictException('Archivierte Kontakte können nicht neu verknüpft werden.');
            }
        }
        // Die vom Editor erzeugte ID macht wiederholte Anfragen (Doppelklick, erneutes Senden nach
        // Verbindungsabbruch) idempotent: Ein bereits angelegter Kontakt wird nicht erneut angelegt.
        $id = $this->clientId($input);
        $existing = $this->repository->find($id);
        if ($existing !== null && (string) $existing['book_id'] !== $bookId) {
            throw new ContactConflictException('Dieser Kontakt wurde bereits in einem anderen Kontaktbuch angelegt. Bitte neu laden.');
        }
        $complete = function () use ($id, $userId, $wantsCustomer, $wantsSupplier, $relateTo, $input): void {
            $current = $this->roles->rolesOf($id);
            if ($wantsCustomer && $current['customer'] === null) {
                $this->roles->assignCustomer($id, ['customer_number' => (string) ($input['customer_number'] ?? '')], $userId);
            }
            if ($wantsSupplier && $current['supplier'] === null) {
                $this->roles->assignSupplier($id, ['supplier_number' => (string) ($input['supplier_number'] ?? '')], $userId);
            }
            $relation = $relateTo === '' ? null : $this->repository->relationBetween($id, $relateTo);
            if ($relateTo !== '' && ($relation === null || $relation['ended_at'] !== null)) {
                $this->contacts->relate($id, $relateTo, $this->text((string) ($input['relation_function'] ?? ''), 'Funktion'),
                    $this->nextSortOrder($relateTo), (bool) ($input['relation_primary'] ?? false), $userId);
            }
        };

        if ($book['kind'] !== 'carddav') {
            $card = VCardDocument::create($id, (string) $data['kind']);
            $card->applyEditable($data);
            $this->transactional(function () use ($id, $bookId, $card, $userId, $complete): void {
                if ($this->repository->find($id) === null) {
                    $this->contacts->create($id, $bookId, $card, $userId);
                    $this->photos?->refresh($id, $card);
                }
                $complete();
            });
            return $id;
        }

        $remote = $this->remote ?? throw new ContactConflictException('Externe Kontaktbücher sind hier nur lesbar.');
        if ($existing === null) {
            $card = VCardDocument::create($id, (string) $data['kind'], (string) ($book['vcard_version'] ?? '') === '3.0' ? '3.0' : '4.0');
            $card->applyEditable($data);
            $remote->create($id, $book, $card, $userId);
        }
        // Rollen und Beziehungen getrennt vom Serverschritt: Scheitert dieser Teil, bleibt der
        // angelegte Kontakt bestehen; erneutes Speichern ergänzt nur das Fehlende.
        try {
            $this->transactional($complete);
        } catch (\Throwable $exception) {
            error_log('Calight Kontakte: Rollen/Beziehung nach CardDAV-Anlage nicht gespeichert (' . $id . '): ' . $exception::class);
            throw new ContactRemoteException('partial', 'Der Kontakt wurde auf dem Server angelegt, die Geschäftsrolle bzw. Verknüpfung aber nicht gespeichert. '
                . ($exception instanceof ContactValidationException || $exception instanceof ContactConflictException ? $exception->getMessage() . ' ' : '')
                . 'Bitte erneut speichern – der Kontakt wird dabei nicht doppelt angelegt.', $id);
        }
        return $id;
    }

    /**
     * Speichert den Editor. Die Version schützt vor parallelen Änderungen; unbekannte
     * vCard-Eigenschaften bleiben erhalten.
     *
     * @param array<string,mixed> $input card, version
     * @param array<string,mixed> $actor
     */
    public function update(string $id, array $input, array $actor): void
    {
        $role = $this->requirePermission($actor, 'contacts.write');
        $contact = $this->writableContact($id, $role);
        $version = $this->version($input);
        $data = $this->cardInput($input['card'] ?? null);
        if ($data['kind'] !== $contact['kind'] && $data['kind'] === VCardDocument::KIND_ORG && $this->hasActivePersonRelations($id)) {
            throw new ContactValidationException(['Der Kontakt ist Ansprechpartner eines anderen Kontakts und muss eine Person bleiben.']);
        }
        // Vorgänge verweisen auf Personen (Ansprechpartner in Angeboten, Aufträgen, Rapporten, Bestellungen).
        if ($data['kind'] !== $contact['kind'] && $data['kind'] === VCardDocument::KIND_ORG && $this->repository->references($id)['processes'] > 0) {
            throw new ContactValidationException(['Der Kontakt ist Ansprechpartner in Geschäftsvorgängen und muss eine Person bleiben.']);
        }
        if ((int) $contact['version'] !== $version) {
            throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
        $card = VCardDocument::parse((string) $contact['vcard']);
        $card->applyEditable($data);
        $this->save($contact, $card, $version, $actor);
    }

    /**
     * Speichert eine geänderte vCard: lokal mit Versionsprüfung, extern per If-Match direkt auf dem
     * Server (lokaler Stand erst nach bestätigtem Erfolg).
     *
     * @param array<string,mixed> $contact
     * @param array<string,mixed> $actor
     */
    private function save(array $contact, VCardDocument $card, int $version, array $actor): void
    {
        $id = (string) $contact['id'];
        if ($this->external($contact)) {
            ($this->remote ?? throw new ContactConflictException('Externe Kontaktbücher sind hier nur lesbar.'))
                ->update($contact, $card, $this->userId($actor));
            return;
        }
        $this->transactional(function () use ($id, $card, $version, $actor): void {
            $this->contacts->update($id, $card, $version, $this->userId($actor));
            $this->photos?->refresh($id, $card);
        });
    }

    /**
     * Archivieren beendet aktive Rollen (Nummern, Vorgänge und Dokumente bleiben unverändert);
     * Reaktivieren stellt nur den Kontakt wieder her, Rollen werden bewusst einzeln reaktiviert.
     *
     * @param array<string,mixed> $actor
     */
    public function setArchived(string $id, bool $archived, array $actor): void
    {
        $role = $this->requirePermission($actor, 'contacts.write');
        $contact = $this->contacts->readable($id, $role);
        if ($this->external($contact)) {
            // Archivieren ist eine lokale Calight-Angabe: internes Schreibrecht genügt, der Server
            // wird nicht verändert und muss nicht erreichbar sein.
            if (!$this->access->hasWriteRight($role, (string) $contact['book_id'])) {
                throw new AccessDeniedException('contacts.write');
            }
        } else {
            $this->writableContact($id, $role, true);
        }
        $userId = $this->userId($actor);
        $this->transactional(function () use ($id, $archived, $userId, $role): void {
            if ($archived) {
                $roles = $this->roles->rolesOf($id);
                if ((BusinessRoleService::state($roles['customer']) === 'active' || BusinessRoleService::state($roles['supplier']) === 'active')
                    && !RolePermissions::allows($role, 'contacts.roles')) {
                    throw new AccessDeniedException('contacts.roles');
                }
                $this->roles->endRolesOf($id, $userId);
            }
            $this->contacts->setArchived($id, $archived, $userId);
        });
    }

    /**
     * Physisches Löschen nur ohne Rollen, Beziehungen, Dokumentverknüpfungen und Übernahmenachweis.
     * Externe Kontakte werden auf dem CardDAV-Server gelöscht (If-Match), lokal erst danach.
     *
     * @param array<string,mixed> $actor
     */
    public function delete(string $id, int $version, array $actor): void
    {
        $role = $this->requirePermission($actor, 'contacts.write');
        $contact = $this->writableContact($id, $role, true);
        if ((int) $contact['version'] !== $version) {
            throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
        if ($this->external($contact)) {
            $this->assertDeletable($id, true);
            ($this->remote ?? throw new ContactConflictException('Externe Kontaktbücher sind hier nur lesbar.'))->delete($contact, $this->userId($actor));
            return;
        }
        $photoPath = null;
        $this->transactional(function () use ($id, &$photoPath): void {
            $this->assertDeletable($id, false);
            $photoPath = $this->repository->photo($id)['storage_path'] ?? null;
            $this->repository->delete($id);
        });
        if (is_string($photoPath)) {
            $this->photos?->discard($photoPath);
        }
    }

    private function assertDeletable(string $id, bool $external): void
    {
        $references = $this->repository->references($id);
        $reasons = array_filter([
            $references['roles'] > 0 ? 'Geschäftsrollen (Kunde/Lieferant)' : null,
            $references['relations'] > 0 ? 'Beziehungen zu anderen Kontakten' : null,
            $references['documents'] > 0 ? 'verknüpfte Dokumente' : null,
            $references['processes'] > 0 ? 'Ansprechpartner in Geschäftsvorgängen' : null,
            $references['objects'] > 0 ? 'Ansprechpartner von Objekten' : null,
            $references['migrated'] > 0 ? 'Übernahmenachweis aus den bisherigen Kunden- und Lieferantendaten' : null,
        ]);
        if ($reasons !== []) {
            throw new ContactConflictException('Der Kontakt kann nicht gelöscht werden (' . implode(', ', $reasons) . '). Bitte stattdessen archivieren'
                . ($external ? ' oder in ein lokales Kontaktbuch übernehmen' : '') . '.');
        }
    }

    /**
     * Verschiebt einen Kontakt. ID, UID, Rollen, Beziehungen und Dokumentverknüpfungen bleiben
     * unverändert; Schreibrecht in beiden Büchern erforderlich.
     *  - lokal → lokal: nur das Buch wechselt;
     *  - lokal → CardDAV: Anlage auf dem Server, danach lokale Umstellung (sonst Rücknahme);
     *  - CardDAV → lokal: Übernahme, danach Löschung auf dem Server (Rückgabe: Hinweis bei unklarem Ausgang);
     *  - CardDAV → CardDAV: nicht unterstützt (Folgeschritt).
     *
     * @param array<string,mixed> $actor
     */
    public function move(string $id, string $bookId, int $version, array $actor): ?string
    {
        $role = $this->requirePermission($actor, 'contacts.write');
        $contact = $this->writableContact($id, $role, true);
        if ((int) $contact['version'] !== $version) {
            throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
        if ($bookId === (string) $contact['book_id']) {
            return null;
        }
        if (!$this->access->canWrite($role, $bookId)) {
            throw new AccessDeniedException('contacts.write');
        }
        $target = $this->repository->book($bookId) ?? throw new ContactValidationException(['Kontaktbuch wurde nicht gefunden.']);
        $sourceExternal = $this->external($contact);
        $targetExternal = $target['kind'] === 'carddav';
        if ($sourceExternal || $targetExternal) {
            $remote = $this->remote ?? throw new ContactConflictException('Externe Kontaktbücher sind hier nur lesbar.');
            if ($sourceExternal && $targetExternal) {
                throw new ContactConflictException('Verschieben zwischen zwei externen Kontaktbüchern ist noch nicht möglich. Bitte den Kontakt zuerst in ein lokales Kontaktbuch übernehmen.');
            }
            if ($targetExternal) {
                $remote->publish($contact, $target, $this->userId($actor));
                return null;
            }
            return $remote->takeOver($contact, $target, $this->userId($actor));
        }
        $this->transactional(function () use ($id, $bookId, $contact, $actor): void {
            $now = Clock::now();
            $this->repository->moveContact($id, $bookId, $now);
            $this->repository->insertEvent(Uuid::v4(), $id, $bookId, 'moved_book', ['from' => $contact['book_id'], 'to' => $bookId], $this->userId($actor), $now);
        });
        return null;
    }

    /**
     * Kopiert die Kontaktdaten (vCard) in ein anderes Buch: neue Kontakt-ID und UID, ohne Rollen,
     * Beziehungen, Dokumente und Verlauf. Der ursprüngliche Kontakt – auch auf dem Server – bleibt
     * unverändert. In ein externes Buch wird die Kopie direkt auf dem Server angelegt.
     *
     * @param array<string,mixed> $actor
     */
    public function copy(string $id, string $bookId, array $actor): string
    {
        $role = $this->requirePermission($actor, 'contacts.write');
        $contact = $this->contacts->readable($id, $role);
        if (!$this->access->canWrite($role, $bookId)) {
            throw new AccessDeniedException('contacts.write');
        }
        $target = $this->repository->book($bookId) ?? throw new ContactValidationException(['Kontaktbuch wurde nicht gefunden.']);
        $copyId = Uuid::v4();
        $card = VCardDocument::parse((string) $contact['vcard'])->copyFor($copyId);
        $userId = $this->userId($actor);
        if ($target['kind'] === 'carddav') {
            if ((string) ($target['vcard_version'] ?? '') === '3.0' && $card->version() !== '3.0') {
                $card = $card->convertedTo('3.0');
            }
            ($this->remote ?? throw new ContactConflictException('Externe Kontaktbücher sind hier nur lesbar.'))
                ->create($copyId, $target, $card, $userId, ['copied_from' => $id]);
            return $copyId;
        }
        $this->transactional(function () use ($copyId, $bookId, $card, $userId, $id): void {
            $this->contacts->create($copyId, $bookId, $card, $userId, 'active', 'created', ['copied_from' => $id]);
            $this->photos?->refresh($copyId, $card);
        });
        return $copyId;
    }

    /**
     * Lädt den aktuellen Serverstand eines externen Kontakts (nach Konflikt oder unklarem Ausgang).
     *
     * @param array<string,mixed> $actor
     * @return string updated|restored|removed|missing|failed|unchanged
     */
    public function refresh(string $id, array $actor): string
    {
        $role = $this->requirePermission($actor, 'contacts.read');
        $contact = $this->contacts->readable($id, $role);
        if (!$this->external($contact)) {
            return 'unchanged';
        }
        return ($this->remote ?? throw new ContactConflictException('Externe Kontaktbücher sind hier nur lesbar.'))->refresh($id, $this->userId($actor));
    }

    // ---------------------------------------------------------------------
    // Fotos
    // ---------------------------------------------------------------------

    /** @param array<string,mixed> $actor */
    public function setPhoto(string $id, string $bytes, int $version, array $actor): void
    {
        $role = $this->requirePermission($actor, 'contacts.write');
        $contact = $this->writableContact($id, $role);
        if ((int) $contact['version'] !== $version) {
            throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
        $photos = $this->photos ?? throw new ContactValidationException(['Fotos sind nicht verfügbar.']);
        $jpeg = $photos->prepareUpload($bytes);
        $card = VCardDocument::parse((string) $contact['vcard']);
        $card->setPhoto($jpeg);
        $this->save($contact, $card, $version, $actor);
    }

    /** @param array<string,mixed> $actor */
    public function removePhoto(string $id, int $version, array $actor): void
    {
        $role = $this->requirePermission($actor, 'contacts.write');
        $contact = $this->writableContact($id, $role);
        if ((int) $contact['version'] !== $version) {
            throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
        $card = VCardDocument::parse((string) $contact['vcard']);
        $card->removePhoto();
        $this->save($contact, $card, $version, $actor);
    }

    /** @param array<string,mixed> $actor */
    public function thumbnail(string $id, array $actor): ?string
    {
        $role = $this->requirePermission($actor, 'contacts.read');
        $contact = $this->contacts->readable($id, $role);
        if ($this->photos === null) {
            return null;
        }
        $existing = $this->photos->thumbnail($id);
        if ($existing !== null) {
            return $existing;
        }
        try {
            return $this->transactional(fn (): ?string => $this->photos?->thumbnail($id, VCardDocument::parse((string) $contact['vcard'])));
        } catch (\Throwable) {
            return null;
        }
    }

    // ---------------------------------------------------------------------
    // Geschäftsrollen
    // ---------------------------------------------------------------------

    /**
     * @param string $type customer|supplier
     * @param string $action assign|update|end|reactivate
     * @param array<string,mixed> $input
     * @param array<string,mixed> $actor
     */
    public function role(string $id, string $type, string $action, array $input, array $actor): void
    {
        $role = $this->requirePermission($actor, 'contacts.roles');
        $this->businessContact($id, $role);
        $userId = $this->userId($actor);
        $this->transactional(function () use ($id, $type, $action, $input, $userId): void {
            $current = $this->roles->rolesOf($id)[$type === 'supplier' ? 'supplier' : 'customer'];
            if ($action !== 'assign' && $current === null) {
                throw new ContactValidationException(['Der Kontakt hat diese Rolle nicht.']);
            }
            $roleId = (string) ($current['id'] ?? '');
            match ($type . ':' . $action) {
                'customer:assign' => $this->roles->assignCustomer($id, [
                    'customer_number' => $this->text((string) ($input['customer_number'] ?? ''), 'Kundennummer', 100),
                    'vat_id' => $this->text((string) ($input['vat_id'] ?? ''), 'Umsatzsteuer-ID', 50),
                    'notes' => $this->text((string) ($input['notes'] ?? ''), 'Notiz', self::MAX_NOTE),
                    'confirm_number_reuse' => ($input['confirm_number_reuse'] ?? false) === true], $userId),
                'supplier:assign' => $this->roles->assignSupplier($id, [
                    'supplier_number' => $this->text((string) ($input['supplier_number'] ?? ''), 'Lieferantennummer', 100),
                    'customer_number' => $this->text((string) ($input['customer_number'] ?? ''), 'Kundennummer beim Lieferanten', 100),
                    'order_recipient' => $this->text((string) ($input['order_recipient'] ?? ''), 'Bestell-Empfängerzusatz'),
                    'confirm_number_reuse' => ($input['confirm_number_reuse'] ?? false) === true], $userId),
                // RC-008: Kunden- bzw. Lieferantennummer nur ändern, wenn das Feld mitgesendet wird.
                'customer:update' => $this->roles->updateCustomerRole($roleId, $this->text((string) ($input['vat_id'] ?? ''), 'Umsatzsteuer-ID', 50),
                    $this->text((string) ($input['notes'] ?? ''), 'Notiz', self::MAX_NOTE), $userId,
                    array_key_exists('customer_number', $input) ? $this->text((string) $input['customer_number'], 'Kundennummer', 100) : null,
                    ($input['confirm_number_reuse'] ?? false) === true),
                'supplier:update' => $this->roles->updateSupplierRole($roleId, $this->text((string) ($input['customer_number'] ?? ''), 'Kundennummer beim Lieferanten', 100),
                    $this->text((string) ($input['order_recipient'] ?? ''), 'Bestell-Empfängerzusatz'), $userId,
                    array_key_exists('supplier_number', $input) ? $this->text((string) $input['supplier_number'], 'Lieferantennummer', 100) : null,
                    ($input['confirm_number_reuse'] ?? false) === true),
                'customer:end' => $this->roles->endCustomer($roleId, $userId),
                'supplier:end' => $this->roles->endSupplier($roleId, $userId),
                'customer:reactivate' => $this->roles->reactivateCustomer($roleId, $userId),
                'supplier:reactivate' => $this->roles->reactivateSupplier($roleId, $userId),
                default => throw new ContactValidationException(['Unbekannte Rollenaktion.']),
            };
            // Lokale Zusatzangaben (Migration 0062) bei Vergabe und Änderung; nur mitgesendete Felder.
            if (in_array($action, ['assign', 'update'], true) && ($extras = $this->roleExtras($type, $input)) !== null) {
                $target = $this->roles->rolesOf($id)[$type === 'supplier' ? 'supplier' : 'customer'];
                if ($target !== null) {
                    $current = $type === 'supplier'
                        ? ['order_email' => (string) ($target['order_email'] ?? ''), 'notes' => (string) ($target['notes'] ?? '')]
                        : ['invoice_email' => (string) ($target['invoice_email'] ?? ''), 'our_supplier_number' => (string) ($target['our_supplier_number'] ?? '')];
                    if (array_merge($current, $extras) !== $current) {
                        $this->roles->updateRoleExtras($type === 'supplier' ? 'supplier' : 'customer', (string) $target['id'], array_merge($current, $extras), $userId);
                    }
                }
            }
        });
    }

    /**
     * Mitgesendete lokale Rollenfelder prüfen; null, wenn keines enthalten ist.
     *
     * @param array<string,mixed> $input
     * @return array<string,string>|null
     */
    private function roleExtras(string $type, array $input): ?array
    {
        $fields = $type === 'supplier'
            ? ['order_email' => ['Bestell-E-Mail', 200], 'supplier_notes' => ['Interne Notiz', self::MAX_NOTE]]
            : ['invoice_email' => ['Rechnungs-E-Mail', 200], 'our_supplier_number' => ['Unsere Lieferantennummer beim Kunden', 100]];
        $result = [];
        foreach ($fields as $key => [$label, $max]) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $this->text((string) $input[$key], $label, $max);
            if (str_ends_with($key, '_email') && $value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                throw new ContactValidationException(['Ungültige ' . $label . ': ' . $value]);
            }
            $result[$key === 'supplier_notes' ? 'notes' : $key] = $value;
        }
        return $result === [] ? null : $result;
    }

    // ---------------------------------------------------------------------
    // Beziehungen
    // ---------------------------------------------------------------------

    /**
     * Verknüpft einen bestehenden Kontakt: entweder als Ansprechpartner dieses Kontakts
     * (person_id) oder diesen Kontakt (Person) als Ansprechpartner eines anderen (target_id).
     * Leserecht auf beide Kontakte, Schreibrecht auf den bearbeiteten Kontakt.
     *
     * @param array<string,mixed> $input person_id | target_id, function, primary
     * @param array<string,mixed> $actor
     */
    public function relate(string $id, array $input, array $actor): string
    {
        $role = $this->requirePermission($actor, 'contacts.roles');
        $this->businessContact($id, $role);
        $personId = trim((string) ($input['person_id'] ?? ''));
        $targetId = trim((string) ($input['target_id'] ?? ''));
        if (($personId === '') === ($targetId === '')) {
            throw new ContactValidationException(['Bitte genau einen Kontakt zum Verknüpfen auswählen.']);
        }
        [$person, $target] = $personId !== '' ? [$personId, $id] : [$id, $targetId];
        $other = $this->contacts->readable($personId !== '' ? $personId : $targetId, $role);
        if ($other['status'] !== 'active') {
            throw new ContactConflictException('Archivierte Kontakte können nicht neu verknüpft werden.');
        }
        $function = $this->text((string) ($input['function'] ?? ''), 'Funktion');
        $existing = $this->repository->relationBetween($person, $target);
        $sortOrder = $existing !== null && $existing['ended_at'] === null ? (int) $existing['sort_order'] : $this->nextSortOrder($target);
        return $this->transactional(fn (): string => $this->contacts->relate($person, $target, $function, $sortOrder,
            (bool) ($input['primary'] ?? false), $this->userId($actor)));
    }

    /**
     * Funktion bzw. Hauptansprechpartner ändern oder Beziehung beenden (Kontakte bleiben).
     *
     * @param array<string,mixed> $input function, primary, ended
     * @param array<string,mixed> $actor
     */
    public function updateRelation(string $id, string $relationId, array $input, array $actor): void
    {
        $role = $this->requirePermission($actor, 'contacts.roles');
        $this->businessContact($id, $role);
        $relation = $this->repository->relation($relationId);
        if ($relation === null || ($relation['person_contact_id'] !== $id && $relation['target_contact_id'] !== $id)) {
            throw new ContactValidationException(['Beziehung wurde nicht gefunden.']);
        }
        // Beendete Beziehungen bleiben nachvollziehbar; erneutes Verknüpfen nur bewusst über relate().
        if ($relation['ended_at'] !== null && !(bool) ($input['ended'] ?? false)) {
            throw new ContactConflictException('Die Beziehung ist beendet. Bitte den Kontakt bei Bedarf neu verknüpfen.');
        }
        $otherId = $relation['person_contact_id'] === $id ? (string) $relation['target_contact_id'] : (string) $relation['person_contact_id'];
        $this->contacts->readable($otherId, $role);
        $userId = $this->userId($actor);
        if ((bool) ($input['ended'] ?? false)) {
            $this->transactional(fn () => $this->contacts->endRelation($relationId, (string) $relation['target_contact_id'], $userId));
            return;
        }
        $this->transactional(fn (): string => $this->contacts->relate((string) $relation['person_contact_id'], (string) $relation['target_contact_id'],
            $this->text((string) ($input['function'] ?? $relation['function']), 'Funktion'), (int) $relation['sort_order'],
            (bool) ($input['primary'] ?? ((int) $relation['is_primary'] === 1)), $userId));
    }

    // ---------------------------------------------------------------------

    /**
     * Prüft und normalisiert die Editorangaben (Längen, Listenumfang, Kontaktart).
     *
     * @return array<string,mixed>
     */
    private function cardInput(mixed $card): array
    {
        if (!is_array($card)) {
            throw new ContactValidationException(['Kontaktangaben fehlen.']);
        }
        $kind = (string) ($card['kind'] ?? '');
        if (!in_array($kind, [VCardDocument::KIND_INDIVIDUAL, VCardDocument::KIND_ORG], true)) {
            throw new ContactValidationException(['Bitte Person oder Organisation wählen.']);
        }
        $result = ['kind' => $kind];
        foreach (['formatted_name' => 'Anzeigename', 'prefix' => 'Anrede', 'given_name' => 'Vorname', 'family_name' => 'Nachname',
            'organization' => 'Organisation', 'title' => 'Funktion/Titel'] as $key => $label) {
            $result[$key] = $this->text((string) ($card[$key] ?? ''), $label);
        }
        // Abteilung (zweite ORG-Komponente) nur übernehmen, wenn der Editor sie mitsendet.
        if (array_key_exists('department', $card)) {
            $result['department'] = $this->text((string) $card['department'], 'Abteilung');
        }
        $result['note'] = $this->text((string) ($card['note'] ?? ''), 'Notiz', self::MAX_NOTE);
        foreach (['emails', 'phones', 'websites', 'addresses', 'categories'] as $list) {
            $rows = $card[$list] ?? [];
            if (!is_array($rows) || count($rows) > self::MAX_LIST_ENTRIES) {
                throw new ContactValidationException(['Zu viele oder ungültige Einträge (höchstens ' . self::MAX_LIST_ENTRIES . ' je Liste).']);
            }
            $result[$list] = array_values(array_map(function (mixed $row) use ($list): mixed {
                if ($list === 'categories') {
                    return $this->text(is_scalar($row) ? (string) $row : '', 'Kategorie', 100);
                }
                if (!is_array($row)) {
                    throw new ContactValidationException(['Ungültige Listenangabe.']);
                }
                foreach ($row as $key => $value) {
                    if (is_string($value)) {
                        $row[$key] = $this->text($value, 'Eingabe');
                    }
                }
                return $row;
            }, $rows));
        }
        return $result;
    }

    private function text(string $value, string $label, int $max = self::MAX_TEXT): string
    {
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            throw new ContactValidationException([$label . ' ist zu lang (höchstens ' . $max . ' Zeichen).']);
        }
        return $value;
    }

    /** @param array<string,mixed> $input */
    private function version(array $input): int
    {
        $version = filter_var($input['version'] ?? null, FILTER_VALIDATE_INT);
        if ($version === false || $version < 1) {
            throw new ContactValidationException(['Die Kontaktversion fehlt. Bitte neu laden.']);
        }
        return $version;
    }

    /**
     * Kontakt mit Lese- und Schreibrecht; archivierte Kontakte sind nur für Archiv-, Rollen-,
     * Lösch- und Verschiebeaktionen ($allowArchived) zugänglich.
     *
     * @return array<string,mixed>
     */
    private function writableContact(string $id, string $role, bool $allowArchived = false): array
    {
        $contact = $this->contacts->readable($id, $role);
        if (!$this->writable($contact, $role)) {
            throw new AccessDeniedException('contacts.write');
        }
        if (!$allowArchived && $contact['status'] === 'archived') {
            throw new ContactConflictException('Archivierte Kontakte werden nicht bearbeitet. Bitte zuerst reaktivieren.');
        }
        return $contact;
    }

    /**
     * Kontakt für Geschäftsrollen und Beziehungen (Calight-Daten, nicht die vCard): lokale Bücher
     * verlangen das Schreibrecht wie bisher; bei externen CardDAV-Büchern genügt das Leserecht
     * (CONTACTS_CONCEPT 7.4, Phase 4.4.2), unabhängig vom Serverzustand (Phase 4.4.3).
     *
     * @return array<string,mixed>
     */
    private function businessContact(string $id, string $role): array
    {
        $contact = $this->contacts->readable($id, $role);
        if ($this->writable($contact, $role) || $this->external($contact)) {
            return $contact;
        }
        throw new AccessDeniedException('contacts.write');
    }

    /** Kontakt eines externen (CardDAV-)Buchs; Lesbarkeit ist bereits geprüft. @param array<string,mixed> $contact */
    private function external(array $contact): bool
    {
        return ($this->repository->book((string) $contact['book_id'])['kind'] ?? 'local') === 'carddav';
    }

    /** @param array<string,mixed> $contact */
    private function writable(array $contact, string $role): bool
    {
        return RolePermissions::allows($role, 'contacts.write') && $contact['status'] !== 'source_missing'
            && $this->access->canWrite($role, (string) $contact['book_id']);
    }

    /**
     * Herkunft und Abgleichstand eines externen Kontakts (ohne Server-URL und Zugangsdaten).
     *
     * @param array<string,mixed> $book
     * @return array<string,mixed>
     */
    private function remoteInfo(string $contactId, array $book): array
    {
        $statement = $this->repository->pdo()->prepare('SELECT r.last_seen_at, r.issue, c.name AS connection_name FROM contact_remote r
            JOIN contact_books b ON b.id = r.book_id LEFT JOIN carddav_connections c ON c.id = b.connection_id WHERE r.contact_id = :id');
        $statement->execute(['id' => $contactId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC) ?: [];
        return [
            'connectionName' => (string) ($row['connection_name'] ?? ''), 'remoteName' => (string) ($book['remote_name'] ?? ''),
            'lastSeenAt' => $row['last_seen_at'] ?? null, 'issue' => (string) ($row['issue'] ?? ''),
            'lastSyncSuccessAt' => $book['last_sync_success_at'] ?? null, 'bookPaused' => ($book['paused_at'] ?? null) !== null,
        ];
    }

    /** Vom Editor erzeugte Kontakt-ID (UUID) oder eine neue. @param array<string,mixed> $input */
    private function clientId(array $input): string
    {
        $id = strtolower(trim((string) ($input['client_id'] ?? '')));
        if ($id === '') {
            return Uuid::v4();
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id) !== 1) {
            throw new ContactValidationException(['Ungültige Kennung des neuen Kontakts. Bitte die Seite neu laden.']);
        }
        return $id;
    }

    /**
     * Verständlicher Grund, warum ein Buch bzw. Kontakt nicht bearbeitet werden kann (ohne Technik).
     *
     * @param array<string,mixed> $book
     */
    private function readOnlyReason(array $book, string $role, string $status = 'active'): ?string
    {
        if ($status === 'source_missing') {
            return 'Der Kontakt fehlt auf dem CardDAV-Server.';
        }
        if (!RolePermissions::allows($role, 'contacts.write') || !$this->access->hasWriteRight($role, (string) ($book['id'] ?? ''))) {
            if (($book['kind'] ?? 'local') === 'carddav' && (int) ($book['write_enabled'] ?? 0) !== 1) {
                return 'Schreiben auf dem Server ist für dieses Kontaktbuch nicht freigegeben.';
            }
            return 'Ihre Rolle hat für dieses Kontaktbuch nur Leserecht.';
        }
        return $this->access->externalBlocker((string) $book['id']);
    }

    private function hasActivePersonRelations(string $id): bool
    {
        foreach ($this->repository->relationsOf($id) as $relation) {
            if ($relation['direction'] === 'contact_person_for' && $relation['ended_at'] === null) {
                return true;
            }
        }
        return false;
    }

    private function nextSortOrder(string $targetId): int
    {
        $max = -1;
        foreach ($this->contacts->activeRelationsFor($targetId) as $relation) {
            $max = max($max, (int) $relation['sort_order']);
        }
        return $max + 1;
    }

    /** @param array<string,mixed>|null $role @return array{id:string,number:?string,state:string}|null */
    private function roleSummary(?array $role, string $numberColumn): ?array
    {
        return $role === null ? null : ['id' => (string) $role['id'], 'number' => $role[$numberColumn], 'state' => BusinessRoleService::state($role)];
    }

    /** @param array<string,mixed>|null $role @return array<string,mixed>|null */
    private function customerShape(?array $role): ?array
    {
        return $role === null ? null : ['id' => $role['id'], 'number' => $role['customer_number'], 'state' => BusinessRoleService::state($role),
            'endedAt' => $role['role_ended_at'], 'vatId' => (string) $role['vat_id'], 'notes' => (string) $role['notes'],
            'invoiceEmail' => (string) ($role['invoice_email'] ?? ''), 'ourSupplierNumber' => (string) ($role['our_supplier_number'] ?? '')];
    }

    /** @param array<string,mixed>|null $role @return array<string,mixed>|null */
    private function supplierShape(?array $role): ?array
    {
        return $role === null ? null : ['id' => $role['id'], 'number' => $role['supplier_number'], 'state' => BusinessRoleService::state($role),
            'endedAt' => $role['role_ended_at'], 'customerNumber' => (string) $role['customer_number'], 'orderRecipient' => (string) $role['order_recipient'],
            'orderEmail' => (string) ($role['order_email'] ?? ''), 'notes' => (string) ($role['notes'] ?? '')];
    }

    /** @param array<string,mixed> $actor */
    private function requirePermission(array $actor, string $permission): string
    {
        $role = (string) ($actor['role'] ?? '');
        if (!RolePermissions::allows($role, $permission)) {
            throw new AccessDeniedException($permission);
        }
        return $role;
    }

    /** @param array<string,mixed> $actor */
    private function userId(array $actor): ?string
    {
        $id = (string) ($actor['id'] ?? '');
        return $id === '' ? null : $id;
    }

    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    private function transactional(callable $operation): mixed
    {
        $pdo = $this->repository->pdo();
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
