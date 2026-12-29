<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Objects\ObjectValidationException;
use App\Infrastructure\Persistence\ObjectRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Security\ContactBookAccess;
use App\Support\Clock;
use App\Support\ListQuery;
use App\Support\Uuid;
use DateTimeImmutable;
use PDOException;
use Throwable;

final readonly class ObjectService
{
    /** Archivierungsstatus der Objekte (objects.status). */
    public const STATUS_LABELS = ['active' => 'Aktiv', 'archived' => 'Archiviert'];
    /** Objekttypen: nur Organisation und Filter, keine abweichenden Pflichtfelder oder Abläufe. */
    public const OBJECT_TYPE_LABELS = [
        'building' => 'Gebäude / Liegenschaft', 'site' => 'Standort / Werk', 'facility' => 'Technische Anlage',
        'project' => 'Projekt / Bauvorhaben', 'other' => 'Sonstiges',
    ];

    /** @return array<string,mixed> */
    public function object(string $id):array{return $this->objectById($id);}

    /**
     * Objektbezogene Ansprechpartner (Migration 0063) für Detail- und Bearbeitungsseite.
     *
     * @param array<string,mixed> $actor
     * @return list<array<string,mixed>>
     */
    public function contacts(string $id, array $actor): array
    {
        $this->requireObject($id);
        return $this->objectContacts()->forObject($id, $actor, $this->books);
    }
    /**
     * Objektstammdaten mit dem Nachweis eines früheren Kundenbezugs (vor Migration 0055).
     *
     * @return array<string,mixed>
     */
    public function objectDetail(string $id): array
    {
        $object = $this->objectById($id);
        $legacy = $this->repository->legacyCustomer($id);
        $object['legacyCustomer'] = $legacy === null ? null : [
            'customerId' => $legacy['customer_id'], 'customerNumber' => $legacy['customer_number'],
            'customerName' => $legacy['customer_name'], 'contactName' => $legacy['contact_name'],
            'previousStatus' => $legacy['previous_status'], 'migratedAt' => $legacy['migrated_at'],
        ];
        return $object;
    }
    /**
     * $books ist für das Speichern objektbezogener Ansprechpartner nötig (Leserecht im Kontaktbuch
     * bei neuen Zuordnungen); ohne bleiben Anfragen mit „contacts“ abgelehnt.
     */
    public function __construct(private ObjectRepository $repository, private NumberRangeRepository $numberRanges, private ?ContactBookAccess $books = null)
    {
    }

    private function objectContacts(): ObjectContacts
    {
        return new ObjectContacts($this->repository->pdo());
    }

    /**
     * Ansprechpartner mit dem Objekt speichern (nur wenn „contacts“ mitgesendet wird).
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $actor
     */
    private function saveContacts(string $id, array $input, ?array $actor, string $now): void
    {
        if (!array_key_exists('contacts', $input)) {
            return;
        }
        if ($this->books === null || $actor === null) {
            $this->fail('Ansprechpartner können hier nicht gespeichert werden.');
        }
        $this->objectContacts()->replace($id, $input['contacts'], $actor, $this->books, $now);
    }

    /**
     * Seite der Objektübersicht für die Listenansicht.
     *
     * @param array<string,mixed> $parameters URL-Parameter (q, status, type, sort, dir, page, per_page)
     * @return array<string,mixed>
     */
    public function objectPage(array $parameters): array
    {
        $query = ListQuery::fromArray($parameters, ObjectRepository::OBJECT_SORTS, 'updated', ObjectRepository::OBJECT_FILTERS);
        $page = $this->repository->objectPage($query);
        $page['items'] = array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'objectNumber' => $row['object_number'],
            'name' => $row['name'],
            'objectType' => $row['object_type'],
            'status' => $row['status'],
            'siteStreet' => trim($row['site_street'] . ' ' . $row['site_house_number']),
            'sitePostalCode' => $row['site_postal_code'],
            'siteCity' => $row['site_city'],
            'offerCount' => (int) $row['offer_count'],
            'orderCount' => (int) $row['order_count'],
            'updatedAt' => $row['updated_at'],
        ], $page['items']);
        return $page;
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $actor für objektbezogene Ansprechpartner
     */
    public function createObject(array $input, ?array $actor = null): array
    {
        $data = $this->objectData($input); $data['id'] = Uuid::v4(); $data['created_at'] = $data['updated_at'] = Clock::now();
        $this->repository->begin();
        try {
            $number = $this->nullable($input, 'objectNumber', 100);
            $data['object_number'] = $number === null
                ? $this->numberRanges->allocate('object', 'object', $data['id'], Uuid::v4(), new DateTimeImmutable())
                : $this->numberRanges->reserveManual('object', 'object', $data['id'], Uuid::v4(), $number, new DateTimeImmutable());
            $this->repository->insertObject($data); $this->saveContacts($data['id'], $input, $actor, $data['updated_at']); $this->repository->commit();
        } catch (Throwable $e) { $this->repository->rollBack(); $this->writeError($e); }
        return $this->objectById($data['id']);
    }

    /**
     * Objekt speichern. Mit „version“ (Stand beim Öffnen) wird eine zwischenzeitliche Änderung durch
     * andere atomar erkannt (UPDATE … WHERE version = erwartet) und abgelehnt, statt sie still zu
     * überschreiben. Stammdaten und Ansprechpartner werden in derselben Transaktion gespeichert;
     * bei einem Konflikt wird nichts geändert.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $actor für objektbezogene Ansprechpartner
     */
    public function updateObject(string $id, array $input, ?array $actor = null): array
    {
        $this->requireObject($id); $data = $this->objectData($input); $data['id'] = $id; $data['updated_at'] = Clock::now();
        $this->repository->begin();
        try {
            $current = $this->requireObject($id);
            $expected = isset($input['version']) && is_numeric($input['version']) ? (int) $input['version'] : (int) $current['version'];
            if ($expected !== (int) $current['version']) $this->fail(self::CONFLICT);
            if ($current['object_number'] === null) {
                $manual = $this->nullable($input, 'objectNumber', 100);
                $number = filter_var($input['autoObjectNumber'] ?? false, FILTER_VALIDATE_BOOL) || $manual === null
                    ? $this->numberRanges->allocate('object', 'object', $id, Uuid::v4(), new DateTimeImmutable())
                    : $this->numberRanges->reserveManual('object', 'object', $id, Uuid::v4(), $manual, new DateTimeImmutable());
                $this->repository->setObjectNumber($id, $number);
            }
            if (!$this->repository->updateObject($data, $expected)) $this->fail(self::CONFLICT);
            $this->saveContacts($id, $input, $actor, $data['updated_at']); $this->repository->commit();
        } catch (Throwable $e) { $this->repository->rollBack(); $this->writeError($e); }
        return $this->objectById($id);
    }

    /** @return array<string,mixed> */
    private function objectById(string $id): array { return $this->mapObject($this->requireObject($id)); }
    private function requireObject(string $id): array { $row=$this->repository->object($id); if(!$row) throw new ObjectValidationException(['Objekt wurde nicht gefunden.']); return $row; }

    /**
     * Objektstammdaten. Objekte sind kundenunabhängig; ein Kundenbezug entsteht nur über
     * Angebote und Aufträge. Der Objekttyp dient ausschließlich der Organisation.
     */
    private function objectData(array $input): array
    {
        foreach (['customerId', 'contactId'] as $key) {
            if (trim((string) ($input[$key] ?? '')) !== '') $this->fail('Objekte werden keinem Kunden zugeordnet. Der Kundenbezug ergibt sich aus Angeboten und Aufträgen.');
        }
        $status=(string)($input['status']??'active'); if(!in_array($status,['active','archived'],true)) $this->fail('Ungültiger Objektstatus.');
        $type=$this->nullable($input,'objectType',20); if($type!==null && !in_array($type,ObjectRepository::OBJECT_TYPES,true)) $this->fail('Ungültiger Objekttyp.');
        return ['name'=>$this->required($input,'name','Die Objektbezeichnung',200),'object_type'=>$type,'description'=>$this->text($input,'description',10000),
            'site_street'=>$this->text($input,'siteStreet',200),'site_house_number'=>$this->text($input,'siteHouseNumber',30),
            'site_postal_code'=>$this->text($input,'sitePostalCode',20),'site_city'=>$this->text($input,'siteCity',120),
            'site_country'=>$this->text($input,'siteCountry',100) ?: 'Deutschland','site_address'=>$this->text($input,'legacySiteAddress',2000),'status'=>$status];
    }

    private function mapObject(array $r): array { return ['id'=>$r['id'],'objectNumber'=>$r['object_number'],'name'=>$r['name'],'objectType'=>$r['object_type'],'description'=>$r['description'],'siteStreet'=>$r['site_street'],'siteHouseNumber'=>$r['site_house_number'],'sitePostalCode'=>$r['site_postal_code'],'siteCity'=>$r['site_city'],'siteCountry'=>$r['site_country'],'legacySiteAddress'=>$r['site_address'],'status'=>$r['status'],'version'=>(int)($r['version']??1),'updatedAt'=>$r['updated_at'],'offerCount'=>(int)($r['offer_count']??0),'orderCount'=>(int)($r['order_count']??0)]; }

    private function text(array $a,string $k,int $max): string { $v=trim((string)($a[$k]??'')); if(mb_strlen($v)>$max)$this->fail("Feld {$k} ist zu lang."); return $v; }
    private function nullable(array $a,string $k,int $max): ?string { $v=$this->text($a,$k,$max); return $v===''?null:$v; }
    private function required(array $a,string $k,string $label,int $max): string { $v=$this->text($a,$k,$max);if($v==='')$this->fail($label.' ist erforderlich.');return $v; }
    private const CONFLICT = 'Das Objekt wurde zwischenzeitlich von anderer Seite geändert. Ihre Eingaben wurden nicht gespeichert und bleiben erhalten; bitte die Seite in einem neuen Tab öffnen, Änderungen abgleichen und erneut speichern.';
    private function fail(string $message): never { throw new ObjectValidationException([$message]); }
    private function writeError(Throwable $e): never { if($e instanceof ObjectValidationException)throw $e;if($e instanceof PDOException && str_contains(strtolower($e->getMessage()),'unique'))$this->fail('Die vergebene Nummer wird bereits verwendet.');throw $e; }
}
