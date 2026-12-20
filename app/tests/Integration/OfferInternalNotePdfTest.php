<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\InternalCalculationPdfService;
use App\Application\OfferPdfService;
use App\Domain\Calculation\PriceCalculator;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Offer\OfferValidator;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Support\Clock;
use App\Support\Uuid;
use App\Tests\TestCase;

/** Interner Positionsvermerk: nur im Kalkulationsdruck, nie im Angebots-PDF. */
final class OfferInternalNotePdfTest extends TestCase
{
    public function testInternalNoteAppearsOnlyInCalculationPdf(): void
    {
        $root = dirname(__DIR__, 2);
        $tmp = sys_get_temp_dir() . '/calight-note-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0770, true);
        try {
            $pdo = ConnectionFactory::create($tmp . '/db.sqlite');
            (new Migrator($pdo, $root . '/migrations'))->migrate();
            $now = Clock::now();
            $customer = Uuid::v4();
            self::insertCustomer($pdo, ['id' => $customer, 'customer_number' => 'K1', 'company_name' => 'Kunde']);
            $offer = [
                'schemaVersion' => 1, 'id' => Uuid::v4(), 'projectId' => null, 'customerId' => $customer,
                'offerNumber' => null, 'revision' => 0, 'status' => 'draft', 'title' => 'Vermerkprüfung',
                'createdAt' => $now, 'updatedAt' => $now,
                'nodes' => [[
                    'id' => Uuid::v4(), 'type' => 'position', 'positionType' => 'normal', 'workStatus' => 'open',
                    'shortText' => 'Unterverteilung', 'longText' => '', 'quantity' => '1.000', 'unit' => 'Stk.',
                    'manualUnitPrice' => '100.00', 'components' => [], 'internalNote' => 'INTERNVERMERK-4711',
                ]],
            ];
            $validator = new OfferValidator();
            $calculator = new OfferCalculator(new PriceCalculator());
            $settings = new DocumentSettingsRepository($pdo);
            $internal = (new InternalCalculationPdfService($pdo, $settings, $validator, $calculator))->render($offer);
            $customerPdf = (new OfferPdfService($pdo, $settings, $validator, $calculator))->render($offer);
            $this->assertTrue(str_contains($internal, 'INTERNVERMERK-4711'), 'Vermerk fehlt im Kalkulationsdruck.');
            $this->assertTrue(!str_contains($customerPdf, 'INTERNVERMERK-4711'), 'Vermerk darf nicht im Angebots-PDF stehen.');
        } finally {
            $this->remove($tmp);
        }
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) return;
        foreach (scandir($path) ?: [] as $item) {
            if ($item === '.' || $item === '..') continue;
            $child = $path . '/' . $item;
            is_dir($child) ? $this->remove($child) : unlink($child);
        }
        rmdir($path);
    }
}
