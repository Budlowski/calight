<?php

declare(strict_types=1);

namespace App\Http;

use App\Application\BillingOverviewService;
use App\Application\BillingService;
use App\Application\InvoiceService;
use App\Application\PdfTemplates;
use App\Application\QuantityDecisionService;
use App\Application\ServiceStatementPdfService;
use App\Domain\Order\OrderValidationException;
use App\View\View;
use JsonException;

/** Abrechnungen (Phase 5.2): Übersicht, Abrechnungsseite und JSON-API (Rechte siehe AuthorizationPolicy). */
final readonly class BillingController
{
    public function __construct(private View $view, private BillingService $service, private ?QuantityDecisionService $quantities = null, private ?ServiceStatementPdfService $statements = null, private ?InvoiceService $invoices = null, private ?BillingOverviewService $overview = null)
    {
    }

    public function register(Router $router): void
    {
        // Phase 5.8.1: „Abrechnungen“ mit zwei Reitern – Auftragsübersicht (Standard) und Belege – je mit eigener Adresse.
        $router->add('GET', '/billings', fn (): Response => $this->view->render('billings/index', [
            'canWrite' => Session::can('billing.write'), 'tab' => 'orders',
        ]));
        $router->add('GET', '/billings/documents', fn (): Response => $this->view->render('billings/index', [
            'canWrite' => Session::can('billing.write'), 'tab' => 'documents',
        ]));
        $router->add('GET', '/billings/{id}', fn (Request $request, array $parameters): Response => $this->view->render('billings/show', [
            'billingId' => $parameters['id'],
        ]));
        // Feste Pfade vor /{id} registrieren.
        // Globaler Einstieg „Abrechnung vorbereiten“: Auftrag wählen (Nummer, Bezeichnung, Kunde, Objekt).
        if ($this->overview !== null) {
            $overview = $this->overview;
            $router->add('GET', '/api/billings/overview', fn (Request $request): Response => Response::json(['data' => $overview->orders($request->query, $this->actor())]));
            $router->add('GET', '/api/billings/overview/{orderId}', fn (Request $request, array $parameters): Response => Response::json(['data' => $overview->orderDetail($parameters['orderId'], $this->actor())]));
        }
        $router->add('GET', '/api/billings/orders', fn (Request $request): Response => Response::json(['data' => $this->service->orderChoices((string) ($request->query['q'] ?? ''), $this->actor())]));
        $router->add('GET', '/api/billings/reference-data', fn (): Response => Response::json(['data' => $this->service->referenceData($this->actor())]));
        $router->add('GET', '/api/billings/order/{orderId}', fn (Request $request, array $parameters): Response => Response::json(['data' => $this->service->orderOverview($parameters['orderId'], $this->actor())]));
        $router->add('POST', '/api/billings/order/{orderId}/review', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (): array => $this->service->markReviewed($parameters['orderId'], $this->actor())));
        $router->add('PUT', '/api/billings/order/{orderId}/recipient', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $this->service->setOrderRecipient($parameters['orderId'], $data, $this->actor())));
        // Rapportabrechnung (Phase 5.4): Stand je Auftrag bzw. Rapport, Entwurf aus Rapporten.
        // Mengenentscheidungen (Phase 5.5.1): Mehr- und Mindermengen, Überträge, Alternativpositionen.
        if ($this->quantities !== null) {
            $quantities = $this->quantities;
            $router->add('GET', '/api/billings/order/{orderId}/quantities', fn (Request $request, array $parameters): Response => Response::json(['data' => $quantities->overview($parameters['orderId'], $this->actor())]));
            $router->add('POST', '/api/billings/order/{orderId}/quantity-decisions', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $quantities->decide($parameters['orderId'], $data, $this->actor()), 201));
            $router->add('POST', '/api/billings/order/{orderId}/quantity-decisions/recognize', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $quantities->recognizeAll($parameters['orderId'], $data, $this->actor()), 201));
            $router->add('POST', '/api/billings/order/{orderId}/quantity-decisions/omit-remaining', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $quantities->omitRemaining($parameters['orderId'], $data, $this->actor()), 201));
        }
        // Abrechnung aus Aufmaßen (Phase 5.5.2): Dialog „Leistungen abrechnen“ und Übernahme in einen Entwurf.
        $router->add('GET', '/api/billings/order/{orderId}/services', fn (Request $request, array $parameters): Response => Response::json(['data' => $this->service->positionSelection(
            $parameters['orderId'], is_string($request->query['billingId'] ?? null) ? $request->query['billingId'] : null, $this->actor())]));
        $router->add('POST', '/api/billings/from-services', fn (Request $request): Response => $this->mutate($request, fn (array $data): array => $this->service->fromPositions($data, $this->actor()), 201));
        $router->add('GET', '/api/billings/order/{orderId}/work-reports', fn (Request $request, array $parameters): Response => Response::json(['data' => $this->service->orderWorkReports($parameters['orderId'], $this->actor())]));
        $router->add('GET', '/api/billings/work-report/{reportId}', fn (Request $request, array $parameters): Response => Response::json(['data' => $this->service->workReportBilling($parameters['reportId'], $this->actor())]));
        $router->add('POST', '/api/billings/from-selection', fn (Request $request): Response => $this->mutate($request, fn (array $data): array => $this->service->fromSelection($data, $this->actor()), 201));
        $router->add('POST', '/api/billings/from-work-reports', fn (Request $request): Response => $this->mutate($request, fn (array $data): array => $this->service->fromWorkReports($data, $this->actor()), 201));
        // Bestehende Rechnung nacherfassen (optional mit Rechnungs-PDF im Feld „file“).
        $router->add('POST', '/api/billings/record', fn (Request $request): Response => $this->event($request, fn (array $data, ?array $upload): array => $this->service->record($data, $upload, $this->actor()), 201));
        // Ausbuchung (Abrechnungsverzicht), Phase 5.3.
        $router->add('POST', '/api/billings/write-off', fn (Request $request): Response => $this->mutate($request, fn (array $data): array => $this->service->writeOff($data, $this->actor()), 201));
        $router->add('GET', '/api/billings', fn (Request $request): Response => Response::json(['data' => $this->service->page($request->query, $this->actor())]));
        $router->add('POST', '/api/billings', fn (Request $request): Response => $this->mutate($request, fn (array $data): array => $this->service->createDraft($data, $this->actor()), 201));
        $router->add('GET', '/api/billings/{id}', fn (Request $request, array $parameters): Response => Response::json(['data' => $this->service->detail($parameters['id'], $this->actor())]));
        $router->add('PUT', '/api/billings/{id}', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $this->service->updateDraft($parameters['id'], $data, $this->actor())));
        $router->add('DELETE', '/api/billings/{id}', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $this->service->deleteDraft($parameters['id'], $data, $this->actor())));
        $router->add('POST', '/api/billings/{id}/prepare', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $this->service->prepare($parameters['id'], $data, $this->actor())));
        $router->add('POST', '/api/billings/{id}/discard', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $this->service->discard($parameters['id'], $data, $this->actor())));
        $router->add('POST', '/api/billings/{id}/book', fn (Request $request, array $parameters): Response => $this->event($request, fn (array $data, ?array $upload): array => $this->service->book($parameters['id'], $data, $upload, $this->actor())));
        $router->add('POST', '/api/billings/{id}/correct', fn (Request $request, array $parameters): Response => $this->event($request, fn (array $data, ?array $upload): array => $this->service->correctReference($parameters['id'], $data, $upload, $this->actor())));
        // Phase 5.3: Rechnungskorrektur, Storno, Storno mit Ersatzrechnung (optional mit Beleg-PDF) und Aufhebung einer Ausbuchung.
        $router->add('POST', '/api/billings/{id}/corrections', fn (Request $request, array $parameters): Response => $this->event($request, fn (array $data, ?array $upload): array => $this->service->correct($parameters['id'], $data, $upload, $this->actor())));
        // Phase 5.5.3: neuer Entwurf aus den durch eine Korrektur bzw. ein Storno freigegebenen Leistungen.
        $router->add('POST', '/api/billings/{id}/rebill-draft', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $this->service->draftFromReleases($parameters['id'], $this->actor()), 201));
        $router->add('POST', '/api/billings/{id}/difference', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $this->service->classifyDifference($parameters['id'], $data, $this->actor())));
        $router->add('POST', '/api/billings/{id}/reverse-write-off', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $this->service->reverseWriteOff($parameters['id'], $data, $this->actor())));
        // Nachträgliche Leistungszuordnung zu einer erfassten Rechnung und begründete Aufhebung (Gegenbuchung).
        $router->add('POST', '/api/billings/{id}/allocations', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $this->service->allocate($parameters['id'], $data, $this->actor())));
        $router->add('POST', '/api/billings/{id}/allocations/{allocation}/reverse', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $this->service->reverseAllocation($parameters['id'], $parameters['allocation'], $data, $this->actor())));
        $router->add('POST', '/api/billings/{id}/assignment', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $this->service->completeAssignment($parameters['id'], $data, $this->actor())));
        $router->add('POST', '/api/billings/{id}/files', fn (Request $request, array $parameters): Response => $this->event($request, function (array $data, ?array $upload) use ($parameters): array {
            return $this->service->addFile($parameters['id'], $data, $upload ?? throw new OrderValidationException(['Bitte eine Datei auswählen.']), $this->actor());
        }, 201));
        // Phase 5.7.2: Leistungsaufstellung (Anlage zur externen Rechnung) und Vorschlag für den Rechnungstext.
        $router->add('GET', '/api/billings/{id}/statement-pdf', function (Request $request, array $parameters): Response {
            $document = ($this->statements ?? throw new \RuntimeException('PDF-Ausgabe ist nicht konfiguriert.'))->pdf($parameters['id'], $this->actor(),
                is_string($request->query['variant'] ?? null) ? $request->query['variant'] : null, PdfTemplates::requested($request->query['layout'] ?? null),
                ($request->query['invoice'] ?? '') === '1');
            return FileResponse::pdf($document['pdf'], $document['fileName']);
        });
        $router->add('GET', '/api/billings/{id}/statement-text', fn (Request $request, array $parameters): Response => Response::json(['data' =>
            ($this->statements ?? throw new \RuntimeException('PDF-Ausgabe ist nicht konfiguriert.'))->text($parameters['id'], $this->actor(),
                is_string($request->query['variant'] ?? null) ? $request->query['variant'] : null)]));
        // Phase 5.7.3: eigene Rechnung (optional, Modul „invoicing“) – Vorbelegung, Vorschau ohne Nummer, verbindliche
        // Erstellung, archiviertes Original und eigener Korrekturbeleg.
        if ($this->invoices !== null) {
            $invoices = $this->invoices;
            $router->add('GET', '/api/billings/{id}/invoice-form', fn (Request $request, array $parameters): Response => Response::json(['data' => $invoices->form($parameters['id'], $this->actor())]));
            // Phase 5.7.3.1: Rechnungsbetrag für die Summenübersicht im Dialog (nur lesend, keine Nummer, nichts gespeichert).
            $router->add('POST', '/api/billings/{id}/invoice-totals', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $invoices->totals($parameters['id'], $data, $this->actor())));
            $router->add('POST', '/api/billings/{id}/invoice-preview', function (Request $request, array $parameters) use ($invoices): Response {
                $this->verifyCsrf($request);
                $document = $invoices->preview($parameters['id'], self::normalize($this->json($request)), $this->actor());
                return FileResponse::pdf($document['pdf'], $document['fileName']);
            });
            $router->add('POST', '/api/billings/{id}/invoice', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $invoices->issue($parameters['id'], $data, $this->actor()), 201));
            $router->add('GET', '/api/billings/{id}/invoice-pdf', function (Request $request, array $parameters) use ($invoices): Response {
                $document = $invoices->pdf($parameters['id'], $this->actor());
                return FileResponse::pdf($document['pdf'], $document['fileName']);
            });
            $router->add('POST', '/api/billings/{id}/invoice-corrections', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data): array => $invoices->correct($parameters['id'], $data, $this->actor())));
        }
        $router->add('GET', '/api/billings/{id}/files/{file}', function (Request $request, array $parameters): Response {
            $file = $this->service->file($parameters['id'], $parameters['file'], $this->actor());
            return FileResponse::make($file['contents'], $file['name'], $file['mimeType'], ($request->query['download'] ?? '') !== '1');
        });
    }

    /**
     * Vorgang mit optionaler Datei: Formularfelder (multipart/form-data) oder JSON-Body.
     *
     * @param callable(array<string,mixed>, array{path:string,name:string}|null): array<string,mixed> $operation
     */
    private function event(Request $request, callable $operation, int $status = 200): Response
    {
        $this->verifyCsrf($request);
        $data = $request->post;
        if ($data === [] && trim($request->body) !== '') {
            $data = $this->json($request);
        }
        return Response::json(['data' => $operation(self::normalize($data), $this->uploadedFile($request))], $status);
    }

    /** Formularwerte: Bestätigung kommt dort als Text. @param array<string,mixed> $data @return array<string,mixed> */
    private static function normalize(array $data): array
    {
        foreach (['confirm', 'dryRun', 'confirmIssue'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = in_array($data[$key], [true, 1, '1', 'true'], true);
            }
        }
        return $data;
    }

    /** @return array{path:string,name:string}|null */
    private function uploadedFile(Request $request): ?array
    {
        $file = $request->files['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        $error = match ($file['error']) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Die Datei ist zu groß.',
            default => 'Die Datei konnte nicht hochgeladen werden.',
        };
        // Nur echte HTTP-Uploads akzeptieren, keine beliebigen Serverpfade.
        if ($error === null && !is_uploaded_file((string) $file['tmp_name'])) {
            $error = 'Die Datei konnte nicht hochgeladen werden.';
        }
        if ($error !== null) {
            throw new OrderValidationException([$error]);
        }
        return ['path' => (string) $file['tmp_name'], 'name' => (string) $file['name']];
    }

    private function verifyCsrf(Request $request): void
    {
        if (!Session::verifyCsrf($request->headers['x-csrf-token'] ?? null)) {
            throw new CsrfException('Sicherheitsprüfung fehlgeschlagen.');
        }
    }

    /** @return array<string,mixed> */
    private function json(Request $request): array
    {
        try {
            $data = $request->body === '' ? [] : json_decode($request->body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new OrderValidationException(['Ungültiger JSON-Anfrageinhalt.']);
        }
        if (!is_array($data)) {
            throw new OrderValidationException(['Der Anfrageinhalt muss ein JSON-Objekt sein.']);
        }
        return $data;
    }

    /** @return array<string,mixed> */
    private function actor(): array
    {
        return Session::user() ?? throw new AccessDeniedException('billing.read');
    }

    private function mutate(Request $request, callable $operation, int $status = 200): Response
    {
        $this->verifyCsrf($request);
        return Response::json(['data' => $operation(self::normalize($this->json($request)))], $status);
    }
}
