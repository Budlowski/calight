<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Domain\Calculation\PriceCalculator;
use App\Infrastructure\Persistence\OfferConflictException;
use App\Domain\Offer\OfferValidationException;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Domain\Order\OrderValidationException;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Support\Uuid;
use App\Tests\TestCase;
use PDOException;

/** Phase 5.9.1: FUNC-021 (Entwürfe verwerfen), FUNC-002 (Ablehnung trotz Auftrag), FUNC-003 (Auftrag löschen). Eigene Testdaten. */
final class OfferDiscardOrderDeletionTest extends TestCase
{
    public function testDiscardReactivateRejectGuardAndOrderDeletion(): void
    {
        $root = dirname(__DIR__, 2); $tmp = sys_get_temp_dir() . '/calight-discard-' . bin2hex(random_bytes(6)); mkdir($tmp, 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite'); (new Migrator($pdo, $root . '/migrations'))->migrate();
            $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES('u-test','test','hash','Testperson','admin',1,'2026-11-01T08:00:00Z','2026-11-01T08:00:00Z')")->execute();
            $actor = ['id' => 'u-test', 'role' => 'admin'];
            $repository = new OfferRepository($pdo); $validator = new OfferValidator(); $calculator = new OfferCalculator(new PriceCalculator());
            $numbers = new NumberRangeRepository($pdo);
            $service = new OfferService($pdo, new ObjectLookupRepository($pdo), $repository, new OfferJsonStore($tmp . '/offers', $validator), $calculator, $numbers,
                new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            [$object, $customer] = self::objectAndCustomer($pdo, 'Verwerfen', 'Kunde Verwerfen', 'Baustelle');

            // Entwurf verwerfen: keine Nummer, kein PDF, Protokoll; reaktivieren.
            $draft = $service->createDraft($object, 'Nie abgegeben', $customer);
            $service->discard($draft, 'Doppelt angelegt', $actor);
            $row = $repository->find($draft);
            $this->assertSame('discarded', $row['status']); $this->assertSame(null, $row['offer_number']); $this->assertSame(null, $row['submitted_pdf_sha256']);
            $this->assertThrows(OfferConflictException::class, fn () => $service->discard($draft, '', $actor));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE offers SET draft_version = draft_version + 1 WHERE id = '" . $draft . "'"));
            $this->assertSame(1, count(array_filter($repository->events($draft), static fn (array $e): bool => $e['action'] === 'discarded')));
            $service->reactivate($draft, $actor);
            $this->assertSame('draft', $repository->find($draft)['status']);

            // Abgegebenes Angebot kann nicht verworfen werden.
            $loaded = $service->loadDraft($draft); $document = $loaded['offer'];
            $document['nodes'] = [['id' => Uuid::v4(), 'type' => 'position', 'positionType' => 'normal', 'workStatus' => 'done', 'shortText' => 'Leistung', 'longText' => '', 'quantity' => '1.000', 'unit' => 'Stk.', 'manualUnitPrice' => '100.00', 'components' => []]];
            $etag = $service->saveDraft($draft, $document, $loaded['etag']);
            $service->submitOffer($draft, $etag, null, '2026-11-09', true);
            $this->assertThrows(OfferValidationException::class, fn () => $service->discard($draft, '', $actor));

            // Revision verwerfen: verbindliche Revision 0 bleibt maßgeblich, Nummer der Revision wird nicht wiederverwendet.
            $rev1 = $service->createRevision($draft); $this->assertSame(1, $rev1['revision']);
            $service->discard($rev1['id'], '', $actor);
            $rev2 = $service->createRevision($draft); $this->assertSame(2, $rev2['revision']);
            $this->assertThrows(OfferValidationException::class, fn () => $service->reactivate($rev1['id'], $actor));
            $service->deleteDraft($rev2['id']);

            // FUNC-002: Ablehnung trotz Auftrag ist gesperrt (Service und Trigger).
            $service->changeStatus($draft, 'submitted', 'commissioned', $actor);
            $orders = new OrderService($pdo, new OrderRepository($pdo), $repository, $service, $numbers);
            $order = $orders->createFromOffer($draft);
            $this->assertThrows(OfferValidationException::class, fn () => $service->changeStatus($draft, 'commissioned', 'rejected', $actor));
            $this->assertThrows(PDOException::class, fn () => $pdo->exec("UPDATE offers SET status = 'rejected' WHERE id = '" . $draft . "'"));

            // FUNC-003: Löschen nur mit Nummernbestätigung, Angebot wieder „Abgegeben“, Nummer nie wiederverwendet.
            $check = $orders->deletionCheck($order['id']); $this->assertTrue($check['deletable']);
            $this->assertThrows(OrderValidationException::class, fn () => $orders->deleteOrder($order['id'], 'falsch', '', $actor));
            $orders->deleteOrder($order['id'], $order['orderNumber'], 'Versehentlich', $actor);
            $this->assertSame('submitted', $repository->find($draft)['status']);
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM order_deletions')->fetchColumn());
            $this->assertThrows(PDOException::class, fn () => $pdo->prepare("INSERT INTO orders (id,order_number,customer_id,order_type,title,description,order_date,status,created_at,updated_at) VALUES ('x',:n,:c,'regie','t','','2026-11-10','open','2026-11-10T08:00:00Z','2026-11-10T08:00:00Z')")->execute(['n' => $order['orderNumber'], 'c' => $customer]));
            $service->changeStatus($draft, 'submitted', 'commissioned', $actor);
            $second = $orders->createFromOffer($draft);
            $this->assertTrue($second['orderNumber'] !== $order['orderNumber']);

            // Folgedaten blockieren: Nachtrag am Auftrag.
            $orders->createChangeOrder($second['id'], 'Nachtrag');
            $this->assertSame(false, $orders->deletionCheck($second['id'])['deletable']);
            $this->assertThrows(OrderValidationException::class, fn () => $orders->deleteOrder($second['id'], $second['orderNumber'], '', $actor));
            $this->assertSame('ok', (string) $pdo->query('PRAGMA integrity_check')->fetchColumn());
            $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
        } finally { $this->remove($tmp); }
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) return; foreach (scandir($path) ?: [] as $item) { if ($item === '.' || $item === '..') continue; $child = $path . '/' . $item; is_dir($child) ? $this->remove($child) : unlink($child); } rmdir($path);
    }
}
