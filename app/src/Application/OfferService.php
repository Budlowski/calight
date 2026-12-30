<?php

declare(strict_types=1);

namespace App\Application;

use App\Infrastructure\Persistence\OfferConflictException;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Domain\Offer\OfferValidationException;
use App\Domain\Offer\OfferNormalizer;
use App\Domain\Offer\OfferSubmissionValidator;
use App\Support\Clock;
use App\Support\ListQuery;
use App\Support\Uuid;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use DateTimeImmutable;

final readonly class OfferService
{
    public function __construct(
        private PDO $pdo,
        private ObjectLookupRepository $objects,
        private OfferRepository $offers,
        private OfferJsonStore $store,
        private OfferCalculator $calculator,
        private ?NumberRangeRepository $numberRanges=null,
        private ?OfferPdfService $pdfService=null,
    ) {
    }

    public function createDraft(?string $objectId,string $title,?string $customerId=null): string
    {
        // Objekte sind kundenunabhängig: Der Kunde stammt immer aus der Eingabe, nie aus dem Objekt.
        $this->assertObject($objectId,true);
        $customerId=(string)$customerId;
        $this->assertCustomer($customerId,true);
        $storageKey=$objectId??$customerId;

        $offerId = Uuid::v4();
        $offer = [
            'schemaVersion' => 1,
            'id' => $offerId,
            'objectId' => $objectId,
            'customerId'=>$customerId,
            'documentType'=>'offer',
            'orderId'=>null,
            'offerNumber' => null,
            'revision' => 0,
            'status' => 'draft',
            'title' => $title,
            'offerAdjustment' => ['type'=>'none','mode'=>'percentage','value'=>'0.00','label'=>null],
            'createdAt' => Clock::now(),
            'updatedAt' => Clock::now(),
            'nodes' => [],
        ];

        $etag = $this->store->saveDraft($storageKey, $offerId, $offer, null);
        try {
            $this->offers->create($offerId,$objectId,$customerId,$storageKey,$this->store->relativeDraftPath($storageKey,$offerId),$etag);
        } catch (Throwable $exception) {
            // Eine verwaiste JSON-Datei ist sicherer als ein DB-Eintrag ohne Datei und wird
            // durch die spaetere Konsistenzpruefung erkennbar. Archivierte Daten werden nie geloescht.
            throw new RuntimeException('Angebotsmetadaten konnten nicht gespeichert werden.', 0, $exception);
        }

        return $offerId;
    }

    public function createChangeOrder(string $orderId,string $title):string
    {
        $statement=$this->pdo->prepare('SELECT * FROM orders WHERE id=:id');$statement->execute(['id'=>$orderId]);$order=$statement->fetch();
        if(!is_array($order))throw new OfferValidationException(['Auftrag wurde nicht gefunden.']);
        $this->assertChangeOrderWritable(['document_type'=>'change_order','order_id'=>$orderId]);
        $title=trim($title);if($title==='')throw new OfferValidationException(['Die Nachtragsbezeichnung ist erforderlich.']);
        $offerId=Uuid::v4();$objectId=$order['object_id']!==null?(string)$order['object_id']:null;$customerId=(string)$order['customer_id'];$storageKey=$objectId??$customerId;
        $offer=['schemaVersion'=>1,'id'=>$offerId,'objectId'=>$objectId,'customerId'=>$customerId,'documentType'=>'change_order','orderId'=>$orderId,
            'offerNumber'=>null,'revision'=>0,'status'=>'draft','title'=>$title,
            'offerAdjustment'=>['type'=>'none','mode'=>'percentage','value'=>'0.00','label'=>null],
            'createdAt'=>Clock::now(),'updatedAt'=>Clock::now(),'nodes'=>[]];
        $etag=$this->store->saveDraft($storageKey,$offerId,$offer,null);
        $this->offers->create($offerId,$objectId,$customerId,$storageKey,$this->store->relativeDraftPath($storageKey,$offerId),$etag,'change_order',$orderId);
        // Nachtrag: Hauptansprechpartner des Auftrags übernehmen (danach unabhängig änderbar).
        $this->pdo->prepare('UPDATE offers SET contact_person_id=(SELECT contact_id FROM order_contacts WHERE order_id=:order AND is_primary=1) WHERE id=:id')->execute(['order'=>$orderId,'id'=>$offerId]);
        return$offerId;
    }

    public function copyAsDraft(string $offerId): string
    {
        $source = $this->loadDraft($offerId)['offer'];
        $source['title'] = 'Kopie von ' . (string) $source['title'];
        $this->assignNewNodeIds($source['nodes']);

        // Die Kopie behält das Objekt der Vorlage, auch wenn es inzwischen archiviert ist.
        $copy=$this->importNew($source['objectId']!==null?(string)$source['objectId']:null,$source,(string)($source['customerId']??''),(string)($source['documentType']??'offer'),$source['orderId']??null,false);
        $this->copyPartnerDetails($offerId,$copy);
        return $copy;
    }

    /**
     * Ansprechpartner und Anschrift eines Angebotsentwurfs (Phase 4.3). Nur Entwürfe; neue Werte
     * müssen zum Kunden gehören, unveränderte Bestandswerte bleiben auch nach Beziehungsende gültig.
     */
    public function setPartnerDetails(string $offerId,?string $personId,string $addressKey): void
    {
        $offer=$this->offers->find($offerId)??throw new OfferValidationException(['Angebot wurde nicht gefunden.']);
        if((string)$offer['status']!=='draft')throw new OfferConflictException('Ansprechpartner und Anschrift sind nur im Entwurf änderbar; ausgegebene Stände bleiben unverändert.');
        $this->assertChangeOrderWritable($offer);
        $personId=trim((string)$personId);$personId=$personId!==''?$personId:null;$addressKey=trim($addressKey);
        $error=(new BusinessPartnerInfo($this->pdo))->selectionError('customer',(string)$offer['customer_id'],
            $personId!==null&&$personId!==($offer['contact_person_id']??null)?$personId:null,
            $addressKey!==''&&$addressKey!==(string)($offer['customer_address_key']??'')?$addressKey:null,false);
        if($error!==null)throw new OfferValidationException([$error]);
        $this->pdo->prepare('UPDATE offers SET contact_person_id=:person,customer_address_key=:address,updated_at=:now WHERE id=:id')
            ->execute(['person'=>$personId,'address'=>$addressKey,'now'=>Clock::now(),'id'=>$offerId]);
    }

    /**
     * Empfänger (Kunde) eines regulären Angebotsentwurfs wechseln. Nicht zulässig für ausgegebene
     * Stände, Nachträge (an den Auftragskunden gebunden) und Revisionen (Empfänger des ursprünglichen
     * Angebots). Ansprechpartner und Anschrift werden gegen den neuen Kunden geprüft; ungültige
     * Zuordnungen werden nie übernommen. Positionen, Kalkulation und übrige Angaben bleiben unverändert.
     */
    public function changeCustomer(string $offerId,string $customerId,?string $personId,string $addressKey): void
    {
        $customerId=trim($customerId);$personId=trim((string)$personId);$personId=$personId!==''?$personId:null;$addressKey=trim($addressKey);
        $this->pdo->exec('BEGIN IMMEDIATE');
        $newEtag=null;$metadata=null;$draft=null;
        try{
            $metadata=$this->offers->find($offerId)??throw new OfferValidationException(['Angebot wurde nicht gefunden.']);
            if((string)$metadata['status']!=='draft')throw new OfferConflictException('Der Empfänger ist nur im Entwurf änderbar; ausgegebene Stände bleiben unverändert.');
            if(($metadata['document_type']??'offer')==='change_order')throw new OfferConflictException('Nachträge sind an den Kunden des Auftrags gebunden.');
            if((int)($metadata['revision_number']??0)>0)throw new OfferConflictException('Revisionen behalten den Empfänger des ursprünglichen Angebots.');
            $this->assertCustomer($customerId,true);
            $error=(new BusinessPartnerInfo($this->pdo))->selectionError('customer',$customerId,$personId,$addressKey!==''?$addressKey:null,false);
            if($error!==null)throw new OfferValidationException([$error]);
            if($customerId!==(string)$metadata['customer_id']){
                $draft=$this->store->loadDraft((string)$metadata['storage_key'],$offerId);
                if(!hash_equals((string)$metadata['draft_etag'],$draft['etag']))throw new OfferConflictException('Der Entwurf wurde zwischenzeitlich geaendert. Bitte neu laden.');
                $document=$draft['offer'];$document['customerId']=$customerId;$document['updatedAt']=Clock::now();
                $newEtag=$this->store->saveDraft((string)$metadata['storage_key'],$offerId,$document,$draft['etag']);
                if(!$this->offers->updateEtag($offerId,$draft['etag'],$newEtag))throw new OfferConflictException('Der Entwurf wurde zwischenzeitlich geaendert. Bitte neu laden.');
            }
            $this->pdo->prepare('UPDATE offers SET customer_id=:customer,contact_person_id=:person,customer_address_key=:address,updated_at=:now WHERE id=:id')
                ->execute(['customer'=>$customerId,'person'=>$personId,'address'=>$addressKey,'now'=>Clock::now(),'id'=>$offerId]);
            $this->pdo->commit();
        }catch(Throwable $exception){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            if($newEtag!==null&&$draft!==null&&$metadata!==null){
                try{$this->store->saveDraft((string)$metadata['storage_key'],$offerId,$draft['offer'],$newEtag);}
                catch(Throwable $rollbackException){error_log('Angebotsdatei konnte nach DB-Fehler nicht wiederhergestellt werden: '.$rollbackException->getMessage());}
            }
            throw $exception;
        }
    }

    /**
     * Anzeige von Ansprechpartner und Empfängeranschrift auf der Angebotsseite (nur Geschäftspartner-
     * information, kein Buchrecht nötig).
     *
     * @return array<string,mixed>
     */
    public function partnerSelection(string $offerId): array
    {
        $offer=$this->offers->find($offerId)??throw new OfferValidationException(['Angebot wurde nicht gefunden.']);
        $partners=new BusinessPartnerInfo($this->pdo);
        $role=$partners->role('customer',(string)$offer['customer_id']);
        $person=$offer['contact_person_id']!==null?$partners->person((string)$offer['contact_person_id'],$role['contact_id']??null):null;
        $addresses=$role!==null?$partners->addresses($role['contact_id']):[];
        $address=$role!==null?BusinessPartnerInfo::chooseAddress($addresses,(string)$offer['customer_address_key']):null;
        // Gewählte Anschrift nicht mehr eindeutig (z. B. extern im CardDAV-Adressbuch geändert): Hinweis statt stiller Umstellung.
        $addressMissing=(string)$offer['customer_address_key']!==''&&!in_array((string)$offer['customer_address_key'],array_column($addresses,'key'),true);
        return ['customerId'=>(string)$offer['customer_id'],'customerName'=>$role['name']??'','customerNumber'=>$role['number']??'','customerActive'=>$role['active']??false,
            'personId'=>$offer['contact_person_id'],'personName'=>$person!==null?$person['name']:'','personFunction'=>$person['function']??'',
            'personInactive'=>$person!==null&&(!$person['related']||$person['archived']),
            'addressKey'=>(string)$offer['customer_address_key'],'addressLines'=>$address!==null?BusinessPartnerInfo::addressLines($address):[],
            'addressMissing'=>$addressMissing,'draft'=>(string)$offer['status']==='draft',
            // Kundenwechsel nur bei regulären Entwürfen ohne Revisionsbindung (siehe changeCustomer).
            'customerChangeable'=>(string)$offer['status']==='draft'&&($offer['document_type']??'offer')!=='change_order'&&(int)($offer['revision_number']??0)===0];
    }

    private function copyPartnerDetails(string $sourceId,string $targetId): void
    {
        $this->pdo->prepare('UPDATE offers SET contact_person_id=(SELECT contact_person_id FROM offers WHERE id=:source),
            customer_address_key=(SELECT customer_address_key FROM offers WHERE id=:source2) WHERE id=:target')
            ->execute(['source'=>$sourceId,'source2'=>$sourceId,'target'=>$targetId]);
    }

    private function assertCustomer(string $customerId,bool $requireActive): void
    {
        $error=$customerId===''?'Ein gültiger Kunde ist erforderlich.':(new BusinessPartnerInfo($this->pdo))->selectionError('customer',$customerId,null,null,$requireActive);
        if($error!==null)throw new OfferValidationException([$error==='Kunde wurde nicht gefunden.'?'Ein gültiger Kunde ist erforderlich.':$error]);
    }

    /** @return array{deleted:true,objectId:string} */
    public function deleteDraft(string $offerId):array
    {
        $metadata=$this->offers->find($offerId);
        if($metadata===null)throw new RuntimeException('Angebotsentwurf wurde nicht gefunden.');
        if(($metadata['status']??null)==='discarded')throw new OfferValidationException(['Verworfene Entwürfe bleiben nachvollziehbar erhalten. Zum Löschen bitte zuerst als Entwurf reaktivieren.']);
        if(($metadata['status']??null)!=='draft'||($metadata['offer_number']??null)!==null)throw new OfferValidationException(['Nur Angebotsentwürfe ohne Angebotsnummer können gelöscht werden.']);
        $this->assertChangeOrderWritable($metadata);
        $storageKey=(string)$metadata['storage_key'];$objectId=$metadata['object_id']!==null?(string)$metadata['object_id']:'';$staged=null;
        $this->pdo->exec('BEGIN IMMEDIATE');
        try{
            $staged=$this->store->stageDraftDeletion($storageKey,$offerId);
            if(!$this->offers->deleteDraft($offerId))throw new RuntimeException('Angebotsentwurf konnte nicht aus der Datenbank gelöscht werden.');
            $this->pdo->commit();
        }catch(Throwable $exception){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            if($staged!==null){try{$this->store->restoreStagedDeletion($staged,$storageKey,$offerId);}catch(Throwable $restoreException){error_log($restoreException->getMessage());}}
            throw$exception;
        }
        try{$this->store->finalizeStagedDeletion((string)$staged);}catch(Throwable $exception){error_log('Vorbereitete Angebotsdateien konnten nicht abschließend entfernt werden: '.$exception->getMessage());}
        return['deleted'=>true,'objectId'=>$objectId];
    }

    /**
     * Alle aktuellen Angebotsstände (neueste Revision je Kette), optional für ein Objekt oder einen Kunden.
     *
     * @return list<array<string,mixed>>
     */
    public function overview(?string $objectId = null, ?string $customerId = null): array
    {
        $items = [];
        $pageNumber = 1;
        $this->refreshListings();
        do {
            $page = $this->offers->page(new ListQuery('', [], 'updated', 'desc', $pageNumber, 100), $objectId, $customerId);
            array_push($items, ...array_map($this->mapListItem(...), $page['items']));
            $pageNumber++;
        } while ($pageNumber <= $page['pageCount']);
        return $items;
    }

    /**
     * Seite der Angebotsübersicht; Suche, Filter und Sortierung laufen in SQLite.
     *
     * @param array<string,mixed> $parameters URL-Parameter (q, status, type, sort, dir, page, per_page)
     * @return array<string,mixed>
     */
    public function page(array $parameters): array
    {
        $this->refreshListings();
        $query = ListQuery::fromArray($parameters, OfferRepository::LIST_SORTS, 'updated', OfferRepository::LIST_FILTERS);
        $page = $this->offers->page($query);
        $page['items'] = array_map($this->mapListItem(...), $page['items']);
        return $page;
    }

    /**
     * Gleicht den Listen-Cache (Titel, Nettosumme) mit geänderten Angebotsdokumenten ab.
     *
     * Nur veraltete Einträge werden aus dem Dokument berechnet; im Normalfall ist
     * dies eine einzige leichte Abfrage ohne Dateizugriff.
     */
    private function refreshListings(): void
    {
        foreach ($this->offers->staleListingIds() as $offerId) {
            try {
                $loaded = $this->loadDraft((string) $offerId);
                $netTotal = $loaded['offer']['calculation']['netTotal'] ?? null;
                $validUntil = in_array($loaded['metadata']['status'] ?? 'draft', ['draft', 'discarded'], true) ? null : self::validUntil($loaded['offer']);
                $this->offers->updateListing((string) $offerId, $loaded['etag'], (string) ($loaded['offer']['title'] ?? ''), $netTotal !== null ? (string) $netTotal : null, $validUntil);
            } catch (Throwable $exception) {
                // Ein einzelnes unlesbares Dokument darf die Übersicht nicht blockieren.
                error_log('Listen-Cache für Angebot ' . $offerId . ' konnte nicht aktualisiert werden: ' . $exception->getMessage());
            }
        }
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function mapListItem(array $row): array
    {
        return [
            'id' => $row['id'],
            'objectId' => $row['object_id'],
            'objectName' => $row['object_name'],
            'objectNumber' => $row['object_number'],
            'customerId' => $row['customer_id'],
            'customerName' => $row['customer_name'] ?? '',
            'offerNumber' => $row['effective_offer_number'],
            'status' => $row['status'],
            'title' => $row['list_title'] ?? 'Angebotsdokument nicht lesbar',
            'updatedAt' => $row['updated_at'],
            'submittedAt' => $row['submitted_at'] ?? null,
            'handedOverOn' => self::handoverDate($row),
            'documentDate' => $row['document_date'] ?? null,
            'revision' => (int) ($row['revision_number'] ?? 0),
            'documentType' => $row['document_type'] ?? 'offer',
            'orderId' => $row['order_id'] ?? null,
            'orderNumber' => $row['order_number'] ?? null,
            'netTotal' => $row['list_net_total'] ?? '0.00',
            // Gültigkeit nur abgegebener Stände; „abgelaufen“ wertet die Oberfläche bzw. das Dashboard aus.
            'validUntil' => $row['list_valid_until'] ?? null,
            'discardedAt' => $row['discarded_at'] ?? null,
            'discardReason' => (string) ($row['discard_reason'] ?? ''),
        ];
    }

    /** @return array{metadata:array<string,mixed>,offer:array<string,mixed>,etag:string} */
    public function loadDraft(string $offerId): array
    {
        $metadata = $this->offers->find($offerId);
        if ($metadata === null) {
            throw new RuntimeException('Angebot wurde nicht gefunden.');
        }
        if($metadata['status']!=='draft'&&($metadata['snapshot_etag']??null)!==null){
            $snapshot=$this->store->loadSnapshot((string)$metadata['storage_key'],$offerId,(string)$metadata['snapshot_etag']);
            return['metadata'=>$metadata,'offer'=>$snapshot,'etag'=>(string)$metadata['snapshot_etag']];
        }
        $draft = $this->store->loadDraft((string)$metadata['storage_key'],$offerId);
        if (!hash_equals((string) $metadata['draft_etag'], $draft['etag'])) {
            throw new RuntimeException('Angebotsdatei und Datenbankstand stimmen nicht ueberein.');
        }
        $document=$draft['offer'];if(!array_key_exists('customerId',$document))$document['customerId']=$metadata['customer_id'];
        if(!array_key_exists('documentType',$document))$document['documentType']=$metadata['document_type']??'offer';
        if(!array_key_exists('orderId',$document))$document['orderId']=$metadata['order_id']??null;
        return ['metadata'=>$metadata,'offer'=>$this->calculator->calculate($document),'etag'=>$draft['etag']];
    }

    /** @return array{offer: array<string,mixed>, etag: string} */
    public function exportDraft(string $offerId): array
    {
        $draft = $this->loadDraft($offerId);
        return [
            'offer' => ($draft['metadata']['status']??'draft')==='draft'?(new OfferNormalizer())->normalize($draft['offer']):$draft['offer'],
            'etag' => $draft['etag'],
        ];
    }

    /** @param array<string,mixed> $offer */
    public function saveDraft(string $offerId, array $offer, string $expectedEtag,?callable $writeGuard=null): string
    {
        $metadata = $this->offers->find($offerId);
        if ($metadata === null || $metadata['status'] !== 'draft') {
            throw new RuntimeException('Bearbeitbarer Angebotsentwurf wurde nicht gefunden.');
        }
        if (!hash_equals((string) $metadata['draft_etag'], $expectedEtag)) {
            throw new OfferConflictException('Der Entwurf wurde zwischenzeitlich geaendert. Bitte neu laden.');
        }
        $revision=(int)($metadata['revision_number']??0);
        $expectedNumber=$revision===0?null:(string)($metadata['effective_offer_number']??'');
        if(($offer['id']??null)!==$offerId||($offer['objectId']??null)!==$metadata['object_id']||($offer['customerId']??null)!==$metadata['customer_id']
            ||($offer['documentType']??'offer')!==($metadata['document_type']??'offer')||($offer['orderId']??null)!==$metadata['order_id']||($offer['status']??null)!=='draft'
            ||($offer['offerNumber']??null)!==$expectedNumber||($offer['revision']??null)!==$revision
            ||array_key_exists('submittedAt',$offer)||array_key_exists('documentDate',$offer)){
            throw new OfferValidationException(['Dokumentart, Zuordnungen, Status, Angebotsnummer, Revision und Abschlussdaten dürfen nicht über die Entwurfsspeicherung verändert werden.']);
        }

        $this->assertChangeOrderWritable($metadata);
        $previousDraft = $this->store->loadDraft((string)$metadata['storage_key'],$offerId);
        $newEtag = null;
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            if($writeGuard!==null)$writeGuard();
            // Erneut unter der Schreibsperre: ein gleichzeitiger kaufmännischer Abschluss gewinnt (Phase 5.1).
            $this->assertChangeOrderWritable($metadata);
            $offer = (new OfferNormalizer())->normalize($offer);
            $offer['updatedAt'] = Clock::now();
            (new OfferValidator())->validate($offer);
            $this->calculator->calculate($offer); // Fachliche Berechnung einschließlich negativer Nettosumme prüfen.
            $newEtag = $this->store->saveDraft((string)$metadata['storage_key'],$offerId,$offer,$expectedEtag);
            if (!$this->offers->updateEtag($offerId, $expectedEtag, $newEtag)) {
                throw new OfferConflictException('Der Entwurf wurde zwischenzeitlich geaendert. Bitte neu laden.');
            }
            $this->pdo->commit();
            return $newEtag;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // Das Dateisystem und SQLite teilen keine Transaktion. Wurde die Datei bereits
            // ersetzt, stellen wir unter derselben exklusiven Dateisperre den vorherigen,
            // validierten Inhalt wieder her. Schlaegt auch dies fehl, meldet loadDraft beim
            // naechsten Zugriff die ETag-Abweichung statt inkonsistente Daten auszuliefern.
            if ($newEtag !== null) {
                try {
                    $this->store->saveDraft(
                        (string)$metadata['storage_key'],
                        $offerId,
                        $previousDraft['offer'],
                        $newEtag,
                    );
                } catch (Throwable $rollbackException) {
                    error_log('Angebotsdatei konnte nach DB-Fehler nicht wiederhergestellt werden: ' . $rollbackException->getMessage());
                }
            }
            throw $exception;
        }
    }

    /** @return array{id:string,url:string,created:bool,revision:int} */
    public function createRevision(string $offerId):array
    {
        $metadata=$this->offers->find($offerId);
        if($metadata===null)throw new RuntimeException('Angebot wurde nicht gefunden.');
        if(in_array($metadata['status']??'draft',['draft','discarded'],true))throw new OfferValidationException(['Eine Revision kann nur aus einem abgegebenen Angebotsstand erstellt werden.']);
        $this->assertChangeOrderWritable($metadata);
        $rootId=(string)($metadata['revision_root_id']??$metadata['id']);
        if(($metadata['document_type']??'offer')==='change_order'){
            $accepted=$this->pdo->prepare('SELECT 1 FROM order_addenda WHERE revision_root_id=:root LIMIT 1');
            $accepted->execute(['root'=>$rootId]);
            if($accepted->fetchColumn()!==false)throw new OfferValidationException(['Ein bereits in den Auftrag übernommener Nachtrag kann nicht mehr revidiert werden. Bitte legen Sie einen neuen Nachtrag an.']);
        }
        $newId='';$objectId=$metadata['object_id']!==null?(string)$metadata['object_id']:null;$storageKey=(string)$metadata['storage_key'];$customerId=(string)$metadata['customer_id'];$documentType=(string)($metadata['document_type']??'offer');$orderId=$metadata['order_id']!==null?(string)$metadata['order_id']:null;
        $this->pdo->exec('BEGIN IMMEDIATE');
        try{
            $open=$this->offers->openRevision($rootId);
            if($open!==null){$this->pdo->commit();return['id'=>(string)$open['id'],'url'=>'/offers/'.rawurlencode((string)$open['id']),'created'=>false,'revision'=>(int)$open['revision_number']];}
            // Quelle ist der letzte verbindliche (abgegebene) Stand; verworfene Entwurfsrevisionen behalten ihre
            // Revisionsnummer, die neue Revision erhält deshalb die höchste vergebene Nummer + 1 (FUNC-021).
            $latest=$this->bindingRevision($rootId);$highest=$this->offers->latestRevision($rootId);
            if($latest===null)throw new OfferConflictException('Der letzte abgegebene Angebotsstand ist nicht verfügbar.');
            $source=$this->store->loadSnapshot($storageKey,(string)$latest['id'],(string)$latest['snapshot_etag']);
            $revision=max((int)$latest['revision_number'],(int)($highest['revision_number']??0))+1;$newId=Uuid::v4();$now=Clock::now();
            $source['id']=$newId;$source['objectId']=$objectId;$source['customerId']=$customerId;$source['documentType']=$documentType;$source['orderId']=$orderId;$source['offerNumber']=(string)$latest['effective_offer_number'];
            $source['revision']=$revision;$source['status']='draft';$source['createdAt']=$now;$source['updatedAt']=$now;
            unset($source['submittedAt'],$source['documentDate']);
            $source=(new OfferNormalizer())->normalize($source);(new OfferValidator())->validate($source);$this->calculator->calculate($source);
            $etag=$this->store->saveDraft($storageKey,$newId,$source,null);
            $this->offers->createRevision($newId,$objectId,$customerId,$storageKey,$this->store->relativeDraftPath($storageKey,$newId),$etag,$rootId,$revision,(string)$latest['id'],$documentType,$orderId);
            $this->copyPartnerDetails((string)$latest['id'],$newId);
            $this->pdo->commit();return['id'=>$newId,'url'=>'/offers/'.rawurlencode($newId),'created'=>true,'revision'=>$revision];
        }catch(Throwable $exception){
            if($this->pdo->inTransaction())$this->pdo->rollBack();
            if($newId!==''){try{$staged=$this->store->stageDraftDeletion($storageKey,$newId);$this->store->finalizeStagedDeletion($staged);}catch(Throwable $cleanup){error_log($cleanup->getMessage());}}
            if($exception instanceof PDOException&&str_starts_with((string)$exception->getCode(),'23'))throw new OfferConflictException('Für dieses Angebot besteht bereits eine offene Revision.');
            throw$exception;
        }
    }

    /** @return array{rootId:string,currentRevision:int,openRevision:?array<string,mixed>,items:list<array<string,mixed>>} */
    public function revisionHistory(string $offerId):array
    {
        $metadata=$this->offers->find($offerId);if($metadata===null)throw new RuntimeException('Angebot wurde nicht gefunden.');
        $rootId=(string)($metadata['revision_root_id']??$metadata['id']);$items=[];$open=null;
        foreach($this->offers->revisions($rootId) as $item){
            $entry=['id'=>(string)$item['id'],'revision'=>(int)$item['revision_number'],'status'=>(string)$item['status'],
                'offerNumber'=>$item['effective_offer_number']??null,'submittedAt'=>$item['submitted_at']??null,'handedOverOn'=>self::handoverDate($item),
                'documentDate'=>$item['document_date']??null,'updatedAt'=>(string)$item['updated_at'],
                'hasPdf'=>($item['submitted_pdf_sha256']??null)!==null,'current'=>(string)$item['id']===$offerId];
            if($entry['status']==='draft')$open=$entry;$items[]=$entry;
        }
        return['rootId'=>$rootId,'currentRevision'=>(int)($metadata['revision_number']??0),'openRevision'=>$open,'items'=>$items];
    }

    /** @return array<string,mixed> */
    public function submitOffer(string $offerId,string $expectedEtag,?string $manualNumber,string $documentDate,bool $confirmIncomplete,?callable $writeGuard=null,?string $handoverDate=null):array
    {
        if($this->numberRanges===null||$this->pdfService===null)throw new RuntimeException('Angebotsabschluss ist nicht konfiguriert.');
        if($manualNumber!==null&&mb_strlen(trim($manualNumber))>100)throw new OfferValidationException(['Die manuelle Angebotsnummer darf höchstens 100 Zeichen lang sein.']);
        $metadata=$this->offers->find($offerId);if($metadata===null)throw new RuntimeException('Angebot wurde nicht gefunden.');
        if($metadata['status']==='discarded')throw new OfferValidationException(['Verworfene Entwürfe können nicht abgegeben werden. Bitte zuerst als Entwurf reaktivieren.']);
        if($metadata['status']!=='draft'){
            if(($metadata['snapshot_etag']??null)!==null)return$this->submissionResult($metadata,true);
            throw new OfferConflictException('Der bestehende Abschluss besitzt keinen unveränderlichen Snapshot.');
        }
        $this->assertChangeOrderWritable($metadata);
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$documentDate);
        if($date===false||$date->format('Y-m-d')!==$documentDate)throw new OfferValidationException(['Das Dokumentdatum ist ungültig.']);
        // Tatsächliches Abgabedatum (Migration 0004): Standard heute, nie in der Zukunft, nicht vor dem Vorgängerstand.
        $handoverDate=$handoverDate===null||trim($handoverDate)===''?(new DateTimeImmutable())->format('Y-m-d'):trim($handoverDate);
        $this->assertHandoverDate($handoverDate,$metadata,null);
        $objectId=(string)$metadata['storage_key'];
        $this->pdo->exec('BEGIN IMMEDIATE');$published=false;
        try{
            if($writeGuard!==null)$writeGuard();
            return$this->store->withExclusiveLock($objectId,$offerId,function()use($offerId,$expectedEtag,$manualNumber,$documentDate,$confirmIncomplete,$objectId,$handoverDate,&$published):array{
                $metadata=$this->offers->find($offerId);
                if($metadata===null)throw new RuntimeException('Angebot wurde nicht gefunden.');
                if($metadata['status']!=='draft'){
                    if(($metadata['snapshot_etag']??null)!==null){$this->pdo->commit();return$this->submissionResult($metadata,true);}
                    throw new OfferConflictException('Der bestehende Abschluss besitzt keinen unveränderlichen Snapshot.');
                }
                if(!hash_equals((string)$metadata['draft_etag'],$expectedEtag))throw new OfferConflictException('Der Entwurf wurde zwischenzeitlich geändert. Bitte neu laden.');
                $draft=$this->store->loadDraft($objectId,$offerId);
                if(!hash_equals($expectedEtag,$draft['etag']))throw new OfferConflictException('Der Entwurf wurde zwischenzeitlich geändert. Bitte neu laden.');
                $calculated=null;$calculationErrors=[];
                try{$calculated=$this->calculator->calculate($draft['offer']);}catch(Throwable $exception){$calculationErrors[]=$exception->getMessage()?:'Die Angebotskalkulation ist nicht berechenbar.';}
                $validation=(new OfferSubmissionValidator())->inspect($draft['offer'],$calculated,$metadata['object_id']!==null?$this->objects->find((string)$metadata['object_id']):null,$calculationErrors,$this->customer((string)$metadata['customer_id']));
                if($validation['errors']!==[]||($validation['warnings']!==[]&&!$confirmIncomplete)){
                    $this->pdo->rollBack();
                    $hasIncomplete=array_filter($validation['warnings'],fn(array $item):bool=>$item['code']==='incomplete_cost_basis')!==[];
                    return['submitted'=>false,'validation'=>$validation,'warning'=>$validation['warnings']!==[]?[
                        'code'=>$hasIncomplete?'incomplete_calculation':'submission_warnings',
                        'message'=>'Der Angebotsabschluss erfordert eine ausdrückliche Bestätigung.',
                        'count'=>count($validation['warnings']),
                        'positions'=>array_values(array_filter(array_map(fn(array $item):?array=>isset($item['positionId'])?['id'=>$item['positionId'],'shortText'=>$item['position']]:null,$validation['warnings']))),
                    ]:null];
                }
                if($calculated===null)throw new OfferValidationException(['Die Angebotskalkulation ist nicht berechenbar.']);
                $now=new DateTimeImmutable();$revision=(int)($metadata['revision_number']??0);
                if($revision>0){
                    $number=(string)($metadata['effective_offer_number']??'');
                    if($number==='')throw new OfferConflictException('Die Angebotsnummer der Revisionskette fehlt.');
                    if(trim((string)$manualNumber)!==''&&trim((string)$manualNumber)!==$number)throw new OfferValidationException(['Die Angebotsnummer kann bei einer Revision nicht geändert werden.']);
                }else{$range=($metadata['document_type']??'offer')==='change_order'?'change_order':'offer';$entityType=$range;
                    $number=trim((string)$manualNumber)!==''
                    ?$this->numberRanges->reserveManual($range,$entityType,$offerId,Uuid::v4(),trim((string)$manualNumber),$now)
                    :$this->numberRanges->allocate($range,$entityType,$offerId,Uuid::v4(),$now);}
                $calculated['offerNumber']=$number;$calculated['status']='submitted';$calculated['revision']=$revision;
                $calculated['documentDate']=$documentDate;$calculated['submittedAt']=$now->format(DATE_ATOM);$calculated['updatedAt']=$now->format(DATE_ATOM);
                $calculated['documentTerms']=$this->pdfService->resolvedDocumentTerms($calculated);
                $calculated=$this->calculator->calculate($calculated);(new OfferValidator())->validate($calculated);
                $pdf=$this->pdfService->render($calculated);
                $files=$this->store->publishSubmission($objectId,$offerId,$calculated,$pdf);$published=true;
                if(!$this->offers->markSubmitted($offerId,$expectedEtag,$number,$calculated['submittedAt'],$documentDate,$files,$handoverDate))throw new OfferConflictException('Das Angebot wurde zwischenzeitlich abgeschlossen.');
                $this->pdo->commit();return['submitted'=>true,'idempotent'=>false,'offerNumber'=>$number,'revision'=>$revision,'status'=>'submitted','submittedAt'=>$calculated['submittedAt'],'handedOverOn'=>$handoverDate,'documentDate'=>$documentDate,'snapshotSha256'=>$files['snapshotHash'],'pdfSha256'=>$files['pdfHash']];
            });
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();if($published)$this->store->removePublishedSubmission($objectId,$offerId);if($e instanceof PDOException&&str_starts_with((string)$e->getCode(),'23'))throw new OfferValidationException(['Die Angebotsnummer ist bereits vergeben.']);throw$e;}
    }

    /**
     * Tatsächliches Abgabedatum eines abgegebenen Stands (Y-m-d): erfasst bzw. korrigiert (handed_over_on), sonst wie
     * bis 1.0.0-rc.1 das Kalenderdatum der Festschreibung (submitted_at) in der Zeitzone der Installation. Maßgeblich für
     * Übersicht, Sortierung, Dashboard, Alter und Nachfassen; submitted_at bleibt der technische Festschreibungszeitpunkt.
     *
     * @param array<string,mixed> $row
     */
    public static function handoverDate(array $row): ?string
    {
        $date = $row['handed_over_on'] ?? null;
        if (is_string($date) && $date !== '') return $date;
        $submitted = $row['submitted_at'] ?? null;
        return is_string($submitted) && $submitted !== '' ? Clock::localDate($submitted) : null;
    }

    /**
     * Abgabedatum nachträglich korrigieren (z. B. Übernahme bestehender Angebote). Keine neue Revision; Nummer,
     * Dokumentdatum, Gültigkeit, Festschreibungszeitpunkt, Snapshot, Kalkulation, Archiv-PDF, Prüfsumme und
     * Auftragsverknüpfung bleiben unverändert. Auch bei angenommenen oder abgelehnten Ständen, solange das Datum
     * nicht nach der Entscheidung bzw. dem Auftragsdatum und nicht außerhalb der Revisionsfolge liegt.
     *
     * @param array<string,mixed> $actor
     * @return array{handedOverOn:string,previous:string}
     */
    public function correctHandoverDate(string $offerId, string $date, string $reason, array $actor): array
    {
        if (!\App\Security\RolePermissions::allows((string) ($actor['role'] ?? ''), 'offers.write')) {
            throw new \App\Http\AccessDeniedException('offers.write');
        }
        $userId = (string) ($actor['id'] ?? '');
        if ($userId === '') throw new OfferValidationException(['Anmeldung erforderlich.']);
        $reason = trim($reason);
        if (mb_strlen($reason) > 500) throw new OfferValidationException(['Der Grund darf höchstens 500 Zeichen lang sein.']);
        $date = trim($date);
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $metadata = $this->offers->find($offerId);
            if ($metadata === null) throw new OfferValidationException(['Angebot wurde nicht gefunden.']);
            if (($metadata['submitted_at'] ?? null) === null || !in_array($metadata['status'], ['submitted', 'commissioned', 'rejected'], true)) {
                throw new OfferValidationException(['Das Abgabedatum lässt sich nur bei abgegebenen, angenommenen oder abgelehnten Ständen korrigieren.']);
            }
            $previous = (string) self::handoverDate($metadata);
            $this->assertHandoverDate($date, $metadata, $metadata);
            if ($date === $previous) throw new OfferValidationException(['Das Abgabedatum ist unverändert.']);
            if (!$this->offers->correctHandoverDate($offerId, $previous, $date, $reason, $userId, Clock::now())) {
                throw new OfferConflictException('Das Angebot wurde zwischenzeitlich geändert. Bitte neu laden.');
            }
            $this->pdo->commit();
            return ['handedOverOn' => $date, 'previous' => $previous];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @return list<array{previousDate:string,newDate:string,reason:string,userName:string,createdAt:string}> */
    public function handoverCorrections(string $offerId): array
    {
        return array_map(static fn (array $row): array => ['previousDate' => (string) $row['previous_date'], 'newDate' => (string) $row['new_date'],
            'reason' => (string) $row['reason'], 'userName' => (string) ($row['user_name'] ?? ''), 'createdAt' => (string) $row['created_at']],
            $this->offers->handoverCorrections($offerId));
    }

    /**
     * Fachliche Grenzen des Abgabedatums: gültiges Datum, nicht in der Zukunft, nicht vor dem Abgabedatum des
     * vorherigen abgegebenen Stands der Kette und nicht nach dem des folgenden; bei Korrektur außerdem nicht nach
     * der Entscheidung (angenommen/abgelehnt) und nicht nach dem Datum eines daraus entstandenen Auftrags.
     *
     * @param array<string,mixed> $metadata
     * @param array<string,mixed>|null $submitted abgegebener Stand (Korrektur) oder null (Abgabe)
     */
    private function assertHandoverDate(string $date, array $metadata, ?array $submitted): void
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) throw new OfferValidationException(['Das Abgabedatum ist ungültig.']);
        $today = (new DateTimeImmutable())->format('Y-m-d');
        if ($date > $today) throw new OfferValidationException(['Das Abgabedatum darf nicht in der Zukunft liegen.']);
        $format = static fn (string $value): string => substr($value, 8, 2) . '.' . substr($value, 5, 2) . '.' . substr($value, 0, 4);
        $revision = (int) ($metadata['revision_number'] ?? 0);
        foreach ($this->offers->revisions((string) ($metadata['revision_root_id'] ?? $metadata['id'])) as $other) {
            if ((string) $other['id'] === (string) $metadata['id'] || ($other['submitted_at'] ?? null) === null) continue;
            $otherDate = (string) self::handoverDate($other);
            if ((int) $other['revision_number'] < $revision && $date < $otherDate) {
                throw new OfferValidationException(['Das Abgabedatum darf nicht vor dem Abgabedatum des vorherigen Stands (' . $format($otherDate) . ') liegen.']);
            }
            if ((int) $other['revision_number'] > $revision && $date > $otherDate) {
                throw new OfferValidationException(['Das Abgabedatum darf nicht nach dem Abgabedatum einer späteren Revision (' . $format($otherDate) . ') liegen.']);
            }
        }
        if ($submitted === null) return;
        if (in_array($submitted['status'], ['commissioned', 'rejected'], true)) {
            foreach ($this->offers->events((string) $submitted['id']) as $event) {
                if ($event['action'] !== 'status_changed' || $event['new_status'] !== $submitted['status']) continue;
                $decided = Clock::localDate((string) $event['created_at']);
                if ($date > $decided) {
                    throw new OfferValidationException(['Das Abgabedatum darf nicht nach der Entscheidung („' . ($submitted['status'] === 'commissioned' ? 'angenommen' : 'abgelehnt') . '“ am ' . $format($decided) . ') liegen.']);
                }
                break;
            }
        }
        $order = $this->offers->chainOrder((string) ($submitted['revision_root_id'] ?? $submitted['id']));
        if ($order !== null && (string) $order['source_offer_id'] === (string) $submitted['id']) {
            $statement = $this->pdo->prepare('SELECT order_date FROM orders WHERE id = :id');
            $statement->execute(['id' => $order['id']]);
            $orderDate = (string) $statement->fetchColumn();
            if ($orderDate !== '' && $date > $orderDate) {
                throw new OfferValidationException(['Das Abgabedatum darf nicht nach dem Auftragsdatum von ' . $order['order_number'] . ' (' . $format($orderDate) . ') liegen.']);
            }
        }
    }

    /** @return array<string,mixed> */
    /**
     * Manueller Geschäftsstatus eines abgegebenen Stands. Ein Angebot, aus dem ein Auftrag entstanden ist,
     * kann weder abgelehnt noch aus „Angenommen“ zurückgenommen werden (FUNC-002; zusätzlich per Trigger).
     * Bestehende inkonsistente Altdatensätze werden nicht verändert.
     *
     * @param array<string,mixed> $actor
     * @return array<string,mixed>
     */
    public function changeStatus(string $offerId,string $expectedStatus,string $newStatus,array $actor=[]):array
    {
        $allowed=['submitted'=>['commissioned','rejected'],'commissioned'=>['rejected'],'rejected'=>['commissioned']];
        if(!in_array($newStatus,$allowed[$expectedStatus]??[],true))throw new OfferValidationException(['Dieser Statuswechsel ist nicht zulässig.']);
        $metadata=$this->offers->find($offerId);if($metadata===null)throw new OfferValidationException(['Angebot wurde nicht gefunden.']);
        if(($metadata['document_type']??'offer')==='change_order'&&($newStatus==='commissioned'||$expectedStatus==='commissioned'))throw new OfferValidationException(['Nachträge werden ausschließlich über den zugehörigen Auftrag angenommen und können danach nicht zurückgesetzt werden.']);
        $this->assertChangeOrderWritable($metadata);
        $this->pdo->exec('BEGIN IMMEDIATE');
        try{
            $order=$this->offers->chainOrder((string)($metadata['revision_root_id']??$metadata['id']));
            if($order!==null)throw new OfferValidationException(['Aus diesem Angebot ist bereits Auftrag '.$order['order_number'].' entstanden. Das Angebot kann deshalb nicht mehr abgelehnt oder zurückgesetzt werden.']);
            if(!$this->offers->changeStatus($offerId,$expectedStatus,$newStatus))throw new OfferConflictException('Der Angebotsstatus wurde zwischenzeitlich geändert.');
            if(isset($actor['id']))$this->offers->addEvent($offerId,'status_changed',$expectedStatus,$newStatus,'',(string)$actor['id'],Clock::now());
            $this->pdo->commit();return['status'=>$newStatus];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();if($e instanceof PDOException&&str_starts_with((string)$e->getCode(),'23')&&$newStatus==='commissioned')throw new OfferValidationException(['In dieser Revisionshistorie ist bereits eine andere Revision als angenommen markiert.']);throw$e;}
    }

    /**
     * Verwirft einen nie abgegebenen Entwurf (FUNC-021). Dokument, Kalkulation und Positionen bleiben
     * unverändert; es wird keine Nummer vergeben und nichts archiviert. Bei einer Entwurfsrevision bleibt
     * der zuletzt abgegebene Stand der Kette maßgeblich.
     *
     * @param array<string,mixed> $actor
     * @return array{status:string,discardedAt:string}
     */
    public function discard(string $offerId,string $reason,array $actor):array
    {
        $reason=trim($reason);if(mb_strlen($reason)>500)throw new OfferValidationException(['Der Verwerfungsgrund darf höchstens 500 Zeichen lang sein.']);
        $userId=(string)($actor['id']??'');if($userId==='')throw new OfferValidationException(['Anmeldung erforderlich.']);
        $metadata=$this->offers->find($offerId);if($metadata===null)throw new OfferValidationException(['Angebot wurde nicht gefunden.']);
        if(($metadata['status']??'')==='discarded')throw new OfferConflictException('Der Entwurf wurde bereits verworfen.');
        if(($metadata['status']??'')!=='draft'||($metadata['offer_number']??null)!==null)throw new OfferValidationException(['Nur nie abgegebene Entwürfe können verworfen werden. Abgegebene Stände bleiben unverändert erhalten.']);
        $this->assertChangeOrderWritable($metadata);
        $now=Clock::now();$this->pdo->exec('BEGIN IMMEDIATE');
        try{
            if(!$this->offers->discard($offerId,$userId,$reason,$now))throw new OfferConflictException('Der Entwurf wurde zwischenzeitlich geändert. Bitte neu laden.');
            $this->offers->addEvent($offerId,'discarded','draft','discarded',$reason,$userId,$now);
            $this->pdo->commit();return['status'=>'discarded','discardedAt'=>$now];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw$e;}
    }

    /**
     * Nimmt einen verworfenen Entwurf wieder auf. Nicht zulässig, wenn die Kette inzwischen einen anderen
     * Entwurf, einen neueren verbindlichen Stand oder einen Auftrag hat; dann bleibt das Kopieren.
     *
     * @param array<string,mixed> $actor
     * @return array{status:string}
     */
    public function reactivate(string $offerId,array $actor):array
    {
        $userId=(string)($actor['id']??'');if($userId==='')throw new OfferValidationException(['Anmeldung erforderlich.']);
        $metadata=$this->offers->find($offerId);if($metadata===null)throw new OfferValidationException(['Angebot wurde nicht gefunden.']);
        if(($metadata['status']??'')==='draft')return['status'=>'draft'];
        if(($metadata['status']??'')!=='discarded')throw new OfferValidationException(['Nur verworfene Entwürfe können reaktiviert werden.']);
        $this->assertChangeOrderWritable($metadata);
        $now=Clock::now();$this->pdo->exec('BEGIN IMMEDIATE');
        try{
            $blocker=$this->reactivationBlocker($metadata);
            if($blocker!==null)throw new OfferValidationException([$blocker.' Sie können den Entwurf stattdessen als neues '.(($metadata['document_type']??'offer')==='change_order'?'Nachtragsdokument':'Angebot').' kopieren.']);
            if(!$this->offers->reactivate($offerId,$userId,$now))throw new OfferConflictException('Der Status wurde zwischenzeitlich geändert. Bitte neu laden.');
            $this->offers->addEvent($offerId,'reactivated','discarded','draft','',$userId,$now);
            $this->pdo->commit();return['status'=>'draft'];
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();if($e instanceof PDOException&&str_starts_with((string)$e->getCode(),'23'))throw new OfferValidationException(['In dieser Revisionskette gibt es bereits einen anderen Entwurf. Sie können den verworfenen Entwurf als neues Angebot kopieren.']);throw$e;}
    }

    /**
     * Grund, aus dem ein verworfener Entwurf nicht reaktiviert werden kann (null = zulässig).
     *
     * @param array<string,mixed> $metadata
     */
    public function reactivationBlocker(array $metadata):?string
    {
        if(($metadata['status']??'')!=='discarded')return null;
        $rootId=(string)($metadata['revision_root_id']??$metadata['id']);$number=(int)($metadata['revision_number']??0);
        foreach($this->offers->revisions($rootId) as $revision){
            if((string)$revision['id']===(string)$metadata['id'])continue;
            if($revision['status']==='draft')return 'In dieser Revisionskette gibt es bereits einen anderen Entwurf (Revision '.(int)$revision['revision_number'].').';
            if((int)$revision['revision_number']>$number&&$revision['status']!=='discarded')return 'Inzwischen gibt es eine neuere verbindliche Revision '.(int)$revision['revision_number'].'.';
            if($revision['status']==='commissioned')return 'Eine Revision dieses Angebots ist bereits angenommen.';
        }
        $order=$this->offers->chainOrder($rootId);
        if($order!==null)return 'Aus diesem Angebot ist bereits Auftrag '.$order['order_number'].' entstanden.';
        if(($metadata['document_type']??'offer')==='change_order'){
            $accepted=$this->pdo->prepare('SELECT 1 FROM order_addenda WHERE revision_root_id=:root LIMIT 1');$accepted->execute(['root'=>$rootId]);
            if($accepted->fetchColumn()!==false)return 'Der Nachtrag ist bereits in den Auftrag übernommen.';
        }
        return null;
    }

    /**
     * Statusangaben für die Angebotsseite: Auftrag der Kette, Verwerfen und Reaktivierung, Gültigkeit.
     *
     * @return array<string,mixed>
     */
    public function lifecycle(string $offerId):array
    {
        $metadata=$this->offers->find($offerId);if($metadata===null)throw new RuntimeException('Angebot wurde nicht gefunden.');
        $order=$this->offers->chainOrder((string)($metadata['revision_root_id']??$metadata['id']));
        $events=$this->offers->events($offerId);$discard=null;
        foreach($events as $event){if($event['action']==='discarded'){$discard=$event;break;}}
        $validUntil=null;
        if(!in_array($metadata['status'],['draft','discarded'],true)&&($metadata['snapshot_etag']??null)!==null){
            try{$validUntil=self::validUntil($this->loadDraft($offerId)['offer']);}catch(Throwable){$validUntil=null;}
        }
        return['order'=>$order!==null?['id'=>(string)$order['id'],'number'=>(string)$order['order_number'],'fromThisRevision'=>(string)$order['source_offer_id']===$offerId]:null,
            'discardedAt'=>$metadata['discarded_at']??null,'discardReason'=>(string)($metadata['discard_reason']??''),'discardedBy'=>$discard['user_name']??null,
            'reactivationBlocker'=>$this->reactivationBlocker($metadata),'validUntil'=>$validUntil,
            'events'=>array_map(static fn(array $e):array=>['action'=>$e['action'],'previous'=>$e['previous_status'],'new'=>$e['new_status'],'reason'=>$e['reason'],'user'=>$e['user_name'],'at'=>$e['created_at']],$events)];
    }

    /**
     * Gültigkeitsende eines abgegebenen Stands aus den im Snapshot festgeschriebenen Angebotsbedingungen
     * (Dauer ab Dokumentdatum oder festes Datum). Null, wenn keine Gültigkeit festgeschrieben ist
     * (z. B. Altbestand ohne aufgelöste Bedingungen) – dann gibt es auch keinen Ablaufhinweis.
     *
     * @param array<string,mixed> $offer
     */
    public static function validUntil(array $offer):?string
    {
        $terms=is_array($offer['documentTerms']??null)?$offer['documentTerms']:[];$mode=(string)($terms['validityMode']??'');
        if($mode==='date'){$date=(string)($terms['validityDate']??'');return preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)===1?$date:null;}
        if($mode==='duration'){
            $days=(int)($terms['validityDays']??0);$base=DateTimeImmutable::createFromFormat('!Y-m-d',(string)($offer['documentDate']??''));
            return $days>0&&$base!==false?$base->modify('+'.$days.' days')->format('Y-m-d'):null;
        }
        return null;
    }

    /** @return array<string,mixed>|null Letzter abgegebener Stand der Kette (ohne Entwürfe und verworfene). */
    private function bindingRevision(string $rootId):?array
    {
        foreach($this->offers->revisions($rootId) as $revision){
            if(!in_array($revision['status'],['draft','discarded'],true)&&($revision['snapshot_etag']??null)!==null)return$revision;
        }
        return null;
    }

    /** @return array{pdf:string,fileName:string} */
    public function submittedPdf(string $offerId):array
    {
        if($this->pdfService===null)throw new RuntimeException('PDF-Erzeugung ist nicht konfiguriert.');
        $metadata=$this->offers->find($offerId);if($metadata===null||($metadata['submitted_pdf_sha256']??null)===null)throw new RuntimeException('Archivierte Angebots-PDF wurde nicht gefunden.');
        $pdf=$this->store->loadSubmittedPdf((string)$metadata['storage_key'],$offerId,(string)$metadata['submitted_pdf_sha256']);
        return['pdf'=>$pdf,'fileName'=>$this->pdfService->fileName(['offerNumber'=>$metadata['effective_offer_number']??$metadata['offer_number'],'documentDate'=>$metadata['document_date'],'revision'=>(int)($metadata['revision_number']??0),'documentType'=>$metadata['document_type']??'offer'])];
    }

    /** @param array<string,mixed> $metadata @return array<string,mixed> */
    private function submissionResult(array $metadata,bool $idempotent):array{return['submitted'=>true,'idempotent'=>$idempotent,'offerNumber'=>$metadata['effective_offer_number']??$metadata['offer_number'],'revision'=>(int)($metadata['revision_number']??0),'status'=>$metadata['status'],'submittedAt'=>$metadata['submitted_at'],'documentDate'=>$metadata['document_date'],'snapshotSha256'=>$metadata['snapshot_etag'],'pdfSha256'=>$metadata['submitted_pdf_sha256']];}

    /** @return array<string,mixed> */
    public function previewImport(string $offerId, array $imported, string $expectedEtag): array
    {
        $current = $this->loadDraft($offerId);
        if (!hash_equals($current['etag'], $expectedEtag)) {
            throw new OfferConflictException('Der Entwurf wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
        $prepared = $this->prepareImport(
            $imported,
            $current['offer']['objectId']!==null?(string)$current['offer']['objectId']:null,
            (string)$current['offer']['customerId'],
            $offerId,
            (string) $current['offer']['createdAt'],
            (string)($current['offer']['documentType']??'offer'),
            $current['offer']['orderId']??null,
        );
        // Beim Import in eine offene Revision bleibt die serverseitig verwaltete
        // Dokumentidentität erhalten; fremde Nummern und Revisionen werden ignoriert.
        $prepared['offerNumber']=$current['offer']['offerNumber']??null;
        $prepared['revision']=(int)($current['offer']['revision']??0);
        $calculated = $this->calculator->calculate($prepared);
        return [
            'offer' => $calculated,
            'changes' => [
                'title' => ['old' => $current['offer']['title'], 'new' => $prepared['title']],
                'nodes' => [
                    'old' => $this->countNodes($current['offer']['nodes']),
                    'new' => $this->countNodes($prepared['nodes']),
                ],
                'netTotal' => [
                    'old' => $current['offer']['calculation']['netTotal'] ?? '0.00',
                    'new' => $calculated['calculation']['netTotal'] ?? '0.00',
                ],
            ],
        ];
    }

    /** @param array<string,mixed> $imported */
    public function importExisting(string $offerId, array $imported, string $expectedEtag,?callable $writeGuard=null): string
    {
        $preview = $this->previewImport($offerId, $imported, $expectedEtag);
        return $this->saveDraft($offerId, $preview['offer'], $expectedEtag,$writeGuard);
    }

    /** @param array<string,mixed> $imported */
    public function importNew(?string $objectId,array $imported,?string $customerId=null,string $documentType='offer',?string $orderId=null,bool $requireActiveObject=true): string
    {
        $this->assertObject($objectId,$requireActiveObject);
        // Neue Angebote nur für aktive Kunden; Kopien bestehender Angebote behalten ihren Kunden.
        $customerId=(string)$customerId;$this->assertCustomer($customerId,$requireActiveObject);
        $storageKey=$objectId??$customerId;
        $id = Uuid::v4();
        if(!in_array($documentType,['offer','change_order'],true)||($documentType==='change_order'&&$orderId===null))throw new OfferValidationException(['Ungültige Dokumentart oder Auftragszuordnung.']);
        $this->assertChangeOrderWritable(['document_type'=>$documentType,'order_id'=>$orderId]);
        $prepared=$this->prepareImport($imported,$objectId,$customerId,$id,Clock::now(),$documentType,$orderId);
        $etag=$this->store->saveDraft($storageKey,$id,$prepared,null);
        $this->offers->create($id,$objectId,$customerId,$storageKey,$this->store->relativeDraftPath($storageKey,$id),$etag,$documentType,$orderId);
        return $id;
    }

    /**
     * Nachträge kaufmännisch abgeschlossener Aufträge sind vollständig schreibgeschützt (Phase 5.1,
     * E15): Entwurf speichern/importieren/löschen, Ansprechpartner, Revision, Abgabe, Statuswechsel.
     * Die Datenbank sichert dasselbe per Trigger ab (Migration 0066).
     *
     * @param array<string,mixed> $metadata Angebotszeile (document_type, order_id)
     */
    private function assertChangeOrderWritable(array $metadata): void
    {
        if (($metadata['document_type'] ?? 'offer') !== 'change_order' || ($metadata['order_id'] ?? null) === null) {
            return;
        }
        $statement = $this->pdo->prepare('SELECT * FROM orders WHERE id = :id');
        $statement->execute(['id' => (string) $metadata['order_id']]);
        $order = $statement->fetch(PDO::FETCH_ASSOC);
        if (is_array($order) && !OrderWorkRules::acceptsChanges($order)) {
            throw new OfferValidationException(['Der zugehörige Auftrag ist kaufmännisch abgeschlossen. Nachträge sind schreibgeschützt; ein Administrator kann die Abrechnung wieder öffnen.']);
        }
    }

    /** @param array<string,mixed> $offer @return array<string,mixed> */
    private function prepareImport(array $offer,?string $objectId,string $customerId,string $offerId,string $createdAt,string $documentType='offer',?string $orderId=null):array
    {
        $offer['schemaVersion'] = 1;
        $offer['id'] = $offerId;
        $offer['objectId'] = $objectId;
        $offer['customerId']=$customerId;
        $offer['documentType']=$documentType;
        $offer['orderId']=$orderId;
        $offer['offerNumber'] = null;
        $offer['revision'] = 0;
        $offer['status'] = 'draft';
        $offer['createdAt'] = $createdAt;
        $offer['updatedAt'] = Clock::now();
        unset($offer['submittedAt'],$offer['documentDate']);
        $offer = (new OfferNormalizer())->normalize($offer, true);
        (new OfferValidator())->validate($offer);
        $this->calculator->calculate($offer);
        return $offer;
    }

    /**
     * Objektzuordnung prüfen: beliebiges Objekt ohne Kundenfilter; neue Zuordnungen nur zu aktiven
     * (nicht archivierten) Objekten. Revisionen, Nachträge und Kopien behalten das bestehende Objekt.
     */
    private function assertObject(?string $objectId,bool $requireActive):void
    {
        if($objectId===null)return;
        $object=$this->objects->find($objectId);
        if($object===null)throw new OfferValidationException(['Objekt wurde nicht gefunden.']);
        if($requireActive&&(string)$object['status']==='archived')throw new OfferValidationException(['Das Objekt ist archiviert. Bitte ein aktives Objekt auswählen.']);
    }

    /** @return array<string,mixed>|null */
    private function customer(string $id):?array{return (new BusinessPartnerInfo($this->pdo))->customer($id);}

    /** @param list<array<string,mixed>> $nodes */
    private function countNodes(array $nodes): int
    {
        $count = count($nodes);
        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'title') {
                $count += $this->countNodes($node['children']);
            }
        }
        return $count;
    }

    /** @param list<array<string,mixed>> $nodes */
    private function assignNewNodeIds(array &$nodes): void
    {
        foreach ($nodes as &$node) {
            $node['id'] = Uuid::v4();
            if (($node['type'] ?? '') === 'title') {
                $this->assignNewNodeIds($node['children']);
            } elseif (($node['type'] ?? '') === 'position') {
                foreach ($node['components'] as &$component) {
                    $component['id'] = Uuid::v4();
                }
                unset($component);
            }
        }
        unset($node);
    }
}
