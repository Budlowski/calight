<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use PDO;

/**
 * Lesender Zugriff auf Objekte (technisch Tabelle projects) für Angebote und Aufträge.
 * Objekte sind kundenunabhängig; Pflege über CustomerProjectService.
 */
final readonly class ProjectRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Aktive Objekte für Auswahllisten (nur Nummer und Bezeichnung, ohne Kundenfilter).
     *
     * @return list<array<string,mixed>>
     */
    public function selectable(): array
    {
        return $this->pdo->query("SELECT id, project_number, name, object_type FROM projects WHERE status = 'active' ORDER BY name COLLATE NOCASE, id")->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function customers(): array
    {
        return $this->pdo->query("SELECT cu.id,cu.customer_number,k.display_name name FROM customers cu JOIN contacts k ON k.id=cu.contact_id WHERE ".\App\Application\BusinessPartnerInfo::activeRole('cu','k')." ORDER BY name")->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM projects WHERE id = :id');
        $statement->execute(['id' => $id]);
        $project = $statement->fetch();

        return is_array($project) ? $project : null;
    }
}
