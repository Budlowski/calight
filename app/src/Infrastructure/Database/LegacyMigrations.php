<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

/**
 * Entwicklungsmigrationen vor Calight 1.0.0 (Git-Stand f1efcb8, docs/migrations.md).
 *
 * Seit der Konsolidierung ersetzt `0001_initial` diese 85 Migrationen. Die Liste dient nur dazu,
 * bestehende Entwicklungsdatenbanken und ihre Gesamtsicherungen zu erkennen und nach Prüfung per
 * `db:adopt-baseline` zu übernehmen. Sie wird nie erweitert.
 */
final class LegacyMigrations
{
    public const BASELINE = '0001_initial';

    /** Git-Stand mit den Migrationsdateien 0001–0085 (für Vergleich und Wiederherstellung alter Stände). */
    public const SOURCE_COMMIT = 'f1efcb8';

    public const VERSIONS = [
        '0001_foundation',
        '0002_master_data',
        '0003_service_component_price_mode',
        '0004_service_numbers_and_component_origin',
        '0005_remove_legacy_service_price_locked',
        '0006_service_template_number_range',
        '0007_customers_and_projects',
        '0008_document_settings',
        '0009_pdf_document_options',
        '0010_offer_document_terms',
        '0011_larger_document_logo',
        '0012_offer_title_summary',
        '0013_document_filename_pattern',
        '0014_trailing_texts',
        '0015_normalize_component_price_modes',
        '0016_offer_submission',
        '0017_offer_revisions',
        '0018_orders_and_optional_projects',
        '0019_change_orders',
        '0020_permissions_and_document_locks',
        '0021_employees_daily_reports',
        '0022_list_views',
        '0023_material_requests_and_report_attachments',
        '0024_measurements',
        '0025_work_reports',
        '0026_standalone_work_reports',
        '0027_documents_and_confirmations',
        '0028_work_report_location',
        '0029_purchase_orders',
        '0030_purchase_order_events',
        '0031_attachments',
        '0032_time_tracking',
        '0033_time_tracking_refinements',
        '0034_time_source_choice_events',
        '0035_daily_reports_without_order',
        '0036_work_report_labor_dates',
        '0037_central_time_bookings',
        '0038_remove_legacy_time_sources',
        '0039_cost_centers',
        '0040_daily_report_cost_centers',
        '0041_daily_reports_optional_customer',
        '0042_time_approvals',
        '0043_travel_expenses',
        '0044_time_absences',
        '0045_daily_report_lifecycle',
        '0046_user_interface_preference',
        '0047_user_account_security',
        '0048_order_employees',
        '0049_time_entry_work_location',
        '0050_system_purge',
        '0051_order_status_reverts',
        '0052_login_attempts',
        '0053_order_project_changes',
        '0054_number_range_history',
        '0055_objects',
        '0056_contacts',
        '0057_contacts_switch',
        '0058_contact_photos',
        '0059_business_contacts',
        '0060_carddav_connections',
        '0061_carddav_sync',
        '0062_contacts_refinement',
        '0063_project_contacts',
        '0064_project_version',
        '0065_order_billing_closure',
        '0066_change_order_closure_lock',
        '0067_billing',
        '0068_billing_number_key',
        '0069_work_report_billing',
        '0070_measurement_service_period',
        '0071_billing_corrections',
        '0072_billing_difference_kind',
        '0073_order_quantity_decisions',
        '0074_measurement_billing',
        '0075_billing_position_releases',
        '0076_billing_position_allocations',
        '0077_billing_position_write_offs',
        '0078_billing_progress_deductions',
        '0079_billing_progress_deductions_exact',
        '0080_generated_documents_billing',
        '0081_billing_statement_snapshot',
        '0082_billing_invoices',
        '0083_document_integrity',
        '0084_offer_discard_and_order_deletion',
        '0085_objects_naming',
    ];

    /** Enthält der Migrationsstand mindestens eine Entwicklungsmigration? @param list<string> $applied */
    public static function isLegacy(array $applied): bool
    {
        return array_intersect($applied, self::VERSIONS) !== [];
    }

    /** Genau der vollständige Entwicklungsstand 0001–0085, nichts sonst? @param list<string> $applied */
    public static function isComplete(array $applied): bool
    {
        $sorted = array_values(array_unique($applied));
        sort($sorted, SORT_STRING);
        return $sorted === self::VERSIONS;
    }
}
