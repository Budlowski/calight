<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Customer\CustomerProjectValidationException;
use App\Infrastructure\Persistence\CustomerProjectRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Support\Clock;
use App\Support\ListQuery;
use App\Support\Uuid;
use DateTimeImmutable;
use PDOException;
use Throwable;

final readonly class CustomerProjectService
{
    /** Archivierungsstatus der Objekte (technisch projects.status). */
    public const STATUS_LABELS = ['active' => 'Aktiv', 'archived' => 'Archiviert'];
    /** Objekttypen: nur Organisation und Filter, keine abweichenden Pflichtfelder oder Abläufe. */
    public const OBJECT_TYPE_LABELS = [
        'building' => 'Gebäude / Liegenschaft', 'site' => 'Standort / Werk', 'facility' => 'Technische Anlage',
        'project' => 'Projekt / Bauvorhaben', 'other' => 'Sonstiges',
    ];

    /** @return array<string,mixed> */
    public function project(string $id):array{return $this->projectById($id);}
    /**
     * Objektstammdaten mit dem Nachweis eines früheren Kundenbezugs (vor Migration 0055).
     *
     * @return array<string,mixed>
     */
    public function projectDetail(string $id): array
    {
        $project = $this->projectById($id);
        $legacy = $this->repository->legacyCustomer($id);
        $project['legacyCustomer'] = $legacy === null ? null : [
            'customerId' => $legacy['customer_id'], 'customerNumber' => $legacy['customer_number'],
            'customerName' => $legacy['customer_name'], 'contactName' => $legacy['contact_name'],
            'previousStatus' => $legacy['previous_status'], 'migratedAt' => $legacy['migrated_at'],
        ];
        return $project;
    }
    public function __construct(private CustomerProjectRepository $repository, private NumberRangeRepository $numberRanges)
    {
    }

    /**
     * Objekte für die Bearbeitungsseite. Kunden werden seit Phase 4.5 ausschließlich in der
     * Kontaktverwaltung geführt (keine Kundenliste mehr in dieser Antwort).
     *
     * @return array{projects:list<array<string,mixed>>}
     */
    public function overview(): array
    {
        return ['projects' => array_map($this->mapProject(...), $this->repository->projects())];
    }

    /**
     * Seite der Objektübersicht für die Listenansicht.
     *
     * @param array<string,mixed> $parameters URL-Parameter (q, status, type, sort, dir, page, per_page)
     * @return array<string,mixed>
     */
    public function projectPage(array $parameters): array
    {
        $query = ListQuery::fromArray($parameters, CustomerProjectRepository::PROJECT_SORTS, 'updated', CustomerProjectRepository::PROJECT_FILTERS);
        $page = $this->repository->projectPage($query);
        $page['items'] = array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'projectNumber' => $row['project_number'],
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

    /** @param array<string,mixed> $input */
    public function createProject(array $input): array
    {
        $data = $this->projectData($input); $data['id'] = Uuid::v4(); $data['created_at'] = $data['updated_at'] = Clock::now();
        $this->repository->begin();
        try {
            $number = $this->nullable($input, 'projectNumber', 100);
            $data['project_number'] = $number === null
                ? $this->numberRanges->allocate('project', 'project', $data['id'], Uuid::v4(), new DateTimeImmutable())
                : $this->numberRanges->reserveManual('project', 'project', $data['id'], Uuid::v4(), $number, new DateTimeImmutable());
            $this->repository->insertProject($data); $this->repository->commit();
        } catch (Throwable $e) { $this->repository->rollBack(); $this->writeError($e); }
        return $this->projectById($data['id']);
    }

    /** @param array<string,mixed> $input */
    public function updateProject(string $id, array $input): array
    {
        $current = $this->requireProject($id); $data = $this->projectData($input); $data['id'] = $id; $data['updated_at'] = Clock::now();
        $this->repository->begin();
        try {
            if ($current['project_number'] === null) {
                $manual = $this->nullable($input, 'projectNumber', 100);
                $number = filter_var($input['autoProjectNumber'] ?? false, FILTER_VALIDATE_BOOL) || $manual === null
                    ? $this->numberRanges->allocate('project', 'project', $id, Uuid::v4(), new DateTimeImmutable())
                    : $this->numberRanges->reserveManual('project', 'project', $id, Uuid::v4(), $manual, new DateTimeImmutable());
                $this->repository->setProjectNumber($id, $number);
            }
            $this->repository->updateProject($data); $this->repository->commit();
        } catch (Throwable $e) { $this->repository->rollBack(); $this->writeError($e); }
        return $this->projectById($id);
    }

    /** @return array<string,mixed> */
    private function projectById(string $id): array { return $this->mapProject($this->requireProject($id)); }
    private function requireProject(string $id): array { $row=$this->repository->project($id); if(!$row) throw new CustomerProjectValidationException(['Objekt wurde nicht gefunden.']); return $row; }

    /**
     * Objektstammdaten. Objekte sind kundenunabhängig; ein Kundenbezug entsteht nur über
     * Angebote und Aufträge. Der Objekttyp dient ausschließlich der Organisation.
     */
    private function projectData(array $input): array
    {
        foreach (['customerId', 'contactId'] as $key) {
            if (trim((string) ($input[$key] ?? '')) !== '') $this->fail('Objekte werden keinem Kunden zugeordnet. Der Kundenbezug ergibt sich aus Angeboten und Aufträgen.');
        }
        $status=(string)($input['status']??'active'); if(!in_array($status,['active','archived'],true)) $this->fail('Ungültiger Objektstatus.');
        $type=$this->nullable($input,'objectType',20); if($type!==null && !in_array($type,CustomerProjectRepository::OBJECT_TYPES,true)) $this->fail('Ungültiger Objekttyp.');
        return ['name'=>$this->required($input,'name','Die Objektbezeichnung',200),'object_type'=>$type,'description'=>$this->text($input,'description',10000),
            'site_street'=>$this->text($input,'siteStreet',200),'site_house_number'=>$this->text($input,'siteHouseNumber',30),
            'site_postal_code'=>$this->text($input,'sitePostalCode',20),'site_city'=>$this->text($input,'siteCity',120),
            'site_country'=>$this->text($input,'siteCountry',100) ?: 'Deutschland','site_address'=>$this->text($input,'legacySiteAddress',2000),'status'=>$status];
    }

    private function mapProject(array $r): array { return ['id'=>$r['id'],'projectNumber'=>$r['project_number'],'name'=>$r['name'],'objectType'=>$r['object_type'],'description'=>$r['description'],'siteStreet'=>$r['site_street'],'siteHouseNumber'=>$r['site_house_number'],'sitePostalCode'=>$r['site_postal_code'],'siteCity'=>$r['site_city'],'siteCountry'=>$r['site_country'],'legacySiteAddress'=>$r['site_address'],'status'=>$r['status'],'updatedAt'=>$r['updated_at'],'offerCount'=>(int)($r['offer_count']??0),'orderCount'=>(int)($r['order_count']??0)]; }

    private function text(array $a,string $k,int $max): string { $v=trim((string)($a[$k]??'')); if(mb_strlen($v)>$max)$this->fail("Feld {$k} ist zu lang."); return $v; }
    private function nullable(array $a,string $k,int $max): ?string { $v=$this->text($a,$k,$max); return $v===''?null:$v; }
    private function required(array $a,string $k,string $label,int $max): string { $v=$this->text($a,$k,$max);if($v==='')$this->fail($label.' ist erforderlich.');return $v; }
    private function fail(string $message): never { throw new CustomerProjectValidationException([$message]); }
    private function writeError(Throwable $e): never { if($e instanceof CustomerProjectValidationException)throw $e;if($e instanceof PDOException && str_contains(strtolower($e->getMessage()),'unique'))$this->fail('Die vergebene Nummer wird bereits verwendet.');throw $e; }
}
