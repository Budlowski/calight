<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Contact\ContactValidationException;
use App\Domain\Contact\VCardDocument;
use App\Domain\Customer\CustomerProjectValidationException;
use App\Security\ContactBookAccess;
use App\Security\RolePermissions;
use App\Support\Uuid;
use PDO;

/**
 * Objektbezogene Ansprechpartner (Migration 0063, Konzept Abschnitt 30).
 *
 * Einem Objekt werden bestehende Kontakte (Personen oder Organisationen) mit einer objekt-
 * bezogenen Rolle zugeordnet. Die Zuordnung ist rein lokal: Kontaktdaten werden nicht kopiert und
 * nie in vCards geschrieben; Kunden- und Lieferantenrollen bleiben unberührt. Der kaufmännische
 * Kundenbezug eines Objekts ergibt sich weiterhin ausschließlich aus Angeboten und Aufträgen.
 *
 * Lesen ist Objektinformation (wie die Geschäftspartnerinformation in Vorgängen): Name, Rolle und
 * geschäftliche Kommunikationsdaten unabhängig vom Kontaktbuch; der Link zur Kontaktansicht nur mit
 * Leserecht im Buch. Neue Zuordnungen verlangen zusätzlich contacts.read und Leserecht im Buch und
 * sind nur für aktive Kontakte möglich; bestehende Zuordnungen archivierter oder extern fehlender
 * Kontakte bleiben erhalten und werden gekennzeichnet.
 */
final readonly class ProjectContacts
{
    /** Objektbezogene Rollen (Datenbankwert => Bezeichnung); „custom“ mit freier Bezeichnung. */
    public const ROLE_LABELS = [
        'owner' => 'Eigentümer', 'operator' => 'Betreiber', 'client' => 'Bauherr', 'site_management' => 'Bauleitung',
        'project_management' => 'Projektleitung', 'technical_management' => 'Technische Leitung',
        'technical_contact' => 'Technischer Ansprechpartner', 'property_management' => 'Hausverwaltung',
        'caretaker' => 'Hausmeister', 'facility_management' => 'Facility Management', 'planner' => 'Fachplaner',
        'electrical_planner' => 'Elektroplaner', 'electrical_contractor' => 'Elektroinstallateur',
        'onsite_contact' => 'Ansprechpartner vor Ort', 'other' => 'Sonstige', 'custom' => 'Eigene Bezeichnung',
    ];

    /**
     * Rollen alphabetisch für Auswahllisten; „Sonstige“ und „Eigene Bezeichnung“ stehen am Ende.
     *
     * @return array<string,string>
     */
    public static function sortedRoleLabels(): array
    {
        $roles = array_diff_key(self::ROLE_LABELS, ['other' => true, 'custom' => true]);
        uasort($roles, static fn (string $a, string $b): int => strnatcasecmp(strtr($a, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U', 'ß' => 'ss']), strtr($b, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U', 'ß' => 'ss'])));
        return $roles + ['other' => self::ROLE_LABELS['other'], 'custom' => self::ROLE_LABELS['custom']];
    }

    private const MAX_ROWS = 100;

    public function __construct(private PDO $pdo)
    {
    }

    public static function roleLabel(string $role, string $customLabel): string
    {
        return $role === 'custom' ? $customLabel : (self::ROLE_LABELS[$role] ?? $role);
    }

    /**
     * Zuordnungen eines Objekts, Hauptansprechpartner zuerst. Kommunikationsdaten stammen aus der
     * aktuellen vCard (keine Kopie). Mit $actor wird je Zeile angegeben, ob die Kontaktansicht
     * geöffnet werden darf.
     *
     * @param array<string,mixed>|null $actor
     * @return list<array<string,mixed>>
     */
    public function forProject(string $projectId, ?array $actor = null, ?ContactBookAccess $access = null, bool $businessOnly = false): array
    {
        $statement = $this->pdo->prepare('SELECT pc.*, c.display_name, c.organization, c.kind, c.status AS contact_status, c.book_id, c.vcard,
            EXISTS (SELECT 1 FROM contact_photos ph WHERE ph.contact_id = c.id) AS has_photo
            FROM project_contacts pc JOIN contacts c ON c.id = pc.contact_id
            WHERE pc.project_id = :id ORDER BY pc.is_primary DESC, pc.sort_order, c.sort_name COLLATE NOCASE, pc.id');
        $statement->execute(['id' => $projectId]);
        $role = (string) ($actor['role'] ?? '');
        $readable = [];
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $book = (string) $row['book_id'];
            if ($access !== null && !array_key_exists($book, $readable)) {
                $readable[$book] = RolePermissions::allows($role, 'contacts.read') && $access->canRead($role, $book);
            }
            $card = self::document((string) $row['vcard']);
            $result[] = [
                'id' => (string) $row['id'], 'contactId' => (string) $row['contact_id'], 'name' => (string) $row['display_name'],
                'organization' => $row['kind'] === VCardDocument::KIND_INDIVIDUAL ? (string) $row['organization'] : '',
                'kind' => (string) $row['kind'], 'role' => (string) $row['role'], 'roleLabel' => (string) $row['role_label'],
                'roleName' => self::roleLabel((string) $row['role'], (string) $row['role_label']), 'note' => (string) $row['note'],
                'primary' => (int) $row['is_primary'] === 1, 'contactStatus' => (string) $row['contact_status'],
                ...BusinessPartnerInfo::communication($card, $businessOnly),
                'canOpen' => $readable[$book] ?? false, 'hasPhoto' => (int) $row['has_photo'] === 1,
            ];
        }
        return $result;
    }

    /**
     * Objekte eines Kontakts (Kontaktdetailseite), je Objekt mit allen Rollen.
     *
     * @return list<array{id:string,number:?string,name:string,city:string,status:string,roles:list<string>,primary:bool}>
     */
    public function forContact(string $contactId): array
    {
        $statement = $this->pdo->prepare('SELECT p.id, p.project_number, p.name, p.site_city, p.status, pc.role, pc.role_label, pc.is_primary
            FROM project_contacts pc JOIN projects p ON p.id = pc.project_id
            WHERE pc.contact_id = :id ORDER BY p.status, p.name COLLATE NOCASE, p.id, pc.sort_order');
        $statement->execute(['id' => $contactId]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (string) $row['id'];
            $result[$id] ??= ['id' => $id, 'number' => $row['project_number'], 'name' => (string) $row['name'],
                'city' => (string) $row['site_city'], 'status' => (string) $row['status'], 'roles' => [], 'primary' => false];
            $result[$id]['roles'][] = self::roleLabel((string) $row['role'], (string) $row['role_label']);
            $result[$id]['primary'] = $result[$id]['primary'] || (int) $row['is_primary'] === 1;
        }
        return array_values($result);
    }

    /**
     * Personen unter den Objektansprechpartnern, die einem Auftrag als Ansprechpartner zugeordnet
     * werden können (nicht archiviert, nicht extern fehlend). Mehrere Rollen werden zusammengefasst.
     *
     * @return list<array{id:string,name:string,function:string}>
     */
    public function assignablePersons(?string $projectId): array
    {
        if ($projectId === null || $projectId === '') {
            return [];
        }
        $statement = $this->pdo->prepare("SELECT c.id, c.display_name, pc.role, pc.role_label
            FROM project_contacts pc JOIN contacts c ON c.id = pc.contact_id
            WHERE pc.project_id = :id AND c.kind = 'individual' AND c.status = 'active'
            ORDER BY pc.is_primary DESC, pc.sort_order, c.sort_name COLLATE NOCASE, pc.id");
        $statement->execute(['id' => $projectId]);
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (string) $row['id'];
            $result[$id] ??= ['id' => $id, 'name' => (string) $row['display_name'], 'function' => ''];
            $label = self::roleLabel((string) $row['role'], (string) $row['role_label']);
            $result[$id]['function'] = $result[$id]['function'] === '' ? $label : $result[$id]['function'] . ', ' . $label;
        }
        return array_values($result);
    }

    /** Objektbezogene Rollen eines Kontakts in einem Objekt (Anzeige in Aufträgen), leer ohne Zuordnung. */
    public function rolesOf(?string $projectId, string $contactId): string
    {
        if ($projectId === null || $projectId === '') {
            return '';
        }
        $statement = $this->pdo->prepare('SELECT role, role_label FROM project_contacts WHERE project_id = :project AND contact_id = :contact ORDER BY is_primary DESC, sort_order');
        $statement->execute(['project' => $projectId, 'contact' => $contactId]);
        return implode(', ', array_map(static fn (array $row): string => self::roleLabel((string) $row['role'], (string) $row['role_label']), $statement->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Prüft die übermittelten Zuordnungen und ersetzt sie (Aufrufer hält die Transaktion).
     * Bestehende Zeilen behalten ID und Anlagezeitpunkt. Neue Kontakte: vorhanden, aktiv, mit
     * contacts.read und Leserecht im Kontaktbuch des Benutzers.
     *
     * @param array<string,mixed> $actor
     */
    public function replace(string $projectId, mixed $rows, array $actor, ContactBookAccess $access, string $now): void
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_ROWS) {
            throw new CustomerProjectValidationException(['Ungültige Ansprechpartner (höchstens ' . self::MAX_ROWS . ' Zuordnungen).']);
        }
        $existing = [];
        $statement = $this->pdo->prepare('SELECT id, contact_id, created_at FROM project_contacts WHERE project_id = :id');
        $statement->execute(['id' => $projectId]);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(string) $row['id']] = $row;
        }
        $assigned = array_flip(array_map(static fn (array $row): string => (string) $row['contact_id'], $existing));
        $role = (string) ($actor['role'] ?? '');
        $clean = [];
        $keys = [];
        $primary = 0;
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                throw new CustomerProjectValidationException(['Ungültige Ansprechpartnerzuordnung.']);
            }
            $contactId = trim((string) ($row['contactId'] ?? ''));
            $type = (string) ($row['role'] ?? '');
            $label = trim((string) ($row['roleLabel'] ?? ''));
            $note = trim((string) ($row['note'] ?? ''));
            if (!array_key_exists($type, self::ROLE_LABELS)) {
                throw new CustomerProjectValidationException(['Bitte für jeden Ansprechpartner eine Rolle wählen.']);
            }
            if ($type === 'custom' && $label === '') {
                throw new CustomerProjectValidationException(['Bitte eine eigene Rollenbezeichnung eingeben.']);
            }
            $label = $type === 'custom' ? $label : '';
            if (mb_strlen($label) > 100 || mb_strlen($note) > 1000) {
                throw new CustomerProjectValidationException(['Rollenbezeichnung (100) oder Bemerkung (1000 Zeichen) ist zu lang.']);
            }
            $contact = $this->contact($contactId) ?? throw new CustomerProjectValidationException(['Ein ausgewählter Kontakt wurde nicht gefunden.']);
            if (!isset($assigned[$contactId])) {
                // Neue Zuordnung: nur lesbare, aktive Kontakte (serverseitige Prüfung jeder ID).
                if (!RolePermissions::allows($role, 'contacts.read') || !$access->canRead($role, (string) $contact['book_id'])) {
                    throw new CustomerProjectValidationException(['Ein ausgewählter Kontakt wurde nicht gefunden.']);
                }
                if ($contact['status'] !== 'active') {
                    throw new CustomerProjectValidationException([sprintf('%s ist %s und kann nicht neu zugeordnet werden.', $contact['display_name'],
                        $contact['status'] === 'archived' ? 'archiviert' : 'in der externen Quelle nicht mehr vorhanden')]);
                }
            }
            $key = $contactId . "\0" . $type . "\0" . mb_strtolower($label);
            if (isset($keys[$key])) {
                throw new CustomerProjectValidationException([sprintf('%s ist bereits mit dieser Rolle zugeordnet.', $contact['display_name'])]);
            }
            $keys[$key] = true;
            $isPrimary = filter_var($row['primary'] ?? false, FILTER_VALIDATE_BOOL);
            $primary += $isPrimary ? 1 : 0;
            $id = (string) ($row['id'] ?? '');
            $keep = isset($existing[$id]) && (string) $existing[$id]['contact_id'] === $contactId;
            $clean[] = ['id' => $keep ? $id : Uuid::v4(), 'contact' => $contactId, 'role' => $type, 'label' => $label, 'note' => $note,
                'primary' => $isPrimary ? 1 : 0, 'sort' => $index, 'created' => $keep ? (string) $existing[$id]['created_at'] : $now];
        }
        if ($primary > 1) {
            throw new CustomerProjectValidationException(['Höchstens ein Hauptansprechpartner je Objekt.']);
        }
        $this->pdo->prepare('DELETE FROM project_contacts WHERE project_id = :id')->execute(['id' => $projectId]);
        $insert = $this->pdo->prepare('INSERT INTO project_contacts (id, project_id, contact_id, role, role_label, note, is_primary, sort_order, created_at, updated_at)
            VALUES (:id, :project, :contact, :role, :label, :note, :primary, :sort, :created, :now)');
        foreach ($clean as $row) {
            $insert->execute($row + ['project' => $projectId, 'now' => $now]);
        }
    }

    /** @return array<string,mixed>|null */
    private function contact(string $id): ?array
    {
        if ($id === '') {
            return null;
        }
        $statement = $this->pdo->prepare('SELECT id, book_id, status, display_name FROM contacts WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private static function document(string $vcard): ?VCardDocument
    {
        try {
            return VCardDocument::parse($vcard);
        } catch (ContactValidationException) {
            return null;
        }
    }
}
