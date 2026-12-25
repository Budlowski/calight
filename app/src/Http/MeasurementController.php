<?php

declare(strict_types=1);

namespace App\Http;

use App\Application\MeasurementPdfService;
use App\Application\PdfTemplates;
use App\Application\MeasurementService;
use App\Application\PositionBillingService;
use App\Domain\Order\OrderValidationException;
use App\Security\ConfidentialDataFilter;
use App\View\View;
use JsonException;

/** Aufmaße: Übersicht, Bearbeitungsseite und JSON-API (Rechte siehe AuthorizationPolicy). */
final readonly class MeasurementController
{
    public function __construct(private View $view, private MeasurementService $service, private ?MeasurementPdfService $pdf = null, private ?PositionBillingService $billing = null)
    {
    }

    public function register(Router $router): void
    {
        $router->add('GET', '/measurements', fn (Request $request): Response => $this->view->render('measurements/index', [
            'initialOrderId' => (string) ($request->query['create_for'] ?? ''),
            'canWrite' => Session::can('measurements.write'),
            'canBilling' => $this->billing !== null && Session::can('billing.read'),
        ]));
        $router->add('GET', '/measurements/{id}', fn (Request $request, array $parameters): Response => $this->view->render('measurements/show', [
            'measurementId' => $parameters['id'],
        ]));
        $router->add('GET', '/api/measurements', function (Request $request): Response {
            // Abrechnungsstand je Auftrag einmal je Anfrage (Filter und Zeilenanzeige teilen sich den Zwischenspeicher).
            $states = [];
            $roots = $this->billingRoots($request->query, $states);
            return Response::json(['data' => $this->visible($this->withBilling($this->service->page($this->listQuery($request->query), $this->actor(), $roots), $states))]);
        });
        $router->add('GET', '/api/measurements/{id}', fn (Request $request, array $parameters): Response => Response::json(['data' => $this->visible($this->service->detail($parameters['id'], $this->actor()))]));
        $router->add('POST', '/api/measurements', fn (Request $request): Response => $this->mutate($request, fn (array $data) => $this->service->create($data, $this->actor()), 201));
        $router->add('PUT', '/api/measurements/{id}', fn (Request $request, array $parameters): Response => $this->mutate($request, fn (array $data) => $this->service->update($parameters['id'], $data, $this->actor())));
        $router->add('DELETE', '/api/measurements/{id}', fn (Request $request, array $parameters): Response => $this->mutate($request, function (array $data) use ($parameters): array {
            $this->service->delete($parameters['id'], (int) ($data['version'] ?? 0), $this->actor());
            return ['deleted' => true];
        }));
        $router->add('GET', '/api/measurements/{id}/pdf', function (Request $request, array $parameters): Response {
            $document = ($this->pdf ?? throw new \RuntimeException('PDF-Ausgabe ist nicht konfiguriert.'))->pdf($parameters['id'], $this->actor(), PdfTemplates::requested($request->query['layout'] ?? null));
            return FileResponse::pdf($document['pdf'], $document['fileName']);
        });
        // Aufmaßnachweis ohne Preise: für alle mit Leserecht (auch Monteure); bewertetes PDF nur mit commercial.read.
        $router->add('GET', '/api/measurements/{id}/proof-pdf', function (Request $request, array $parameters): Response {
            $document = ($this->pdf ?? throw new \RuntimeException('PDF-Ausgabe ist nicht konfiguriert.'))->proof($parameters['id'], $this->actor(), PdfTemplates::requested($request->query['layout'] ?? null));
            return FileResponse::pdf($document['pdf'], $document['fileName']);
        });
        // Gesamtaufmaß eines Auftrags (Phase 5.4.1): kumuliert aus abgeschlossenen Aufmaßen, optional bis zu
        // einem Aufmaß (until) oder Stichtag (date); signatures=1 ergänzt Unterschriftsfelder. Nicht archiviert.
        $router->add('GET', '/api/measurements/order/{orderId}/summary-pdf', fn (Request $request, array $parameters): Response => $this->summaryPdf($request, $parameters['orderId'], true));
        $router->add('GET', '/api/measurements/order/{orderId}/summary-proof-pdf', fn (Request $request, array $parameters): Response => $this->summaryPdf($request, $parameters['orderId'], false));
        $router->add('POST', '/api/measurements/{id}/complete', fn (Request $request, array $parameters): Response => $this->complete($request, $parameters['id']));
    }

    /**
     * Aufmaßbeträge (Einzelpreise, Zeilen- und Nettosummen) nur mit commercial.read; Monteure
     * erfassen und sehen Mengen.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    /**
     * Abrechnungsstand je abgeschlossenem Aufmaß (Phase 5.5.2), nur mit billing.read. Korrekturen
     * werden beim Ursprung abgerechnet und zeigen dessen Stand.
     *
     * @param array<string,mixed> $page
     * @return array<string,mixed>
     */
    private function withBilling(array $page, array &$states = []): array
    {
        if ($this->billing === null || !Session::can('billing.read')) {
            return $page;
        }
        foreach ($page['items'] as $index => $item) {
            if ($item['status'] !== 'completed') {
                continue;
            }
            $orderId = (string) $item['orderId'];
            if (!array_key_exists($orderId, $states)) {
                try {
                    $states[$orderId] = array_column($this->billing->summary($orderId, $this->actor())['measurements'], null, 'id');
                } catch (\Throwable) {
                    $states[$orderId] = [];
                }
            }
            $root = (string) ($item['correctionOfId'] ?? $item['id']);
            $state = $states[$orderId][$root] ?? null;
            if ($state !== null) {
                $page['items'][$index]['billing'] = ['state' => $state['billingState'], 'label' => $state['billingStateLabel'], 'hasAvailable' => $state['hasAvailable'],
                    'atOrigin' => $root !== (string) $item['id'], 'hints' => array_column($state['hints'], 'label')];
            }
        }
        return $page;
    }

    public const BILLING_FILTERS = ['available', 'not_billed', 'partial', 'prepared', 'billed', 'clarification'];

    /**
     * Abrechnungsstand-Filter der globalen Aufmaßliste (Phase 5.5.2.1): serverseitig vor der Seitenbildung, damit
     * Anzahl und Seiten stimmen. Der Stand wird je Auftrag genau einmal berechnet (kein Aufwand je Aufmaß).
     *
     * @param array<string,mixed> $query
     * @return list<string>|null
     */
    private function billingRoots(array $query, array &$states): ?array
    {
        $filter = is_string($query['billing'] ?? null) ? $query['billing'] : '';
        if (!in_array($filter, self::BILLING_FILTERS, true) || $this->billing === null || !Session::can('billing.read')) {
            return null;
        }
        $roots = [];
        foreach ($this->service->orderIdsWithCompleted() as $orderId) {
            if (!array_key_exists($orderId, $states)) {
                try {
                    $states[$orderId] = array_column($this->billing->summary($orderId, $this->actor())['measurements'], null, 'id');
                } catch (\Throwable) {
                    // Nicht sichtbare oder nicht abrechenbare Aufträge fallen aus dem Filter.
                    $states[$orderId] = [];
                }
            }
            foreach ($states[$orderId] as $rootId => $state) {
                $hints = array_column($state['hints'], 'key');
                $match = match ($filter) {
                    'available' => (bool) $state['hasAvailable'],
                    'prepared' => in_array('prepared', $hints, true),
                    'clarification' => in_array('clarification', $hints, true),
                    // Erledigt: vollständig abgerechnet, nicht berechnet oder beides (Phase 5.5.5).
                    'billed' => in_array($state['billingState'], ['billed', 'waived', 'settled'], true) && !in_array('prepared', $hints, true),
                    default => $state['billingState'] === $filter,
                };
                if ($match) {
                    $roots[] = (string) $rootId;
                }
            }
        }
        return $roots;
    }

    private function visible(array $data): array
    {
        return Session::can('commercial.read') ? $data : ConfidentialDataFilter::salesValues($data);
    }

    /** Sortierung nach Betrag nur mit commercial.read. @param array<string,mixed> $query @return array<string,mixed> */
    private function listQuery(array $query): array
    {
        if (!Session::can('commercial.read') && ($query['sort'] ?? '') === 'total') {
            unset($query['sort'], $query['dir']);
        }
        return $query;
    }

    /** @return array<string,mixed> */
    private function actor(): array
    {
        return Session::user() ?? throw new AccessDeniedException('measurements.read');
    }

    private function summaryPdf(Request $request, string $orderId, bool $priced): Response
    {
        $text = static fn (string $key): string => is_string($request->query[$key] ?? null) ? $request->query[$key] : '';
        $options = ['until' => $text('until'), 'date' => $text('date'), 'signatures' => $text('signatures') === '1', 'layout' => PdfTemplates::requested($text('layout'))];
        $document = ($this->pdf ?? throw new \RuntimeException('PDF-Ausgabe ist nicht konfiguriert.'))->orderSummary($orderId, $this->actor(), $priced, $options);
        return FileResponse::pdf($document['pdf'], $document['fileName']);
    }

    /** Ohne Bestätigung von Mengenüberschreitungen antwortet der Abschluss mit 409 und der Liste. */
    private function complete(Request $request, string $id): Response
    {
        $data = $this->body($request);
        $result = $this->service->complete($id, $data, $this->actor());
        return Response::json(['data' => $this->visible($result)], $result['completed'] ? 200 : 409);
    }

    private function mutate(Request $request, callable $operation, int $status = 200): Response
    {
        return Response::json(['data' => $this->visible($operation($this->body($request)))], $status);
    }

    /** @return array<string,mixed> */
    private function body(Request $request): array
    {
        if (!Session::verifyCsrf($request->headers['x-csrf-token'] ?? null)) {
            throw new CsrfException('Sicherheitsprüfung fehlgeschlagen.');
        }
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
}
