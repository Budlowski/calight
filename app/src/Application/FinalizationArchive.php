<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Order\OrderValidationException;
use Throwable;

/**
 * Archivierung beim Festschreiben (PDF-001, Phase 5.9.4).
 *
 * Verbindliche Dokumente (Aufmaß, bewertetes Aufmaß, Rapport mit Bestätigungsstand, Leistungsaufstellung)
 * werden innerhalb der Transaktion des Statuswechsels mit dem dann gültigen Datenbestand (Unternehmensdaten,
 * Logo, Vorlage, Anschriften, Texte, Mengen, Preise, Nachweise) erzeugt und abgelegt. Schlägt das Erzeugen
 * oder Ablegen fehl, wird der Statuswechsel zurückgerollt und bereits geschriebene Dateien werden entfernt:
 * Es gibt keine gemeldete Festschreibung ohne ihr Original.
 *
 * Die Dokumentdienste melden ihre Originale mit register() an (Bootstrap). Jedes Original hat denselben
 * Prüfwert (Stand) wie beim Abruf; der Abruf liefert danach genau diese Datei. Ein bereits archivierter Stand
 * wird nie ersetzt. Ohne angemeldeten Dienst (z. B. direkt aufgebaute Dienste) bleibt es beim bisherigen
 * Verhalten: Archivierung beim ersten Abruf.
 */
final class FinalizationArchive
{
    /**
     * Kennzeichnung eines Altbestands (PDF-001): Ist ein festgeschriebener Stand beim ersten Abruf noch nicht archiviert,
     * entstand er vor der Archivierung beim Festschreiben. Das dann erzeugte Dokument trägt sichtbar „NACHERZEUGT“
     * statt sich als historisches Original auszugeben (nur mit aktiver Archivierung, siehe Bootstrap).
     */
    public const LATE_MARK = 'NACHERZEUGT';

    /** @var array<string,callable(string,array<string,mixed>):list<array{state:string,fileName:string,render:callable():string}>> */
    private array $sources = [];

    /** @var list<string> in der laufenden Transaktion abgelegte Dateien */
    private array $pending = [];

    public function __construct(private readonly DocumentArchive $archive)
    {
    }

    /**
     * @param string $type document_type der Archivzeile (measurement, work_report, billing)
     * @param callable(string,array<string,mixed>):list<array{state:string,fileName:string,render:callable():string}> $originals
     */
    public function register(string $type, callable $originals): void
    {
        $this->sources[$type] = $originals;
    }

    /**
     * Originale eines Vorgangs innerhalb der laufenden Transaktion ablegen. Der Aufrufer ruft danach
     * settle() mit dem Ergebnis seiner Transaktion auf.
     *
     * @param array<string,mixed> $actor
     */
    public function archive(string $type, string $entityId, array $actor): void
    {
        $source = $this->sources[$type] ?? null;
        if ($source === null) {
            return;
        }
        try {
            foreach ($source($entityId, $actor) as $document) {
                if ($this->archive->exists($type, $entityId, $document['state'])) {
                    continue;
                }
                $pdf = ($document['render'])();
                if ($pdf === '' || !str_starts_with($pdf, '%PDF')) {
                    throw new \RuntimeException('Das erzeugte Dokument ist kein PDF.');
                }
                $stored = $this->archive->storeWithin($type, $entityId, $document['state'], $document['fileName'], $pdf, (string) ($actor['id'] ?? ''),
                    DocumentArchive::FOLDERS[$type]);
                $this->pending[] = $stored['path'];
            }
        } catch (OrderValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Technische Ursache nur ins Protokoll (ohne Inhalte), dem Benutzer eine verständliche Meldung.
            error_log('Calight: Archivierung beim Festschreiben fehlgeschlagen (' . $type . ' ' . $entityId . '): ' . $exception->getMessage());
            throw new OrderValidationException(['Das Originaldokument konnte nicht erzeugt oder gespeichert werden (z. B. kein Speicherplatz oder keine Schreibberechtigung). '
                . 'Der Vorgang wurde nicht festgeschrieben; bitte später erneut versuchen oder den Administrator informieren.']);
        }
    }

    /** Nach Commit (true) bzw. Rollback (false): abgelegte Dateien behalten bzw. entfernen. */
    public function settle(bool $committed): void
    {
        if (!$committed) {
            foreach ($this->pending as $path) {
                $this->archive->discardStored($path);
            }
        }
        $this->pending = [];
    }
}
