<?php

declare(strict_types=1);

namespace App\Domain\Document;

/**
 * Integritätsprüfung archivierter Originale (Phase 5.7.5).
 *
 * Verglichen wird die SHA-256-Prüfsumme der vollständigen Dateibytes mit der bei der Archivierung gespeicherten
 * Referenzprüfsumme (PHP-Standardfunktionen hash()/hash_file()). Das ist eine Integritätskontrolle, keine
 * digitale Signatur: Sie belegt weder Urheber noch Erstellungszeitpunkt. Die Prüfung verändert nie Dateien
 * oder Referenzwerte; eine Abweichung wird ohne Inhalte und ohne Pfade protokolliert.
 */
final class DocumentIntegrity
{
    public const VERIFIED = 'verified';
    public const NO_REFERENCE = 'no_reference';
    public const MISSING = 'missing';
    public const MISMATCH = 'mismatch';
    public const ERROR = 'error';

    public const LABELS = [
        self::VERIFIED => 'Integrität bestätigt',
        self::NO_REFERENCE => 'Ohne Referenzprüfsumme',
        self::MISSING => 'Datei nicht gefunden',
        self::MISMATCH => 'Abweichende Prüfsumme',
        self::ERROR => 'Technischer Prüffehler',
    ];

    /** @var (\Closure(string):void)|null Abweichender Protokollempfänger (Tests); sonst Server-Log. */
    public static ?\Closure $logger = null;

    /** Prüft eine Datei speicherschonend (blockweise), ohne sie zu verändern. */
    public static function check(string $path, ?string $reference): string
    {
        if (!is_file($path)) {
            return self::MISSING;
        }
        if (!self::validReference($reference)) {
            return self::NO_REFERENCE;
        }
        $actual = @hash_file('sha256', $path);
        if ($actual === false) {
            return self::ERROR;
        }
        return hash_equals(strtolower((string) $reference), $actual) ? self::VERIFIED : self::MISMATCH;
    }

    /**
     * Liest ein archiviertes Original und prüft dabei seine Integrität (ein Dateizugriff). Ein abweichendes,
     * fehlendes oder unlesbares Original wird nie ausgegeben. Ohne Referenzprüfsumme (Altbestand) wird die Datei
     * ausgegeben, aber nicht als geprüft behandelt.
     *
     * @param string $reference Archivbezug für das Protokoll, z. B. „generated_documents:<id>“ (keine Inhalte)
     */
    public static function read(string $path, ?string $expected, string $reference): string
    {
        if (!is_file($path)) {
            self::log(self::MISSING, $reference);
            throw new DocumentIntegrityException(self::MISSING);
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            self::log(self::ERROR, $reference);
            throw new DocumentIntegrityException(self::ERROR);
        }
        if (self::validReference($expected) && !hash_equals(strtolower((string) $expected), hash('sha256', $contents))) {
            self::log(self::MISMATCH, $reference);
            throw new DocumentIntegrityException(self::MISMATCH);
        }
        return $contents;
    }

    public static function validReference(?string $reference): bool
    {
        return $reference !== null && preg_match('/^[a-f0-9]{64}$/Di', $reference) === 1;
    }

    /** Nachvollziehbares Protokoll im Server-Log (Art der Auffälligkeit und Archivbezug). */
    private static function log(string $status, string $reference): void
    {
        $message = 'Calight Dokumentintegrität: ' . self::LABELS[$status] . ' (' . $reference . ')';
        self::$logger !== null ? (self::$logger)($message) : error_log($message);
    }
}
