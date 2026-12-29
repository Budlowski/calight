<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Offer\OfferValidator;
use App\Domain\Calculation\PriceCalculator;
use App\Http\MasterDataController;
use App\Http\CustomerProjectController;
use App\Http\OfferCalculationController;
use App\Http\SettingsController;
use App\Http\SystemPurgeController;
use App\Http\NumberRangeController;
use App\Http\OrderController;
use App\Http\DocumentLockController;
use App\Http\UserAccessController;
use App\Http\EmployeeController;
use App\Http\DailyReportController;
use App\Http\MaterialRequestController;
use App\Http\MeasurementController;
use App\Http\PurchaseOrderController;
use App\Http\DocumentController;
use App\Http\TimeTrackingController;
use App\Http\CostCenterController;
use App\Http\MobileController;
use App\Infrastructure\Persistence\CostCenterRepository;
use App\Infrastructure\Persistence\TimeApprovalRepository;
use App\Infrastructure\Persistence\TimeTrackingRepository;
use App\Infrastructure\Persistence\AttachmentRepository;
use App\Infrastructure\Persistence\DocumentRepository;
use App\Http\WorkReportController;
use App\Domain\Offer\OfferCalculator;
use App\Http\Router;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Persistence\OfferJsonStore;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\ProjectRepository;
use App\Infrastructure\Persistence\UserRepository;
use App\Infrastructure\Persistence\MasterDataRepository;
use App\Infrastructure\Persistence\NumberRangeRepository;
use App\Infrastructure\Persistence\CustomerProjectRepository;
use App\Infrastructure\Persistence\DocumentSettingsRepository;
use App\Infrastructure\Persistence\OrderRepository;
use App\Infrastructure\Persistence\DocumentLockRepository;
use App\Infrastructure\Persistence\EmployeeRepository;
use App\Infrastructure\Persistence\DailyReportRepository;
use App\Infrastructure\Persistence\AttachmentStore;
use App\Infrastructure\Persistence\GeneratedDocumentRepository;
use App\Infrastructure\Persistence\MaterialRequestRepository;
use App\Infrastructure\Persistence\MeasurementRepository;
use App\Infrastructure\Persistence\PurchaseOrderRepository;
use App\Infrastructure\Persistence\WorkReportRepository;
use App\View\View;
use PDO;

final readonly class Bootstrap
{
    public function __construct(public Config $config, public PDO $pdo)
    {
    }

    public static function create(string $root): self
    {
        /** @var Config $config */
        $config = require $root . '/config/app.php';
        date_default_timezone_set($config->timezone);
        return new self($config, ConnectionFactory::create($config->databasePath));
    }

    /**
     * CardDAV-Verbindungen (Modul carddav): gemeinsam für Weboberfläche und Konsole, damit Modul-,
     * Pausen- und Schlüsselregeln überall gleich gelten.
     */
    public function cardDavConnections(string $root, ?ModuleService $modules = null): \App\Application\CardDav\CardDavConnectionService
    {
        return new \App\Application\CardDav\CardDavConnectionService($this->pdo, $modules ?? new ModuleService($this->pdo),
            \App\Infrastructure\Security\SecretBox::fromConfig($this->config, $root, $this->pdo),
            new \App\Infrastructure\WebDav\WebDavClient($this->config->davPorts));
    }

    /**
     * Lesender CardDAV-Abgleich (Phase 4.4.2) für Weboberfläche und Konsole (contacts:sync).
     * Eigener WebDAV-Client mit größerem Antwortlimit (Sammelabfragen mit Fotos), gleiche Prüfungen.
     */
    public function cardDavSync(string $root, ?ModuleService $modules = null): \App\Application\CardDav\CardDavSyncService
    {
        $contacts = new \App\Infrastructure\Persistence\ContactRepository($this->pdo);
        return new \App\Application\CardDav\CardDavSyncService($this->pdo, $contacts, new \App\Security\ContactBookAccess($this->pdo),
            new ContactPhotoService($contacts, new AttachmentStore($this->config->documentsPath)), $modules ?? new ModuleService($this->pdo),
            \App\Infrastructure\Security\SecretBox::fromConfig($this->config, $root, $this->pdo),
            new \App\Infrastructure\WebDav\WebDavClient($this->config->davPorts, null, null, 48 * 1_048_576, 30));
    }

    /**
     * Schreibender CardDAV-Zugriff (Phase 4.4.3): eigener WebDAV-Client mit denselben Netzwerk- und
     * Antwortprüfungen wie der Abgleich; Zugangsdaten nur über CardDavSyncService::requestOptions().
     */
    public function cardDavWriter(\App\Application\CardDav\CardDavSyncService $sync): \App\Application\CardDav\CardDavContactWriter
    {
        $contacts = new \App\Infrastructure\Persistence\ContactRepository($this->pdo);
        return new \App\Application\CardDav\CardDavContactWriter($this->pdo, $contacts,
            new ContactPhotoService($contacts, new AttachmentStore($this->config->documentsPath)), $sync,
            new \App\Infrastructure\WebDav\WebDavClient($this->config->davPorts, null, null, 48 * 1_048_576, 30));
    }

    public function cardDavBooks(string $root, \App\Application\CardDav\CardDavSyncService $sync, ?ModuleService $modules = null): \App\Application\CardDav\CardDavBookService
    {
        $contacts = new \App\Infrastructure\Persistence\ContactRepository($this->pdo);
        return new \App\Application\CardDav\CardDavBookService($this->pdo, $contacts,
            new ContactPhotoService($contacts, new AttachmentStore($this->config->documentsPath)), $sync, $modules ?? new ModuleService($this->pdo));
    }

    public function application(string $root): Application
    {
        // Datenverzeichnisse im öffentlichen Webverzeichnis würden Dateien direkt ausliefern.
        $storageProblems = (new StoragePaths($this->config, $root))->blockingProblems();
        if ($storageProblems !== []) {
            throw new \RuntimeException('Unsichere Speicherkonfiguration: ' . implode(' ', $storageProblems));
        }
        // Abgeleitete Kontaktspalten nach geänderten Ableitungsregeln einmalig neu berechnen (vCards bleiben unverändert).
        (new ContactIndexRefresher($this->pdo))->refreshIfOutdated();
        $projects = new ProjectRepository($this->pdo);
        $offers = new OfferRepository($this->pdo);
        $store = new OfferJsonStore($this->config->offersPath, new OfferValidator());
        // Zentrale Modulregistrierung: Navigation/Templates (View), Routenprüfung (Application), Einstellungen.
        $modules = new ModuleService($this->pdo);
        $view = new View($root . '/templates', $modules);
        $priceCalculator=new PriceCalculator();
        $offerCalculator=new OfferCalculator($priceCalculator);
        $masterDataService=new MasterDataService(new MasterDataRepository($this->pdo),$priceCalculator,new NumberRangeRepository($this->pdo));
        $masterData = new MasterDataController($view,$masterDataService);
        $numberRanges = new NumberRangeRepository($this->pdo);
        $documentSettingsRepository=new DocumentSettingsRepository($this->pdo);
        $settingsService=new DocumentSettingsService($documentSettingsRepository);
        $offerPdfService=new OfferPdfService($this->pdo,$documentSettingsRepository,new OfferValidator(),$offerCalculator);
        $offerService=new OfferService($this->pdo,$projects,$offers,$store,$offerCalculator,$numberRanges,$offerPdfService);
        $documentStore=new AttachmentStore($this->config->documentsPath);
        $documentArchive=new DocumentArchive(new GeneratedDocumentRepository($this->pdo),$documentStore);
        // PDF-001 (Phase 5.9.4): Originale beim Festschreiben archivieren; die Dokumentdienste melden sich unten an.
        $finalization=new FinalizationArchive($documentArchive);
        $measurementRepository=new MeasurementRepository($this->pdo);
        $quantityDecisions=new \App\Infrastructure\Persistence\QuantityDecisionRepository($this->pdo);
        $measurementService=new MeasurementService($this->pdo,$measurementRepository,new OrderRepository($this->pdo),$numberRanges,new \App\Domain\Order\OrderBasisPositions(),$quantityDecisions,$finalization);
        $closureCheck=new OrderClosureCheck($this->pdo,$measurementService);
        $orderService=new OrderService($this->pdo,new OrderRepository($this->pdo),$offers,$offerService,$numberRanges,$measurementService,$closureCheck);
        // Kontaktverwaltung (Phase 4.2): Buchrechte, Rollen, Beziehungen, Fotos und Kontaktbücher.
        $contactRepository = new \App\Infrastructure\Persistence\ContactRepository($this->pdo);
        $contactBookAccess = new \App\Security\ContactBookAccess($this->pdo);
        $contactService = new ContactService($contactRepository, $contactBookAccess);
        $cardDavSync = $this->cardDavSync($root, $modules);
        // Nur die Kontaktverwaltung (einschließlich der Schnellanlage der Partnerauswahl) schreibt in
        // CardDAV-Bücher (Phase 4.4.3); ohne Prüfer gelten externe Bücher als nur lesbar.
        $contactManagementAccess = new \App\Security\ContactBookAccess($this->pdo, $cardDavSync->writeBlocker(...));
        $contactManagement = new ContactManagementService($contactRepository, $contactService,
            new BusinessRoleService(new \App\Infrastructure\Persistence\BusinessRoleRepository($this->pdo), $contactService, new BusinessPartnerInfo($this->pdo), $numberRanges),
            $contactManagementAccess, new ContactPhotoService($contactRepository, new AttachmentStore($this->config->documentsPath)),
            $this->cardDavWriter($cardDavSync));
        $cardDavBooks = $this->cardDavBooks($root, $cardDavSync, $modules);
        $customerProjects = new CustomerProjectController(
            $view,
            $customerProjectService = new CustomerProjectService(new CustomerProjectRepository($this->pdo), $numberRanges, $contactBookAccess),
            $offerService,
            $orderService,
            $contactManagement,
        );
        $documentLockService=new DocumentLockService($this->pdo,new DocumentLockRepository($this->pdo));
        $userRepository=new UserRepository($this->pdo);
        $employeeRepository=new EmployeeRepository($this->pdo);
        $dailyReportRepository=new DailyReportRepository($this->pdo);
        $dailyReportService=new DailyReportService($this->pdo,$dailyReportRepository,$employeeRepository,new OrderRepository($this->pdo),$documentStore,new DocumentSettingsRepository($this->pdo));
        $workReportService=new WorkReportService($this->pdo,new WorkReportRepository($this->pdo),new OrderRepository($this->pdo),$numberRanges,$priceCalculator,$documentStore,$orderService,$finalization);
        $purchaseOrderService=new PurchaseOrderService($this->pdo,new PurchaseOrderRepository($this->pdo),$numberRanges,$documentStore,new PurchaseOrderPdfService($documentSettingsRepository));
        $materialRequestService=new MaterialRequestService(new MaterialRequestRepository($this->pdo),new OrderRepository($this->pdo),$dailyReportRepository,$modules);
        $documentService=new DocumentService($this->pdo,new AttachmentRepository($this->pdo),new DocumentRepository($this->pdo),$documentStore,new ArchiveIntegrityService($this->pdo,$this->config->documentsPath,$this->config->offersPath));
        $timeTracking=new TimeTrackingService(new TimeTrackingRepository($this->pdo),$documentStore,new CostTargets($this->pdo),new DocumentSettingsRepository($this->pdo));
        $timeApprovals=new TimeApprovalService(new TimeApprovalRepository($this->pdo),new TimeTrackingRepository($this->pdo),$timeTracking,new OperationalSettingsService($this->pdo),new DocumentSettingsRepository($this->pdo),$documentStore,null,$dailyReportService);
        // Mobiles Frontend: dieselben Dienste, nur lesende Projektionen ohne kaufmännische Werte.
        $mobileWorkspace=new MobileWorkspace($modules,$orderService,$measurementService,$dailyReportService,$workReportService,$materialRequestService,$documentService,$timeTracking,$timeApprovals);

        $positionBilling=new PositionBillingService($measurementService,new \App\Infrastructure\Persistence\PositionBillingRepository($this->pdo));
        $billingService=new BillingService($this->pdo,new \App\Infrastructure\Persistence\BillingRepository($this->pdo),$numberRanges,$documentStore,$modules,$positionBilling,$finalization);
        $measurementPdf=new MeasurementPdfService($measurementService,$measurementRepository,$documentSettingsRepository,$documentArchive,true);
        $workReportPdf=new WorkReportPdfService($workReportService,$documentSettingsRepository,$documentArchive,true);
        $serviceStatementPdf=new ServiceStatementPdfService($billingService,$documentSettingsRepository,$documentArchive,true);
        $finalization->register('measurement',$measurementPdf->originals(...));
        $finalization->register('work_report',$workReportPdf->originals(...));
        $finalization->register('billing',$serviceStatementPdf->originals(...));
        // Abschlussprüfung des Auftrags kennt die Abrechnung (Phase 5.5.5); die Abrechnung hängt nicht vom Auftragsdienst ab.
        $closureCheck->useBilling($billingService);

        // Startseite „Übersicht“: bündelt die Listen der Fachdienste (keine eigene Statuslogik).
        // Phase 5.8.2: kaufmännische Kennzahlen aus derselben Abrechnungsübersicht wie /billings.
        $billingOverview=new BillingOverviewService($this->pdo, $billingService, new \App\Infrastructure\Persistence\BillingRepository($this->pdo), $closureCheck, $modules);
        $dashboard=new DashboardService($this->pdo,$modules,$offerService,$orderService,$measurementService,$customerProjectService,$purchaseOrderService,$materialRequestService,$workReportService,$dailyReportService,$timeTracking,$timeApprovals,$billingService,$billingOverview);

        return new Application(
            new Router(),
            $view,
            $userRepository,
            $projects,
            $offers,
            $offerService,
            $masterData,
            $customerProjects,
            new OfferCalculationController(new OfferCalculationService($masterDataService,new OfferValidator(),$offerCalculator)),
            new SettingsController($view,$settingsService,new OperationalSettingsService($this->pdo,$modules),$modules,$offerPdfService),
            $offerPdfService,
            new InternalCalculationPdfService($this->pdo,$documentSettingsRepository,new OfferValidator(),$offerCalculator),
            new OrderController($view,$orderService,$dailyReportService,$materialRequestService,$measurementService,$workReportService,$purchaseOrderService,$modules,$billingService),
            new DocumentLockController($documentLockService),
            $documentLockService,
            new UserAccessController($userAccess=new UserAccessService($userRepository,$this->pdo,$employeeRepository),$view),
            new EmployeeController($view,new EmployeeService($employeeRepository,$userRepository,$this->pdo,$userAccess)),
            new DailyReportController($view,$dailyReportService,$materialRequestService,new DailyReportPdfService($dailyReportService,$documentSettingsRepository)),
            new MaterialRequestController($view,$materialRequestService),
            new MeasurementController($view,$measurementService,$measurementPdf,$positionBilling),
            new WorkReportController($view,$workReportService,$workReportPdf,$documentSettingsRepository),
            new PurchaseOrderController($view,$purchaseOrderService),
            new DocumentController($view,$documentService),
            new TimeTrackingController($view,$timeTracking,$timeApprovals),
            new CostCenterController($view,new CostCenterService($this->pdo,new CostCenterRepository($this->pdo),dirname(__DIR__,2).'/config/cost-center-template.json')),
            $modules,
            new MobileController($view,$mobileWorkspace,$userRepository,$root.'/public',$workReportService,$modules,$documentSettingsRepository),
            new UserInterface($this->config->mobileHost),
            new SystemPurgeController($view, new SystemPurgeService($this->pdo,
                new SystemPurgePlanner($this->pdo, $this->config->documentsPath, $this->config->offersPath),
                new SystemPurgeBackup($this->pdo, $this->config->databasePath, $this->config->documentsPath, $this->config->offersPath,
                    $this->config->backupsPath !== '' ? $this->config->backupsPath : dirname($this->config->databasePath, 2) . '/backups'))),
            new NumberRangeController($view, new NumberRangeService($this->pdo, $numberRanges, $modules)),
            new \App\Security\LoginThrottle($this->pdo, $this->config->trustedProxies),
            new \App\Http\ContactController($view, $contactManagement, new ContactBookService($contactRepository, $cardDavSync, $cardDavBooks), $offerService, $orderService, $purchaseOrderService,
                new ContactPickerService($this->pdo, new BusinessPartnerInfo($this->pdo), $contactManagementAccess, $contactService),
                $this->cardDavConnections($root, $modules), $cardDavSync, $cardDavBooks),
            $dashboard,
            new \App\Http\BillingController($view, $billingService, new QuantityDecisionService($this->pdo, $quantityDecisions, $measurementService, $billingService, $modules, $positionBilling),
                $serviceStatementPdf,
                // Phase 5.7.3: optionale eigene Rechnungserstellung (Modul „invoicing“).
                new InvoiceService($this->pdo, $billingService, new \App\Infrastructure\Persistence\BillingRepository($this->pdo), $numberRanges, $documentSettingsRepository, $documentArchive, $modules),
                // Phase 5.8.1: globale Abrechnungsübersicht je Auftrag (zentrale Kennzahlen und Abschlussprüfung).
                $billingOverview),
        );
    }
}
