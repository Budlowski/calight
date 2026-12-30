<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Support\Clock;
use App\Support\ListQuery;
use App\Support\Uuid;
use PDO;

final readonly class OfferRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<string,mixed>|null */
    public function find(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT o.*,
            COALESCE(o.offer_number, root.offer_number) AS effective_offer_number, ord.order_number
            FROM offers o LEFT JOIN offers root ON root.id = COALESCE(o.revision_root_id, o.id)
            LEFT JOIN orders ord ON ord.id=o.order_id
            WHERE o.id = :id');
        $statement->execute(['id' => $id]);
        $offer = $statement->fetch();

        return is_array($offer) ? $offer : null;
    }

    /** @return list<array<string,mixed>> */
    public function forObject(string $objectId): array
    {
        $statement = $this->pdo->prepare('SELECT o.*,
            COALESCE(o.offer_number, root.offer_number) AS effective_offer_number
            FROM offers o LEFT JOIN offers root ON root.id = COALESCE(o.revision_root_id, o.id)
            WHERE o.object_id = :object_id AND o.status <> \'discarded\'
              AND NOT EXISTS (SELECT 1 FROM offers newer
                WHERE COALESCE(newer.revision_root_id,newer.id)=COALESCE(o.revision_root_id,o.id)
                  AND newer.revision_number>o.revision_number AND newer.status <> \'discarded\')
            ORDER BY o.created_at DESC');
        $statement->execute(['object_id' => $objectId]);
        return $statement->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->pdo->query("SELECT o.*, p.name AS object_name, p.object_number,c.customer_number,
            (SELECT bp_name.display_name FROM contacts bp_name WHERE bp_name.id = c.contact_id) AS customer_name,
            COALESCE(o.offer_number, root.offer_number) AS effective_offer_number, ord.order_number
            FROM offers o LEFT JOIN objects p ON p.id=o.object_id
            LEFT JOIN customers c ON c.id=o.customer_id
            LEFT JOIN offers root ON root.id=COALESCE(o.revision_root_id,o.id)
            LEFT JOIN orders ord ON ord.id=o.order_id
            WHERE o.status <> 'discarded' AND NOT EXISTS (SELECT 1 FROM offers newer
                WHERE COALESCE(newer.revision_root_id,newer.id)=COALESCE(o.revision_root_id,o.id)
                  AND newer.revision_number>o.revision_number AND newer.status <> 'discarded')
            ORDER BY o.updated_at DESC")->fetchAll();
    }

    /** Sortierbare Spalten der Angebotsübersicht mit natürlicher Richtung. */
    public const LIST_SORTS = ['updated' => 'desc', 'handover' => 'desc', 'number' => 'asc', 'title' => 'asc', 'customer' => 'asc', 'object' => 'asc', 'status' => 'asc', 'net' => 'desc'];
    public const LIST_FILTERS = ['status', 'type'];

    /** ETag des Dokumentstands, den die Listenansicht zeigt (abgegeben: Snapshot, sonst Entwurf). */
    private const CURRENT_ETAG = "CASE WHEN o.status <> 'draft' AND o.snapshot_etag IS NOT NULL THEN o.snapshot_etag ELSE o.draft_etag END";

    /** Abgegebener Stand, dem kein späterer abgegebener, angenommener oder abgelehnter Stand folgt. */
    private const AWAITING_DECISION = "o.status = 'submitted' AND NOT EXISTS (SELECT 1 FROM offers newer
        WHERE COALESCE(newer.revision_root_id, newer.id) = COALESCE(o.revision_root_id, o.id)
          AND newer.revision_number > o.revision_number AND newer.status NOT IN ('draft', 'discarded'))";

    /**
     * Nur die jeweils neueste Revision einer Angebotskette erscheint in Listen. Eine verworfene
     * Entwurfsrevision verdeckt den letzten verbindlichen Stand nicht (Phase 5.9.1, FUNC-021).
     */
    private const LATEST_REVISION = "NOT EXISTS (SELECT 1 FROM offers newer
        WHERE COALESCE(newer.revision_root_id, newer.id) = COALESCE(o.revision_root_id, o.id)
          AND newer.revision_number > o.revision_number AND newer.status <> 'discarded')";

    /** Statuswerte des Listenfilters; „Verworfen“ erscheint nur ausdrücklich gefiltert. */
    public const LIST_STATUSES = ['draft', 'submitted', 'commissioned', 'rejected', 'discarded'];

    /** @return list<string> IDs, deren Listen-Cache fehlt oder nicht zum aktuellen Dokumentstand passt */
    public function staleListingIds(): array
    {
        return $this->pdo->query('SELECT o.id FROM offers o WHERE o.list_etag IS NULL OR o.list_etag <> ' . self::CURRENT_ETAG)
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Aktualisiert den Listen-Cache nur, wenn sich der Dokumentstand seit dem Laden nicht geändert hat. */
    public function updateListing(string $id, string $etag, string $title, ?string $netTotal, ?string $validUntil = null): void
    {
        $statement = $this->pdo->prepare('UPDATE offers AS o SET list_title = :title, list_net_total = :net_total, list_valid_until = :valid_until, list_etag = :etag
            WHERE o.id = :id AND ' . self::CURRENT_ETAG . ' = :current_etag');
        $statement->execute(['title' => $title, 'net_total' => $netTotal, 'valid_until' => $validUntil, 'etag' => $etag, 'id' => $id, 'current_etag' => $etag]);
    }

    /** @return array{items:list<array<string,mixed>>,total:int,page:int,perPage:int,pageCount:int,sort:string,dir:string} */
    public function page(ListQuery $query, ?string $objectId = null, ?string $customerId = null): array
    {
        $customer = "(SELECT bp_name.display_name FROM contacts bp_name WHERE bp_name.id = c.contact_id)";
        $number = 'COALESCE(o.offer_number, root.offer_number)';
        // „In Entscheidung“ (awaiting): je Angebotskette der neueste nicht als Entwurf geführte Stand,
        // sofern er abgegeben ist. Eine neue Revision im Entwurf ersetzt den abgegebenen Stand erst mit
        // ihrer Abgabe; angenommene oder abgelehnte Folgestände beenden die Entscheidung.
        $awaiting = $query->filter('status') === 'awaiting';
        $page = (new Paginator($this->pdo))
            ->where($awaiting ? self::AWAITING_DECISION : self::LATEST_REVISION)
            ->search($query, ['o.list_title', $customer, 'p.name', 'p.object_number', $number, 'ord.order_number']);
        if ($objectId !== null) {
            $page->where('o.object_id = :object_id', ['object_id' => $objectId]);
        }
        if ($customerId !== null) {
            $page->where('o.customer_id = :customer_id', ['customer_id' => $customerId]);
        }
        if (in_array($query->filter('status'), self::LIST_STATUSES, true)) {
            $page->where('o.status = :offer_status', ['offer_status' => (string) $query->filter('status')]);
        } elseif (!$awaiting) {
            // Verworfene Angebote sind standardmäßig ausgeblendet (Filter „Verworfen“).
            $page->where("o.status <> 'discarded'");
        }
        if (in_array($query->filter('type'), ['offer', 'change_order'], true)) {
            $page->where('o.document_type = :document_type', ['document_type' => (string) $query->filter('type')]);
        }

        return $page->fetch(
            "o.id, o.object_id, o.customer_id, o.status, o.updated_at, o.submitted_at, o.handed_over_on, o.document_date, o.revision_number,
             o.document_type, o.order_id, o.list_title, o.list_net_total, o.list_valid_until, o.discarded_at, o.discard_reason,
             {$number} AS effective_offer_number,
             p.name AS object_name, p.object_number, {$customer} AS customer_name, ord.order_number",
            'offers o LEFT JOIN offers root ON root.id = COALESCE(o.revision_root_id, o.id)
             LEFT JOIN objects p ON p.id = o.object_id
             LEFT JOIN customers c ON c.id = o.customer_id
             LEFT JOIN orders ord ON ord.id = o.order_id',
            [
                'updated' => 'o.updated_at',
                // Tatsächliches Abgabedatum (korrigierbar, Migration 0004); ohne Eintrag das Kalenderdatum der
                // Festschreibung (submitted_at mit Ortszeit-Versatz gespeichert). Entwürfe zuletzt.
                'handover' => "CASE WHEN o.submitted_at IS NULL THEN '' ELSE COALESCE(o.handed_over_on, substr(o.submitted_at, 1, 10)) END",
                // Revisionen derselben Angebotsnummer in Revisionsreihenfolge (ohne Nummer bleibt der Ausdruck NULL).
                'number' => "({$number} || printf('-%06d', COALESCE(o.revision_number, 0))) COLLATE NOCASE",
                'title' => 'o.list_title COLLATE NOCASE',
                'customer' => "{$customer} COLLATE NOCASE",
                'object' => 'p.name COLLATE NOCASE',
                'status' => "CASE o.status WHEN 'draft' THEN 0 WHEN 'submitted' THEN 1 WHEN 'commissioned' THEN 2 WHEN 'rejected' THEN 3 ELSE 4 END",
                // Nur zum Ordnen; angezeigte Beträge bleiben exakte Dezimalstrings.
                'net' => 'CAST(o.list_net_total AS REAL)',
            ],
            'o.id',
            $query,
        );
    }

    public function create(string $id,?string $objectId,string $customerId,string $storageKey,string $relativePath,string $etag,string $documentType='offer',?string $orderId=null): void
    {
        $now = Clock::now();
        $statement = $this->pdo->prepare(
            'INSERT INTO offers (id,object_id,customer_id,storage_key,document_type,order_id,draft_relative_path,draft_etag,revision_root_id,revision_number,created_at,updated_at)
             VALUES (:id,:object_id,:customer_id,:storage_key,:document_type,:order_id,:draft_relative_path,:draft_etag,:id,0,:created_at,:updated_at)'
        );
        $statement->execute([
            'id' => $id,
            'object_id' => $objectId,
            'customer_id'=>$customerId,'storage_key'=>$storageKey,'document_type'=>$documentType,'order_id'=>$orderId,
            'draft_relative_path' => $relativePath,
            'draft_etag' => $etag,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function createRevision(string $id,?string $objectId,string $customerId,string $storageKey,string $relativePath,string $etag,string $rootId,int $revision,string $previousId,string $documentType='offer',?string $orderId=null):void
    {
        $now=Clock::now();
        $statement=$this->pdo->prepare('INSERT INTO offers
            (id,object_id,customer_id,storage_key,document_type,order_id,draft_relative_path,draft_etag,revision_root_id,revision_number,previous_revision_id,created_at,updated_at)
            VALUES (:id,:object_id,:customer_id,:storage_key,:document_type,:order_id,:path,:etag,:root,:revision,:previous,:created,:updated)');
        $statement->execute(['id'=>$id,'object_id'=>$objectId,'customer_id'=>$customerId,'storage_key'=>$storageKey,'document_type'=>$documentType,'order_id'=>$orderId,'path'=>$relativePath,'etag'=>$etag,'root'=>$rootId,
            'revision'=>$revision,'previous'=>$previousId,'created'=>$now,'updated'=>$now]);
    }

    /** @return list<array<string,mixed>> */
    public function revisions(string $rootId):array
    {
        $statement=$this->pdo->prepare('SELECT o.*,COALESCE(o.offer_number,root.offer_number) AS effective_offer_number
            FROM offers o LEFT JOIN offers root ON root.id=:joined_root
            WHERE COALESCE(o.revision_root_id,o.id)=:filtered_root ORDER BY o.revision_number DESC');
        $statement->execute(['joined_root'=>$rootId,'filtered_root'=>$rootId]);return$statement->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function latestRevision(string $rootId):?array
    {
        $items=$this->revisions($rootId);return$items[0]??null;
    }

    /** @return array<string,mixed>|null */
    public function openRevision(string $rootId):?array
    {
        $statement=$this->pdo->prepare('SELECT o.*,COALESCE(o.offer_number,root.offer_number) AS effective_offer_number
            FROM offers o LEFT JOIN offers root ON root.id=:joined_root
            WHERE COALESCE(o.revision_root_id,o.id)=:filtered_root AND o.status=:draft LIMIT 1');
        $statement->execute(['joined_root'=>$rootId,'filtered_root'=>$rootId,'draft'=>'draft']);$row=$statement->fetch();return is_array($row)?$row:null;
    }

    public function updateEtag(string $id, string $oldEtag, string $newEtag): bool
    {
        $statement = $this->pdo->prepare(
            'UPDATE offers
             SET draft_etag = :new_etag, draft_version = draft_version + 1, updated_at = :updated_at
             WHERE id = :id AND draft_etag = :old_etag AND status = :status'
        );
        $statement->execute([
            'new_etag' => $newEtag,
            'updated_at' => Clock::now(),
            'id' => $id,
            'old_etag' => $oldEtag,
            'status' => 'draft',
        ]);
        return $statement->rowCount() === 1;
    }

    /** @param array{snapshotPath:string,snapshotHash:string,pdfPath:string,pdfHash:string} $files */
    public function markSubmitted(string $id,string $expectedEtag,string $number,string $submittedAt,string $documentDate,array $files,?string $handedOverOn=null):bool
    {
        $statement=$this->pdo->prepare('UPDATE offers SET offer_number=CASE WHEN revision_number=0 THEN :number ELSE NULL END,status=:submitted,snapshot_relative_path=:snapshot_path,
            snapshot_etag=:snapshot_hash,submitted_pdf_relative_path=:pdf_path,submitted_pdf_sha256=:pdf_hash,
            submitted_at=:submitted_at,document_date=:document_date,handed_over_on=:handed_over_on,updated_at=:updated_at
            WHERE id=:id AND status=:draft AND draft_etag=:etag');
        $statement->execute(['number'=>$number,'submitted'=>'submitted','snapshot_path'=>$files['snapshotPath'],'snapshot_hash'=>$files['snapshotHash'],
            'pdf_path'=>$files['pdfPath'],'pdf_hash'=>$files['pdfHash'],'submitted_at'=>$submittedAt,'document_date'=>$documentDate,
            'handed_over_on'=>$handedOverOn,'updated_at'=>$submittedAt,'id'=>$id,'draft'=>'draft','etag'=>$expectedEtag]);
        return$statement->rowCount()===1;
    }

    public function changeStatus(string $id,string $expected,string $newStatus):bool
    {
        $statement=$this->pdo->prepare('UPDATE offers SET status=:new_status,updated_at=:updated_at WHERE id=:id AND status=:expected AND snapshot_etag IS NOT NULL');
        $statement->execute(['new_status'=>$newStatus,'updated_at'=>Clock::now(),'id'=>$id,'expected'=>$expected]);return$statement->rowCount()===1;
    }

    /** Verwirft einen nie abgegebenen Entwurf (Phase 5.9.1); Dokument und Kalkulation bleiben unverändert. */
    public function discard(string $id, string $userId, string $reason, string $now): bool
    {
        $statement = $this->pdo->prepare("UPDATE offers SET status = 'discarded', discarded_at = :now, discarded_by_user_id = :user,
            discard_reason = :reason, updated_at = :updated WHERE id = :id AND status = 'draft' AND offer_number IS NULL AND snapshot_etag IS NULL");
        $statement->execute(['now' => $now, 'user' => $userId, 'reason' => $reason, 'updated' => $now, 'id' => $id]);
        return $statement->rowCount() === 1;
    }

    /** Nimmt einen verworfenen Entwurf wieder auf; die Angaben zum letzten Verwerfen bleiben als Verlauf erhalten. */
    public function reactivate(string $id, string $userId, string $now): bool
    {
        $statement = $this->pdo->prepare("UPDATE offers SET status = 'draft', reactivated_at = :now, reactivated_by_user_id = :user, updated_at = :updated
            WHERE id = :id AND status = 'discarded'");
        $statement->execute(['now' => $now, 'user' => $userId, 'updated' => $now, 'id' => $id]);
        return $statement->rowCount() === 1;
    }

    /**
     * Korrigiert das tatsächliche Abgabedatum eines abgegebenen Stands (Migration 0004) und protokolliert alt/neu.
     * submitted_at, Snapshot, Archiv-PDF, Prüfsumme, Nummer, Dokumentdatum und updated_at bleiben unverändert.
     */
    public function correctHandoverDate(string $id, string $previous, string $new, string $reason, string $userId, string $now): bool
    {
        $statement = $this->pdo->prepare("UPDATE offers SET handed_over_on = :new WHERE id = :id AND submitted_at IS NOT NULL
            AND status IN ('submitted', 'commissioned', 'rejected')");
        $statement->execute(['new' => $new, 'id' => $id]);
        if ($statement->rowCount() !== 1) return false;
        $this->pdo->prepare('INSERT INTO offer_handover_corrections (id, offer_id, previous_date, new_date, reason, user_id, created_at)
            VALUES (:id, :offer, :previous, :new, :reason, :user, :now)')
            ->execute(['id' => Uuid::v4(), 'offer' => $id, 'previous' => $previous, 'new' => $new, 'reason' => $reason, 'user' => $userId, 'now' => $now]);
        return true;
    }

    /** @return list<array<string,mixed>> Korrekturen des Abgabedatums, neueste zuerst. */
    public function handoverCorrections(string $offerId): array
    {
        $statement = $this->pdo->prepare('SELECT c.*, u.display_name AS user_name FROM offer_handover_corrections c LEFT JOIN users u ON u.id = c.user_id
            WHERE c.offer_id = :id ORDER BY c.created_at DESC, c.rowid DESC');
        $statement->execute(['id' => $offerId]);
        return $statement->fetchAll();
    }

    public function addEvent(string $offerId, string $action, string $previous, string $new, string $reason, string $userId, string $now): void
    {
        $this->pdo->prepare('INSERT INTO offer_events (id, offer_id, action, previous_status, new_status, reason, user_id, created_at)
            VALUES (:id, :offer, :action, :previous, :new, :reason, :user, :now)')
            ->execute(['id' => Uuid::v4(), 'offer' => $offerId, 'action' => $action, 'previous' => $previous, 'new' => $new, 'reason' => $reason, 'user' => $userId, 'now' => $now]);
    }

    /** @return list<array<string,mixed>> Statusverlauf einer Revision, neueste zuerst. */
    public function events(string $offerId): array
    {
        $statement = $this->pdo->prepare('SELECT e.*, u.display_name AS user_name FROM offer_events e LEFT JOIN users u ON u.id = e.user_id
            WHERE e.offer_id = :id ORDER BY e.created_at DESC, e.rowid DESC');
        $statement->execute(['id' => $offerId]);
        return $statement->fetchAll();
    }

    /**
     * Auftrag, der aus einer Revision dieser Angebotskette entstanden ist (höchstens einer je Kette).
     *
     * @return array{id:string,order_number:string,source_offer_id:string}|null
     */
    public function chainOrder(string $rootId): ?array
    {
        $statement = $this->pdo->prepare('SELECT o.id, o.order_number, o.source_offer_id FROM orders o JOIN offers r ON r.id = o.source_offer_id
            WHERE COALESCE(r.revision_root_id, r.id) = :root ORDER BY o.created_at LIMIT 1');
        $statement->execute(['root' => $rootId]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    public function deleteDraft(string $id):bool
    {
        $statement=$this->pdo->prepare('DELETE FROM offers WHERE id=:id AND status=:status');
        $statement->execute(['id'=>$id,'status'=>'draft']);
        return $statement->rowCount()===1;
    }
}
