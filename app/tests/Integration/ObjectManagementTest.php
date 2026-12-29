<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\ObjectService;
use App\Domain\Objects\ObjectValidationException;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\ObjectRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Tests\TestCase;
use PDO;
use PDOException;

final class ObjectManagementTest extends TestCase
{
    public function testCustomerIndependentObjects(): void
    {
        [$service,$pdo,$temporary]=$this->service();
        try {
            // Kunden entstehen seit Phase 4.5 nur in der Kontaktverwaltung (Kontakt + Kundenrolle).
            $customerId=self::insertCustomer($pdo,['company_name'=>'Muster Elektro GmbH','customer_number'=>'10003'],[['first_name'=>'Erika','last_name'=>'Muster','function'=>'Bauleitung']]);
            $manualId=self::insertCustomer($pdo,['customer_type'=>'private','first_name'=>'Hans','last_name'=>'Handwerk','customer_number'=>'12000']);
            $personId=self::firstContactPerson($pdo,$customerId);

            // Objekte sind kundenunabhängige Stammdaten (Migration 0055).
            $object=$service->createObject([
                'name'=>'Werkhalle Nord','description'=>'Interne Notiz','objectType'=>'building','siteStreet'=>'Baustellenweg','siteHouseNumber'=>'8',
                'sitePostalCode'=>'54321','siteCity'=>'Bauort','siteCountry'=>'Deutschland',
            ]);
            $this->assertTrue(str_starts_with($object['objectNumber'],'PR'),'Objektnummer stammt nicht aus dem Nummernkreis.');
            $this->assertSame('active',$object['status']);
            $this->assertSame('building',$object['objectType']);
            $this->assertSame('Bauort',$object['siteCity']);
            $this->assertTrue(!array_key_exists('customerId',$object),'Objekt liefert einen Kundenbezug.');
            $this->assertSame([null,null,''],array_values($pdo->query('SELECT customer_id,contact_id,customer_name FROM objects WHERE id='.$pdo->quote($object['id']))->fetch(PDO::FETCH_NUM)));
            $this->assertSame(null,$service->objectDetail($object['id'])['legacyCustomer']);
            $untyped=$service->createObject(['name'=>'Ohne Typ']);
            $this->assertSame(null,$untyped['objectType']);
            $this->assertSame(1,(int)$pdo->query("SELECT COUNT(*) FROM assigned_numbers WHERE entity_type='object' AND entity_id=".$pdo->quote($untyped['id']))->fetchColumn());

            // Kundenbindung, Altstatus und unbekannte Typen werden abgelehnt.
            $this->assertThrows(ObjectValidationException::class,fn()=>$service->createObject(['name'=>'Mit Kunde','customerId'=>$customerId]));
            $this->assertThrows(ObjectValidationException::class,fn()=>$service->createObject(['name'=>'Mit Kontakt','contactId'=>$personId]));
            $this->assertThrows(ObjectValidationException::class,fn()=>$service->createObject(['name'=>'Alter Status','status'=>'completed']));
            $this->assertThrows(ObjectValidationException::class,fn()=>$service->createObject(['name'=>'Falscher Typ','objectType'=>'hierarchy']));
            $this->assertThrows(ObjectValidationException::class,fn()=>$service->createObject(['name'=>'']));
            $this->assertThrows(PDOException::class,fn()=>$pdo->prepare('UPDATE objects SET customer_id=:customer WHERE id=:id')->execute(['customer'=>$customerId,'id'=>$object['id']]));
            $this->assertThrows(PDOException::class,fn()=>$pdo->prepare("UPDATE objects SET status='completed' WHERE id=:id")->execute(['id'=>$object['id']]));
            $this->assertThrows(PDOException::class,fn()=>$pdo->exec("INSERT INTO objects(id,name,customer_name,status,created_at,updated_at) VALUES('x','Direkt','Kunde','active','2026-01-01','2026-01-01')"));

            $objectOverview=$service->object($object['id']);
            $this->assertSame(0,$objectOverview['offerCount']);
            $this->assertSame(0,$objectOverview['orderCount']);
            $this->assertTrue($objectOverview['updatedAt']!=='');

            $changed=$service->updateObject($object['id'],[
                'objectNumber'=>$object['objectNumber'],'name'=>'Werkhalle Süd','description'=>'','objectType'=>'site',
                'siteStreet'=>'Neuer Weg','siteHouseNumber'=>'1','sitePostalCode'=>'11111','siteCity'=>'Neuort','siteCountry'=>'Deutschland','status'=>'archived',
            ]);
            $this->assertSame(['Werkhalle Süd','site','archived','Neuort',$object['objectNumber']],[$changed['name'],$changed['objectType'],$changed['status'],$changed['siteCity'],$changed['objectNumber']]);
            $this->assertSame('active',$service->updateObject($object['id'],['name'=>'Werkhalle Süd','objectType'=>'','status'=>'active'])['status']);
            $this->assertThrows(ObjectValidationException::class,fn()=>$service->updateObject($object['id'],['name'=>'Werkhalle Süd','customerId'=>$manualId]));
            $this->assertThrows(ObjectValidationException::class,fn()=>$service->object('00000000-0000-4000-8000-000000000000'));

            // Kunden ohne Vorgänge sind unabhängig von vorhandenen Objekten löschbar; Objekte bleiben erhalten.
            $delete=$pdo->prepare('DELETE FROM customers WHERE id=:id');$delete->execute(['id'=>$manualId]);
            $this->assertSame(1,$delete->rowCount());
            $this->assertSame(2,(int)$pdo->query('SELECT COUNT(*) FROM objects')->fetchColumn());

        } finally { $this->removeTree($temporary); }
    }

    /** @return array{ObjectService,PDO,string} */
    private function service(): array
    {
        $root=dirname(__DIR__,2);$temporary=sys_get_temp_dir().'/kalkulation-customer-test-'.bin2hex(random_bytes(8));mkdir($temporary,0770,true);
        $pdo=ConnectionFactory::create($temporary.'/app.sqlite');(new Migrator($pdo,$root.'/migrations'))->migrate();
        return [new ObjectService(new ObjectRepository($pdo),new NumberRangeRepository($pdo)),$pdo,$temporary];
    }
    private function removeTree(string $path): void { if(!is_dir($path))return;foreach(scandir($path)?:[] as $item){if($item==='.'||$item==='..')continue;$child=$path.'/'.$item;is_dir($child)?$this->removeTree($child):unlink($child);}rmdir($path); }
}
