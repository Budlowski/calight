<?php

declare(strict_types=1);

namespace App\Domain\Document;

use RuntimeException;

/**
 * Ein archiviertes Original kann nicht als unverändertes Original ausgegeben werden (Phase 5.7.5):
 * Datei fehlt, Prüfsumme weicht ab oder die Prüfung war technisch nicht möglich. Die Meldung enthält
 * keine Dokumentinhalte und keine Speicherpfade.
 */
final class DocumentIntegrityException extends RuntimeException
{
    public function __construct(public readonly string $status)
    {
        parent::__construct(match ($status) {
            DocumentIntegrity::MISMATCH => 'Dokumentintegrität verletzt. Die archivierte Datei stimmt nicht mit der ursprünglich gespeicherten Prüfsumme überein. '
                . 'Das Dokument wird deshalb nicht als Original ausgegeben. Bitte die Administration informieren.',
            DocumentIntegrity::MISSING => 'Das archivierte Original wurde nicht gefunden. Bitte die Administration informieren; die Datei kann aus einer Sicherung wiederhergestellt werden.',
            default => 'Das archivierte Original konnte technisch nicht geprüft werden. Bitte später erneut versuchen oder die Administration informieren.',
        });
    }

    /** HTTP-Status: abweichend 409, nicht auffindbar 404, technischer Fehler 500. */
    public function httpStatus(): int
    {
        return match ($this->status) {
            DocumentIntegrity::MISMATCH => 409,
            DocumentIntegrity::MISSING => 404,
            default => 500,
        };
    }
}
