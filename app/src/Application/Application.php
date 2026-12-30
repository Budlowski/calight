<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Offer\OfferValidationException;
use App\Domain\MasterData\MasterDataConflictException;
use App\Domain\MasterData\MasterDataValidationException;
use App\Domain\Objects\ObjectValidationException;
use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactValidationException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Http\Session;
use App\Http\CsrfException;
use App\Http\AccessDeniedException;
use App\Http\MasterDataController;
use App\Http\ObjectController;
use App\Http\OfferCalculationController;
use App\Http\SettingsController;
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
use App\Http\WorkReportController;
use App\Http\MobileController;
use App\Http\SystemPurgeController;
use App\Http\NumberRangeController;
use App\Domain\NumberRangeConflictException;
use App\Domain\Order\OrderValidationException;
use App\Domain\Document\DocumentValidationException;
use App\Domain\DocumentLockException;
use App\Infrastructure\Persistence\OfferConflictException;
use App\Infrastructure\Persistence\OfferRepository;
use App\Infrastructure\Persistence\ObjectLookupRepository;
use App\Infrastructure\Persistence\UserRepository;
use App\View\View;
use App\Security\AuthorizationPolicy;
use App\Security\ConfidentialDataFilter;
use JsonException;
use Throwable;

final readonly class Application
{
    /** Meldung, wenn eine Änderung eingereichte oder festgeschriebene Arbeitszeiten beträfe. */
    /** Vergleichshash für unbekannte Benutzer (gleicher Rechenaufwand wie bei vorhandenen Konten). */
    private static function dummyHash(): string
    {
        static $hash = null;
        return $hash ??= password_hash('calight-unknown-user', PASSWORD_DEFAULT);
    }

    public const TIME_LOCKED_MESSAGE = 'Die Arbeitszeiten dieses Tages sind eingereicht oder festgeschrieben und können nicht geändert werden – auch nicht über Rapporte oder Tagesberichte. Bitte im Büro zur Korrektur öffnen lassen.';

    public function __construct(
        private Router $router,
        private View $view,
        private UserRepository $users,
        private ObjectLookupRepository $objects,
        private OfferRepository $offers,
        private OfferService $offerService,
        private MasterDataController $masterDataController,
        private ObjectController $objectController,
        private OfferCalculationController $offerCalculationController,
        private SettingsController $settingsController,
        private OfferPdfService $offerPdfService,
        private InternalCalculationPdfService $internalCalculationPdfService,
        private OrderController $orderController,
        private DocumentLockController $documentLockController,
        private DocumentLockService $documentLocks,
        private UserAccessController $userAccessController,
        private EmployeeController $employeeController,
        private DailyReportController $dailyReportController,
        private MaterialRequestController $materialRequestController,
        private MeasurementController $measurementController,
        private WorkReportController $workReportController,
        private PurchaseOrderController $purchaseOrderController,
        private DocumentController $documentController,
        private TimeTrackingController $timeTrackingController,
        private CostCenterController $costCenterController,
        private ?ModuleService $modules = null,
        private ?MobileController $mobileController = null,
        private UserInterface $interfaces = new UserInterface(),
        private ?SystemPurgeController $systemPurgeController = null,
        private ?NumberRangeController $numberRangeController = null,
        private ?\App\Security\LoginThrottle $loginThrottle = null,
        private ?\App\Http\ContactController $contactController = null,
        private ?DashboardService $dashboard = null,
        private ?\App\Http\BillingController $billingController = null,
    ) {
        $this->registerRoutes();
    }

    /** @return list<array{method:string,pattern:string}> Registrierte Routen (Tests, Rechteabgleich). */
    public function routes(): array
    {
        return $this->router->routes();
    }

    public function handle(Request $request): Response
    {
        try {
            $sessionUser=Session::user();
            if($sessionUser!==null){
                $currentUser=$this->users->findActiveById((string)$sessionUser['id']);
                // Deaktivierte Konten und Sitzungen vor einem administrativen Passwortwechsel bzw. einer
                // Deaktivierung (session_version) werden sofort beendet.
                if($currentUser===null||(int)($sessionUser['sessionVersion']??1)!==(int)($currentUser['session_version']??1)){Session::logout();return str_starts_with($request->path,'/api/')?Response::json(['error'=>'Anmeldung erforderlich.'],401):Response::redirect('/login');}
                Session::refreshUser($currentUser);
            }
            $requiredPermissions=AuthorizationPolicy::required($request);
            if($requiredPermissions!==[]&&Session::user()===null)return str_starts_with($request->path,'/api/')?Response::json(['error'=>'Anmeldung erforderlich.'],401):Response::redirect('/login');
            foreach($requiredPermissions as $permission)Session::require($permission);
            // Modulprüfung zusätzlich zur Berechtigung: Deaktivierte Module bleiben lesbar,
            // nehmen aber keine neuen Vorgänge oder Änderungen an (auch nicht per direktem API-Aufruf).
            $moduleBlocked=$this->modules?->blockedMessage($request->method,$request->path);
            if($moduleBlocked!==null){
                return str_starts_with($request->path,'/api/')
                    ?Response::json(['error'=>$moduleBlocked,'details'=>[$moduleBlocked]],409)
                    :new Response('<h1>Modul deaktiviert</h1><p>'.htmlspecialchars($moduleBlocked,ENT_QUOTES,'UTF-8').'</p>',409,['Content-Type'=>'text/html; charset=utf-8']);
            }
            return $this->router->dispatch($request);
        } catch (AccessDeniedException) {
            return AuthorizationPolicy::deniedResponse($request);
        } catch (DocumentLockException $exception) {
            return Response::json(['error'=>$exception->getMessage(),'lock'=>$exception->lock],423);
        } catch (OfferConflictException $exception) {
            return Response::json(['error' => $exception->getMessage()], 409);
        } catch (NumberRangeConflictException $exception) {
            return Response::json(['error' => $exception->getMessage()], 409);
        } catch (MasterDataConflictException $exception) {
            return Response::json(['error' => $exception->getMessage(), 'conflict' => true], 409);
        } catch (OfferValidationException $exception) {
            return Response::json(['error' => 'Validierung fehlgeschlagen.', 'details' => $exception->errors], 422);
        } catch (MasterDataValidationException $exception) {
            return Response::json(['error' => 'Validierung fehlgeschlagen.', 'details' => $exception->errors], 422);
        } catch (ObjectValidationException $exception) {
            return Response::json(['error' => 'Validierung fehlgeschlagen.', 'details' => $exception->errors], 422);
        } catch (\App\Domain\Billing\BillingConfirmationException $exception) {
            // Abrechnung: Warnung ohne Sperre, Vorgang nach ausdrücklicher Bestätigung wiederholbar.
            $messages = array_map(static fn (array $warning): string => $warning['message'], $exception->warnings);
            return Response::json(['error' => 'Bestätigung erforderlich.', 'details' => $messages, 'requiresConfirmation' => true, 'warnings' => $exception->warnings], 409);
        } catch (\App\Domain\Contact\ContactConfirmationException $exception) {
            return Response::json(['error' => 'Bestätigung erforderlich.', 'details' => [$exception->getMessage()], 'requiresConfirmation' => true], 409);
        } catch (\App\Domain\Billing\BillingConflictException $exception) {
            return Response::json(['error' => $exception->getMessage(), 'details' => [$exception->getMessage()], 'conflict' => true], 409);
        } catch (OrderValidationException $exception) {
            return Response::json(['error'=>'Validierung fehlgeschlagen.','details'=>$exception->errors],422);
        } catch (ContactValidationException $exception) {
            return Response::json(['error' => 'Validierung fehlgeschlagen.', 'details' => $exception->errors], 422);
        } catch (\App\Domain\Contact\ContactRemoteException $exception) {
            // Schreibvorgang auf dem CardDAV-Server: Grund für den Konfliktdialog der Oberfläche.
            return Response::json(['error' => $exception->getMessage(), 'details' => [$exception->getMessage()],
                'conflict' => $exception->reason, 'contactId' => $exception->contactId], 409);
        } catch (ContactConflictException $exception) {
            return Response::json(['error' => $exception->getMessage(), 'details' => [$exception->getMessage()]], 409);
        } catch (DocumentValidationException $exception) {
            return Response::json(['error' => 'Validierung fehlgeschlagen.', 'details' => $exception->errors], 422);
        } catch (\App\Domain\Document\DocumentIntegrityException $exception) {
            // Phase 5.7.5: Archivierte Originale werden nur unverändert ausgegeben; sonst eine verständliche Meldung
            // (JSON für Anfragen der Oberfläche, eine kurze Seite für im Browser geöffnete Downloads).
            if (str_contains((string) ($request->headers['accept'] ?? ''), 'application/json')) {
                return Response::json(['error' => $exception->getMessage(), 'details' => [$exception->getMessage()], 'integrity' => $exception->status], $exception->httpStatus());
            }
            return new Response('<!doctype html><meta charset="utf-8"><title>Dokument nicht verfügbar</title><h1>Dokument nicht verfügbar</h1><p>'
                . htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>', $exception->httpStatus(), ['Content-Type' => 'text/html; charset=utf-8']);
        } catch (CsrfException $exception) {
            return new Response('Sicherheitsprüfung fehlgeschlagen.', 419, ['Content-Type' => 'text/plain; charset=utf-8']);
        } catch (\PDOException $exception) {
            // Zentrale Tagessperre der Zeiterfassung (Trigger, Migration 0042) – gilt für alle Module.
            if (str_contains($exception->getMessage(), 'calight_time_locked')) {
                return Response::json(['error' => 'Validierung fehlgeschlagen.', 'details' => [self::TIME_LOCKED_MESSAGE]], 422);
            }
            // Kontaktmodell (Migrationen 0056/0057): Altdaten eingefroren, referenzierte Kontakte bleiben.
            if (str_contains($exception->getMessage(), 'calight_contact_referenced')) {
                return Response::json(['error' => 'Der Kontakt ist noch mit Dokumenten verknüpft.', 'details' => ['Der Kontakt ist noch mit Dokumenten verknüpft.']], 409);
            }
            // Kaufmännischer Abschluss (Migration 0065): Sperren auch bei konkurrierenden Änderungen.
            if (str_contains($exception->getMessage(), 'calight_order_billing_closed')) {
                return Response::json(['error' => OrderWorkRules::CLOSED_MESSAGE, 'details' => [OrderWorkRules::CLOSED_MESSAGE]], 409);
            }
            // Mengenentscheidungen (Migration 0073): unveränderlich, nur zu Positionen und Belegen des Auftrags.
            if (str_contains($exception->getMessage(), 'calight_quantity_decision_')) {
                $message = 'Die Mengenentscheidung passt nicht (mehr) zum Stand des Auftrags. Es wurde nichts gespeichert. Bitte neu laden.';
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            // Abrechnungen (Migration 0067): erfasste Belege unveränderlich, Abschluss nur ohne offene Vorbereitungen.
            if (str_contains($exception->getMessage(), 'calight_billing_prepared_open')) {
                $message = OrderWorkRules::PREPARED_BILLINGS_MESSAGE;
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            if (str_contains($exception->getMessage(), 'calight_billing_immutable') || str_contains($exception->getMessage(), 'calight_billing_invalid')) {
                $message = 'Die Abrechnung ist in diesem Stand nicht mehr änderbar. Bitte die Seite neu laden.';
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            // Leistungszeitraum eines Aufmaßes (Migration 0070): ungültig oder nach dem Abschluss geändert.
            if (str_contains($exception->getMessage(), 'calight_measurement_service_period')) {
                $message = 'Der Leistungszeitraum ist ungültig oder das Aufmaß ist bereits abgeschlossen.';
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            // Rapportabrechnung (Migration 0069): Doppelabrechnungsschutz und abgerechnete Bewertungen.
            if (str_contains($exception->getMessage(), 'calight_work_report_billed')) {
                $message = 'Die Leistungsbewertung dieses Rapports ist bereits zur Abrechnung vorbereitet oder abgerechnet und kann nicht mehr geändert werden.';
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            if (str_contains($exception->getMessage(), 'calight_work_report_overbilled') || str_contains($exception->getMessage(), 'calight_billing_allocation_invalid')) {
                $message = 'Die Rapportleistung ist zwischenzeitlich bereits reserviert oder abgerechnet worden. Bitte die Seite neu laden.';
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            // Abrechnung aus Aufmaßen (Migration 0074): Doppelabrechnungsschutz je Position und Aufmaßbeitrag.
            if (str_contains($exception->getMessage(), 'calight_position_overbilled') || str_contains($exception->getMessage(), 'calight_billing_share_invalid')) {
                $message = 'Leistungen dieser Abrechnung sind zwischenzeitlich bereits reserviert, abgerechnet oder verändert worden. Es wurde nichts gespeichert. Bitte neu laden und die Mengen auf die verfügbaren Mengen kürzen.';
                return Response::json(['error' => $message, 'details' => [$message], 'conflict' => true], 409);
            }
            if (str_contains($exception->getMessage(), 'calight_measurement_sequence_missing')) {
                $message = 'Die Abschlussfolge eines Aufmaßes ist fest vergeben und kann nicht geändert werden.';
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            // Rechnungskorrekturen (Migration 0071): Korrektur- und Mengengrenzen, Belegbeziehungen, Dubletten.
            if (str_contains($exception->getMessage(), 'calight_billing_overcorrected')) {
                $message = 'Der Beleg bzw. die Leistung ist zwischenzeitlich bereits korrigiert oder freigegeben worden. Bitte die Seite neu laden.';
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            if (str_contains($exception->getMessage(), 'calight_billing_release_invalid') || str_contains($exception->getMessage(), 'calight_billing_relation_invalid')) {
                $message = 'Der Bezug auf den ursprünglichen Beleg ist nicht (mehr) zulässig. Bitte die Seite neu laden.';
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            if (str_contains($exception->getMessage(), 'calight_billing_external_duplicate')) {
                $message = 'Diese Belegnummer ist für diesen Aussteller bereits erfasst.';
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            if (str_contains($exception->getMessage(), 'calight_evaluated_replacement_unconfirmed')) {
                $message = 'Der korrigierte Rapport ist bereits bewertet. Das Ersetzen muss ausdrücklich bestätigt werden.';
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            if (str_contains($exception->getMessage(), 'calight_work_report_superseded')) {
                $message = 'Dieser Rapport wurde durch eine Korrektur ersetzt und kann nicht mehr bewertet werden.';
                return Response::json(['error' => $message, 'details' => [$message]], 409);
            }
            if (str_contains($exception->getMessage(), 'calight_order_invoiced_retired') || str_contains($exception->getMessage(), 'calight_order_billing_invalid')) {
                $message = 'Der Auftragsstatus „Abgerechnet“ wird nicht mehr verwendet; bitte den kaufmännischen Abschluss nutzen.';
                return Response::json(['error' => 'Validierung fehlgeschlagen.', 'details' => [$message]], 422);
            }
            // Phase 5.9.1: Angebotsstatus, verworfene Angebote, gelöschte Auftragsnummern (Trigger aus 0084).
            if (str_contains($exception->getMessage(), 'calight_offer_has_order')) {
                return Response::json(['error' => 'Validierung fehlgeschlagen.', 'details' => ['Aus diesem Angebot ist bereits ein Auftrag entstanden. Es kann nicht abgelehnt oder zurückgesetzt werden.']], 422);
            }
            if (str_contains($exception->getMessage(), 'calight_offer_discarded') || str_contains($exception->getMessage(), 'calight_offer_status_invalid')) {
                return Response::json(['error' => 'Validierung fehlgeschlagen.', 'details' => ['Verworfene Angebote sind schreibgeschützt. Bitte zuerst als Entwurf reaktivieren.']], 422);
            }
            if (str_contains($exception->getMessage(), 'calight_order_number_retired')) {
                return Response::json(['error' => 'Validierung fehlgeschlagen.', 'details' => ['Diese Auftragsnummer gehörte zu einem gelöschten Auftrag und wird nicht erneut vergeben.']], 422);
            }
            if (str_contains($exception->getMessage(), 'calight_report_locked')) {
                return Response::json(['error' => 'Validierung fehlgeschlagen.', 'details' => ['Der Tagesbericht ist eingereicht, festgeschrieben oder storniert und kann so nicht geändert werden.']], 422);
            }
            error_log((string) $exception);
            return new Response('<h1>Fehler</h1><p>Die Anfrage konnte nicht verarbeitet werden.</p>', 500, ['Content-Type' => 'text/html; charset=utf-8']);
        } catch (Throwable $exception) {
            error_log((string) $exception);
            return new Response('<h1>Fehler</h1><p>Die Anfrage konnte nicht verarbeitet werden.</p>', 500, ['Content-Type' => 'text/html; charset=utf-8']);
        }
    }

    private function registerRoutes(): void
    {
        $this->masterDataController->register($this->router);
        $this->objectController->register($this->router);
        $this->offerCalculationController->register($this->router);
        $this->settingsController->register($this->router);
        $this->orderController->register($this->router);
        $this->documentLockController->register($this->router);
        $this->userAccessController->register($this->router);
        $this->employeeController->register($this->router);
        $this->dailyReportController->register($this->router);
        $this->materialRequestController->register($this->router);
        $this->measurementController->register($this->router);
        $this->workReportController->register($this->router);
        $this->purchaseOrderController->register($this->router);
        $this->documentController->register($this->router);
        $this->timeTrackingController->register($this->router);
        $this->costCenterController->register($this->router);
        $this->mobileController?->register($this->router);
        $this->systemPurgeController?->register($this->router);
        $this->numberRangeController?->register($this->router);
        $this->billingController?->register($this->router);
        $this->contactController?->register($this->router);

        // Einstieg je Konto: Monteure mobil, Büro/Administratoren nach gespeicherter Auswahl
        // (Standard Büro); auf dem optionalen mobilen Hostnamen immer mobil. Keine Geräteerkennung.
        $this->router->add('GET', '/', fn (Request $request): Response => Session::user() === null
            ? Response::redirect('/login')
            : Response::redirect($this->landingPath($request)));

        $this->router->add('GET', '/login', function (Request $request): Response {
            if (Session::user() !== null) {
                return Response::redirect($this->landingPath($request));
            }
            return $this->view->render('auth/login', ['hasUsers' => $this->users->count() > 0]);
        });

        $this->router->add('POST', '/login', function (Request $request): Response {
            if (!Session::verifyCsrf($request->post['_csrf'] ?? null)) {
                return $this->view->render('auth/login', ['hasUsers' => $this->users->count() > 0, 'error' => 'Sicherheitsprüfung fehlgeschlagen.'], 419);
            }
            $username = trim((string) ($request->post['username'] ?? ''));
            // Drosselung gegen Passwort-Raten (LoginThrottle): gleiche Meldung für alle Benutzernamen.
            $attempt = $this->loginThrottle?->begin($username, $this->loginThrottle->clientIp($request));
            if ($this->loginThrottle !== null && $attempt === null) {
                usleep(250000);
                return $this->view->render('auth/login', ['hasUsers' => true, 'error' => 'Zu viele fehlgeschlagene Anmeldeversuche. Bitte in einigen Minuten erneut versuchen.'], 429);
            }
            $user = $this->users->findActiveByUsername($username);
            // Auch ohne Benutzer ein Hash-Vergleich, damit die Antwortzeit die Existenz nicht verrät.
            $valid = password_verify((string) ($request->post['password'] ?? ''), $user !== null ? (string) $user['password_hash'] : self::dummyHash()) && $user !== null;
            if ($attempt !== null) {
                $this->loginThrottle?->finish($attempt, $valid);
            }
            if (!$valid) {
                usleep(250000);
                return $this->view->render('auth/login', ['hasUsers' => true, 'error' => 'Benutzername oder Passwort ist falsch.'], 401);
            }
            Session::login($user);
            return Response::redirect($this->landingPath($request));
        });

        $this->router->add('POST', '/logout', function (Request $request): Response {
            if (!Session::verifyCsrf($request->post['_csrf'] ?? null)) {
                return new Response('Sicherheitsprüfung fehlgeschlagen.', 419);
            }
            Session::logout();
            return Response::redirect('/login');
        });

        $this->router->add('GET', '/dashboard', fn (Request $request): Response => $this->protected(
            fn (): Response => $this->view->render('dashboard/index', ['dashboard' => $this->dashboard?->overview(Session::user() ?? [], null, is_string($request->query['week'] ?? null) ? $request->query['week'] : null)])
        ));


        $this->router->add('GET', '/offers', fn (): Response => $this->protected(
            fn (): Response => $this->view->render('offers/index',['objects'=>$this->objects->selectable(),'customers'=>$this->objects->customers()])
        ));

        $this->router->add('GET', '/api/offers', fn (Request $request): Response => $this->protected(
            fn (): Response => Response::json(['data' => $this->offerService->page($request->query)])
        ));

        $this->router->add('POST', '/api/offers', fn (Request $request): Response => $this->protected(function () use ($request): Response {
            $this->requireCsrf($request, $request->headers['x-csrf-token'] ?? null);
            try { $data=json_decode($request->body,true,flags:JSON_THROW_ON_ERROR); }
            catch(JsonException){ return Response::json(['error'=>'Ungültiger JSON-Anfrageinhalt.'],400); }
            if(!is_array($data)) return Response::json(['error'=>'Der Anfrageinhalt muss ein JSON-Objekt sein.'],400);
            $objectId=trim((string)($data['objectId']??''))?:null;$customerId=trim((string)($data['customerId']??''));$title=trim((string)($data['title']??''));
            if($customerId===''||$title==='')return Response::json(['error'=>'Kunde und Angebotsbezeichnung sind erforderlich.'],422);
            $id=$this->offerService->createDraft($objectId,$title,$customerId);
            // Phase 4.3: optionaler Ansprechpartner und gewählte Anschrift (serverseitig geprüft).
            if(trim((string)($data['contactPersonId']??''))!==''||trim((string)($data['addressKey']??''))!=='')$this->offerService->setPartnerDetails($id,(string)($data['contactPersonId']??''),(string)($data['addressKey']??''));
            return Response::json(['id'=>$id,'url'=>'/offers/'.rawurlencode($id)],201);
        }));
        $this->router->add('PUT','/api/offers/{id}/partner',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters):Response{
            $this->requireCsrf($request,$request->headers['x-csrf-token']??null);$data=$this->jsonBody($request);
            if(array_key_exists('customerId',$data)){
                // Kundenwechsel: nie gegen die Bearbeitungssperre eines anderen Benutzers.
                $lock=$this->documentLocks->status('offer',$parameters['id']);$user=Session::user()??[];
                if(($lock['locked']??false)&&(string)($lock['owner']['id']??'')!==(string)($user['id']??''))throw new OfferConflictException('Das Angebot wird gerade von '.($lock['owner']['displayName']??'einem anderen Benutzer').' bearbeitet.');
                $this->offerService->changeCustomer($parameters['id'],(string)$data['customerId'],(string)($data['contactPersonId']??''),(string)($data['addressKey']??''));
                return Response::json(['data'=>['saved'=>true,'reload'=>true]]);
            }
            $this->offerService->setPartnerDetails($parameters['id'],(string)($data['contactPersonId']??''),(string)($data['addressKey']??''));
            return Response::json(['data'=>['saved'=>true]]);
        }));

        $this->router->add('GET', '/offers/{id}', fn (Request $request, array $parameters): Response => $this->protected(function () use ($parameters): Response {
            $draft = $this->offerService->loadDraft($parameters['id']);
            if(!Session::can('costs.read'))$draft['offer']=ConfidentialDataFilter::offer($draft['offer']);
            $draft['revisionHistory']=$this->offerService->revisionHistory($parameters['id']);
            $draft['partnerSelection']=$this->offerService->partnerSelection($parameters['id']);
            $draft['lifecycle']=$this->offerService->lifecycle($parameters['id']);
            // Tatsächliches Abgabedatum und Korrekturverlauf (Migration 0004).
            $draft['handedOverOn']=\App\Application\OfferService::handoverDate($draft['metadata']);
            $draft['handoverCorrections']=$this->offerService->handoverCorrections($parameters['id']);
            $draft['breadcrumbObject']=$draft['metadata']['object_id']!==null
                ? $this->objects->find((string)$draft['metadata']['object_id'])
                : null;
            return $this->view->render('offers/edit', $draft);
        }));

        $this->router->add('GET', '/api/offers/{id}', fn (Request $request, array $parameters): Response => $this->protected(function () use ($parameters): Response {
            $draft = $this->offerService->loadDraft($parameters['id']);
            $visibleOffer=Session::can('costs.read')?$draft['offer']:ConfidentialDataFilter::offer($draft['offer']);
            return Response::json(
                ['offer' => $visibleOffer, 'etag' => $draft['etag'], 'lifecycleStatus'=>$draft['metadata']['status'],
                    'revisionHistory'=>$this->offerService->revisionHistory($parameters['id']),
                    'submittedAt'=>$draft['metadata']['submitted_at']??null,'handedOverOn'=>\App\Application\OfferService::handoverDate($draft['metadata']),'documentDate'=>$draft['metadata']['document_date']??null],
                headers: ['ETag' => '"' . $draft['etag'] . '"'],
            );
        }));

        $this->router->add('PUT', '/api/offers/{id}', fn (Request $request, array $parameters): Response => $this->protected(function () use ($request, $parameters): Response {
            $this->requireCsrf($request, $request->headers['x-csrf-token'] ?? null);
            $this->requireOfferLock($request,$parameters['id']);
            $offer = $this->jsonBody($request);
            $etag = trim((string) ($request->headers['if-match'] ?? ''), '"');
            if ($etag === '') {
                return Response::json(['error' => 'If-Match-Header fehlt.'], 428);
            }
            $newEtag = $this->offerService->saveDraft($parameters['id'], $offer, $etag,fn()=>$this->requireOfferLock($request,$parameters['id']));
            return Response::json(['saved' => true, 'etag' => $newEtag], headers: ['ETag' => '"' . $newEtag . '"']);
        }));

        $this->router->add('DELETE','/api/offers/{id}',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters):Response{
            $this->requireCsrf($request,$request->headers['x-csrf-token']??null);
            return Response::json($this->offerService->deleteDraft($parameters['id']));
        }));
        $this->router->add('POST','/api/offers/{id}/copy',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters):Response{
            $this->requireCsrf($request,$request->headers['x-csrf-token']??null);
            $id=$this->offerService->copyAsDraft($parameters['id']);
            return Response::json(['id'=>$id,'url'=>'/offers/'.rawurlencode($id)],201);
        }));
        $this->router->add('POST','/api/offers/{id}/revisions',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters):Response{
            $this->requireCsrf($request,$request->headers['x-csrf-token']??null);
            $result=$this->offerService->createRevision($parameters['id']);return Response::json($result,$result['created']?201:200);
        }));
        $this->router->add('POST','/api/offers/{id}/submit',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters):Response{
            $this->requireCsrf($request,$request->headers['x-csrf-token']??null);$data=$this->jsonBody($request);
            $this->requireOfferLock($request,$parameters['id']);
            $etag=trim((string)($request->headers['if-match']??''),'"');if($etag==='')return Response::json(['error'=>'If-Match-Header fehlt.'],428);
            $documentDate=trim((string)($data['documentDate']??date('Y-m-d')));$manual=isset($data['offerNumber'])?trim((string)$data['offerNumber']):null;
            $handover=isset($data['handoverDate'])?trim((string)$data['handoverDate']):null;
            $result=$this->offerService->submitOffer($parameters['id'],$etag,$manual,$documentDate,filter_var($data['confirmIncomplete']??false,FILTER_VALIDATE_BOOL),fn()=>$this->requireOfferLock($request,$parameters['id']),$handover);
            $status=($result['submitted']??false)?200:((($result['validation']['errors']??[])!==[])?422:409);
            return Response::json($result,$status);
        }));
        // Tatsächliches Abgabedatum nachträglich korrigieren (Migration 0004); Berechtigung offers.write (Route und Dienst).
        $this->router->add('POST','/api/offers/{id}/handover-date',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters):Response{
            $this->requireCsrf($request,$request->headers['x-csrf-token']??null);$data=$this->jsonBody($request);
            return Response::json($this->offerService->correctHandoverDate($parameters['id'],(string)($data['date']??''),(string)($data['reason']??''),Session::user()??[]));
        }));
        $this->router->add('PATCH','/api/offers/{id}/status',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters):Response{
            $this->requireCsrf($request,$request->headers['x-csrf-token']??null);$data=$this->jsonBody($request);
            return Response::json($this->offerService->changeStatus($parameters['id'],(string)($data['expectedStatus']??''),(string)($data['status']??''),Session::user()??[]));
        }));
        // Phase 5.9.1 (FUNC-021): nie abgegebene Entwürfe verwerfen und wieder aufnehmen. Wer den Entwurf
        // gerade bearbeitet, hält die Bearbeitungssperre; ohne sie kein Statuswechsel.
        $this->router->add('POST','/api/offers/{id}/discard',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters):Response{
            $this->requireCsrf($request,$request->headers['x-csrf-token']??null);$data=$this->jsonBody($request);
            $this->requireOfferLock($request,$parameters['id']);
            return Response::json($this->offerService->discard($parameters['id'],(string)($data['reason']??''),Session::user()??[]));
        }));
        $this->router->add('POST','/api/offers/{id}/reactivate',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters):Response{
            $this->requireCsrf($request,$request->headers['x-csrf-token']??null);
            return Response::json($this->offerService->reactivate($parameters['id'],Session::user()??[]));
        }));
        $this->router->add('GET','/api/offers/{id}/submitted-pdf',fn(Request $request,array $parameters):Response=>$this->protected(function()use($parameters):Response{
            $archive=$this->offerService->submittedPdf($parameters['id']);return new Response($archive['pdf'],200,['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="'.$archive['fileName'].'"','Cache-Control'=>'private, no-store']);
        }));
        $this->router->add('POST','/offers/{id}/delete',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters):Response{
            $this->requireCsrf($request);$result=$this->offerService->deleteDraft($parameters['id']);Session::flash('success','Angebotsentwurf gelöscht.');
            return Response::redirect($result['objectId']!==''?'/objects/'.rawurlencode($result['objectId']):'/offers');
        }));

        $this->router->add('GET','/api/offers/{id}/export',fn(Request $request,array $parameters):Response=>$this->protected(function()use($parameters){$export=$this->offerService->exportDraft($parameters['id']);$visible=Session::can('costs.read')?$export['offer']:ConfidentialDataFilter::offer($export['offer']);$json=json_encode($visible,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";return new Response($json,200,['Content-Type'=>'application/json; charset=utf-8','Content-Disposition'=>'attachment; filename="angebot-'.$parameters['id'].'.json"','ETag'=>'"'.$export['etag'].'"']);}));
        $this->router->add('POST','/api/offers/{id}/import-preview',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters){$this->requireCsrf($request,$request->headers['x-csrf-token']??null);$data=$this->jsonBody($request);$etag=trim((string)($request->headers['if-match']??''),'"');if($etag==='')return Response::json(['error'=>'If-Match-Header fehlt.'],428);return Response::json($this->offerService->previewImport($parameters['id'],$data,$etag));}));
        $this->router->add('PUT','/api/offers/{id}/import',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters){$this->requireCsrf($request,$request->headers['x-csrf-token']??null);$this->requireOfferLock($request,$parameters['id']);$data=$this->jsonBody($request);$etag=trim((string)($request->headers['if-match']??''),'"');if($etag==='')return Response::json(['error'=>'If-Match-Header fehlt.'],428);$new=$this->offerService->importExisting($parameters['id'],$data,$etag,fn()=>$this->requireOfferLock($request,$parameters['id']));return Response::json(['saved'=>true,'etag'=>$new],headers:['ETag'=>'"'.$new.'"']);}));
        $this->router->add('POST','/api/offers/import',fn(Request $request):Response=>$this->protected(function()use($request){$this->requireCsrf($request,$request->headers['x-csrf-token']??null);$data=$this->jsonBody($request);$object=trim((string)($data['objectId']??''))?:null;$customer=trim((string)($data['customerId']??''));$offer=$data['offer']??null;if($customer===''||!is_array($offer))return Response::json(['error'=>'Kunde und Angebotsdokument sind erforderlich.'],422);$id=$this->offerService->importNew($object,$offer,$customer);return Response::json(['id'=>$id,'url'=>'/offers/'.rawurlencode($id)],201);}));
        $this->router->add('POST','/api/offers/{id}/pdf',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters){$this->requireCsrf($request,$request->headers['x-csrf-token']??null);$loaded=$this->offerService->loadDraft($parameters['id']);if(($loaded['metadata']['status']??'draft')!=='draft'){$archive=$this->offerService->submittedPdf($parameters['id']);return new Response($archive['pdf'],200,['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="'.$archive['fileName'].'"','Cache-Control'=>'private, no-store']);}$offer=$this->jsonBody($request);$stored=$loaded['offer'];if(($offer['id']??null)!==$parameters['id']||($offer['objectId']??null)!==$stored['objectId'])return Response::json(['error'=>'Angebots- oder Objekt-ID stimmt nicht überein.'],422);$offer['offerNumber']=$stored['offerNumber']??null;$offer['revision']=$stored['revision']??0;$offer['status']='draft';$pdf=$this->offerPdfService->render($offer,PdfTemplates::requested($request->query['layout']??null));$fileName=$this->offerPdfService->fileName($offer);return new Response($pdf,200,['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="'.$fileName.'"','Cache-Control'=>'no-store']);}));
        $this->router->add('POST','/api/offers/{id}/calculation-pdf',fn(Request $request,array $parameters):Response=>$this->protected(function()use($request,$parameters){$this->requireCsrf($request,$request->headers['x-csrf-token']??null);$loaded=$this->offerService->loadDraft($parameters['id']);$stored=$loaded['offer'];if(($loaded['metadata']['status']??'draft')==='draft'){$offer=$this->jsonBody($request);if(($offer['id']??null)!==$parameters['id']||($offer['objectId']??null)!==$stored['objectId'])return Response::json(['error'=>'Angebots- oder Objekt-ID stimmt nicht überein.'],422);$offer['offerNumber']=$stored['offerNumber']??null;$offer['revision']=$stored['revision']??0;$offer['status']='draft';}else{$offer=$stored;}$pdf=$this->internalCalculationPdfService->render($offer);$fileName=$this->internalCalculationPdfService->fileName($offer);return new Response($pdf,200,['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="'.$fileName.'"','Cache-Control'=>'no-store']);}));
    }

    /** @return array<string,mixed> */ private function jsonBody(Request $request):array{if(strlen($request->body)>5_000_000)throw new OfferValidationException(['JSON-Dateien dürfen höchstens 5 MB groß sein.']);try{$data=json_decode($request->body,true,flags:JSON_THROW_ON_ERROR);}catch(JsonException){throw new OfferValidationException(['Die Datei enthält kein gültiges JSON.']);}if(!is_array($data))throw new OfferValidationException(['Das JSON-Wurzelelement muss ein Objekt sein.']);return $data;}

    private function landingPath(Request $request): string
    {
        return $this->interfaces->landingPath(Session::user() ?? [], (string) ($request->headers['host'] ?? ''));
    }

    private function protected(callable $handler): Response
    {
        if (Session::user() === null) {
            return Response::redirect('/login');
        }
        return $handler();
    }

    private function requireCsrf(Request $request, ?string $token = null): void
    {
        $token ??= isset($request->post['_csrf']) ? (string) $request->post['_csrf'] : null;
        if (!Session::verifyCsrf($token)) {
            throw new CsrfException('Sicherheitsprüfung fehlgeschlagen.');
        }
    }

    private function requireOfferLock(Request $request,string $offerId):void
    {
        $metadata=$this->offers->find($offerId);if($metadata!==null&&($metadata['status']??'draft')!=='draft')return;
        $user=Session::user();if($user===null)throw new AccessDeniedException('offers.write');
        $this->documentLocks->assertOwned('offer',$offerId,$user,(string)($request->headers['x-document-lock']??''));
    }
}
