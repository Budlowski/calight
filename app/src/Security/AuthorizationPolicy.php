<?php

declare(strict_types=1);

namespace App\Security;

use App\Http\Request;
use App\Http\Response;

final class AuthorizationPolicy
{
    /**
     * Ausdrücklich öffentliche Pfade (ohne Anmeldung): Einstieg, Anmeldung/Abmeldung (CSRF-geschützt),
     * Web-App-Manifest und Service Worker des mobilen Frontends (enthalten keine Daten).
     */
    public const PUBLIC_PATHS = ['/', '/login', '/logout', '/mobile/manifest.webmanifest', '/mobile/sw.js'];

    /**
     * Pfade ohne eigene Regel (Systemaudit F-03): standardmäßig verweigert. Diese Kennung erlaubt
     * RolePermissions keiner Rolle, auch nicht Administratoren.
     */
    public const UNREGISTERED = 'route.unregistered';

    /** @return list<string> */
    public static function required(Request $request): array
    {
        $path = $request->path;
        $write = !in_array($request->method, ['GET', 'HEAD'], true);
        if (in_array($path, self::PUBLIC_PATHS, true)) return [];
        if ($path === '/dashboard') return ['dashboard.read'];
        // Mobiles Frontend: Manifest und Service Worker enthalten keine Daten und werden vom Browser
        // ohne Anmeldedaten geladen. Alle übrigen mobilen Seiten verlangen dieselben Rechte wie die
        // Büroansicht; die Datensatzrechte prüfen die Fachdienste.
        if ($path === '/interface') return ['interface.switch'];
        if ($path === '/mobile/orders' || str_starts_with($path, '/mobile/orders/')) return ['orders.read'];
        if ($path === '/mobile/times') return ['timesheet.own'];
        if ($path === '/mobile/daily-reports' || str_starts_with($path, '/mobile/daily-reports/')) return ['reports.read'];
        if ($path === '/mobile/rapports' || str_starts_with($path, '/mobile/rapports/')) return ['workreports.read'];
        if ($path === '/mobile/measurements' || str_starts_with($path, '/mobile/measurements/')) return ['measurements.read'];
        if ($path === '/mobile/material-requests') return ['reports.read'];
        if ($path === '/mobile' || str_starts_with($path, '/mobile/')) return ['dashboard.read'];
        // Datenbereinigung (Einstellungen → System): nur Administratoren.
        if (str_starts_with($path, '/settings/system') || str_starts_with($path, '/api/system/')) return ['system.purge'];
        // Nummernkreise beeinflussen alle künftigen Geschäftsnummern und sind ausschließlich administrativ.
        if ($path === '/settings/number-ranges' || str_starts_with($path, '/api/number-ranges')) return ['number_ranges.manage'];
        if (str_starts_with($path, '/api/users')) return ['users.manage'];
        if ($path === '/settings/employees' || $path === '/master-data/employees' || str_starts_with($path, '/api/employees')) return ['employees.manage', 'costs.read'];
        // Benutzerverwaltung: Benutzerkonten und Berechtigungsübersicht nur für Administratoren.
        if ($path === '/settings/users' || $path === '/settings/permissions') return ['users.manage'];
        // Betriebseinstellungen (Einstellungen → Arbeitserfassung): nur Administratoren.
        if ($path === '/settings/operations' || $path === '/settings/work-tracking' || $path === '/settings/orders' || str_starts_with($path, '/api/operational-settings')) return ['operations.manage'];
        // Modulverwaltung (Einstellungen → Module): global für den Betrieb, nur Administratoren.
        if ($path === '/settings/modules' || $path === '/api/modules' || str_starts_with($path, '/api/modules/')) return ['operations.manage'];
        if (str_starts_with($path, '/daily-reports') || str_starts_with($path, '/api/daily-reports')) return [$write ? 'reports.write' : 'reports.read'];
        // Rapporte: Leistungsnachweis erfassen (workreports.write); Preise, Abrechnung und Abschluss nur mit workreports.process.
        if (preg_match('#^/api/work-reports/([^/]+/(billing|process|reopen|assign-order|confirmation-document|confirmation-request)|catalog)$#', $path) === 1) return ['workreports.read', 'workreports.process'];
        if (str_starts_with($path, '/work-reports') || str_starts_with($path, '/api/work-reports')) return [$write ? 'workreports.write' : 'workreports.read'];
        // Aufmaße: Entwürfe erfassen (measurements.write), verbindlich abschließen nur mit measurements.complete.
        if (preg_match('#^/api/measurements/[^/]+/complete$#', $path) === 1) return ['measurements.read', 'measurements.complete'];
        // Aufmaß-PDF enthält Einzelpreise und Summen (Kundendokument): nur mit commercial.read.
        if (preg_match('#^/api/measurements/[^/]+/pdf$#', $path) === 1) return ['measurements.read', 'commercial.read'];
        // Gesamtaufmaß (Phase 5.4.1): bewertet nur mit commercial.read, Nachweis ohne Preise mit Leserecht.
        if (preg_match('#^/api/measurements/order/[^/]+/summary-pdf$#', $path) === 1) return ['measurements.read', 'commercial.read'];
        if (str_starts_with($path, '/measurements') || str_starts_with($path, '/api/measurements')) return [$write ? 'measurements.write' : 'measurements.read'];
        // Materialanforderungen: Erfassen wie Berichte, Erledigen/Wiedereröffnen nur durch Büro/Admin.
        if (preg_match('#^/api/material-requests/[^/]+/status$#', $path) === 1) return ['reports.read', 'materials.manage'];
        if (str_starts_with($path, '/material-requests') || str_starts_with($path, '/api/material-requests')) return [$write ? 'reports.write' : 'reports.read'];
        // Zeiterfassung: Grundrecht timesheet.own (Büro hat zusätzlich timesheet.manage); Zuordnung zum Mitarbeiter prüft der Service.
        if ($path === '/time-tracking' || str_starts_with($path, '/api/time-tracking')) return ['timesheet.own'];
        // Dokumente und Anhänge: Grundrecht documents.read; Schreib- und Objektrechte prüft DocumentService.
        if ($path === '/documents' || str_starts_with($path, '/api/documents') || str_starts_with($path, '/api/attachments')) return ['documents.read'];
        // Bestellungen: Verwaltung durch Büro/Admin; Belege, Zahlungen, Ist-Kosten und Kostenverteilung zusätzlich nur mit costs.read.
        if (preg_match('#^/api/purchase-orders/[^/]+/(invoices|payments|actual-cost|allocations)$#', $path) === 1) return ['purchases.write', 'costs.read'];
        if (str_starts_with($path, '/purchase-orders') || str_starts_with($path, '/api/purchase-orders')) return [$write ? 'purchases.write' : 'purchases.read'];
        // Abrechnungen (Phase 5.2): kaufmännische Daten, immer zusätzlich commercial.read.
        if (str_starts_with($path, '/billings') || str_starts_with($path, '/api/billings')) return [$write ? 'billing.write' : 'billing.read', 'commercial.read'];
        if (preg_match('#^/api/offers/[^/]+/order$#', $path) === 1) return ['offers.read', 'orders.write'];
        if (preg_match('#^/api/change-orders/[^/]+/accept$#', $path) === 1) return ['offers.write', 'orders.write'];
        // Kaufmännischer Abschluss (Phase 5.1): billing.close; Wiedereröffnung zusätzlich nur Administratoren (Dienst).
        if (preg_match('#^/api/orders/[^/]+/billing/(close|reopen)$#', $path) === 1) return ['orders.read', 'billing.close'];
        // Löschprüfung gibt Auftragsnummer und Folgedaten preis und dient nur dem Löschen (orders.write).
        if (preg_match('#^/api/orders/[^/]+/deletion-check$#', $path) === 1) return ['orders.read', 'orders.write'];
        // Geschäftspartnerauswahl in Vorgängen (Phase 4.3): Grundrecht hier, das Schreibrecht des
        // jeweiligen Vorgangs (Zweck) prüft ContactPickerService. Monteure nutzen sie für Rapporte und Berichte.
        if ($path === '/api/contact-picker' || str_starts_with($path, '/api/contact-picker/')) return ['dashboard.read'];
        // Kontaktbücher (Einstellungen → Kontakte → Kontaktbücher): nur Administratoren.
        if ($path === '/settings/contact-books' || $path === '/settings/carddav' || str_starts_with($path, '/api/contact-books')) return ['contact_books.manage'];
        // CardDAV-Verbindungen (Modul carddav): nur Administratoren; Modulsperre über ModuleService::ROUTES.
        if (str_starts_with($path, '/api/carddav/')) return ['contact_books.manage'];
        // Abgleich externer Kontaktbücher bei Bedarf (Phase 4.4.2): nur lesbare Bücher, Prüfung im Dienst.
        if ($path === '/api/contacts/sync-due') return ['contacts.read'];
        // Kontaktverwaltung (Phase 4.2): Rollenrecht hier, Buchrechte prüft ContactManagementService je Kontakt.
        if (preg_match('#^/api/contacts/[^/]+/(customer-role|supplier-role|relations)(/.*)?$#', $path) === 1) return ['contacts.read', 'contacts.roles'];
        if ($path === '/contacts/new' || preg_match('#^/contacts/[^/]+/edit$#', $path) === 1) return ['contacts.read', 'contacts.write'];
        if ($path === '/contacts' || str_starts_with($path, '/contacts/') || str_starts_with($path, '/api/contacts')) return $write ? ['contacts.read', 'contacts.write'] : ['contacts.read'];
        if (str_starts_with($path, '/settings') || str_starts_with($path, '/api/settings')) return ['settings.manage'];
        // Kostenstellen: Übersicht mit master_data.read (Beträge nur mit costs.read, Prüfung im Service), Verwaltung nur Administratoren.
        if (str_starts_with($path, '/api/cost-centers')) return [$write ? 'cost_centers.manage' : 'master_data.read'];
        if ($path === '/master-data/cost-centers') return ['master_data.read'];
        if (str_starts_with($path, '/master-data') || str_starts_with($path, '/api/master-data')) return [$write ? 'master_data.write' : 'master_data.read', 'costs.read'];
        // Kundenbearbeitung: eigene Seite neben der schreibgeschützten Detailansicht, nur mit Schreibrecht.
        // Frühere Kundenseiten und -API (Phase 4.5): Weiterleitung bzw. Ablehnung, Rechte der Kontaktverwaltung.
        if (preg_match('#^/customers/[^/]+/edit$#', $path) === 1) return ['contacts.read', 'contacts.write'];
        if (str_starts_with($path, '/customers') || str_starts_with($path, '/api/customers')) return $write ? ['contacts.read', 'contacts.write'] : ['contacts.read'];
        // Lieferantenlink aus Vorgängen: nur Weiterleitung auf den Kontakt (Buchrecht prüft der Dienst).
        if (preg_match('#^/suppliers/[^/]+$#', $path) === 1 && !$write) return ['contacts.read'];
        if (str_starts_with($path, '/projects') || str_starts_with($path, '/api/projects')) return [$write ? 'projects.write' : 'projects.read'];
        if (str_starts_with($path, '/api/offer-calculation/save-')) return ['offers.write','master_data.write','costs.read'];
        if (str_starts_with($path, '/api/offer-calculation')) return [$write ? 'offers.write' : 'offers.read', 'costs.read'];
        if (preg_match('#^/api/offers/[^/]+/calculation-pdf$#', $path) === 1) return ['offers.read', 'costs.read'];
        if (preg_match('#^/api/offers/[^/]+/(pdf|submitted-pdf)$#', $path) === 1) return ['offers.read'];
        if (str_starts_with($path, '/offers') || str_starts_with($path, '/api/offers') || str_starts_with($path, '/api/change-orders')) return [$write ? 'offers.write' : 'offers.read'];
        if (str_starts_with($path, '/orders') || str_starts_with($path, '/api/orders')) return [$write ? 'orders.write' : 'orders.read'];
        if (str_starts_with($path, '/api/document-locks/offers/')) return ['offers.write'];
        // Standard: verweigern. Neue Routen brauchen eine ausdrückliche Regel (geprüft in RouteAuthorizationTest).
        return [self::UNREGISTERED];
    }

    public static function deniedResponse(Request $request):Response
    {
        return str_starts_with($request->path,'/api/')
            ?Response::json(['error'=>'Keine Berechtigung'],403)
            :new Response('<h1>Keine Berechtigung</h1><p>Sie dürfen diese Funktion nicht verwenden.</p>',403,['Content-Type'=>'text/html; charset=utf-8']);
    }
}
