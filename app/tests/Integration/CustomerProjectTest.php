<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\CustomerProjectService;
use App\Domain\Customer\CustomerProjectValidationException;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\CustomerProjectRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Tests\TestCase;
use PDO;
use PDOException;

final class CustomerProjectTest extends TestCase
{
    public function testCustomersAndCustomerIndependentObjects(): void
    {
        [$service,$pdo,$temporary]=$this->service();
        try {
            $customer=$service->createCustomer([
                'customerType'=>'company','companyName'=>'Muster Elektro GmbH','street'=>'Werkstraße','houseNumber'=>'12',
                'postalCode'=>'12345','city'=>'Musterstadt','country'=>'Deutschland','email'=>'info@example.test',
                'contacts'=>[
                    ['firstName'=>'Erika','lastName'=>'Muster','function'=>'Bauleitung','email'=>'erika@example.test','phone'=>'0123'],
                    ['firstName'=>'Max','lastName'=>'Muster','function'=>'Einkauf'],
                ],
                'addresses'=>[
                    ['addressType'=>'invoice','label'=>'Buchhaltung','street'=>'Rechnungsweg','houseNumber'=>'3','postalCode'=>'12345','city'=>'Musterstadt','country'=>'Deutschland'],
                    ['addressType'=>'site','label'=>'Halle 2','street'=>'Baustellenweg','houseNumber'=>'8','postalCode'=>'54321','city'=>'Bauort','country'=>'Deutschland'],
                ],
            ]);
            $this->assertSame('10003',$customer['customerNumber']);
            $this->assertSame(2,count($customer['contacts']),'Ansprechpartner wurden beim Anlegen nicht gespeichert.');
            $this->assertSame(2,count($customer['addresses']),'Adressen wurden beim Anlegen nicht gespeichert.');

            $manual=$service->createCustomer(['customerNumber'=>'12000','customerType'=>'private','firstName'=>'Hans','lastName'=>'Handwerk']);
            $this->assertSame('12000',$manual['customerNumber']);
            $this->assertThrows(CustomerProjectValidationException::class,fn()=> $service->createCustomer(['customerNumber'=>'12000','customerType'=>'company','companyName'=>'Doppelt']));

            // Objekte sind kundenunabhängige Stammdaten (Migration 0055).
            $project=$service->createProject([
                'name'=>'Werkhalle Nord','description'=>'Interne Notiz','objectType'=>'building','siteStreet'=>'Baustellenweg','siteHouseNumber'=>'8',
                'sitePostalCode'=>'54321','siteCity'=>'Bauort','siteCountry'=>'Deutschland',
            ]);
            $this->assertTrue(str_starts_with($project['projectNumber'],'PR'),'Objektnummer stammt nicht aus dem Nummernkreis.');
            $this->assertSame('active',$project['status']);
            $this->assertSame('building',$project['objectType']);
            $this->assertSame('Bauort',$project['siteCity']);
            $this->assertTrue(!array_key_exists('customerId',$project),'Objekt liefert einen Kundenbezug.');
            $this->assertSame([null,null,''],array_values($pdo->query('SELECT customer_id,contact_id,customer_name FROM projects WHERE id='.$pdo->quote($project['id']))->fetch(PDO::FETCH_NUM)));
            $this->assertSame(null,$service->projectDetail($project['id'])['legacyCustomer']);
            $untyped=$service->createProject(['name'=>'Ohne Typ']);
            $this->assertSame(null,$untyped['objectType']);
            $this->assertSame(1,(int)$pdo->query("SELECT COUNT(*) FROM assigned_numbers WHERE entity_type='project' AND entity_id=".$pdo->quote($untyped['id']))->fetchColumn());

            // Kundenbindung, Altstatus und unbekannte Typen werden abgelehnt.
            $this->assertThrows(CustomerProjectValidationException::class,fn()=>$service->createProject(['name'=>'Mit Kunde','customerId'=>$customer['id']]));
            $this->assertThrows(CustomerProjectValidationException::class,fn()=>$service->createProject(['name'=>'Mit Kontakt','contactId'=>$customer['contacts'][0]['id']]));
            $this->assertThrows(CustomerProjectValidationException::class,fn()=>$service->createProject(['name'=>'Alter Status','status'=>'completed']));
            $this->assertThrows(CustomerProjectValidationException::class,fn()=>$service->createProject(['name'=>'Falscher Typ','objectType'=>'hierarchy']));
            $this->assertThrows(CustomerProjectValidationException::class,fn()=>$service->createProject(['name'=>'']));
            $this->assertThrows(PDOException::class,fn()=>$pdo->prepare('UPDATE projects SET customer_id=:customer WHERE id=:id')->execute(['customer'=>$customer['id'],'id'=>$project['id']]));
            $this->assertThrows(PDOException::class,fn()=>$pdo->prepare("UPDATE projects SET status='completed' WHERE id=:id")->execute(['id'=>$project['id']]));
            $this->assertThrows(PDOException::class,fn()=>$pdo->exec("INSERT INTO projects(id,name,customer_name,status,created_at,updated_at) VALUES('x','Direkt','Kunde','active','2026-01-01','2026-01-01')"));

            $overview=$service->overview();
            $customerOverview=array_values(array_filter($overview['customers'],fn($item)=>$item['id']===$customer['id']))[0];
            $projectOverview=array_values(array_filter($overview['projects'],fn($item)=>$item['id']===$project['id']))[0];
            $this->assertSame(0,$customerOverview['projectCount'],'Kunde zählt Objekte ohne Vorgang.');
            $this->assertSame(0,$projectOverview['offerCount']);
            $this->assertSame(0,$projectOverview['orderCount']);
            $this->assertTrue($customerOverview['updatedAt']!=='');
            $this->assertTrue($projectOverview['updatedAt']!=='');

            $customer['companyName']='Muster Elektro & Technik GmbH';
            $customer['contacts'][0]['phone']='0999';
            $updated=$service->updateCustomer($customer['id'],$customer);
            $this->assertSame('Muster Elektro & Technik GmbH',$updated['companyName']);
            $this->assertSame('0999',$updated['contacts'][0]['phone']);

            $changed=$service->updateProject($project['id'],[
                'projectNumber'=>$project['projectNumber'],'name'=>'Werkhalle Süd','description'=>'','objectType'=>'site',
                'siteStreet'=>'Neuer Weg','siteHouseNumber'=>'1','sitePostalCode'=>'11111','siteCity'=>'Neuort','siteCountry'=>'Deutschland','status'=>'archived',
            ]);
            $this->assertSame(['Werkhalle Süd','site','archived','Neuort',$project['projectNumber']],[$changed['name'],$changed['objectType'],$changed['status'],$changed['siteCity'],$changed['projectNumber']]);
            $this->assertSame('active',$service->updateProject($project['id'],['name'=>'Werkhalle Süd','objectType'=>'','status'=>'active'])['status']);
            $this->assertThrows(CustomerProjectValidationException::class,fn()=>$service->updateProject($project['id'],['name'=>'Werkhalle Süd','customerId'=>$manual['id']]));
            $this->assertThrows(CustomerProjectValidationException::class,fn()=>$service->project('00000000-0000-4000-8000-000000000000'));
            $this->assertSame(false,$service->setCustomerArchived($customer['id'],true)['active']);

            // Kunden ohne Vorgänge sind unabhängig von vorhandenen Objekten löschbar; Objekte bleiben erhalten.
            $delete=$pdo->prepare('DELETE FROM customers WHERE id=:id');$delete->execute(['id'=>$manual['id']]);
            $this->assertSame(1,$delete->rowCount());
            $this->assertSame(2,(int)$pdo->query('SELECT COUNT(*) FROM projects')->fetchColumn());

            $copy=$service->copyCustomer($customer['id']);
            $this->assertSame('10004',$copy['customerNumber']);
            $this->assertSame(2,count($copy['contacts']),'Ansprechpartner wurden beim Kopieren nicht übernommen.');
        } finally { $this->removeTree($temporary); }
    }

    /** @return array{CustomerProjectService,PDO,string} */
    private function service(): array
    {
        $root=dirname(__DIR__,2);$temporary=sys_get_temp_dir().'/kalkulation-customer-test-'.bin2hex(random_bytes(8));mkdir($temporary,0770,true);
        $pdo=ConnectionFactory::create($temporary.'/app.sqlite');(new Migrator($pdo,$root.'/migrations'))->migrate();
        return [new CustomerProjectService(new CustomerProjectRepository($pdo),new NumberRangeRepository($pdo)),$pdo,$temporary];
    }
    private function removeTree(string $path): void { if(!is_dir($path))return;foreach(scandir($path)?:[] as $item){if($item==='.'||$item==='..')continue;$child=$path.'/'.$item;is_dir($child)?$this->removeTree($child):unlink($child);}rmdir($path); }
}
