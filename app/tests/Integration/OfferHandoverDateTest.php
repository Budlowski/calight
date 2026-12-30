<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\OfferPdfService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidationException;
use App\Domain\Offer\OfferValidator;
use App\Http\AccessDeniedException;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Support\Clock;
use App\Support\Uuid;
use App\Tests\TestCase;
use DateTimeImmutable;
use PDO;

/**
 * Tatsächliches Abgabedatum (Migration 0004, 1.0.0-rc.2): Erfassung beim Abgeben, nachträgliche Korrektur ohne
 * Revision, Protokoll, Grenzen; Nummer, Dokumentdatum, Festschreibung, Snapshot, Archiv-PDF und Prüfsummen bleiben.
 * Eigene, isolierte Testdaten.
 */
final class OfferHandoverDateTest extends TestCase
{
    private const ADMIN = ['id' => 'u-admin', 'role' => 'admin'];

    public function testTakenOverOfferKeepsArchiveAndCanBeCorrectedAcrossTheYearBoundary(): void
    {
        $this->with(function (PDO $pdo, OfferService $service, OfferRepository $repository, string $tmp): void {
            [$object, $customer] = self::objectAndCustomer($pdo, 'Übernahme', 'Kunde Übernahme', 'Baustelle');
            $offer = $this->submittable($service, $object, $customer, 'Übernommenes Angebot');
            $today = (new DateTimeImmutable())->format('Y-m-d');
            $lastYear = (int) (new DateTimeImmutable())->format('Y') - 1;

            // Zukünftiges Abgabedatum wird abgelehnt, das Angebot bleibt Entwurf.
            $etag = $service->loadDraft($offer)['etag'];
            $tomorrow = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
            $this->assertThrows(OfferValidationException::class, fn () => $service->submitOffer($offer, $etag, null, $lastYear . '-12-20', true, null, $tomorrow));
            $this->assertSame('draft', $repository->find($offer)['status']);

            // Manuelle Übernahme: Dokumentdatum und tatsächliche Abgabe im Vorjahr, Festschreibung heute.
            $result = $service->submitOffer($offer, $etag, null, $lastYear . '-12-20', true, null, $lastYear . '-12-29');
            $this->assertSame($lastYear . '-12-29', $result['handedOverOn']);
            $before = $repository->find($offer);
            $this->assertSame([$lastYear . '-12-29', $lastYear . '-12-20', $today], [$before['handed_over_on'], $before['document_date'], Clock::localDate((string) $before['submitted_at'])]);
            $files = $this->archiveHashes($tmp);
            $this->assertSame(2, count($files), 'Snapshot und Archiv-PDF vorhanden.');

            // Korrektur über den Jahreswechsel (29.12. → 02.01.): keine Revision, alles Festgeschriebene unverändert.
            $corrected = $lastYear + 1 . '-01-02';
            $this->assertSame(['handedOverOn' => $corrected, 'previous' => $lastYear . '-12-29'], $service->correctHandoverDate($offer, $corrected, 'Übernahme aus der bisherigen Software', self::ADMIN));
            $after = $repository->find($offer);
            foreach (['offer_number', 'document_date', 'submitted_at', 'snapshot_etag', 'snapshot_relative_path', 'submitted_pdf_relative_path', 'submitted_pdf_sha256', 'revision_number', 'status', 'updated_at', 'draft_etag', 'list_valid_until', 'order_id'] as $column) {
                $this->assertSame($before[$column], $after[$column], 'Unverändert: ' . $column);
            }
            $this->assertSame($corrected, $after['handed_over_on']);
            $this->assertSame($files, $this->archiveHashes($tmp), 'Archivdateien bitgleich.');
            $this->assertSame($before['submitted_pdf_sha256'], hash_file('sha256', $tmp . '/offers/' . $after['submitted_pdf_relative_path']), 'Prüfsumme des Archiv-PDF passt weiter.');
            $this->assertSame(1, count($repository->revisions((string) $after['revision_root_id'])), 'Keine neue Revision.');
            $this->assertTrue(str_starts_with((string) $after['offer_number'], (string) $before['offer_number']), 'Angebotsnummer bleibt.');

            // Protokoll: alt, neu, Benutzer, Zeitpunkt, Grund.
            $log = $service->handoverCorrections($offer);
            $this->assertSame(1, count($log));
            $this->assertSame([$lastYear . '-12-29', $corrected, 'Übernahme aus der bisherigen Software', 'Testperson'], [$log[0]['previousDate'], $log[0]['newDate'], $log[0]['reason'], $log[0]['userName']]);
            $this->assertTrue($log[0]['createdAt'] !== '');

            // Maßgeblich für Übersicht und Sortierung.
            $older = $this->submittable($service, $object, $customer, 'Früher abgegeben');
            $service->submitOffer($older, $service->loadDraft($older)['etag'], null, $lastYear . '-06-01', true, null, $lastYear . '-06-02');
            $page = $service->page(['sort' => 'handover', 'dir' => 'asc']);
            $this->assertSame([$lastYear . '-06-02', $corrected], array_column($page['items'], 'handedOverOn'));
            $this->assertSame([$older, $offer], array_column($page['items'], 'id'));
            $this->assertSame([$offer, $older], array_column($service->page(['sort' => 'handover', 'dir' => 'desc'])['items'], 'id'));

            // Unzulässig: Zukunft, unverändert, ungültig, ohne Schreibrecht, Entwurf.
            $this->assertThrows(OfferValidationException::class, fn () => $service->correctHandoverDate($offer, $tomorrow, '', self::ADMIN));
            $this->assertThrows(OfferValidationException::class, fn () => $service->correctHandoverDate($offer, $corrected, '', self::ADMIN));
            $this->assertThrows(OfferValidationException::class, fn () => $service->correctHandoverDate($offer, '2026-02-30', '', self::ADMIN));
            $this->assertThrows(AccessDeniedException::class, fn () => $service->correctHandoverDate($offer, $lastYear . '-12-30', '', ['id' => 'u-admin', 'role' => 'technician']));
            $draft = $service->createDraft($object, 'Entwurf', $customer);
            $this->assertThrows(OfferValidationException::class, fn () => $service->correctHandoverDate($draft, $lastYear . '-12-30', '', self::ADMIN));
            $this->assertThrows(\PDOException::class, fn () => $pdo->exec("UPDATE offers SET handed_over_on = '2026-01-01' WHERE id = " . $pdo->quote($draft)));
            $this->assertSame(1, count($service->handoverCorrections($offer)), 'Abgelehnte Korrekturen werden nicht protokolliert.');
        });
    }

    public function testExistingOffersKeepTheirDateAndDecidedOrRevisedOffersStayConsistent(): void
    {
        $this->with(function (PDO $pdo, OfferService $service, OfferRepository $repository, string $tmp): void {
            [$object, $customer] = self::objectAndCustomer($pdo, 'Bestand', 'Kunde Bestand', 'Baustelle');
            $lastYear = (int) (new DateTimeImmutable())->format('Y') - 1;

            // Bestand aus rc.1: kein Abgabedatum gespeichert → Kalenderdatum der Festschreibung in Ortszeit.
            $legacy = $this->submittable($service, $object, $customer, 'Bestand');
            $service->submitOffer($legacy, $service->loadDraft($legacy)['etag'], null, $lastYear . '-03-01', true);
            $pdo->exec("UPDATE offers SET handed_over_on = NULL, submitted_at = '{$lastYear}-03-01T23:30:00Z' WHERE id = " . $pdo->quote($legacy));
            $row = $repository->find($legacy);
            $zone = date_default_timezone_get();
            date_default_timezone_set('Europe/Berlin');
            try {
                $this->assertSame($lastYear . '-03-02', OfferService::handoverDate($row), '23:30 UTC ist in Europe/Berlin bereits der Folgetag.');
                $this->assertSame($lastYear . '-03-02', $service->page([])['items'][0]['handedOverOn']);
            } finally {
                date_default_timezone_set($zone);
            }

            // Revisionen: nicht vor dem vorherigen Stand.
            $revision = $service->createRevision($legacy);
            $loaded = $service->loadDraft($revision['id']);
            $service->submitOffer($revision['id'], $loaded['etag'], null, $lastYear . '-04-01', true, null, $lastYear . '-04-02');
            $this->assertThrows(OfferValidationException::class, fn () => $service->correctHandoverDate($revision['id'], $lastYear . '-02-15', '', self::ADMIN), 'Nicht vor dem vorherigen Stand.');
            $this->assertThrows(OfferValidationException::class, fn () => $service->correctHandoverDate($legacy, $lastYear . '-04-03', '', self::ADMIN), 'Nicht nach einer späteren Revision.');
            $service->correctHandoverDate($legacy, $lastYear . '-02-27', '', self::ADMIN);

            // Angenommen: Korrektur möglich, aber nicht nach der Entscheidung bzw. dem Auftragsdatum.
            $service->changeStatus($revision['id'], 'submitted', 'commissioned', self::ADMIN);
            $pdo->exec("UPDATE offer_events SET created_at = '{$lastYear}-05-10T09:00:00Z' WHERE offer_id = " . $pdo->quote($revision['id']));
            $this->assertThrows(OfferValidationException::class, fn () => $service->correctHandoverDate($revision['id'], $lastYear . '-05-11', '', self::ADMIN));
            $service->correctHandoverDate($revision['id'], $lastYear . '-04-05', '', self::ADMIN);
            $orders = new OrderService($pdo, new OrderRepository($pdo), $repository, $service, new NumberRangeRepository($pdo));
            $order = $orders->createFromOffer($revision['id']);
            $pdo->exec("UPDATE orders SET order_date = '{$lastYear}-04-20' WHERE id = " . $pdo->quote($order['id']));
            $this->assertThrows(OfferValidationException::class, fn () => $service->correctHandoverDate($revision['id'], $lastYear . '-04-21', '', self::ADMIN));
            $service->correctHandoverDate($revision['id'], $lastYear . '-04-03', '', self::ADMIN);
            $this->assertSame([$order['id'], 'commissioned'], [$repository->find($revision['id'])['order_id'] ?? $order['id'], $repository->find($revision['id'])['status']], 'Auftragsverknüpfung und Status bleiben.');
            $this->assertSame($order['id'], (string) $pdo->query('SELECT id FROM orders WHERE source_offer_id = ' . $pdo->quote($revision['id']))->fetchColumn());

            // Abgelehnt: ebenfalls korrigierbar.
            $rejected = $this->submittable($service, $object, $customer, 'Abgelehnt');
            $service->submitOffer($rejected, $service->loadDraft($rejected)['etag'], null, $lastYear . '-07-01', true, null, $lastYear . '-07-01');
            $service->changeStatus($rejected, 'submitted', 'rejected', self::ADMIN);
            $service->correctHandoverDate($rejected, $lastYear . '-07-03', 'Versanddatum laut Ausgangsbuch', self::ADMIN);
            $this->assertSame($lastYear . '-07-03', OfferService::handoverDate($repository->find($rejected)));
        });
    }

    private function submittable(OfferService $service, string $object, string $customer, string $title): string
    {
        $id = $service->createDraft($object, $title, $customer);
        $loaded = $service->loadDraft($id);
        $document = $loaded['offer'];
        $document['nodes'] = [['id' => Uuid::v4(), 'type' => 'position', 'positionType' => 'normal', 'workStatus' => 'done', 'shortText' => 'Leistung', 'longText' => '',
            'quantity' => '1.000', 'unit' => 'Stk.', 'manualUnitPrice' => '100.00', 'components' => []]];
        $service->saveDraft($id, $document, $loaded['etag']);
        return $id;
    }

    /** @return array<string,string> */
    private function archiveHashes(string $tmp): array
    {
        $hashes = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp . '/offers', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (in_array($file->getFilename(), ['snapshot.json', 'submitted.pdf'], true)) $hashes[substr($file->getPathname(), strlen($tmp))] = (string) hash_file('sha256', $file->getPathname());
        }
        ksort($hashes);
        return $hashes;
    }

    private function with(callable $test): void
    {
        $root = dirname(__DIR__, 2);
        $tmp = sys_get_temp_dir() . '/calight-handover-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, $root . '/migrations'))->migrate();
            $pdo->exec("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES('u-admin','test','hash','Testperson','admin',1,'2026-01-01T08:00:00Z','2026-01-01T08:00:00Z')");
            $repository = new OfferRepository($pdo);
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $service = new OfferService($pdo, new ObjectLookupRepository($pdo), $repository, new OfferJsonStore($tmp . '/offers', $validator), $calculator,
                new NumberRangeRepository($pdo), new OfferPdfService($pdo, new DocumentSettingsRepository($pdo), $validator, $calculator));
            $test($pdo, $service, $repository, $tmp);
        } finally {
            $this->removeTree($tmp);
        }
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) return;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                @chmod($file->getPathname(), 0640);
                unlink($file->getPathname());
            }
        }
        rmdir($path);
    }
}
