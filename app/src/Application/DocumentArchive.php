<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\GeneratedDocumentRepository;
use App\Support\Clock;
use App\Support\Uuid;
use PDOException;
use Throwable;

/**
 * Archiv ausgegebener verbindlicher Dokumente.
 *
 * Für einen fachlichen Stand (Prüfsumme) wird das PDF einmal erzeugt und unter
 * APP_DOCUMENTS_PATH gespeichert; spätere Abrufe liefern genau diese Datei.
 * Ein neuer Stand erhält eine neue Datei, ältere bleiben erhalten.
 */
final readonly class DocumentArchive
{
    public const FOLDERS = ['work_report' => 'work-reports', 'measurement' => 'measurements', 'billing' => 'billing-statements'];

    public function __construct(private GeneratedDocumentRepository $documents, private AttachmentStore $store)
    {
    }

    /**
     * @param callable():string $render erzeugt das PDF nur, wenn der Stand noch nicht archiviert ist
     * @return array{pdf:string,fileName:string,archivedAt:string}
     */
    public function fetchOrCreate(string $type, string $entityId, string $sourceHash, string $fileName, callable $render, string $userId): array
    {
        $existing = $this->documents->find($type, $entityId, $sourceHash);
        if ($existing !== null) {
            return ['pdf' => $this->original($existing), 'fileName' => (string) $existing['file_name'], 'archivedAt' => (string) $existing['created_at']];
        }
        $pdf = $render();
        $id = Uuid::v4();
        $path = $this->store->storeContents($pdf, self::FOLDERS[$type] . '/' . $entityId, $id, 'pdf');
        $now = Clock::now();
        try {
            $this->documents->insert([
                'id' => $id, 'document_type' => $type, 'entity_id' => $entityId, 'source_sha256' => $sourceHash,
                'file_name' => $fileName, 'storage_path' => $path, 'sha256' => hash('sha256', $pdf), 'size_bytes' => strlen($pdf),
                'created_by_user_id' => $userId, 'created_at' => $now,
            ]);
        } catch (PDOException $exception) {
            // Gleichzeitige Erzeugung desselben Stands: die zuerst archivierte Datei gilt.
            $this->discard($path);
            $winner = $this->documents->find($type, $entityId, $sourceHash);
            if ($winner === null) {
                throw $exception;
            }
            return ['pdf' => $this->original($winner), 'fileName' => (string) $winner['file_name'], 'archivedAt' => (string) $winner['created_at']];
        } catch (Throwable $exception) {
            $this->discard($path);
            throw $exception;
        }
        return ['pdf' => $pdf, 'fileName' => $fileName, 'archivedAt' => $now];
    }

    /** Ist dieser Stand bereits archiviert (ohne die Datei zu lesen)? */
    public function exists(string $type, string $entityId, string $sourceHash): bool
    {
        return $this->documents->find($type, $entityId, $sourceHash) !== null;
    }

    /**
     * Bereits archivierter Stand, ohne einen neuen anzulegen (z. B. für verworfene oder stornierte Abrechnungen).
     *
     * @return array{pdf:string,fileName:string,archivedAt:string}|null
     */
    public function find(string $type, string $entityId, string $sourceHash): ?array
    {
        $existing = $this->documents->find($type, $entityId, $sourceHash);
        return $existing === null ? null
            : ['pdf' => $this->original($existing), 'fileName' => (string) $existing['file_name'], 'archivedAt' => (string) $existing['created_at']];
    }

    /**
     * Fertiges Original innerhalb der laufenden Datenbanktransaktion des Aufrufers ablegen (Phase 5.7.3:
     * Rechnung bei der Erstellung, nicht erst beim ersten Abruf). Schlägt danach etwas fehl, muss der Aufrufer
     * zurückrollen und die Datei mit discardStored() entfernen.
     *
     * @return array{id:string,path:string}
     */
    public function storeWithin(string $type, string $entityId, string $sourceHash, string $fileName, string $pdf, string $userId, string $folder): array
    {
        $id = Uuid::v4();
        $path = $this->store->storeContents($pdf, $folder . '/' . $entityId, $id, 'pdf');
        try {
            $this->documents->insert([
                'id' => $id, 'document_type' => $type, 'entity_id' => $entityId, 'source_sha256' => $sourceHash,
                'file_name' => $fileName, 'storage_path' => $path, 'sha256' => hash('sha256', $pdf), 'size_bytes' => strlen($pdf),
                'created_by_user_id' => $userId, 'created_at' => Clock::now(),
            ]);
        } catch (Throwable $exception) {
            $this->discard($path);
            throw $exception;
        }
        return ['id' => $id, 'path' => $path];
    }

    /** Archiviertes Dokument über seine ID (unverändertes Original). @return array{pdf:string,fileName:string,sha256:string}|null */
    public function byId(string $id): ?array
    {
        $row = $this->documents->byId($id);
        return $row === null ? null : ['pdf' => $this->original($row), 'fileName' => (string) $row['file_name'], 'sha256' => (string) $row['sha256']];
    }

    /** Gespeichertes Original, geprüft gegen seine Referenzprüfsumme (Phase 5.7.5). @param array<string,mixed> $row */
    private function original(array $row): string
    {
        return $this->store->readVerified((string) $row['storage_path'], (string) $row['sha256'], 'generated_documents:' . $row['id']);
    }

    /** Datei einer zurückgerollten Ablage entfernen. */
    public function discardStored(string $path): void
    {
        $this->discard($path);
    }

    private function discard(string $path): void
    {
        try {
            $this->store->delete($path);
        } catch (Throwable) {
            // Verwaiste Datei ist unkritisch.
        }
    }
}
