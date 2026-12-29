<?php

declare(strict_types=1);

namespace App\Http;

use App\Application\ContactManagementService;
use App\Application\ObjectService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Domain\Objects\ObjectValidationException;
use App\View\View;
use JsonException;

/**
 * Objekte und Weiterleitungen der früheren Kundenseiten. Objekte sind kundenunabhängige Stammdaten;
 * ihre Übersicht zeigt Angebote und Aufträge beliebiger Kunden, jeweils nur mit dem Leserecht des
 * Fachmoduls und ohne verkaufsseitige Werte.
 */
final readonly class ObjectController
{
    public function __construct(
        private View $view,
        private ObjectService $service,
        private ?OfferService $offers = null,
        private ?OrderService $orders = null,
        private ?ContactManagementService $contacts = null,
    ) {
    }

    public function register(Router $router): void
    {
        $router->add('GET', '/objects', fn (): Response => $this->page(fn () => $this->view->render('objects/index')));
        // Geschäftspartnerlinks: Vorgänge (Partnerlinks in calight.js, Auftragsansicht, Dokumentverknüpfungen) verlinken
        // Kunden und Lieferanten über ihre Rollen-ID; die Route löst sie nach Prüfung des Kontaktbuchrechts auf den Kontakt auf.
        $router->add('GET', '/customers/{id}', fn (Request $r, array $p): Response => $this->page(fn () => $this->partnerRedirect($p['id'])));
        $router->add('GET', '/suppliers/{id}', fn (Request $r, array $p): Response => $this->page(fn () => $this->partnerRedirect($p['id'], 'supplier')));
        $router->add('GET', '/objects/{id}', fn (Request $r, array $p): Response => $this->page(function () use ($p): Response {
            try {
                $data = $this->overview($p['id']);
            } catch (ObjectValidationException) {
                return new Response('Objekt nicht gefunden.', 404);
            }
            return $this->view->render('objects/show', $data);
        }));
        $router->add('GET','/objects/{id}/edit',fn(Request $r,array $p):Response=>$this->page(function () use ($p): Response {
            try {
                $object = $this->service->object($p['id']);
            } catch (ObjectValidationException) {
                return new Response('Objekt nicht gefunden.', 404);
            }
            return $this->view->render('objects/edit', ['object' => $object, 'contacts' => $this->service->contacts($p['id'], Session::user() ?? [])]);
        }));
        $router->add('GET', '/api/objects', fn (Request $r): Response => $this->api(fn () => Response::json(['data' => $this->service->objectPage($r->query)])));
        $router->add('POST', '/api/objects', fn (Request $r): Response => $this->mutation($r, fn ($d) => $this->service->createObject($d, Session::user() ?? []), 201));
        $router->add('PUT', '/api/objects/{id}', fn (Request $r, array $p): Response => $this->mutation($r, fn ($d) => $this->service->updateObject($p['id'], $d, Session::user() ?? []) + ['contacts' => $this->service->contacts($p['id'], Session::user() ?? [])]));
    }

    /**
     * Objektübersicht: Stammdaten, Angebote und Aufträge (je Vorgang mit Kunde und Status).
     * Angebote nur mit offers.read, Aufträge nur mit orders.read und nach OrderVisibility.
     *
     * @return array<string,mixed>
     */
    private function overview(string $id): array
    {
        $object = $this->service->objectDetail($id);
        $offers = $this->offers !== null && Session::can('offers.read') ? $this->offers->overview($id) : [];
        $orders = $this->orders !== null && Session::can('orders.read') ? $this->orders->forObject($id, Session::user() ?? []) : [];
        return ['object' => $object, 'offers' => $offers, 'orders' => $orders, 'contacts' => $this->service->contacts($id, Session::user() ?? [])];
    }

    /** Weiterleitung einer Kunden- oder Lieferantenrolle auf ihren Kontakt (nur mit Leserecht im Kontaktbuch). */
    private function partnerRedirect(string $roleId, string $type = 'customer'): Response
    {
        $contactId = $this->contacts?->contactForRole($type, $roleId, Session::user() ?? []);
        return $contactId === null
            ? new Response(($type === 'supplier' ? 'Lieferant' : 'Kunde') . ' nicht gefunden oder keine Berechtigung für das Kontaktbuch.', 404)
            : Response::redirect('/contacts/' . rawurlencode($contactId));
    }

    private function page(callable $handler): Response { return Session::user()===null?Response::redirect('/login'):$handler(); }
    private function api(callable $handler): Response { return Session::user()===null?Response::json(['error'=>'Anmeldung erforderlich.'],401):$handler(); }
    private function mutation(Request $request, callable $operation, int $status=200): Response
    {
        return $this->api(function() use($request,$operation,$status){
            if(!Session::verifyCsrf($request->headers['x-csrf-token']??null)) throw new CsrfException('Sicherheitsprüfung fehlgeschlagen.');
            try{$data=$request->body===''?[]:json_decode($request->body,true,flags:JSON_THROW_ON_ERROR);}catch(JsonException){throw new ObjectValidationException(['Ungültiger JSON-Anfrageinhalt.']);}
            if(!is_array($data))throw new ObjectValidationException(['Der Anfrageinhalt muss ein JSON-Objekt sein.']);
            return Response::json(['data'=>$operation($data)],$status);
        });
    }
}
