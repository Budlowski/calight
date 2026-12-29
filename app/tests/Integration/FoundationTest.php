<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\OfferService;
use App\Domain\Offer\OfferValidator;
use App\Domain\Offer\OfferValidationException;
use App\Domain\Offer\OfferCalculator;
use App\Domain\Calculation\PriceCalculator;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Infrastructure\Persistence\OfferConflictException;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Tests\TestCase;
use App\Support\Uuid;
use RuntimeException;

final class FoundationTest extends TestCase
{
    public function testMigrationIsReproducibleAndDraftRoundTripDetectsConflict(): void
    {
        $root = dirname(__DIR__, 2);
        $temporary = sys_get_temp_dir() . '/kalkulation-test-' . bin2hex(random_bytes(8));
        mkdir($temporary, 0770, true);

        try {
            $pdo = ConnectionFactory::create($temporary . '/app.sqlite');
            $migrator = new Migrator($pdo, $root . '/migrations');
            $this->assertSame(['0001_foundation', '0002_master_data', '0003_service_component_price_mode', '0004_service_numbers_and_component_origin', '0005_remove_legacy_service_price_locked', '0006_service_template_number_range', '0007_customers_and_projects', '0008_document_settings', '0009_pdf_document_options', '0010_offer_document_terms', '0011_larger_document_logo', '0012_offer_title_summary', '0013_document_filename_pattern', '0014_trailing_texts', '0015_normalize_component_price_modes', '0016_offer_submission', '0017_offer_revisions', '0018_orders_and_optional_projects', '0019_change_orders', '0020_permissions_and_document_locks', '0021_employees_daily_reports', '0022_list_views', '0023_material_requests_and_report_attachments', '0024_measurements', '0025_work_reports', '0026_standalone_work_reports', '0027_documents_and_confirmations', '0028_work_report_location', '0029_purchase_orders', '0030_purchase_order_events', '0031_attachments', '0032_time_tracking', '0033_time_tracking_refinements', '0034_time_source_choice_events', '0035_daily_reports_without_order', '0036_work_report_labor_dates', '0037_central_time_bookings', '0038_remove_legacy_time_sources', '0039_cost_centers', '0040_daily_report_cost_centers', '0041_daily_reports_optional_customer', '0042_time_approvals', '0043_travel_expenses', '0044_time_absences', '0045_daily_report_lifecycle', '0046_user_interface_preference', '0047_user_account_security', '0048_order_employees', '0049_time_entry_work_location', '0050_system_purge', '0051_order_status_reverts', '0052_login_attempts', '0053_order_project_changes', '0054_number_range_history', '0055_objects', '0056_contacts', '0057_contacts_switch', '0058_contact_photos', '0059_business_contacts', '0060_carddav_connections', '0061_carddav_sync', '0062_contacts_refinement', '0063_project_contacts', '0064_project_version', '0065_order_billing_closure', '0066_change_order_closure_lock', '0067_billing', '0068_billing_number_key', '0069_work_report_billing', '0070_measurement_service_period', '0071_billing_corrections', '0072_billing_difference_kind', '0073_order_quantity_decisions', '0074_measurement_billing', '0075_billing_position_releases', '0076_billing_position_allocations', '0077_billing_position_write_offs', '0078_billing_progress_deductions', '0079_billing_progress_deductions_exact', '0080_generated_documents_billing', '0081_billing_statement_snapshot', '0082_billing_invoices', '0083_document_integrity', '0084_offer_discard_and_order_deletion', '0085_objects_naming'], $migrator->migrate());
            $this->assertSame([], $migrator->migrate());

            $objects = new ObjectLookupRepository($pdo);
            $offers = new OfferRepository($pdo);
            $store = new OfferJsonStore($temporary . '/offers', new OfferValidator());
            $service = new OfferService($pdo, $objects, $offers, $store,new OfferCalculator(new PriceCalculator()));
            [$objectId, $customerId] = self::objectAndCustomer($pdo, 'E2E Objekt', 'Musterkunde', 'Musterstraße 1');
            $offerId = $service->createDraft($objectId, 'E2E Angebot', $customerId);

            $loaded = $service->loadDraft($offerId);
            $this->assertSame('E2E Angebot', $loaded['offer']['title']);
            $this->assertSame(null, $loaded['offer']['offerNumber']);
            $this->assertSame(null, $loaded['metadata']['offer_number']);
            $oldEtag = $loaded['etag'];
            $changed = $loaded['offer'];
            $changed['title'] = 'Gespeichert und geladen';
            $changed['nodes'] = [[
                'id'=>Uuid::v4(),'type'=>'title','name'=>'Titel 1','description'=>'','children'=>[[
                    'id'=>Uuid::v4(),'type'=>'title','name'=>'Untertitel','description'=>'','children'=>[[
                        'id'=>Uuid::v4(),'type'=>'position','positionType'=>'normal','shortText'=>'Leitung verlegen',
                        'longText'=>'Ausführlicher Text','quantity'=>'12.500','unit'=>'m','manualUnitPrice'=>null,'components'=>[],
                    ]],
                ]],
            ]];
            $newEtag = $service->saveDraft($offerId, $changed, $oldEtag);
            $this->assertTrue($newEtag !== $oldEtag);
            $this->assertSame('Gespeichert und geladen', $service->loadDraft($offerId)['offer']['title']);
            $this->assertSame('Leitung verlegen', $service->loadDraft($offerId)['offer']['nodes'][0]['children'][0]['children'][0]['shortText']);
            $overview=$service->overview();
            $this->assertSame(1,count($overview));
            $this->assertSame('Gespeichert und geladen',$overview[0]['title']);
            $this->assertSame('draft',$overview[0]['status']);
            $this->assertTrue(!array_key_exists('draftVersion',$overview[0]));

            $copyId=$service->copyAsDraft($offerId);
            $copy=$service->loadDraft($copyId);
            $this->assertSame('Kopie von Gespeichert und geladen',$copy['offer']['title']);
            $this->assertSame('draft',$copy['offer']['status']);
            $this->assertSame(null,$copy['offer']['offerNumber']);
            $this->assertTrue($copy['offer']['nodes'][0]['id']!==$changed['nodes'][0]['id']);
            $this->assertTrue($copy['offer']['nodes'][0]['children'][0]['children'][0]['id']!==$changed['nodes'][0]['children'][0]['children'][0]['id']);
            $service->deleteDraft($copyId);

            $this->assertThrows(
                OfferConflictException::class,
                fn () => $service->saveDraft($offerId, $changed, $oldEtag),
            );

            $deleted=$service->deleteDraft($offerId);
            $this->assertSame(true,$deleted['deleted']);
            $this->assertSame($objectId,$deleted['objectId']);
            $this->assertSame(null,$offers->find($offerId));
            $this->assertSame(0,count($service->overview()));
            $this->assertThrows(RuntimeException::class,fn()=>$service->loadDraft($offerId));

            $submittedId=$service->createDraft($objectId,'Verbindliches Angebot',$customerId);
            $pdo->prepare('UPDATE offers SET status=:status, offer_number=:number WHERE id=:id')->execute(['status'=>'submitted','number'=>'AG-1','id'=>$submittedId]);
            $this->assertThrows(OfferValidationException::class,fn()=>$service->deleteDraft($submittedId));
            $this->assertTrue($offers->find($submittedId)!==null);
        } finally {
            $this->removeTree($temporary);
        }
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = scandir($path) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path . '/' . $item;
            is_dir($child) ? $this->removeTree($child) : unlink($child);
        }
        rmdir($path);
    }
}
