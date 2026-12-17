<?php

declare(strict_types=1);

namespace App\Application\CardDav;

use App\Application\ContactPhotoService;
use App\Application\ContactService;
use App\Domain\Contact\ContactConflictException;
use App\Domain\Contact\ContactRemoteException;
use App\Domain\Contact\ContactValidationException;
use App\Domain\Contact\VCardDocument;
use App\Infrastructure\Persistence\ContactRepository;
use App\Infrastructure\Security\SecretKeyException;
use App\Infrastructure\WebDav\WebDavClient;
use App\Infrastructure\WebDav\WebDavException;
use App\Infrastructure\WebDav\WebDavResponse;
use App\Support\Clock;
use App\Support\Uuid;
use PDO;
use Throwable;

/**
 * Schreibender Zugriff auf einzelne Kontakte externer CardDAV-Bücher (Phase 4.4.3,
 * CONTACTS_CONCEPT 6.3, 6.4, 10.9, 11.1).
 *
 * Grundsätze:
 * - Der Server ist führend. Erst die Serveroperation, dann – nur nach bestätigtem Erfolg – der
 *   lokale Cache in einer kurzen Transaktion. Keine Datenbanktransaktion während eines Netzwerkzugriffs.
 * - Keine Warteschlange, keine automatische Wiederholung, keine Offline-Bearbeitung.
 * - Ändern und Löschen nur bedingt (If-Match mit dem ETag der bearbeiteten Fassung); ohne bekanntes
 *   ETag wird nicht geschrieben. Anlegen mit If-None-Match: * auf <Buch>/<Kontakt-ID>.vcf: Eine
 *   Wiederholung mit derselben Kontakt-ID übernimmt die vorhandene Ressource statt doppelt anzulegen.
 * - Ergebnis unklar (Zeitüberschreitung oder Abbruch nach dem Senden, Gateway-Fehler): Die Zuordnung
 *   verliert ihr ETag und erhält einen Prüfhinweis; erneutes Schreiben ist erst nach dem Laden des
 *   Serverstands möglich (Abgleich oder „Serverstand laden“).
 * - Während eines Schreibvorgangs ist das Buch gesperrt (dieselbe Sperre wie der Abgleich).
 * - Nach erfolgreichem Schreiben wird die tatsächlich gespeicherte Fassung geladen (Server dürfen
 *   vCards normalisieren); ETag und Zuordnung stammen immer vom Server.
 * - Rollen, Nummern, Beziehungen, Dokumente und interne Notizen liegen ausschließlich in Calight und
 *   werden nie in die vCard geschrieben: Gesendet wird nur die vCard des Kontakts.
 */
final class CardDavContactWriter
{
    public const UNCLEAR_ISSUE = 'Speicherergebnis unklar: Bitte den aktuellen Serverstand laden, bevor der Kontakt erneut bearbeitet wird.';
    private const BUSY = 'Für dieses Kontaktbuch läuft gerade ein Abgleich oder eine andere Änderung. Bitte in einigen Sekunden erneut versuchen.';
    private const CONTENT_TYPE = 'text/vcard; charset=utf-8';

    public function __construct(
        private readonly PDO $pdo,
        private readonly ContactRepository $contacts,
        private readonly ContactPhotoService $photos,
        private readonly CardDavSyncService $sync,
        private readonly WebDavClient $http,
    ) {
    }

    /** @param array<string,mixed> $book Grund, warum nicht geschrieben werden kann; null = beschreibbar. */
    public function blocker(array $book): ?string
    {
        return $this->sync->writeBlocker($book);
    }

    /**
     * Neuer Kontakt in einem externen Buch. Legt nach bestätigter Anlage Cache und Zuordnung an.
     *
     * @param array<string,mixed> $book
     * @param array<string,mixed> $eventDetails
     */
    public function create(string $contactId, array $book, VCardDocument $card, ?string $userId, array $eventDetails = []): void
    {
        $this->assertWritable($book);
        ContactService::row($card); // Prüfung vor jedem Netzwerkzugriff
        $bookId = (string) $book['id'];
        $this->locked($bookId, function () use ($contactId, $book, $bookId, $card, $userId, $eventDetails): void {
            if ($this->contactByUid($bookId, $card->uid()) !== null) {
                throw new ContactConflictException('Im Kontaktbuch gibt es bereits einen Kontakt mit derselben UID.');
            }
            [$href, $stored] = $this->put($book, $contactId, $card);
            $this->transaction(function () use ($contactId, $bookId, $href, $stored, $userId, $eventDetails): void {
                [$card, $issue] = $this->storedCard($stored);
                $raw = $stored['data']; // Serverfassung unverändert speichern
                $now = Clock::now();
                $this->contacts->insert($card->index() + [
                    'vcard' => $raw, 'vcard_sha256' => VCardDocument::sha256($raw), 'id' => $contactId, 'book_id' => $bookId, 'status' => 'active',
                    'source_missing_since' => null, 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->insertMapping($contactId, $bookId, $href, $issue === '' ? $stored['etag'] : '', hash('sha256', $stored['data']), $now, $issue);
                $this->contacts->insertEvent(Uuid::v4(), $contactId, $bookId, 'created', ['source' => 'calight', 'remote' => 'carddav'] + $eventDetails, $userId, $now);
                $this->photos->refresh($contactId, $card);
            });
        });
    }

    /**
     * Geänderte vCard eines externen Kontakts auf den Server schreiben (If-Match). Liefert false,
     * wenn sich die vCard nicht geändert hat (dann keine Serveranfrage).
     *
     * @param array<string,mixed> $contact Zeile der bearbeiteten Fassung (Version, vCard)
     * @param array<string,mixed> $eventDetails
     */
    public function update(array $contact, VCardDocument $card, ?string $userId, array $eventDetails = []): bool
    {
        $contactId = (string) $contact['id'];
        [$book, $mapping] = $this->writableMapping($contact);
        $row = ContactService::row($card);
        if ($row['vcard_sha256'] === $contact['vcard_sha256']) {
            return false;
        }
        $bookId = (string) $book['id'];
        $this->locked($bookId, function () use ($contact, $contactId, $book, $bookId, $mapping, $row, $userId, $eventDetails): void {
            $this->assertUnchanged($contact, $mapping);
            [$options, $bookUrl] = $this->session($book, $contactId);
            $url = (new CardDavSyncClient($this->http))->url($bookUrl, (string) $mapping['href']);
            $response = $this->send('PUT', $url, $options, ['If-Match' => (string) $mapping['etag'], 'Content-Type' => self::CONTENT_TYPE], $row['vcard'], $contactId, $bookId, $userId);
            $this->assertWritten($response, $contactId, $userId, 'Ihre Änderungen wurden nicht gespeichert');
            $stored = $this->storedAfterWrite($bookUrl, (string) $mapping['href'], $options, $row['vcard'], $response);
            $this->transaction(fn () => $this->store($contactId, $bookId, (string) $mapping['href'], $stored, $userId, 'updated', $eventDetails));
        });
        return true;
    }

    /**
     * Kontakt auf dem Server löschen (If-Match) und danach aus dem Cache entfernen. Nur für Kontakte
     * ohne Rollen, Beziehungen, Dokumente und Vorgangsbezüge (prüft der Aufrufer und erneut hier);
     * entstehen solche Bezüge zwischenzeitlich, bleibt der Kontakt als „Quelle fehlt“ erhalten.
     *
     * @param array<string,mixed> $contact
     */
    public function delete(array $contact, ?string $userId): void
    {
        $contactId = (string) $contact['id'];
        [$book, $mapping] = $this->writableMapping($contact);
        $bookId = (string) $book['id'];
        $photoPath = null;
        $this->locked($bookId, function () use ($contact, $contactId, $book, $bookId, $mapping, $userId, &$photoPath): void {
            $this->assertUnchanged($contact, $mapping);
            [$options, $bookUrl] = $this->session($book, $contactId);
            $url = (new CardDavSyncClient($this->http))->url($bookUrl, (string) $mapping['href']);
            $response = $this->send('DELETE', $url, $options, ['If-Match' => (string) $mapping['etag']], '', $contactId, $bookId, $userId);
            if (!in_array($response->status, [404, 410], true)) {
                $this->assertWritten($response, $contactId, $userId, 'Es wurde nichts gelöscht');
            }
            $this->transaction(function () use ($contactId, $bookId, $userId, &$photoPath): void {
                $now = Clock::now();
                if (array_sum($this->contacts->references($contactId)) > 0) {
                    // Zwischenzeitlich verwendet: Kontakt bleibt mit letztem Stand erhalten.
                    $this->pdo->prepare("UPDATE contacts SET status = 'source_missing', source_missing_since = :now, updated_at = :now, version = version + 1 WHERE id = :id")
                        ->execute(['now' => $now, 'id' => $contactId]);
                    $this->pdo->prepare("UPDATE contact_remote SET etag = '', issue = '' WHERE contact_id = :id")->execute(['id' => $contactId]);
                    $this->contacts->insertEvent(Uuid::v4(), $contactId, $bookId, 'source_missing', ['source' => 'calight'], $userId, $now);
                    return;
                }
                $photoPath = $this->contacts->photo($contactId)['storage_path'] ?? null;
                $this->pdo->prepare('DELETE FROM contact_remote WHERE contact_id = :id')->execute(['id' => $contactId]);
                $this->contacts->delete($contactId);
                $this->contacts->insertEvent(Uuid::v4(), null, $bookId, 'deleted_remote', ['count' => 1, 'source' => 'calight'], $userId, $now);
            });
        });
        if (is_string($photoPath)) {
            $this->photos->discard($photoPath);
        }
    }

    /**
     * CardDAV → lokal (Übernahme): Zuerst wird der Kontakt mit gleicher ID, Rollen, Beziehungen und
     * Dokumenten in das lokale Buch übernommen, danach auf dem Server gelöscht (If-Match). Lehnt der
     * Server die Löschung eindeutig ab, wird die Übernahme zurückgenommen (nichts geändert). Ist das
     * Ergebnis der Löschung unklar, bleibt der Kontakt lokal; zurückgegeben wird dann ein Hinweis.
     *
     * @param array<string,mixed> $contact
     * @param array<string,mixed> $target lokales Buch
     */
    public function takeOver(array $contact, array $target, ?string $userId): ?string
    {
        $contactId = (string) $contact['id'];
        [$book, $mapping] = $this->writableMapping($contact);
        if ($target['kind'] !== 'local' || $target['archived_at'] !== null) {
            throw new ContactConflictException('Bitte ein aktives lokales Kontaktbuch als Ziel wählen.');
        }
        $bookId = (string) $book['id'];
        $targetId = (string) $target['id'];
        return $this->locked($bookId, function () use ($contact, $contactId, $book, $bookId, $mapping, $targetId, $userId): ?string {
            $this->assertUnchanged($contact, $mapping);
            [$options, $bookUrl] = $this->session($book, $contactId);
            // 1. Ziel: lokale Übernahme (Zuordnung entfernt, gleiche Kontakt-ID).
            $this->transaction(function () use ($contactId, $bookId, $targetId, $userId): void {
                $now = Clock::now();
                $this->pdo->prepare('DELETE FROM contact_remote WHERE contact_id = :id')->execute(['id' => $contactId]);
                $this->contacts->moveContact($contactId, $targetId, $now);
                $this->contacts->insertEvent(Uuid::v4(), $contactId, $targetId, 'moved_book', ['from' => $bookId, 'to' => $targetId, 'source' => 'carddav', 'remote' => 'delete'], $userId, $now);
            });
            // 2. Quelle: Löschung auf dem Server.
            $url = (new CardDavSyncClient($this->http))->url($bookUrl, (string) $mapping['href']);
            try {
                $response = $this->http->request('DELETE', $url, $options + ['followRedirects' => false], ['If-Match' => (string) $mapping['etag']]);
            } catch (WebDavException $exception) {
                if (self::unclear($exception)) {
                    return $this->unclearTakeOver($contact, $contactId, $bookId, $targetId, $bookUrl, (string) $mapping['href'], $options, $userId);
                }
                $this->restoreMapping($contactId, $bookId, $mapping, $userId);
                throw new ContactRemoteException('unreachable', $exception->getMessage() . ' Es wurde nichts geändert.', $contactId);
            }
            if (in_array($response->status, [502, 504], true)) {
                return $this->unclearTakeOver($contact, $contactId, $bookId, $targetId, $bookUrl, (string) $mapping['href'], $options, $userId);
            }
            if ($response->ok() || in_array($response->status, [404, 410], true)) {
                return null;
            }
            $this->restoreMapping($contactId, $bookId, $mapping, $userId);
            if ($response->status === 412) {
                $this->refreshQuietly($contactId, $userId);
            }
            throw self::failure($response, $contactId, 'Es wurde nichts geändert');
        });
    }

    /**
     * Lokal → CardDAV: Kontakt auf dem Server anlegen (If-None-Match), erst danach Buch und Zuordnung
     * umstellen. ID, Rollen, Beziehungen und Dokumente bleiben. Scheitert die lokale Umstellung, wird
     * die neue Serverressource wieder entfernt (bestmöglich).
     *
     * @param array<string,mixed> $contact
     * @param array<string,mixed> $target externes Buch
     */
    public function publish(array $contact, array $target, ?string $userId): void
    {
        $this->assertWritable($target);
        $contactId = (string) $contact['id'];
        $source = (string) $contact['book_id'];
        $card = VCardDocument::parse((string) $contact['vcard']);
        $version = (string) ($target['vcard_version'] ?? '');
        if ($version === '3.0' && $card->version() !== '3.0') {
            // Das Zielbuch kennt nur vCard 3.0 (Konzept 5.2: Umwandlung nur beim ausdrücklichen Verschieben).
            $card = $card->convertedTo('3.0');
        }
        ContactService::row($card);
        $targetId = (string) $target['id'];
        $this->locked($targetId, function () use ($contact, $contactId, $source, $target, $targetId, $card, $userId): void {
            $fresh = $this->contacts->find($contactId);
            if ($fresh === null || (int) $fresh['version'] !== (int) $contact['version'] || $fresh['book_id'] !== $source) {
                throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
            }
            if ($this->contactByUid($targetId, $card->uid()) !== null) {
                throw new ContactConflictException('Im Zielbuch gibt es bereits einen Kontakt mit derselben UID.');
            }
            [$href, $stored] = $this->put($target, $contactId, $card);
            try {
                $this->transaction(function () use ($contactId, $source, $targetId, $href, $stored, $userId): void {
                    $now = Clock::now();
                    $this->contacts->moveContact($contactId, $targetId, $now);
                    $this->insertMapping($contactId, $targetId, $href, '', '', $now, '');
                    $this->store($contactId, $targetId, $href, $stored, $userId, 'moved_book', ['from' => $source, 'to' => $targetId, 'remote' => 'created']);
                });
            } catch (Throwable $exception) {
                // Lokale Umstellung gescheitert: neue Serverressource wieder entfernen (keine Dublette).
                try {
                    [$options] = $this->session($target, $contactId);
                    $this->http->request('DELETE', (new CardDavSyncClient($this->http))->url((string) $target['remote_url'], $href), $options + ['followRedirects' => false],
                        $stored['etag'] !== '' ? ['If-Match' => $stored['etag']] : []);
                } catch (Throwable) {
                    error_log('Calight CardDAV: neue Ressource nach gescheiterter Umstellung nicht entfernt (Kontakt ' . $contactId . ').');
                }
                throw $exception;
            }
        });
    }

    /**
     * Serverstand eines Kontakts laden (Konfliktauflösung, unklares Ergebnis).
     *
     * @return string updated|unchanged|restored|missing|removed|failed
     */
    public function refresh(string $contactId, ?string $userId): string
    {
        return $this->sync->refreshContact($contactId, $userId);
    }

    // ---------------------------------------------------------------------

    /**
     * PUT einer neuen Ressource mit If-None-Match: *; bei 412 wird eine vorhandene Ressource mit
     * gleicher UID übernommen (frühere, im Ergebnis unklare Anlage), sonst abgelehnt.
     *
     * @param array<string,mixed> $book
     * @return array{0:string,1:array{etag:string,data:string,verified:bool}} [href, gespeicherte Fassung]
     */
    private function put(array $book, string $contactId, VCardDocument $card): array
    {
        [$options, $bookUrl] = $this->session($book, null);
        $client = new CardDavSyncClient($this->http);
        $url = rtrim($bookUrl, '/') . '/' . rawurlencode($contactId) . '.vcf';
        $href = $client->member($bookUrl, $url) ?? throw new ContactConflictException('Die Adresse des Kontaktbuchs ist ungültig.');
        $raw = $card->serialize();
        try {
            $response = $this->http->request('PUT', $url, $options + ['followRedirects' => false], ['If-None-Match' => '*', 'Content-Type' => self::CONTENT_TYPE], $raw);
        } catch (WebDavException $exception) {
            throw self::unclear($exception)
                ? new ContactRemoteException('unknown', 'Ob der Kontakt auf dem Server angelegt wurde, ist unklar (' . $exception->getMessage() . '). '
                    . 'Bitte erneut speichern: Calight prüft dabei den Server und legt den Kontakt nicht doppelt an.')
                : new ContactRemoteException('unreachable', $exception->getMessage() . ' Der Kontakt wurde nicht angelegt; Ihre Eingaben bleiben erhalten.');
        }
        if ($response->status === 412) {
            $existing = $this->fetchQuietly($bookUrl, $href, $options);
            $uid = null;
            try {
                $uid = $existing === null ? null : VCardDocument::parse($existing['data'])->uid();
            } catch (ContactValidationException) {
            }
            if ($existing === null || $uid !== $card->uid()) {
                throw new ContactRemoteException('failed', 'Auf dem Server gibt es unter dieser Adresse bereits einen anderen Kontakt. Es wurde nichts angelegt.');
            }
            return [$href, $existing + ['verified' => true]];
        }
        if (in_array($response->status, [502, 504], true)) {
            throw new ContactRemoteException('unknown', 'Ob der Kontakt auf dem Server angelegt wurde, ist unklar (Antwort ' . $response->status . '). '
                . 'Bitte erneut speichern: Calight prüft dabei den Server und legt den Kontakt nicht doppelt an.');
        }
        if (!$response->ok()) {
            throw self::failure($response, null, 'Der Kontakt wurde nicht angelegt');
        }
        $location = $response->header('location');
        if ($location !== '') {
            $href = $client->member($bookUrl, $location) ?? $href;
        }
        return [$href, $this->storedAfterWrite($bookUrl, $href, $options, $raw, $response)];
    }

    /**
     * Schreibende Anfrage für einen bestehenden Kontakt. Unklare Ergebnisse markieren die
     * Zuordnung; nicht gesendete Anfragen (Verbindung abgelehnt, DNS, TLS) ändern nichts.
     *
     * @param array<string,mixed> $options
     * @param array<string,string> $headers
     */
    private function send(string $method, string $url, array $options, array $headers, string $body, string $contactId, string $bookId, ?string $userId): WebDavResponse
    {
        try {
            $response = $this->http->request($method, $url, $options + ['followRedirects' => false], $headers, $body);
        } catch (WebDavException $exception) {
            if (self::unclear($exception)) {
                $this->markUnclear($contactId, $bookId, $userId);
                throw new ContactRemoteException('unknown', 'Ob die Änderung auf dem Server angekommen ist, ist unklar (' . $exception->getMessage() . '). '
                    . 'Bitte den aktuellen Serverstand laden und danach erneut bearbeiten.', $contactId);
            }
            throw new ContactRemoteException('unreachable', $exception->getMessage() . ' Es wurde nichts geändert; Ihre Eingaben bleiben erhalten.', $contactId);
        }
        if (in_array($response->status, [502, 504], true)) {
            $this->markUnclear($contactId, $bookId, $userId);
            throw new ContactRemoteException('unknown', 'Ob die Änderung auf dem Server angekommen ist, ist unklar (Antwort ' . $response->status . '). '
                . 'Bitte den aktuellen Serverstand laden und danach erneut bearbeiten.', $contactId);
        }
        return $response;
    }

    /** Erfolgsprüfung für Ändern/Löschen; 412 lädt den Serverstand und meldet einen Konflikt. */
    private function assertWritten(WebDavResponse $response, string $contactId, ?string $userId, string $nothing): void
    {
        if ($response->ok()) {
            return;
        }
        if ($response->status === 412) {
            $this->refreshQuietly($contactId, $userId);
            throw new ContactRemoteException('changed', 'Der Kontakt wurde inzwischen auf dem Server geändert (z. B. in Thunderbird, auf einem Smartphone oder von einem anderen Benutzer). '
                . $nothing . '; der aktuelle Serverstand wurde geladen. Bitte die Änderung erneut vornehmen.', $contactId);
        }
        if (in_array($response->status, [404, 410], true)) {
            $this->refreshQuietly($contactId, $userId);
            throw new ContactRemoteException('missing', 'Der Kontakt ist auf dem Server nicht mehr vorhanden. ' . $nothing . '.', $contactId);
        }
        throw self::failure($response, $contactId, $nothing);
    }

    /** Verständliche Meldung je Status (ohne Server-URL, ohne Zugangsdaten). */
    private static function failure(WebDavResponse $response, ?string $contactId, string $nothing): ContactRemoteException
    {
        $status = $response->status;
        return match (true) {
            $status === 412 => new ContactRemoteException('changed', 'Der Kontakt wurde inzwischen auf dem Server geändert. ' . $nothing . '.', $contactId),
            $status >= 300 && $status < 400 => new ContactRemoteException('failed', 'Der Server leitet die Anfrage an eine andere Adresse weiter (' . $status . '). ' . $nothing . '. Bitte die Verbindung prüfen.', $contactId),
            $status === 401 => new ContactRemoteException('denied', 'Anmeldung am CardDAV-Server abgelehnt (401). ' . $nothing . '. Bitte die Zugangsdaten der Verbindung prüfen.', $contactId),
            $status === 403 => new ContactRemoteException('denied', 'Der CardDAV-Server erlaubt diese Änderung nicht (403). ' . $nothing . '.', $contactId),
            in_array($status, [404, 410], true) => new ContactRemoteException('missing', 'Die Adresse ist auf dem Server nicht vorhanden (' . $status . '). ' . $nothing . '.', $contactId),
            in_array($status, [413, 507], true) => new ContactRemoteException('failed', 'Der Kontakt ist für den Server zu groß oder der Speicherplatz ist erschöpft (' . $status . '). ' . $nothing . '.', $contactId),
            in_array($status, [400, 409, 415, 422], true) => new ContactRemoteException('failed', 'Der Server hat die Kontaktdaten abgelehnt (' . $status . '). ' . $nothing . '.', $contactId),
            $status >= 500 => new ContactRemoteException('failed', 'Der Server meldet einen Fehler (' . $status . '). ' . $nothing . '.', $contactId),
            default => new ContactRemoteException('failed', 'Unerwartete Antwort des Servers (' . $status . '). ' . $nothing . '.', $contactId),
        };
    }

    /** Fehler nach möglichem Senden: Zeitüberschreitung, Abbruch während der Übertragung, übergroße Antwort. */
    private static function unclear(WebDavException $exception): bool
    {
        return in_array($exception->kind, ['timeout', 'interrupted', 'too_large'], true);
    }

    /**
     * Tatsächlich gespeicherte Fassung nach erfolgreichem Schreiben. Ist sie nicht abrufbar, gilt
     * die gesendete Fassung mit dem ETag der Antwort; ohne ETag bleibt der Stand unbestätigt.
     *
     * @param array<string,mixed> $options
     * @return array{etag:string,data:string,verified:bool}
     */
    private function storedAfterWrite(string $bookUrl, string $href, array $options, string $sent, WebDavResponse $response): array
    {
        $fetched = $this->fetchQuietly($bookUrl, $href, $options);
        if ($fetched !== null && $fetched['etag'] !== '') {
            return $fetched + ['verified' => true];
        }
        $etag = trim($response->header('etag'));
        // Schwache ETags taugen nicht für If-Match; dann bleibt der Stand unbestätigt.
        $etag = str_starts_with($etag, 'W/') ? '' : $etag;
        return ['etag' => $etag, 'data' => $fetched['data'] ?? $sent, 'verified' => $etag !== ''];
    }

    /**
     * @param array<string,mixed> $options
     * @return array{etag:string,data:string}|null
     */
    private function fetchQuietly(string $bookUrl, string $href, array $options): ?array
    {
        try {
            $result = (new CardDavSyncClient($this->http))->fetch($bookUrl, [$href], $options);
            return $result['cards'][$href] ?? null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Gespeicherte Fassung lesen; ist sie unbrauchbar, wird die gesendete Fassung behalten und
     * der Stand als unklar markiert (nächster Abgleich lädt die Serverfassung).
     *
     * @param array{etag:string,data:string,verified:bool} $stored
     * @return array{0:VCardDocument,1:string} [vCard, Prüfhinweis]
     */
    private function storedCard(array $stored): array
    {
        try {
            $card = VCardDocument::parse($stored['data']);
            if ($card->problems() === []) {
                return [$card, $stored['verified'] ? '' : self::UNCLEAR_ISSUE];
            }
        } catch (ContactValidationException) {
        }
        throw new ContactRemoteException('unknown', 'Der Server hat den Kontakt gespeichert, liefert ihn aber in einer nicht lesbaren Form zurück. '
            . 'Bitte das Kontaktbuch aktualisieren.');
    }

    /**
     * Cache und Zuordnung auf die gespeicherte Serverfassung setzen (in der Transaktion des Aufrufers).
     *
     * @param array{etag:string,data:string,verified:bool} $stored
     * @param array<string,mixed> $details
     */
    private function store(string $contactId, string $bookId, string $href, array $stored, ?string $userId, string $event, array $details): void
    {
        [$card, $issue] = $this->storedCard($stored);
        $current = $this->contacts->find($contactId) ?? throw new ContactConflictException('Kontakt wurde nicht gefunden.');
        $raw = $stored['data'];
        $now = Clock::now();
        if (!$this->contacts->update($contactId, (int) $current['version'], $card->index() + ['vcard' => $raw, 'vcard_sha256' => VCardDocument::sha256($raw), 'updated_at' => $now])) {
            throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
        $this->pdo->prepare('UPDATE contact_remote SET href = :href, etag = :etag, raw_sha256 = :sha, last_seen_at = :now, issue = :issue WHERE contact_id = :id')
            ->execute(['href' => $href, 'etag' => $issue === '' ? $stored['etag'] : '', 'sha' => hash('sha256', $raw), 'now' => $now, 'issue' => $issue, 'id' => $contactId]);
        $this->contacts->insertEvent(Uuid::v4(), $contactId, $bookId, $event, ['source' => 'calight', 'remote' => 'carddav'] + $details, $userId, $now);
        $this->photos->refresh($contactId, $card);
    }

    /**
     * Buch und Zuordnung eines externen Kontakts, sofern geschrieben werden darf.
     *
     * @param array<string,mixed> $contact
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    private function writableMapping(array $contact): array
    {
        $book = $this->contacts->book((string) $contact['book_id']) ?? throw new ContactValidationException(['Kontaktbuch wurde nicht gefunden.']);
        $this->assertWritable($book);
        if ($contact['status'] === 'source_missing') {
            throw new ContactConflictException('Die externe Kontaktquelle ist nicht mehr verfügbar. Der Kontakt ist schreibgeschützt.');
        }
        $mapping = $this->mapping((string) $contact['id']) ?? throw new ContactConflictException('Der Kontakt hat keine Zuordnung zu einem CardDAV-Server.');
        if ((string) $mapping['etag'] === '') {
            throw new ContactRemoteException('reload', 'Der aktuelle Serverstand dieses Kontakts ist nicht bekannt. Bitte zuerst „Serverstand laden“ und danach erneut bearbeiten.', (string) $contact['id']);
        }
        return [$book, $mapping];
    }

    /** @param array<string,mixed> $book */
    private function assertWritable(array $book): void
    {
        if ($book['kind'] !== 'carddav') {
            throw new ContactConflictException('Das Kontaktbuch ist kein externes CardDAV-Buch.');
        }
        $blocker = $this->sync->writeBlocker($book);
        if ($blocker !== null) {
            throw new ContactConflictException('Das Kontaktbuch ist derzeit schreibgeschützt: ' . $blocker);
        }
    }

    /**
     * Unter der Buchsperre erneut prüfen, dass niemand den Kontakt seit dem Laden geändert hat.
     *
     * @param array<string,mixed> $contact
     * @param array<string,mixed> $mapping
     */
    private function assertUnchanged(array $contact, array $mapping): void
    {
        $fresh = $this->contacts->find((string) $contact['id']);
        $freshMapping = $this->mapping((string) $contact['id']);
        if ($fresh === null || (int) $fresh['version'] !== (int) $contact['version'] || $freshMapping === null || $freshMapping['etag'] !== $mapping['etag']) {
            throw new ContactConflictException('Der Kontakt wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
    }

    /**
     * @param array<string,mixed> $book
     * @return array{0:array<string,mixed>,1:string} [Anfrageoptionen, Buch-URL]
     */
    private function session(array $book, ?string $contactId): array
    {
        $connection = $this->sync->connectionRow((string) $book['connection_id']);
        try {
            return [$this->sync->requestOptions($connection), (string) $book['remote_url']];
        } catch (SecretKeyException $exception) {
            throw new ContactRemoteException('unreachable', 'Zugangsdaten nicht lesbar: ' . $exception->getMessage() . ' Es wurde nichts geändert.', $contactId);
        }
    }

    /**
     * Unklarer Ausgang der Löschung nach einer Übernahme: Der Serverstand wird lesend geprüft (keine
     * Wiederholung der Löschung). Ist die Ressource weg, ist alles erledigt. Sonst merkt Calight sie
     * vor (carddav_tombstones), damit der nächste Abgleich keine Dublette anlegt, und meldet es.
     *
     * @param array<string,mixed> $contact
     * @param array<string,mixed> $options
     */
    private function unclearTakeOver(array $contact, string $contactId, string $bookId, string $targetId, string $bookUrl, string $href, array $options, ?string $userId): ?string
    {
        if ($this->probe($bookUrl, $href, $options) === 'gone') {
            return null;
        }
        $now = Clock::now();
        $this->pdo->prepare('INSERT OR REPLACE INTO carddav_tombstones (book_id, href, uid, contact_id, created_at) VALUES (:book, :href, :uid, :contact, :now)')
            ->execute(['book' => $bookId, 'href' => $href, 'uid' => (string) ($contact['uid'] ?? ''), 'contact' => $contactId, 'now' => $now]);
        $this->contacts->insertEvent(Uuid::v4(), $contactId, $targetId, 'needs_review', ['reason' => 'Löschung auf dem CardDAV-Server unklar'], $userId, $now);
        return 'Der Kontakt ist jetzt im lokalen Kontaktbuch. Ob er auf dem Server gelöscht wurde, ist unklar. '
            . 'Calight legt ihn beim nächsten Abgleich nicht erneut an und meldet ihn dort zur Prüfung; bitte bei Bedarf auf dem Server löschen.';
    }

    /**
     * Lesende Prüfung einer Ressource: gone (sicher nicht vorhanden), present oder unknown.
     *
     * @param array<string,mixed> $options
     */
    private function probe(string $bookUrl, string $href, array $options): string
    {
        try {
            $result = (new CardDavSyncClient($this->http))->fetch($bookUrl, [$href], $options);
        } catch (Throwable) {
            return 'unknown';
        }
        if (isset($result['cards'][$href])) {
            return 'present';
        }
        return in_array($href, $result['missing'], true) ? 'gone' : 'unknown';
    }

    private function markUnclear(string $contactId, string $bookId, ?string $userId): void
    {
        $this->pdo->prepare('UPDATE contact_remote SET etag = :etag, issue = :issue WHERE contact_id = :id')
            ->execute(['etag' => '', 'issue' => self::UNCLEAR_ISSUE, 'id' => $contactId]);
        $this->contacts->insertEvent(Uuid::v4(), $contactId, $bookId, 'needs_review', ['reason' => 'Speicherergebnis auf dem CardDAV-Server unklar'], $userId, Clock::now());
    }

    private function refreshQuietly(string $contactId, ?string $userId): void
    {
        try {
            $this->sync->refreshContact($contactId, $userId, true);
        } catch (Throwable) {
            // Der nächste Abgleich lädt den Serverstand.
        }
    }

    /** @param array<string,mixed> $mapping */
    private function restoreMapping(string $contactId, string $bookId, array $mapping, ?string $userId): void
    {
        $this->transaction(function () use ($contactId, $bookId, $mapping, $userId): void {
            $now = Clock::now();
            $this->contacts->moveContact($contactId, $bookId, $now);
            $this->insertMapping($contactId, $bookId, (string) $mapping['href'], (string) $mapping['etag'], (string) $mapping['raw_sha256'], $now, (string) $mapping['issue']);
            $this->contacts->insertEvent(Uuid::v4(), $contactId, $bookId, 'moved_book', ['to' => $bookId, 'source' => 'carddav', 'reverted' => true], $userId, $now);
        });
    }

    private function insertMapping(string $contactId, string $bookId, string $href, string $etag, string $sha, string $now, string $issue): void
    {
        $this->pdo->prepare('INSERT INTO contact_remote (contact_id, book_id, href, etag, raw_sha256, last_seen_at, issue) VALUES (:id, :book, :href, :etag, :sha, :now, :issue)')
            ->execute(['id' => $contactId, 'book' => $bookId, 'href' => $href, 'etag' => $etag, 'sha' => $sha, 'now' => $now, 'issue' => $issue]);
    }

    /** @return array<string,mixed>|null */
    private function mapping(string $contactId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM contact_remote WHERE contact_id = :id');
        $statement->execute(['id' => $contactId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private function contactByUid(string $bookId, string $uid): ?array
    {
        $statement = $this->pdo->prepare('SELECT id FROM contacts WHERE book_id = :book AND uid = :uid');
        $statement->execute(['book' => $bookId, 'uid' => $uid]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Arbeit unter der Buchsperre; nie innerhalb einer offenen Datenbanktransaktion.
     *
     * @template T
     * @param callable():T $operation
     * @return T
     */
    private function locked(string $bookId, callable $operation): mixed
    {
        if ($this->pdo->inTransaction()) {
            throw new \LogicException('CardDAV-Schreibvorgänge laufen nie innerhalb einer Datenbanktransaktion.');
        }
        if (!$this->sync->lockForWrite($bookId)) {
            throw new ContactConflictException(self::BUSY);
        }
        try {
            return $operation();
        } finally {
            $this->sync->unlockWrite($bookId);
        }
    }

    private function transaction(callable $operation): void
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $operation();
            $this->pdo->exec('COMMIT');
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }
            throw $exception;
        }
    }
}
