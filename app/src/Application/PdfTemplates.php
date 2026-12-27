<?php

declare(strict_types=1);

namespace App\Application;

use InvalidArgumentException;

/**
 * PDF-Seitenvorlagen „Klassisch“ und „Kompakt“ (Phase 5.7.1).
 *
 * Eine Stelle für Dokumentarten, Standardvorlagen, die Auswahl aus den Dokumenteinstellungen
 * (`pdfTemplates`) und die einmalige Auswahl beim Export. Die einmalige Auswahl verändert keine
 * Einstellungen. Archivierte Originale werden davon nie berührt (siehe Dienste).
 */
final class PdfTemplates
{
    public const CLASSIC = 'classic';
    public const COMPACT = 'compact';
    public const LABELS = [self::CLASSIC => 'Klassisch', self::COMPACT => 'Kompakt'];

    /**
     * Vorhandene Dokumentarten in Anzeigereihenfolge. `footer`: full = Unternehmens-, Steuer- und
     * Bankangaben; contact = nur Unternehmen und Kontakt (technische Nachweise).
     */
    public const TYPES = [
        'offer' => ['label' => 'Angebot', 'default' => self::CLASSIC, 'footer' => 'full', 'module' => null],
        'change_order' => ['label' => 'Nachtrag', 'default' => self::CLASSIC, 'footer' => 'full', 'module' => null],
        'measurement_proof' => ['label' => 'Aufmaßnachweis', 'default' => self::COMPACT, 'footer' => 'contact', 'module' => null],
        'measurement_priced' => ['label' => 'Bewertetes Aufmaß', 'default' => self::COMPACT, 'footer' => 'contact', 'module' => null],
        'measurement_summary' => ['label' => 'Gesamtaufmaß', 'default' => self::COMPACT, 'footer' => 'contact', 'module' => null],
        'work_report' => ['label' => 'Rapport', 'default' => self::COMPACT, 'footer' => 'contact', 'module' => 'work_tracking'],
        'daily_report' => ['label' => 'Tagesbericht', 'default' => self::COMPACT, 'footer' => 'contact', 'module' => 'work_tracking'],
        'purchase_order' => ['label' => 'Bestellung', 'default' => self::CLASSIC, 'footer' => 'full', 'module' => 'procurement'],
        'time_statement' => ['label' => 'Stundennachweis', 'default' => self::COMPACT, 'footer' => 'contact', 'module' => 'work_tracking'],
        'service_statement' => ['label' => 'Leistungsaufstellung', 'default' => self::COMPACT, 'footer' => 'contact', 'module' => 'billing'],
        // Phase 5.7.3: eigene Rechnungen (optional); Pflichtangaben in Kopf und Fuß werden nie ausgeblendet.
        'invoice' => ['label' => 'Rechnung', 'default' => self::CLASSIC, 'footer' => 'full', 'module' => 'invoicing'],
        'invoice_correction' => ['label' => 'Rechnungskorrektur', 'default' => self::CLASSIC, 'footer' => 'full', 'module' => 'invoicing'],
    ];

    /** Konzeptionell vorgesehen, noch ohne Oberfläche. */
    public const PLANNED = [
        'order_confirmation' => ['label' => 'Auftragsbestätigung', 'default' => self::CLASSIC, 'footer' => 'full'],
    ];

    /**
     * Wirksame Vorlage: einmalige Auswahl, sonst Einstellung, sonst Standard der Dokumentart.
     *
     * @param array<string,mixed> $settings Dokumenteinstellungen
     */
    public static function resolve(array $settings, string $type, ?string $requested = null): string
    {
        if ($requested !== null && isset(self::LABELS[$requested])) {
            return $requested;
        }
        $configured = is_array($settings['pdfTemplates'] ?? null) ? ($settings['pdfTemplates'][$type] ?? null) : null;
        if (is_string($configured) && isset(self::LABELS[$configured])) {
            return $configured;
        }
        return self::TYPES[$type]['default'] ?? self::PLANNED[$type]['default'] ?? self::COMPACT;
    }

    /** Fußzeilenumfang der Dokumentart (full|contact). */
    public static function footer(string $type): string
    {
        return self::TYPES[$type]['footer'] ?? self::PLANNED[$type]['footer'] ?? 'full';
    }

    /** Einmalige Auswahl aus der Anfrage (`?layout=classic|compact`); leer oder unbekannt = Standard. */
    public static function requested(mixed $value): ?string
    {
        return is_string($value) && isset(self::LABELS[$value]) ? $value : null;
    }

    /**
     * Standardvorlagen aller vorhandenen Dokumentarten (für Einstellungen und Oberfläche).
     *
     * @param array<string,mixed> $settings
     * @return array<string,string>
     */
    public static function configured(array $settings): array
    {
        $result = [];
        foreach (array_keys(self::TYPES) as $type) {
            $result[$type] = self::resolve($settings, $type);
        }
        return $result;
    }

    /**
     * Prüft die gespeicherte Auswahl; unbekannte Dokumentarten oder Vorlagen werden abgewiesen.
     *
     * @return array<string,string>
     */
    public static function validate(mixed $input): array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (!is_array($input)) {
            throw new InvalidArgumentException('Die Auswahl der PDF-Vorlagen ist ungültig.');
        }
        $result = [];
        foreach ($input as $type => $template) {
            if (!isset(self::TYPES[$type])) {
                throw new InvalidArgumentException('Unbekannte Dokumentart für die PDF-Vorlage.');
            }
            if (!is_string($template) || !isset(self::LABELS[$template])) {
                throw new InvalidArgumentException('Die gewählte PDF-Vorlage ist nicht verfügbar.');
            }
            $result[$type] = $template;
        }
        return $result;
    }

    /** Dateiname einer einmaligen Ausgabe in abweichender Vorlage (Original bleibt unverändert). */
    public static function variantFileName(string $fileName, string $template): string
    {
        $suffix = '_' . self::LABELS[$template];
        return str_ends_with($fileName, '.pdf') ? substr($fileName, 0, -4) . $suffix . '.pdf' : $fileName . $suffix;
    }
}
