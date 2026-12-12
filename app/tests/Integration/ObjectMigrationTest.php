<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\CustomerProjectService;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\CustomerProjectRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Tests\TestCase;
use PDO;
use PDOException;

/**
 * Migration 0055: Bestehende, kundengebundene Projekte werden zu kundenunabhängigen Objekten.
 * Zuordnungen von Angeboten, Aufträgen, Berichten und Verläufen sowie Nummern bleiben erhalten;
 * der frühere Kundenbezug wird als unveränderlicher Nachweis gesichert.
 */
final class ObjectMigrationTest extends TestCase
{
    public function testLegacyProjectsBecomeCustomerIndependentObjectsWithoutLosingAssignments(): void
    {
        $tmp = sys_get_temp_dir() . '/calight-object-migration-' . bin2hex(random_bytes(6));
        mkdir($tmp . '/migrations', 0770, true);
        try {
            foreach (glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: [] as $file) {
                if (strcmp(basename($file), '0055') < 0) {
                    copy($file, $tmp . '/migrations/' . basename($file));
                }
            }
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, $tmp . '/migrations'))->migrate();
            $now = '2026-11-01T08:00:00Z';
            $pdo->exec("INSERT INTO users(id,username,password_hash,display_name,role,created_at,updated_at) VALUES('u1','buero','x','Büro','office','$now','$now')");
            $pdo->exec("INSERT INTO customers(id,customer_number,customer_type,company_name,created_at,updated_at) VALUES('c1','10001','company','Muster GmbH','$now','$now')");
            $pdo->exec("INSERT INTO customers(id,customer_number,customer_type,first_name,last_name,created_at,updated_at) VALUES('c2','10002','private','Erika','Beispiel','$now','$now')");
            $pdo->exec("INSERT INTO customer_contacts(id,customer_id,first_name,last_name,created_at,updated_at) VALUES('k1','c1','Max','Bauleiter','$now','$now')");
            $projects = $pdo->prepare('INSERT INTO projects(id,project_number,name,customer_id,contact_id,customer_name,status,site_city,created_at,updated_at)
                VALUES(:id,:number,:name,:customer,:contact,:customer_name,:status,:city,:now,:updated)');
            foreach ([
                ['p1', 'PR202601001', 'Werkhalle', 'c1', 'k1', '', 'draft', 'Ehningen', '2026-02-02T10:00:00Z'],
                ['p2', 'PR202601002', 'Wohnhaus', 'c2', null, '', 'completed', 'Böblingen', $now],
                ['p3', 'PR202601003', 'Altbestand', null, null, 'Freitext-Kunde', 'archived', '', $now],
                ['p4', 'PR202601004', 'Ohne Kunde', null, null, '', 'active', '', $now],
            ] as [$id, $number, $name, $customer, $contact, $customerName, $status, $city, $updated]) {
                $projects->execute(['id' => $id, 'number' => $number, 'name' => $name, 'customer' => $customer, 'contact' => $contact,
                    'customer_name' => $customerName, 'status' => $status, 'city' => $city, 'now' => $now, 'updated' => $updated]);
                $pdo->prepare("INSERT INTO assigned_numbers(id,number_range_id,business_number,entity_type,entity_id,counter_value,assigned_at)
                    SELECT :id,id,:number,'project',:entity,:counter,:now FROM number_ranges WHERE code='project'")
                    ->execute(['id' => 'n-' . $id, 'number' => $number, 'entity' => $id, 'counter' => (int) substr($number, -3), 'now' => $now]);
            }
            $pdo->exec("UPDATE number_ranges SET next_counter=5 WHERE code='project'");
            $offers = $pdo->prepare("INSERT INTO offers(id,project_id,customer_id,storage_key,offer_number,status,draft_relative_path,draft_etag,created_at,updated_at)
                VALUES(:id,:project,:customer,:id,:number,:status,'drafts/x.json','etag',:now,:now)");
            $offers->execute(['id' => 'of1', 'project' => 'p1', 'customer' => 'c1', 'number' => 'AG1', 'status' => 'submitted', 'now' => $now]);
            $offers->execute(['id' => 'of2', 'project' => 'p2', 'customer' => 'c2', 'number' => null, 'status' => 'draft', 'now' => $now]);
            $pdo->exec("INSERT INTO orders(id,order_number,customer_id,project_id,order_type,title,order_date,created_at,updated_at) VALUES('o1','A1','c1','p1','regie','Regie','2026-03-01','$now','$now')");
            $pdo->exec("INSERT INTO orders(id,order_number,customer_id,project_id,order_type,title,order_date,created_at,updated_at) VALUES('o2','A2','c2','p2','regie','Regie','2026-03-01','$now','$now')");
            $pdo->exec("INSERT INTO order_project_history(id,order_id,previous_project_id,new_project_id,changed_by_user_id,changed_at) VALUES('h1','o2','p1','p2','u1','$now')");
            $pdo->exec("INSERT INTO daily_reports(id,customer_id,project_id,order_id,report_date,activities,created_by_user_id,created_at,updated_at) VALUES('d1','c1','p1','o1','2026-03-02','Montage','u1','$now','$now')");
            $pdo->exec("INSERT INTO work_reports(id,customer_id,project_id,order_id,work_date,created_by_user_id,created_at,updated_at) VALUES('w1','c2','p2','o2','2026-03-03','u1','$now','$now')");
            $before = $this->assignments($pdo);

            copy(dirname(__DIR__, 2) . '/migrations/0055_objects.sql', $tmp . '/migrations/0055_objects.sql');
            $this->assertSame(['0055_objects'], (new Migrator($pdo, $tmp . '/migrations'))->migrate());

            // Alle Projekte bleiben als Objekte mit Nummer, Bezeichnung, Adresse und Änderungszeitpunkt erhalten.
            $rows = $pdo->query('SELECT id,project_number,name,customer_id,contact_id,customer_name,status,site_city,updated_at,object_type FROM projects ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            $this->assertSame(4, count($rows));
            $this->assertSame(['PR202601001', 'Werkhalle', null, null, '', 'active', 'Ehningen', '2026-02-02T10:00:00Z', null],
                [$rows[0]['project_number'], $rows[0]['name'], $rows[0]['customer_id'], $rows[0]['contact_id'], $rows[0]['customer_name'], $rows[0]['status'], $rows[0]['site_city'], $rows[0]['updated_at'], $rows[0]['object_type']]);
            $this->assertSame(['active', 'archived', 'active'], [$rows[1]['status'], $rows[2]['status'], $rows[3]['status']]);
            foreach ($rows as $row) {
                $this->assertSame([null, null, ''], [$row['customer_id'], $row['contact_id'], $row['customer_name']], 'Kundenbindung entfernt: ' . $row['id']);
            }

            // Zuordnungen von Angeboten, Aufträgen, Berichten und Verläufen bleiben unverändert.
            $this->assertSame($before, $this->assignments($pdo));
            $this->assertSame(4, (int) $pdo->query("SELECT COUNT(*) FROM assigned_numbers WHERE entity_type='project'")->fetchColumn());
            $this->assertSame(['Objekte', 'PR', 5], array_values($pdo->query("SELECT label,prefix,next_counter FROM number_ranges WHERE code='project'")->fetch(PDO::FETCH_NUM)));

            // Früherer Kundenbezug als unveränderlicher Nachweis (nicht für Objekte ohne Kunde und Altstatus).
            $legacy = $pdo->query('SELECT project_id,customer_id,customer_number,customer_name,contact_name,previous_status FROM project_legacy_customers ORDER BY project_id')->fetchAll(PDO::FETCH_NUM);
            $this->assertSame([
                ['p1', 'c1', '10001', 'Muster GmbH', 'Max Bauleiter', 'draft'],
                ['p2', 'c2', '10002', 'Erika Beispiel', '', 'completed'],
                ['p3', null, '', 'Freitext-Kunde', '', 'archived'],
            ], $legacy);
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE project_legacy_customers SET customer_name='X' WHERE project_id='p1'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("DELETE FROM project_legacy_customers WHERE project_id='p1'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE projects SET customer_id='c1' WHERE id='p4'"));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE projects SET status='completed' WHERE id='p4'"));

            $service = new CustomerProjectService(new CustomerProjectRepository($pdo), new NumberRangeRepository($pdo));
            $detail = $service->projectDetail('p1');
            $this->assertSame(['Muster GmbH', 'Max Bauleiter', 'draft'], [$detail['legacyCustomer']['customerName'], $detail['legacyCustomer']['contactName'], $detail['legacyCustomer']['previousStatus']]);
            $this->assertSame(null, $service->projectDetail('p4')['legacyCustomer']);
            $this->assertSame([1, 1], [$detail['offerCount'], $detail['orderCount']]);
            // Neue Objekte setzen den Zähler fort.
            $this->assertSame('5', substr($service->createProject(['name' => 'Neues Objekt'])['projectNumber'], -1));

            $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
        } finally {
            $pdo = null;
            $this->remove($tmp);
        }
    }

    /** @return array<string,list<array<int,mixed>>> */
    private function assignments(PDO $pdo): array
    {
        $result = [];
        foreach ([
            'offers' => 'SELECT id,project_id,customer_id,status,offer_number,updated_at FROM offers ORDER BY id',
            'orders' => 'SELECT id,project_id,customer_id,updated_at FROM orders ORDER BY id',
            'history' => 'SELECT id,previous_project_id,new_project_id FROM order_project_history ORDER BY id',
            'daily' => 'SELECT id,project_id,customer_id FROM daily_reports ORDER BY id',
            'work' => 'SELECT id,project_id,customer_id FROM work_reports ORDER BY id',
            'numbers' => "SELECT business_number,entity_id,counter_value FROM assigned_numbers WHERE entity_type='project' ORDER BY entity_id",
        ] as $key => $sql) {
            $result[$key] = $pdo->query($sql)->fetchAll(PDO::FETCH_NUM);
        }
        return $result;
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
