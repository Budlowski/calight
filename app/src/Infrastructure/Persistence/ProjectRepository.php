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
        return $this->pdo->query("SELECT id,customer_number,CASE WHEN customer_type='company' THEN company_name ELSE trim(first_name||' '||last_name) END name FROM customers WHERE active=1 ORDER BY name")->fetchAll();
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
