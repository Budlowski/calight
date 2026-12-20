<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Contact\ContactValidationException;
use App\Http\AccessDeniedException;
use App\Security\ContactBookAccess;
use App\Security\RolePermissions;
use PDO;

/**
 * Einheitliche Geschäftspartnerauswahl in Vorgängen (Phase 4.3, Konzept 7.4 und 12.5).
 *
 * Die Auswahl ist Geschäftspartnerinformation, keine Kontaktverwaltung: berechtigt durch das
 * Schreibrecht des Vorgangs (Zweck), unabhängig vom Kontaktbuch und vom CardDAV-Zustand. Treffer
 * sind ausschließlich aktive Rollen nicht archivierter Kontakte mit Name, Nummer und Ort.
 * Ansprechpartner erscheinen nur mit Name und Funktion, Anschriften nur als Auswahlzeile.
 * Ob Neuanlage oder Rollenvergabe möglich ist, folgt aus den Kontaktrechten (contacts.*, Buchrecht).
 */
final readonly class ContactPickerService
{
    /** Zweck => [Rollentyp, erforderliches Recht des Vorgangs] */
    public const PURPOSES = [
        'offers' => ['customer', 'offers.write'],
        'orders' => ['customer', 'orders.write'],
        'workreports' => ['customer', 'workreports.write'],
        'daily' => ['customer', 'reports.write'],
        'purchases' => ['supplier', 'purchases.write'],
        'articles' => ['supplier', 'master_data.write'],
        // Rechnungsempfänger (Phase 5.2): Kundenrollen, nie automatisch Objektkontakte.
        'billings' => ['customer', 'billing.write'],
    ];

    private const LIMIT = 20;

    public function __construct(private PDO $pdo, private BusinessPartnerInfo $partners, private ContactBookAccess $access, private ContactService $contacts)
    {
    }

    /**
     * @param array<string,mixed> $actor
     * @return array{items:list<array<string,mixed>>,capabilities:array<string,bool>}
     */
    public function search(string $purpose, string $term, array $actor): array
    {
        [$type, $role] = $this->purpose($purpose, $actor);
        $table = $type === 'supplier' ? 'suppliers' : 'customers';
        $number = $type === 'supplier' ? 'supplier_number' : 'customer_number';
        $conditions = [BusinessPartnerInfo::activeRole('r', 'k')];
        $parameters = [];
        foreach (array_slice(preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6) as $index => $word) {
            $conditions[] = "(calight_fold(k.search_text) LIKE :term_{$index} ESCAPE '\\' OR calight_fold(COALESCE(r.{$number}, '')) LIKE :term_{$index} ESCAPE '\\')";
            $parameters['term_' . $index] = '%' . addcslashes(mb_strtolower($word, 'UTF-8'), '%_\\') . '%';
        }
        $statement = $this->pdo->prepare("SELECT r.id, COALESCE(r.{$number}, '') AS number, k.display_name, k.kind,
                COALESCE(k.primary_postal_code, '') AS postal_code, COALESCE(k.primary_city, '') AS city
            FROM {$table} r JOIN contacts k ON k.id = r.contact_id
            WHERE " . implode(' AND ', $conditions) . '
            ORDER BY k.sort_name COLLATE NOCASE, r.id LIMIT ' . self::LIMIT);
        $statement->execute($parameters);
        $items = array_map(static fn (array $row): array => [
            'id' => (string) $row['id'], 'number' => (string) $row['number'], 'name' => (string) $row['display_name'],
            'kind' => (string) $row['kind'], 'place' => trim($row['postal_code'] . ' ' . $row['city']),
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
        return ['items' => $items, 'capabilities' => $this->capabilities($role)];
    }

    /**
     * Geschäftspartner mit Ansprechpartnern und Anschriften für die Auswahl im Vorgang. Auch
     * beendete Rollen sind lesbar (bestehende Vorgänge), aber als inaktiv gekennzeichnet.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function partner(string $purpose, string $roleId, array $actor): array
    {
        [$type, $role] = $this->purpose($purpose, $actor);
        $partner = $this->partners->role($type, $roleId) ?? throw new ContactValidationException([($type === 'supplier' ? 'Lieferant' : 'Kunde') . ' wurde nicht gefunden.']);
        $addresses = $this->partners->addresses($partner['contact_id']);
        // Kunden: Rechnungsanschrift ohne Lieferadressen (Phase 5.2.1); nur Lieferadressen → bewusste Auswahl.
        $billingAddress = $type === 'customer' ? BusinessPartnerInfo::billingAddress($addresses) : null;
        $suggested = $billingAddress !== null ? $billingAddress['address'] : BusinessPartnerInfo::chooseAddress($addresses, '', ['work']);
        $bookId = $this->bookOf($partner['contact_id']);
        $capabilities = $this->capabilities($role);
        $canRelate = RolePermissions::allows($role, 'contacts.roles') && $bookId !== null && $this->access->canWrite($role, $bookId) && $partner['active'];
        // Externe (CardDAV-)Kontakte: Verknüpfen mit Leserecht, neue Personen nur in beschreibbaren Büchern.
        $canLink = $canRelate || (RolePermissions::allows($role, 'contacts.roles') && $bookId !== null && $partner['active']
            && $this->external($bookId) && $this->access->canRead($role, $bookId));
        return [
            'id' => $partner['id'], 'number' => $partner['number'], 'name' => $partner['name'], 'place' => $partner['city'],
            'active' => $partner['active'],
            'contactId' => $canLink ? $partner['contact_id'] : null,
            'persons' => $this->partners->persons($partner['contact_id']),
            'addresses' => array_map(static fn (array $address): array => [
                'key' => $address['key'], 'purpose' => $address['purpose'], 'label' => $address['label'], 'main' => $address['main'],
                'lines' => BusinessPartnerInfo::addressLines($address),
            ], $addresses),
            'suggestedAddress' => $suggested['key'] ?? '',
            'addressNotice' => ($billingAddress['status'] ?? '') === 'delivery_only'
                ? 'Beim Kontakt ist nur eine Lieferadresse hinterlegt. Bitte bewusst auswählen, ob sie verwendet werden soll.' : '',
            'capabilities' => $capabilities + ['createPerson' => $canRelate && $capabilities['create'], 'linkPerson' => $canLink],
        ];
    }

    /**
     * @param array<string,mixed> $actor
     * @return array{0:string,1:string} Rollentyp und Benutzerrolle
     */
    private function purpose(string $purpose, array $actor): array
    {
        $definition = self::PURPOSES[$purpose] ?? throw new ContactValidationException(['Unbekannter Auswahlzweck.']);
        $role = (string) ($actor['role'] ?? '');
        if (!RolePermissions::allows($role, $definition[1])) {
            throw new AccessDeniedException($definition[1]);
        }
        return [$definition[0], $role];
    }

    /** @return array{create:bool,assign:bool} */
    private function capabilities(string $role): array
    {
        $roles = RolePermissions::allows($role, 'contacts.roles');
        // Dasselbe Zielbuch und dieselbe Schreibprüfung wie die Anlage (ContactManagementService::create):
        // externes Standardbuch nur, solange es beschreibbar ist; sonst keine Schnellanlage.
        $book = $this->contacts->newContactBookId();
        return [
            'create' => $roles && RolePermissions::allows($role, 'contacts.write') && $book !== '' && $this->access->canWrite($role, $book),
            'assign' => $roles && RolePermissions::allows($role, 'contacts.read'),
        ];
    }

    private function external(string $bookId): bool
    {
        $statement = $this->pdo->prepare('SELECT kind FROM contact_books WHERE id = :id');
        $statement->execute(['id' => $bookId]);
        return $statement->fetchColumn() === 'carddav';
    }

    private function bookOf(string $contactId): ?string
    {
        $statement = $this->pdo->prepare('SELECT book_id FROM contacts WHERE id = :id');
        $statement->execute(['id' => $contactId]);
        $book = $statement->fetchColumn();
        return is_string($book) ? $book : null;
    }
}
