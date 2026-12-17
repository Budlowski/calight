<?php

declare(strict_types=1);

namespace App\Http;

use App\Application\ContactBookService;
use App\Application\ContactManagementService;
use App\Application\ContactPhotoService;
use App\Application\OfferService;
use App\Application\OrderService;
use App\Application\PurchaseOrderService;
use App\Domain\Contact\ContactValidationException;
use App\View\View;
use JsonException;

/**
 * Kontaktverwaltung (Phase 4.2): Übersicht, Detailseite, Editor, Rollen, Beziehungen, Fotos und
 * Kontaktbücher. Pfadrechte regelt AuthorizationPolicy, Buch- und Datensatzrechte prüfen
 * ContactManagementService bzw. ContactBookService.
 */
final readonly class ContactController
{
    public function __construct(
        private View $view,
        private ContactManagementService $contacts,
        private ContactBookService $books,
        private ?OfferService $offers = null,
        private ?OrderService $orders = null,
        private ?PurchaseOrderService $purchaseOrders = null,
        private ?\App\Application\ContactPickerService $picker = null,
        private ?\App\Application\CardDav\CardDavConnectionService $cardDav = null,
        private ?\App\Application\CardDav\CardDavSyncService $davSync = null,
        private ?\App\Application\CardDav\CardDavBookService $davBooks = null,
    ) {
    }

    public function register(Router $router): void
    {
        $router->add('GET', '/contacts', fn (): Response => $this->page(fn () => $this->view->render('contacts/index', [
            'books' => $this->contacts->books($this->actor()),
        ])));
        $router->add('GET', '/contacts/new', fn (Request $r): Response => $this->page(fn () => $this->view->render('contacts/edit', [
            'contact' => null, 'books' => $this->contacts->books($this->actor()),
            'relateTo' => $this->relateTarget((string) ($r->query['relate_to'] ?? '')),
            'initialKind' => ($r->query['kind'] ?? '') === 'org' ? 'org' : 'individual',
            'initialRole' => in_array($r->query['role'] ?? '', ['customer', 'supplier'], true) ? (string) $r->query['role'] : '',
        ])));
        $router->add('GET', '/contacts/{id}', fn (Request $r, array $p): Response => $this->page(function () use ($p): Response {
            try {
                $contact = $this->contacts->detail($p['id'], $this->actor());
            } catch (ContactValidationException) {
                return new Response('Kontakt nicht gefunden.', 404);
            }
            return $this->view->render('contacts/show', ['contact' => $contact, 'books' => $this->contacts->books($this->actor())] + $this->processes($contact));
        }));
        $router->add('GET', '/contacts/{id}/edit', fn (Request $r, array $p): Response => $this->page(function () use ($p): Response {
            try {
                $contact = $this->contacts->detail($p['id'], $this->actor());
            } catch (ContactValidationException) {
                return new Response('Kontakt nicht gefunden.', 404);
            }
            if (!$contact['permissions']['write'] || $contact['status'] === 'archived') {
                return Response::redirect('/contacts/' . rawurlencode($p['id']));
            }
            return $this->view->render('contacts/edit', ['contact' => $contact, 'books' => [], 'relateTo' => null, 'initialKind' => $contact['kind'], 'initialRole' => '']);
        }));
        $router->add('GET', '/settings/contact-books', fn (): Response => $this->page(fn () => $this->view->render('settings/contact-books')));
        $router->add('GET', '/settings/carddav', fn (): Response => $this->page(fn () => $this->view->render('settings/carddav')));

        // Einheitliche Geschäftspartnerauswahl (Phase 4.3): Recht des Vorgangs prüft ContactPickerService.
        $router->add('GET', '/api/contact-picker', fn (Request $r): Response => $this->api(fn () => Response::json(['data' => $this->pickerService()->search(
            (string) ($r->query['purpose'] ?? ''), (string) ($r->query['q'] ?? ''), $this->actor())])));
        $router->add('GET', '/api/contact-picker/{id}', fn (Request $r, array $p): Response => $this->api(fn () => Response::json(['data' => $this->pickerService()->partner(
            (string) ($r->query['purpose'] ?? ''), $p['id'], $this->actor())])));
        $router->add('GET', '/api/contacts', fn (Request $r): Response => $this->api(fn () => Response::json(['data' => $this->contacts->page($r->query, $this->actor())])));
        $router->add('GET', '/api/contacts/search', fn (Request $r): Response => $this->api(fn () => Response::json(['data' => $this->contacts->search(
            (string) ($r->query['q'] ?? ''), isset($r->query['kind']) ? (string) $r->query['kind'] : null, $this->actor())])));
        $router->add('POST', '/api/contacts', fn (Request $r): Response => $this->mutation($r, fn (array $d) => ['id' => $this->contacts->create($d, $this->actor())], 201));
        $router->add('GET', '/api/contacts/{id}', fn (Request $r, array $p): Response => $this->api(fn () => Response::json(['data' => $this->contacts->detail($p['id'], $this->actor())])));
        $router->add('PUT', '/api/contacts/{id}', fn (Request $r, array $p): Response => $this->mutation($r, function (array $d) use ($p): array {
            $this->contacts->update($p['id'], $d, $this->actor());
            return $this->contacts->detail($p['id'], $this->actor());
        }));
        $router->add('DELETE', '/api/contacts/{id}', fn (Request $r, array $p): Response => $this->mutation($r, function (array $d) use ($p): array {
            $this->contacts->delete($p['id'], (int) ($d['version'] ?? 0), $this->actor());
            return ['deleted' => true];
        }));
        $router->add('POST', '/api/contacts/{id}/archive', fn (Request $r, array $p): Response => $this->mutation($r, function (array $d) use ($p): array {
            $this->contacts->setArchived($p['id'], (bool) ($d['archived'] ?? true), $this->actor());
            return $this->contacts->detail($p['id'], $this->actor());
        }));
        $router->add('POST', '/api/contacts/{id}/move', fn (Request $r, array $p): Response => $this->mutation($r, function (array $d) use ($p): array {
            $notice = $this->contacts->move($p['id'], (string) ($d['book_id'] ?? ''), (int) ($d['version'] ?? 0), $this->actor());
            return $this->contacts->detail($p['id'], $this->actor()) + ['notice' => $notice];
        }));
        $router->add('POST', '/api/contacts/{id}/copy', fn (Request $r, array $p): Response => $this->mutation($r, function (array $d) use ($p): array {
            return ['id' => $this->contacts->copy($p['id'], (string) ($d['book_id'] ?? ''), $this->actor())];
        }));
        // Phase 4.4.3: aktuellen Serverstand eines externen Kontakts laden (Konflikt, unklarer Ausgang).
        $router->add('POST', '/api/contacts/{id}/refresh', fn (Request $r, array $p): Response => $this->mutation($r, function () use ($p): array {
            $result = $this->contacts->refresh($p['id'], $this->actor());
            if ($result === 'removed' || $result === 'missing') {
                return ['refreshed' => $result];
            }
            return $this->contacts->detail($p['id'], $this->actor()) + ['refreshed' => $result];
        }));
        $router->add('GET', '/api/contacts/{id}/events', fn (Request $r, array $p): Response => $this->api(fn () => Response::json(['data' => $this->contacts->events($p['id'], $this->actor())])));
        $router->add('GET', '/api/contacts/{id}/photo', fn (Request $r, array $p): Response => $this->api(function () use ($p): Response {
            $jpeg = $this->contacts->thumbnail($p['id'], $this->actor());
            return $jpeg === null ? new Response('', 404) : FileResponse::make($jpeg, 'kontakt.jpg', 'image/jpeg', true);
        }));
        $router->add('POST', '/api/contacts/{id}/photo', fn (Request $r, array $p): Response => $this->api(function () use ($r, $p): Response {
            $this->verifyCsrf($r);
            $file = $r->files['photo'] ?? null;
            if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
                throw new ContactValidationException(['Das Foto konnte nicht hochgeladen werden (höchstens 10 MiB).']);
            }
            if ((int) $file['size'] > ContactPhotoService::MAX_UPLOAD_BYTES) {
                throw new ContactValidationException(['Das Foto ist größer als 10 MiB.']);
            }
            $this->contacts->setPhoto($p['id'], (string) file_get_contents((string) $file['tmp_name']), (int) ($r->post['version'] ?? 0), $this->actor());
            return Response::json(['data' => $this->contacts->detail($p['id'], $this->actor())]);
        }));
        $router->add('DELETE', '/api/contacts/{id}/photo', fn (Request $r, array $p): Response => $this->mutation($r, function (array $d) use ($p): array {
            $this->contacts->removePhoto($p['id'], (int) ($d['version'] ?? 0), $this->actor());
            return $this->contacts->detail($p['id'], $this->actor());
        }));
        foreach (['customer', 'supplier'] as $type) {
            $router->add('POST', "/api/contacts/{id}/{$type}-role", fn (Request $r, array $p): Response => $this->roleAction($r, $p['id'], $type, 'assign'));
            $router->add('PUT', "/api/contacts/{id}/{$type}-role", fn (Request $r, array $p): Response => $this->roleAction($r, $p['id'], $type, 'update'));
            $router->add('POST', "/api/contacts/{id}/{$type}-role/end", fn (Request $r, array $p): Response => $this->roleAction($r, $p['id'], $type, 'end'));
            $router->add('POST', "/api/contacts/{id}/{$type}-role/reactivate", fn (Request $r, array $p): Response => $this->roleAction($r, $p['id'], $type, 'reactivate'));
        }
        $router->add('POST', '/api/contacts/{id}/relations', fn (Request $r, array $p): Response => $this->mutation($r, function (array $d) use ($p): array {
            $this->contacts->relate($p['id'], $d, $this->actor());
            return $this->contacts->detail($p['id'], $this->actor());
        }, 201));
        $router->add('PUT', '/api/contacts/{id}/relations/{relation}', fn (Request $r, array $p): Response => $this->mutation($r, function (array $d) use ($p): array {
            $this->contacts->updateRelation($p['id'], $p['relation'], $d, $this->actor());
            return $this->contacts->detail($p['id'], $this->actor());
        }));
        $router->add('POST', '/api/contacts/{id}/relations/{relation}/end', fn (Request $r, array $p): Response => $this->mutation($r, function () use ($p): array {
            $this->contacts->updateRelation($p['id'], $p['relation'], ['ended' => true], $this->actor());
            return $this->contacts->detail($p['id'], $this->actor());
        }));

        $router->add('GET', '/api/contact-books', fn (): Response => $this->api(fn () => Response::json(['data' => $this->books->all($this->actor())])));
        $router->add('POST', '/api/contact-books', fn (Request $r): Response => $this->mutation($r, fn (array $d) => ['id' => $this->books->create($d, $this->actor())], 201));
        $router->add('PUT', '/api/contact-books/{id}', fn (Request $r, array $p): Response => $this->mutation($r, function (array $d) use ($p): array {
            $this->books->update($p['id'], $d, $this->actor());
            return $this->books->all($this->actor());
        }));
        $router->add('POST', '/api/contact-books/{id}/default', fn (Request $r, array $p): Response => $this->mutation($r, function () use ($p): array {
            $this->books->makeDefault($p['id'], $this->actor());
            return $this->books->all($this->actor());
        }));
        $router->add('POST', '/api/contact-books/{id}/remove', fn (Request $r, array $p): Response => $this->mutation($r, function () use ($p): array {
            $this->books->remove($p['id'], $this->actor());
            return $this->books->all($this->actor());
        }));

        // CardDAV-Verbindungen (Modul carddav, Phase 4.4.1). Schreibende Aufrufe sperrt bei
        // deaktiviertem Modul ModuleService zentral (außer Entfernen); der Dienst prüft zusätzlich.
        if ($this->cardDav !== null) {
            $dav = $this->cardDav;
            $router->add('GET', '/api/carddav/connections', fn (): Response => $this->api(fn () => Response::json(['data' => $dav->overview($this->actor())])));
            $router->add('POST', '/api/carddav/connections', fn (Request $r): Response => $this->mutation($r, fn (array $d) => $dav->create($d, $this->actor()), 201));
            $router->add('POST', '/api/carddav/connections/test', fn (Request $r): Response => $this->mutation($r, fn (array $d) => $dav->testInput($d, $this->actor())));
            $router->add('PUT', '/api/carddav/connections/{id}', fn (Request $r, array $p): Response => $this->mutation($r, fn (array $d) => $dav->update($p['id'], $d, $this->actor())));
            $router->add('POST', '/api/carddav/connections/{id}/test', fn (Request $r, array $p): Response => $this->mutation($r, fn () => $dav->test($p['id'], $this->actor())));
            $router->add('POST', '/api/carddav/connections/{id}/pause', fn (Request $r, array $p): Response => $this->mutation($r, fn () => $dav->setPaused($p['id'], true, $this->actor())));
            $router->add('POST', '/api/carddav/connections/{id}/resume', fn (Request $r, array $p): Response => $this->mutation($r, fn () => $dav->setPaused($p['id'], false, $this->actor())));
            $router->add('POST', '/api/carddav/connections/{id}/remove', fn (Request $r, array $p): Response => $this->mutation($r, function () use ($dav, $p): array {
                $dav->remove($p['id'], $this->actor());
                return ['removed' => true];
            }));
        }
        // Externe Kontaktbücher (Phase 4.4.2). Einbinden braucht das aktive Modul (Routenprüfung);
        // Pausieren, Fortsetzen, Umwandeln und Entfernen gehen ohne Serverzugriff in jedem Modulzustand.
        if ($this->davSync !== null && $this->davBooks !== null) {
            $sync = $this->davSync;
            $external = $this->davBooks;
            $router->add('POST', '/api/carddav/connections/{id}/books', fn (Request $r, array $p): Response => $this->mutation($r,
                fn (array $d) => $external->integrate($p['id'], $d, $this->actor()), 201));
            $router->add('POST', '/api/contact-books/{id}/sync', fn (Request $r, array $p): Response => $this->mutation($r, function () use ($sync, $p): array {
                self::releaseSession();
                return $sync->syncManually($p['id'], $this->actor());
            }));
            $router->add('POST', '/api/contact-books/{id}/pause', fn (Request $r, array $p): Response => $this->mutation($r, function () use ($external, $p): array {
                $external->setPaused($p['id'], true, $this->actor());
                return ['paused' => true];
            }));
            $router->add('POST', '/api/contact-books/{id}/resume', fn (Request $r, array $p): Response => $this->mutation($r, function () use ($external, $p): array {
                $external->setPaused($p['id'], false, $this->actor());
                return ['paused' => false];
            }));
            $router->add('GET', '/api/contact-books/{id}/convert', fn (Request $r, array $p): Response => $this->api(fn () => Response::json(['data' => $external->preview($p['id'], $this->actor())])));
            $router->add('POST', '/api/contact-books/{id}/convert', fn (Request $r, array $p): Response => $this->mutation($r, function (array $d) use ($external, $p): array {
                $external->convert($p['id'], (string) ($d['confirm_name'] ?? ''), $this->actor());
                return ['converted' => true];
            }));
            // Abgleich bei Bedarf aus Kontaktliste und Auswahl: eigener, asynchroner Aufruf mit kurzem Zeitbudget.
            $router->add('POST', '/api/contacts/sync-due', fn (Request $r): Response => $this->mutation($r, function () use ($sync): array {
                self::releaseSession();
                return $sync->syncDue($this->actor());
            }));
        }
    }

    /**
     * Vorgänge eines Kontakts über seine Rollen, jeweils nur mit dem Leserecht des Fachmoduls
     * (Aufträge zusätzlich nach OrderVisibility). Keine verkaufsseitigen Werte.
     *
     * @param array<string,mixed> $contact
     * @return array{offers:list<array<string,mixed>>,orders:list<array<string,mixed>>,purchaseOrders:list<array<string,mixed>>,purchaseOrderTotal:int,asContactPerson:array<string,list<array<string,mixed>>>}
     */
    private function processes(array $contact): array
    {
        $customerId = $contact['customer']['id'] ?? null;
        $supplierId = $contact['supplier']['id'] ?? null;
        $result = ['offers' => [], 'orders' => [], 'purchaseOrders' => [], 'purchaseOrderTotal' => 0];
        if ($customerId !== null && $this->offers !== null && Session::can('offers.read')) {
            $result['offers'] = $this->offers->overview(null, (string) $customerId);
        }
        if ($customerId !== null && $this->orders !== null && Session::can('orders.read')) {
            $result['orders'] = $this->orders->forCustomer((string) $customerId, $this->actor());
        }
        // Deaktivierte Module bleiben lesbar (ModuleService); daher nur das Leserecht.
        if ($supplierId !== null && $this->purchaseOrders !== null && Session::can('purchases.read')) {
            $page = $this->purchaseOrders->page(['supplier' => (string) $supplierId, 'per_page' => '25', 'sort' => 'date'], $this->actor());
            $result['purchaseOrders'] = $page['items'];
            $result['purchaseOrderTotal'] = (int) $page['total'];
        }
        // Phase 4.4.4: Vorgänge, in denen die Person Ansprechpartner ist.
        $result['asContactPerson'] = ($contact['kind'] ?? '') === 'individual'
            ? $this->contacts->personProcesses((string) $contact['id'], $this->actor(), [
                'offers' => Session::can('offers.read'), 'orders' => Session::can('orders.read'), 'purchases' => Session::can('purchases.read')])
            : ['offers' => [], 'orders' => [], 'purchaseOrders' => []];
        return $result;
    }

    /** @return array<string,mixed>|null */
    private function relateTarget(string $id): ?array
    {
        if ($id === '') {
            return null;
        }
        try {
            $target = $this->contacts->detail($id, $this->actor());
        } catch (ContactValidationException) {
            return null;
        }
        return ['id' => $target['id'], 'displayName' => $target['displayName']];
    }

    private function roleAction(Request $request, string $id, string $type, string $action): Response
    {
        return $this->mutation($request, function (array $d) use ($id, $type, $action): array {
            $this->contacts->role($id, $type, $action, $d, $this->actor());
            return $this->contacts->detail($id, $this->actor());
        }, $action === 'assign' ? 201 : 200);
    }

    private function pickerService(): \App\Application\ContactPickerService
    {
        return $this->picker ?? throw new \RuntimeException('Die Kontaktauswahl ist nicht eingerichtet.');
    }

    /** @return array<string,mixed> */
    /**
     * Sitzung vor langen Serveranfragen freigeben, damit parallele Seitenaufrufe desselben
     * Benutzers nicht auf die Sitzungssperre warten (langsame CardDAV-Server).
     */
    private static function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private function actor(): array
    {
        return Session::user() ?? [];
    }

    private function page(callable $handler): Response
    {
        return Session::user() === null ? Response::redirect('/login') : $handler();
    }

    private function api(callable $handler): Response
    {
        return Session::user() === null ? Response::json(['error' => 'Anmeldung erforderlich.'], 401) : $handler();
    }

    private function verifyCsrf(Request $request): void
    {
        $token = $request->headers['x-csrf-token'] ?? ($request->post['_csrf'] ?? null);
        if (!Session::verifyCsrf(is_string($token) ? $token : null)) {
            throw new CsrfException('Sicherheitsprüfung fehlgeschlagen.');
        }
    }

    private function mutation(Request $request, callable $operation, int $status = 200): Response
    {
        return $this->api(function () use ($request, $operation, $status): Response {
            $this->verifyCsrf($request);
            try {
                $data = $request->body === '' ? [] : json_decode($request->body, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new ContactValidationException(['Ungültiger JSON-Anfrageinhalt.']);
            }
            if (!is_array($data)) {
                throw new ContactValidationException(['Der Anfrageinhalt muss ein JSON-Objekt sein.']);
            }
            return Response::json(['data' => $operation($data)], $status);
        });
    }
}
