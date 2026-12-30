<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Application\Application;
use App\Application\Bootstrap;
use App\Application\Config;
use App\Application\DashboardService;
use App\Http\Request;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Database\Migrator;
use App\Tests\TestCase;
use PDO;

/**
 * Übersicht (Dashboard): Kennzahlen aus den Modullisten mit identischem Listenfilter (Angebote „In
 * Entscheidung“ je Angebotskette, Nachträge getrennt, Regieaufträge ohne Summe gezählt statt summiert,
 * offene Bestellungen), gruppierter Handlungsbedarf, Reiter „Alle“, Wochenwechsel, Rollen ohne
 * kaufmännische Werte und deaktivierte Module.
 */
final class DashboardTest extends TestCase
{
    public function testOfferRevisionsCountTheSubmittedStateUntilTheNextRevisionIsSubmitted(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $this->scenario($pdo);
            $data = $this->overview($application, 'office');
            $kpi = $this->kpi($data, 'Angebote in Entscheidung');
            // Kette A: neueste abgegebene Revision (700) statt 500 + 700. Kette B: abgegebene 10.000 zählen,
            // die neue Revision über 12.000 ist nur Entwurf. Kette C (angenommen) und D (abgelehnt) zählen nicht.
            $this->assertSame([2, '10700.00'], [$kpi['value'], $kpi['money']], 'Angebotsvolumen je Angebotskette ohne Doppelzählung.');
            $this->assertSame('/offers?status=awaiting&type=offer', $kpi['url']);
            $offers = $this->group($data, 'offers');
            $this->assertSame(4, $offers['total'], 'Zwei in Entscheidung, ein Nachtrag, ein Revisionsentwurf.');

            // Die verlinkte Liste zeigt genau diese Angebote.
            $this->login('office');
            $list = json_decode($application->handle($this->get('/api/offers?status=awaiting&type=offer'))->body, true)['data'];
            $ids = array_column($list['items'], 'id');
            sort($ids);
            $this->assertSame([2, ['offer-a1', 'offer-b0']], [$list['total'], $ids], 'Liste „In Entscheidung“ passt zur Kennzahl.');
            $drafts = json_decode($application->handle($this->get('/api/offers?status=draft'))->body, true)['data'];
            $this->assertSame(['offer-b1'], array_column($drafts['items'], 'id'), 'Revisionsentwurf zählt separat als Entwurf.');
            $latest = json_decode($application->handle($this->get('/api/offers?status=submitted&type=offer'))->body, true)['data'];
            $this->assertSame(['offer-a1'], array_column($latest['items'], 'id'), 'Bisheriger Filter „Abgegeben“ unverändert (neueste Revision).');
        });
    }

    public function testOfficeSeesKpisMatchingTheirListsAndGroupedAttention(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $this->scenario($pdo);
            $data = $this->overview($application, 'office');

            // Phase 5.8.2: kaufmännische Kennzahlen aus der Abrechnungsübersicht (Modul „Abrechnung“ aktiv).
            $billing = $this->kpi($data, 'Abschluss ausstehend');
            $this->assertSame([2, '/billings?state=completed_open', 'davon 2 abschließbar'], [$billing['value'], $billing['url'], $billing['hint']], 'Operativ abgeschlossen, kaufmännisch offen.');
            $billable = $this->kpi($data, 'Noch abrechenbar');
            $this->assertSame(['0,00 €', '/billings?state=billable'], [$billable['value'], $billable['url']], 'Ohne Leistungen nichts abrechenbar.');
            $this->assertSame('/billings?state=prepared', $this->kpi($data, 'Vorbereitet')['url']);
            $this->assertSame(6, count($data['kpis']), 'Angebote, Aufträge, Abschluss ausstehend, abrechenbar, vorbereitet, Bestellungen.');
            $running = $this->kpi($data, 'Aktive Aufträge');
            $this->assertSame([1, '/orders?status=active'], [$running['value'], $running['url']]);
            $purchases = $this->kpi($data, 'Offene Bestellungen');
            $this->assertSame([2, true, '/purchase-orders?status=ordered&delivery=open'], [$purchases['value'], $purchases['alert'], $purchases['url']], 'Bestellt, nicht vollständig geliefert.');
            $this->assertTrue(!in_array('Bestellungen unterwegs', array_column($data['kpis'], 'label'), true));

            // Verlinkte Listen liefern dieselben Mengen.
            $this->login('office');
            $orders = json_decode($application->handle($this->get('/api/orders?status=completed'))->body, true);
            $this->assertSame(2, (int) ($orders['data']['total'] ?? $orders['total'] ?? -1), 'Liste „Abgeschlossen“ passt zur Kennzahl.');
            $open = json_decode($application->handle($this->get('/api/purchase-orders?status=ordered&delivery=open'))->body, true)['data'];
            $numbers = array_column($open['items'], 'orderNumber');
            sort($numbers);
            $this->assertSame(['BE-LATE', 'BE-WAIT'], $numbers, 'Liste „Nicht vollständig geliefert“ passt zur Kennzahl.');

            // Handlungsbedarf: je Art ein Eintrag, kritisch zuerst; Einzelvorgang verlinkt direkt.
            $titles = array_column($data['attention'], 'title');
            $this->assertSame('Lieferung überfällig', $titles[0], 'Kritisch zuerst.');
            $this->assertSame(['critical', '/purchase-orders/po-late'], [$data['attention'][0]['level'], $data['attention'][0]['url']]);
            $this->assertTrue(str_contains($data['attention'][0]['detail'], 'BE-LATE') && str_contains($data['attention'][0]['detail'], 'Großhandel'), 'Nummer und Lieferant.');
            $this->assertSame('critical', $data['attentionLevel']);
            $billingItem = $this->attentionItem($data, '2 Aufträge kaufmännisch abschließbar');
            $this->assertSame(['/billings?state=closable', 'info'], [$billingItem['url'], $billingItem['level']], 'Mehrere Vorgänge: gefilterte Ansicht.');
            $offerItem = $this->attentionItem($data, '2 Angebote warten auf Entscheidung');
            $this->assertSame('/offers?status=awaiting&type=offer', $offerItem['url']);
            $change = $this->attentionItem($data, 'Nachtrag wartet auf Annahme');
            $this->assertSame('/offers/offer-co', $change['url'], 'Einzelner Nachtrag verlinkt direkt.');
            $this->assertSame(count($titles), count(array_unique($titles)), 'Keine doppelten Hinweisgruppen.');

            // Zusammenfassung im Kopf aus echten Zahlen.
            $this->assertSame('1 Lieferung ist überfällig, 2 Angebote warten auf Entscheidung und 2 Aufträge sind kaufmännisch abzuschließen.', $data['summary']);

            // Offene Vorgänge: „Alle“ zuerst, Summe der Bereiche, begrenzt und nach Änderung sortiert.
            $all = $data['open'][0];
            $this->assertSame('all', $all['key']);
            $this->assertSame(array_sum(array_column(array_slice($data['open'], 1), 'total')), $all['total'], 'Gesamtzahl = Summe der Bereiche.');
            $this->assertTrue(count($all['rows']) <= DashboardService::ALL_ROWS, 'Vorschau begrenzt.');
            $dates = array_column($all['rows'], 'updatedAt');
            $sorted = $dates;
            rsort($sorted);
            $this->assertSame($sorted, $dates, 'Nach letzter Änderung sortiert.');
            $this->assertSame(array_column(array_slice($data['open'], 1), 'url'), array_column($all['links'], 'url'), 'Alle Bereiche bleiben erreichbar.');

            $response = $application->handle($this->get('/dashboard'));
            $this->assertSame(200, $response->status, 'Übersicht erreichbar.');
            foreach (['dash-count is-critical', 'id="dash-tab-all"', 'Offene Bestellungen', 'Abschluss ausstehend', '/offers?new=1', 'Zuletzt geändert', 'Tagesbericht anlegen', 'title="Operativ abgeschlossene Aufträge'] as $needle) {
                $this->assertTrue(str_contains($response->body, $needle), 'Übersicht enthält: ' . $needle);
            }
        });
    }

    public function testOffersToFollowUpUseValidityExpiredOrWithinSevenDays(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $this->scenario($pdo);
            $service = (new \ReflectionProperty(Application::class, 'dashboard'))->getValue($application);
            $now = new \DateTimeImmutable('2026-11-10 09:00:00');
            $overview = fn (): array => $service->overview(['id' => 'u-office', 'role' => 'office', 'displayName' => 'office'], $now);
            $titles = fn (): array => array_column($overview()['attention'], 'title');
            $valid = $pdo->prepare('UPDATE offers SET list_valid_until = :date WHERE id = :id');

            // Ohne Gültigkeitsdatum bzw. mit ferner Gültigkeit: nur der bisherige Hinweis „warten auf Entscheidung“.
            $valid->execute(['date' => '2026-12-31', 'id' => 'offer-a1']);
            $this->assertTrue(in_array('2 Angebote warten auf Entscheidung', $titles(), true));
            $this->assertTrue(!in_array('Angebot nachfassen', $titles(), true), 'Gültigkeit in mehr als 7 Tagen: kein Nachfassen.');

            // Abgelaufen: ein Angebot nachfassen, direkt verlinkt; ersetzt den allgemeinen Hinweis (keine Doppelung).
            $valid->execute(['date' => '2026-11-05', 'id' => 'offer-a1']);
            $item = $this->attentionItem($overview(), 'Angebot nachfassen');
            $this->assertSame(['/offers/offer-a1', 'Gültigkeit abgelaufen am 05.11.2026', 'Nachfassen'], [$item['url'], $item['meta'], $item['action']]);
            $this->assertTrue(!in_array('2 Angebote warten auf Entscheidung', $titles(), true), 'Keine doppelte Hinweisgruppe.');
            // Die Angebotsliste darf die gesammelten Hinweise nicht ersetzen: jeder Eintrag ist ein vollständiger Hinweis.
            foreach ($overview()['attention'] as $entry) {
                $this->assertTrue(isset($entry['level'], $entry['rank'], $entry['title']), 'Handlungsbedarf enthält nur vollständige Hinweise.');
            }

            // Zusätzlich eines innerhalb von 7 Tagen (Grenze eingeschlossen): gefilterte Liste, beide Gründe benannt.
            $valid->execute(['date' => '2026-11-17', 'id' => 'offer-b0']);
            $item = $this->attentionItem($overview(), '2 Angebote nachfassen');
            $this->assertSame(['/offers?status=awaiting&type=offer', '1 abgelaufen · 1 läuft in den nächsten 7 Tagen ab'], [$item['url'], $item['meta']]);

            // Angenommene oder abgelehnte Angebote werden nie nachgefasst.
            $valid->execute(['date' => '2026-11-01', 'id' => 'offer-d0']);
            $this->assertSame('2 Angebote nachfassen', $this->attentionItem($overview(), '2 Angebote nachfassen')['title']);
        });
    }

    public function testTimeHintsAreGroupedAndWeeksCanBeNavigated(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $pdo->exec("INSERT INTO employees (id, user_id, display_name, hourly_cost_rate, active, created_at, updated_at) VALUES ('00000000-0000-4000-8000-0000000000e2', 'u-office', 'Büro', '40.0000', 1, '2020-01-01T08:00:00Z', '2020-01-01T08:00:00Z')");
            $data = $this->overview($application, 'office');
            $now = new \DateTimeImmutable();
            $workdays = 0;
            for ($day = $now->modify('monday this week'); $day->format('Y-m-d') <= $now->format('Y-m-d'); $day = $day->modify('+1 day')) {
                if ((int) $day->format('N') <= 5) $workdays++;
            }
            $empty = array_values(array_filter($data['attention'], static fn (array $item): bool => $item['title'] === 'Zeiterfassung unvollständig'));
            if ($workdays === 0) {
                $this->assertSame([], $empty);
            } else {
                $this->assertSame(1, count($empty), 'Tage ohne Zeiterfassung als eine Gruppe.');
                if ($workdays > 1) {
                    $this->assertSame($workdays . ' Tage ohne Arbeitszeiterfassung · KW ' . $now->format('W'), $empty[0]['detail']);
                    $this->assertTrue(str_contains($empty[0]['meta'], 'Montag') && str_contains($empty[0]['meta'], ' und '), 'Wochentage genannt.');
                }
            }
            // RC-012: Ohne Vollständigkeitserinnerung entfällt der Hinweis „Zeiterfassung unvollständig“ ganz;
            // die Erinnerung an ausstehende Zeitfreigaben ist davon unabhängig.
            $pdo->exec("INSERT INTO operational_settings (setting_key, setting_value, updated_at) VALUES ('time_tracking.missing_time_reminders', '0', '2026-12-30T08:00:00Z')");
            $disabled = $this->overview($application, 'office');
            $this->assertSame([], array_values(array_filter($disabled['attention'], static fn (array $item): bool => $item['title'] === 'Zeiterfassung unvollständig')));
            $this->assertTrue(!str_contains(json_encode($disabled, JSON_UNESCAPED_UNICODE) ?: '', 'ohne Arbeitszeiterfassung'), 'Auch kein Detailtext.');
            $pdo->exec("DELETE FROM operational_settings WHERE setting_key = 'time_tracking.missing_time_reminders'");
            $week = $data['week'];
            $this->assertSame([true, true, 0], [$week['available'], $week['isCurrent'], $week['bookedDays']]);
            $this->assertSame('/time-tracking?view=day&date=' . $week['days'][0]['date'], $week['days'][0]['url'], 'Tage führen zur Tagesansicht.');

            $this->login('office');
            $html = $application->handle($this->get('/dashboard?week=2020-01-08'))->body;
            foreach (['Meine Woche · KW 2', '6.–12.1.2020', 'week=2019-12-30', 'week=2020-01-13', 'Aktuelle Woche', '/time-tracking?view=day&amp;date=2020-01-06'] as $needle) {
                $this->assertTrue(str_contains($html, $needle), 'Wochenansicht enthält: ' . $needle);
            }
            $current = $application->handle($this->get('/dashboard?week=2020-13-45'))->body;
            $this->assertTrue(!str_contains($current, 'Aktuelle Woche') && str_contains($current, 'KW ' . $now->format('W')), 'Ungültige Woche: aktuelle Woche.');
        });
    }

    public function testTechnicianSeesNoCommercialData(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $this->scenario($pdo);
            $this->login('technician');
            $response = $application->handle($this->get('/dashboard'));
            $this->assertSame(200, $response->status, 'Übersicht für Monteure erreichbar.');
            foreach (['€', 'Angebote in Entscheidung', 'Abschluss ausstehend', 'Noch abrechenbar', 'Vorbereitet', '/billings', 'Angebot anlegen', 'Regieauftrag anlegen', 'AN-1', 'BE-LATE', '/offers/'] as $needle) {
                $this->assertTrue(!str_contains($response->body, $needle), 'Monteur sieht nicht: ' . $needle);
            }
            $data = $this->overview($application, 'technician');
            foreach ($data['open'] as $group) {
                foreach ($group['rows'] as $row) {
                    $this->assertSame(null, $row['amount'], 'Keine Beträge in Vorgängen.');
                }
            }
        });
    }

    public function testDisabledModulesDisappear(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $this->scenario($pdo);
            $this->login('office');
            $html = $application->handle($this->get('/dashboard'))->body;
            foreach (['Offene Bestellungen', 'Lieferung überfällig', 'BE-LATE', 'Meine Woche', 'Zeit erfassen'] as $needle) {
                $this->assertTrue(!str_contains($html, $needle), 'Deaktiviertes Modul ausgeblendet: ' . $needle);
            }
            $this->assertTrue(str_contains($html, 'Angebote in Entscheidung'), 'Aktive Module bleiben sichtbar.');
            $this->assertTrue(str_contains($html, '<small class="user-menu-version">Calight ' . \App\Application\AppVersion::fromEnvironment()->label() . '</small>'), 'Versionsanzeige im Benutzermenü (OPS-005).');
        }, ['procurement' => '0', 'work_tracking' => '0']);
        // Abrechnungsmodul aus: keine kaufmännischen Abrechnungsbereiche; bisherige Kennzahl aus den Auftragssummen.
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $this->scenario($pdo);
            $data = $this->overview($application, 'office');
            $this->assertTrue(!in_array('Noch abrechenbar', array_column($data['kpis'], 'label'), true) && !in_array('Vorbereitet', array_column($data['kpis'], 'label'), true));
            $this->assertSame('/orders?status=completed&billing=open', $this->kpi($data, 'Abschluss ausstehend')['url']);
            $this->assertTrue(!in_array('billing', array_column($data['open'], 'key'), true), 'Kein Reiter „Abrechnungen“.');
        }, ['billing' => '0']);
    }

    public function testEmptyInstallationShowsPositiveEmptyState(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $this->login('office');
            $response = $application->handle($this->get('/dashboard'));
            $this->assertSame(200, $response->status);
            $this->assertTrue(str_contains($response->body, 'Willkommen bei Calight'), 'Einladender Einstieg ohne Geschäftsdaten.');
            $this->assertTrue(!str_contains($response->body, 'dash-ledger'), 'Keine Kennzahlenleiste voller Nullen.');
            $this->assertSame([0, 0, 0], array_map(static fn (string $table): int => (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(), ['orders', 'offers', 'billings']), 'Keine Beispieldaten angelegt.');
            $this->assertTrue(!str_contains($response->body, 'Offene Vorgänge') && !str_contains($response->body, 'dash-count'), 'Keine leeren Listen, keine Anzahl.');
            $this->assertTrue(str_contains($response->body, 'Derzeit wartet nichts auf Sie.'), 'Zusammenfassung ohne offene Vorgänge.');
        });
    }

    /** RC-001/RC-002/RC-003: Einrichtung, Hinweis ohne Mitarbeiterzuordnung und stimmige Zusammenfassung. */
    public function testSetupChecklistAndRoleSpecificHintsForAdministrators(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            $pdo->exec("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES('u-admin','admin-test','hash','admin','admin',1,'2026-11-01T00:00:00Z','2026-11-01T00:00:00Z')");
            $admin = $this->overview($application, 'admin');
            $this->assertTrue($admin['setup'] !== null, 'Leere Installation: Einrichtung offen.');
            $this->assertSame(['company', 'finance', 'document', 'numbers', 'employees', 'rates', 'contacts'], array_column($admin['setup']['steps'], 'key'));
            $this->assertSame(0, $admin['setup']['done']);
            $this->assertSame(null, $this->overview($application, 'office')['setup'], 'Nur für Administratoren.');
            $this->assertSame(null, $this->overview($application, 'technician')['setup']);

            // RC-002: Administrator ohne Mitarbeiter erhält den Weg zur Zuordnung, Monteure weiterhin „Bitte im Büro melden“.
            $this->assertSame([false, \App\Application\TimeTrackingService::NO_EMPLOYEE_MANAGER_MESSAGE, '/master-data/employees'],
                [$admin['week']['available'], $admin['week']['message'], $admin['week']['setupUrl']]);
            $tech = $this->overview($application, 'technician');
            $this->assertTrue(str_contains((string) $tech['week']['message'], 'Bitte im Büro melden') && $tech['week']['setupUrl'] === null);
            $this->login('admin');
            $html = $application->handle($this->get('/dashboard'))->body;
            $this->assertTrue(str_contains($html, 'data-dash-setup') && str_contains($html, 'Mitarbeiter zuordnen'), 'Checkliste und Zuordnungslink.');

            // Erkennung aus dem Datenbestand: Firmen-, Steuer- und Bankdaten, erste Nummernvergabe, Mitarbeiter mit Konto und Satz.
            $settings = new \App\Infrastructure\Persistence\DocumentSettingsRepository($pdo);
            $settings->save(['companyName' => 'Beispiel Elektro', 'street' => 'Werkweg 1', 'postalCode' => '12345', 'city' => 'Musterstadt',
                'taxNumber' => '12/345/67890', 'iban' => 'DE00 0000 0000 0000 0000 00', 'logoData' => null] + $settings->get());
            $customer = self::insertCustomer($pdo, ['customer_number' => '10001', 'company_name' => 'Muster GmbH']);
            (new \App\Infrastructure\Persistence\NumberRangeRepository($pdo))->allocate('customer', 'customer', $customer, 'a-1', new \DateTimeImmutable());
            $pdo->exec("INSERT INTO employees (id, user_id, display_name, hourly_cost_rate, active, created_at, updated_at) VALUES ('e-admin', 'u-admin', 'Admin', '', 1, '2026-11-01T00:00:00Z', '2026-11-01T00:00:00Z')");
            $steps = array_column($this->overview($application, 'admin')['setup']['steps'], 'done', 'key');
            $this->assertSame(['company' => true, 'finance' => true, 'document' => false, 'numbers' => true, 'employees' => true, 'rates' => false, 'contacts' => true], $steps);

            // RC-003: Ohne offene Vorgänge, aber mit Handlungsbedarf (fehlender Kostensatz) keine Entwarnung.
            $data = $this->overview($application, 'admin');
            $this->assertTrue($data['attention'] !== [], 'Handlungsbedarf: Kostensatz fehlt.');
            $this->assertTrue(!str_contains($data['summary'], 'wartet nichts'), 'Zusammenfassung passt zum Handlungsbedarf: ' . $data['summary']);

            // Vollständige Einrichtung: keine Checkliste mehr.
            $pdo->exec("UPDATE employees SET hourly_cost_rate = '45.0000' WHERE id = 'e-admin'");
            $settings->save(['pdfTemplates' => []] + $settings->get());
            $this->assertSame(null, $this->overview($application, 'admin')['setup']);
            $this->assertTrue(!str_contains($application->handle($this->get('/dashboard'))->body, 'data-dash-setup'));
        });
    }

    public function testOfferAgeUsesTheActualHandoverDate(): void
    {
        $this->withApplication(function (Application $application, PDO $pdo): void {
            // Migration 0004: Alter und Nachfassen nach dem tatsächlichen Abgabedatum, nicht nach der Festschreibung.
            $customer = self::insertCustomer($pdo, ['customer_number' => '20001', 'company_name' => 'Übernahme GmbH']);
            $today = new \DateTimeImmutable('today');
            $offer = $pdo->prepare("INSERT INTO offers(id,customer_id,storage_key,offer_number,status,draft_relative_path,draft_etag,revision_root_id,revision_number,document_type,list_title,list_net_total,list_etag,submitted_at,handed_over_on,created_at,updated_at)
                VALUES(:id,:customer,:id,:number,'submitted',:path,'etag',:id,0,'offer',:title,'100.00','etag',:submitted,:handover,:submitted,:submitted)");
            $submitted = $today->setTime(9, 0)->format(DATE_ATOM);
            $handover = $today->modify('-3 days')->format('Y-m-d');
            $offer->execute(['id' => 'offer-h1', 'customer' => $customer, 'number' => 'AN-H1', 'path' => 'offer-h1.json', 'title' => 'Übernommen', 'submitted' => $submitted, 'handover' => $handover]);
            $item = $this->attentionItem($this->overview($application, 'office'), 'Angebot wartet auf Entscheidung');
            $german = substr($handover, 8, 2) . '.' . substr($handover, 5, 2) . '.' . substr($handover, 0, 4);
            $this->assertTrue(str_contains((string) $item['meta'], 'Abgegeben am ' . $german . ' (vor 3 Tagen)'), (string) $item['meta']);

            // Über den Jahreswechsel: ältestes offenes Angebot vor mehr als einem Jahr abgegeben, heute festgeschrieben.
            $old = $today->modify('-400 days')->format('Y-m-d');
            $offer->execute(['id' => 'offer-h2', 'customer' => $customer, 'number' => 'AN-H2', 'path' => 'offer-h2.json', 'title' => 'Alt übernommen', 'submitted' => $submitted, 'handover' => $old]);
            $data = $this->overview($application, 'office');
            $item = $this->attentionItem($data, '2 Angebote warten auf Entscheidung');
            $this->assertTrue(str_contains((string) $item['meta'], 'Ältestes seit 400 Tagen'), (string) $item['meta']);
            $dates = [];
            $collect = static function (array $node) use (&$collect, &$dates): void {
                if (isset($node['number'], $node['dateLabel']) && in_array($node['number'], ['AN-H1', 'AN-H2'], true)) $dates[$node['number']] = [$node['date'], $node['dateLabel']];
                foreach ($node as $child) if (is_array($child)) $collect($child);
            };
            $collect($data['open']);
            ksort($dates);
            $this->assertSame(['AN-H1' => [$handover, 'abgegeben'], 'AN-H2' => [$old, 'abgegeben']], $dates, 'Offene Vorgänge zeigen das Abgabedatum.');

            // Ohne gespeichertes Abgabedatum (Bestand aus rc.1): Kalenderdatum der Festschreibung.
            $pdo->exec("UPDATE offers SET handed_over_on = NULL WHERE id = 'offer-h2'");
            $item = $this->attentionItem($this->overview($application, 'office'), '2 Angebote warten auf Entscheidung');
            $this->assertTrue(str_contains((string) $item['meta'], 'Ältestes seit 3 Tagen'), (string) $item['meta']);
        });
    }

    private function scenario(PDO $pdo): void
    {
        $now = '2026-11-01T08:00:00Z';
        $customer = self::insertCustomer($pdo, ['customer_number' => '10001', 'company_name' => 'Muster Elektro GmbH']);
        $offer = $pdo->prepare("INSERT INTO offers(id,customer_id,storage_key,offer_number,status,draft_relative_path,draft_etag,revision_root_id,revision_number,document_type,list_title,list_net_total,list_etag,submitted_at,created_at,updated_at)
            VALUES(:id,:customer,:id,:number,:status,:path,'etag',:root,:revision,:type,:title,:net,'etag',:submitted,:now,:now)");
        $insert = static fn (string $id, ?string $number, string $status, string $root, int $revision, string $type, string $net, string $updated) => $offer->execute([
            'id' => $id, 'customer' => $customer, 'number' => $number, 'status' => $status, 'path' => $id . '.json', 'root' => $root, 'revision' => $revision, 'type' => $type,
            'title' => 'Angebot ' . $id, 'net' => $net, 'submitted' => $status === 'draft' ? null : $now, 'now' => $updated]);
        // A: zwei abgegebene Revisionen – nur die neueste zählt.
        $insert('offer-a0', 'AN-1', 'submitted', 'offer-a0', 0, 'offer', '500.00', '2026-11-01T08:00:00Z');
        $insert('offer-a1', 'AN-1-1', 'submitted', 'offer-a0', 1, 'offer', '700.00', '2026-11-02T08:00:00Z');
        // B: abgegeben über 10.000, neue Revision über 12.000 noch im Entwurf.
        $insert('offer-b0', 'AN-2', 'submitted', 'offer-b0', 0, 'offer', '10000.00', '2026-11-03T08:00:00Z');
        $insert('offer-b1', null, 'draft', 'offer-b0', 1, 'offer', '12000.00', '2026-11-04T08:00:00Z');
        // C: frühere Revision abgegeben, neueste angenommen. D: abgelehnt.
        $insert('offer-c0', 'AN-3', 'submitted', 'offer-c0', 0, 'offer', '4000.00', '2026-11-01T08:00:00Z');
        $insert('offer-c1', 'AN-3-1', 'commissioned', 'offer-c0', 1, 'offer', '4100.00', '2026-11-05T08:00:00Z');
        $insert('offer-d0', 'AN-4', 'rejected', 'offer-d0', 0, 'offer', '900.00', '2026-11-01T08:00:00Z');
        // Abgegebener Nachtrag: eigene Hinweisgruppe, nicht im Angebotsvolumen.
        $insert('offer-co', 'NT-1', 'submitted', 'offer-co', 0, 'change_order', '300.00', '2026-11-06T08:00:00Z');

        $order = $pdo->prepare("INSERT INTO orders(id,order_number,customer_id,order_type,title,order_date,status,original_net_total,created_at,updated_at)
            VALUES(:id,:number,:customer,'regie',:title,'2026-11-01',:status,:net,:now,:now)");
        $order->execute(['id' => 'order-sum', 'number' => 'A-1', 'customer' => $customer, 'title' => 'Mit Summe', 'status' => 'completed', 'net' => '2500.00', 'now' => '2026-11-07T08:00:00Z']);
        $order->execute(['id' => 'order-regie', 'number' => 'A-2', 'customer' => $customer, 'title' => 'Regie ohne Summe', 'status' => 'completed', 'net' => null, 'now' => '2026-11-08T08:00:00Z']);
        $order->execute(['id' => 'order-run', 'number' => 'A-3', 'customer' => $customer, 'title' => 'Laufend', 'status' => 'in_progress', 'net' => null, 'now' => '2026-11-09T08:00:00Z']);

        $supplier = self::insertSupplier($pdo, ['supplier_number' => '7', 'name' => 'Großhandel', 'active' => 1]);
        $purchase = $pdo->prepare("INSERT INTO purchase_orders(id,order_number,origin,status,delivery_status,expected_delivery_date,supplier_id,created_by_user_id,created_at,updated_at)
            VALUES(:id,:number,'external','ordered',:delivery,:expected,:supplier,'u-office',:now,:now)");
        $purchase->execute(['id' => 'po-late', 'number' => 'BE-LATE', 'delivery' => 'pending', 'expected' => '2020-01-01', 'supplier' => $supplier, 'now' => $now]);
        $purchase->execute(['id' => 'po-wait', 'number' => 'BE-WAIT', 'delivery' => 'partial', 'expected' => '2999-01-01', 'supplier' => $supplier, 'now' => $now]);
        $purchase->execute(['id' => 'po-done', 'number' => 'BE-DONE', 'delivery' => 'delivered', 'expected' => '2020-01-01', 'supplier' => $supplier, 'now' => $now]);
    }

    /** Daten der Übersicht direkt aus dem Dienst der Anwendung (wie die Route). @return array<string,mixed> */
    private function overview(Application $application, string $role): array
    {
        $service = (new \ReflectionProperty(Application::class, 'dashboard'))->getValue($application);
        return $service->overview(['id' => 'u-' . $role, 'role' => $role, 'displayName' => $role]);
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function kpi(array $data, string $label): array
    {
        foreach ($data['kpis'] as $kpi) {
            if ($kpi['label'] === $label) return $kpi;
        }
        throw new \RuntimeException('Kennzahl fehlt: ' . $label);
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function group(array $data, string $key): array
    {
        foreach ($data['open'] as $group) {
            if ($group['key'] === $key) return $group;
        }
        throw new \RuntimeException('Gruppe fehlt: ' . $key);
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function attentionItem(array $data, string $title): array
    {
        foreach ($data['attention'] as $item) {
            if ($item['title'] === $title) return $item;
        }
        throw new \RuntimeException('Hinweis fehlt: ' . $title . ' (vorhanden: ' . implode(' | ', array_column($data['attention'], 'title')) . ')');
    }

    private function login(string $role): void
    {
        $_SESSION = ['user' => ['id' => 'u-' . $role, 'username' => $role . '-test', 'displayName' => $role, 'role' => $role, 'sessionVersion' => 1], 'csrf_token' => 'token'];
    }

    private function get(string $path): Request
    {
        $parts = parse_url($path);
        parse_str($parts['query'] ?? '', $query);
        return new Request('GET', (string) $parts['path'], $query, [], [], '');
    }

    /** @param array<string,string> $modules Modulschalter vor dem Start (`modules.<schlüssel>`). */
    private function withApplication(callable $test, array $modules = []): void
    {
        $tmp = sys_get_temp_dir() . '/calight-dashboard-' . bin2hex(random_bytes(6));
        foreach (['database', 'offers', 'documents', 'backups'] as $directory) {
            mkdir($tmp . '/' . $directory, 0770, true);
        }
        try {
            $config = new Config($tmp . '/database/app.sqlite', $tmp . '/offers', $tmp . '/documents', 'calight_test', false, 'Europe/Berlin', '', $tmp . '/backups');
            $pdo = ConnectionFactory::create($config->databasePath);
            (new Migrator($pdo, dirname(__DIR__, 2) . '/migrations'))->migrate();
            foreach (['technician', 'office'] as $role) {
                $pdo->prepare("INSERT INTO users(id,username,password_hash,display_name,role,active,created_at,updated_at) VALUES(:id,:name,'hash',:name,:role,1,'2026-11-01T00:00:00Z','2026-11-01T00:00:00Z')")
                    ->execute(['id' => 'u-' . $role, 'name' => $role . '-test', 'role' => $role]);
            }
            foreach ($modules as $module => $value) {
                $pdo->prepare("INSERT OR REPLACE INTO operational_settings(setting_key,setting_value,updated_at) VALUES(:key,:value,'2026-11-01T00:00:00Z')")
                    ->execute(['key' => 'modules.' . $module, 'value' => $value]);
            }
            $test((new Bootstrap($config, $pdo))->application(dirname(__DIR__, 2)), $pdo, $tmp);
        } finally {
            $_SESSION = [];
            $pdo = null;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($tmp);
        }
    }
}
