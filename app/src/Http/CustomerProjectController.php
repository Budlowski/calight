<?php

declare(strict_types=1);

namespace App\Http;

use App\Application\ContactManagementService;
use App\Application\CustomerProjectService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Domain\Customer\CustomerProjectValidationException;
use App\Security\ContactBookAccess;
use App\View\View;
use JsonException;

/**
 * Kunden und Objekte (technisch weiterhin „projects“). Objekte sind kundenunabhängige Stammdaten;
 * ihre Übersicht zeigt Angebote und Aufträge beliebiger Kunden, jeweils nur mit dem Leserecht des
 * Fachmoduls und ohne verkaufsseitige Werte.
 */
final readonly class CustomerProjectController
{
    public function __construct(
        private View $view,
        private CustomerProjectService $service,
        private ?OfferService $offers = null,
        private ?OrderService $orders = null,
        private ?ContactManagementService $contacts = null,
        private ?ContactBookAccess $books = null,
    ) {
    }

    public function register(Router $router): void
    {
        // Kunden werden seit Phase 4.2 unter „Kontakte“ geführt. Bisherige Links leiten für Benutzer
        // mit Kontaktzugriff weiter; ohne Kontaktzugriff bleiben die bisherigen Seiten (Buchrechte: guardPartner).
        $router->add('GET', '/customers', fn (): Response => $this->page(fn () => Session::can('contacts.read') && $this->contacts !== null
            ? Response::redirect('/contacts?role=customer')
            : $this->view->render('customers/index')));
        $router->add('GET', '/projects', fn (): Response => $this->page(fn () => $this->view->render('projects/index')));
        // Kunden: schreibgeschützte Detailansicht, Bearbeitung auf eigener Seite (wie bei Objekten).
        $router->add('GET', '/customers/{id}', fn (Request $r, array $p): Response => $this->page(function () use ($p): Response {
            $contactId = $this->contacts?->contactForRole('customer', $p['id'], Session::user() ?? []);
            if ($contactId !== null) {
                return Response::redirect('/contacts/' . rawurlencode($contactId));
            }
            // Ohne Buchleserecht keine vollständige Kundenansicht über die bisherige Seite.
            $this->guardPartner('customer', $p['id'], false);
            try {
                $data = $this->customerOverview($p['id']);
            } catch (CustomerProjectValidationException) {
                return new Response('Kunde nicht gefunden.', 404);
            }
            return $this->view->render('customers/show', $data);
        }));
        $router->add('GET', '/customers/{id}/edit', fn (Request $r, array $p): Response => $this->page(function () use ($p): Response {
            // Mit Kontaktzugriff wird im Kontakteditor bearbeitet (verlustfrei, mit Versionsprüfung).
            $contactId = $this->contacts?->contactForRole('customer', $p['id'], Session::user() ?? []);
            if ($contactId !== null) {
                return Response::redirect('/contacts/' . rawurlencode($contactId) . '/edit');
            }
            $this->guardPartner('customer', $p['id'], true);
            try {
                $customer = $this->service->customer($p['id']);
            } catch (CustomerProjectValidationException) {
                return new Response('Kunde nicht gefunden.', 404);
            }
            return $this->view->render('customers/edit', ['customer' => $customer]);
        }));
        $router->add('GET', '/projects/{id}', fn (Request $r, array $p): Response => $this->page(function () use ($p): Response {
            try {
                $data = $this->overview($p['id']);
            } catch (CustomerProjectValidationException) {
                return new Response('Objekt nicht gefunden.', 404);
            }
            return $this->view->render('projects/show', $data);
        }));
        $router->add('GET','/projects/{id}/edit',fn(Request $r,array $p):Response=>$this->page(fn()=>$this->view->render('projects/edit',['project'=>$this->service->project($p['id'])])));
        $router->add('GET', '/api/customers', fn (Request $r): Response => $this->api(fn () => Response::json(['data' => $this->service->customerPage($r->query)])));
        $router->add('GET', '/api/projects', fn (Request $r): Response => $this->api(fn () => Response::json(['data' => $this->service->projectPage($r->query)])));
        $router->add('GET', '/api/customer-projects', fn (): Response => $this->api(fn () => Response::json($this->service->overview())));
        $router->add('POST', '/api/customers', fn (Request $r): Response => $this->mutation($r, fn ($d) => $this->guardPartner('customer', null, true) ?? $this->service->createCustomer($d), 201));
        $router->add('PUT', '/api/customers/{id}', fn (Request $r, array $p): Response => $this->mutation($r, fn ($d) => $this->guardPartner('customer', $p['id'], true) ?? $this->service->updateCustomer($p['id'], $d, true)));
        $router->add('POST', '/api/customers/{id}/copy', fn (Request $r, array $p): Response => $this->mutation($r, fn () => $this->guardPartner('customer', $p['id'], true) ?? $this->guardPartner('customer', null, true) ?? $this->service->copyCustomer($p['id']), 201));
        $router->add('POST', '/api/customers/{id}/archive', fn (Request $r, array $p): Response => $this->mutation($r, fn ($d) => $this->guardPartner('customer', $p['id'], true) ?? $this->service->setCustomerArchived($p['id'], (bool)($d['archived']??true))));
        $router->add('POST', '/api/projects', fn (Request $r): Response => $this->mutation($r, fn ($d) => $this->service->createProject($d), 201));
        $router->add('PUT', '/api/projects/{id}', fn (Request $r, array $p): Response => $this->mutation($r, fn ($d) => $this->service->updateProject($p['id'], $d)));
    }

    /**
     * Objektübersicht: Stammdaten, Angebote und Aufträge (je Vorgang mit Kunde und Status).
     * Angebote nur mit offers.read, Aufträge nur mit orders.read und nach OrderVisibility.
     *
     * @return array<string,mixed>
     */
    private function overview(string $id): array
    {
        $project = $this->service->projectDetail($id);
        $offers = $this->offers !== null && Session::can('offers.read') ? $this->offers->overview($id) : [];
        $orders = $this->orders !== null && Session::can('orders.read') ? $this->orders->forProject($id, Session::user() ?? []) : [];
        return ['project' => $project, 'offers' => $offers, 'orders' => $orders];
    }

    /**
     * Kundendetailansicht: Stammdaten sowie Angebote und Aufträge ausschließlich über ihren Kunden
     * (nie über gemeinsam genutzte Objekte). Angebote nur mit offers.read, Aufträge nur mit
     * orders.read und nach OrderVisibility; keine verkaufsseitigen Werte.
     *
     * @return array<string,mixed>
     */
    private function customerOverview(string $id): array
    {
        $customer = $this->service->customer($id);
        $offers = $this->offers !== null && Session::can('offers.read') ? $this->offers->overview(null, $id) : [];
        $orders = $this->orders !== null && Session::can('orders.read') ? $this->orders->forCustomer($id, Session::user() ?? []) : [];
        return ['customer' => $customer, 'offers' => $offers, 'orders' => $orders];
    }

    /** Buchrechte der bisherigen Kunden-/Lieferantenpflege (ContactBookAccess::legacyPartner). */
    private function guardPartner(string $type, ?string $roleId, bool $write): null
    {
        return $this->books?->requireLegacyPartner((string) (Session::user()['role'] ?? ''), $type, $roleId, $write);
    }

    private function page(callable $handler): Response { return Session::user()===null?Response::redirect('/login'):$handler(); }
    private function api(callable $handler): Response { return Session::user()===null?Response::json(['error'=>'Anmeldung erforderlich.'],401):$handler(); }
    private function mutation(Request $request, callable $operation, int $status=200): Response
    {
        return $this->api(function() use($request,$operation,$status){
            if(!Session::verifyCsrf($request->headers['x-csrf-token']??null)) throw new CsrfException('Sicherheitsprüfung fehlgeschlagen.');
            try{$data=$request->body===''?[]:json_decode($request->body,true,flags:JSON_THROW_ON_ERROR);}catch(JsonException){throw new CustomerProjectValidationException(['Ungültiger JSON-Anfrageinhalt.']);}
            if(!is_array($data))throw new CustomerProjectValidationException(['Der Anfrageinhalt muss ein JSON-Objekt sein.']);
            return Response::json(['data'=>$operation($data)],$status);
        });
    }
}
