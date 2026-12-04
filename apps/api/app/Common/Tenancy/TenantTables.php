<?php
declare(strict_types=1);

namespace Sanara\Common\Tenancy;

/** Registre des tables métier filtrées par tenant_id. Un test échoue si une table portant tenant_id n'y figure pas. */
final class TenantTables
{
    private const SCOPED = ['tenant_settings', 'devices', 'opening_hours', 'onboarding_progress', 'product_families', 'generic_groups', 'products', 'product_barcodes', 'price_history', 'lots', 'stock_movements', 'stock_alerts', 'destructions', 'inventories', 'inventory_lines', 'inventory_counts', 'public_pharmacies', 'document_sequences', 'cash_sessions', 'cash_counts', 'sales', 'sale_lines', 'payments', 'held_carts', 'cash_movements', 'sale_returns', 'return_lines', 'credit_notes', 'sync_operations', 'sync_conflicts', 'customers', 'customer_entries', 'ref_changes', 'storefront_profiles', 'duty_periods', 'patient_requests', 'request_documents', 'request_events', 'quotes', 'quote_lines', 'presence', 'escalation_attempts', 'pharmacy_photos', 'assistant_runs', 'login_stations', 'suppliers', 'purchase_orders', 'purchase_order_lines', 'purchase_receipts', 'purchase_receipt_lines', 'supplier_invoices', 'supplier_returns', 'patients', 'prescriptions', 'prescription_lines', 'controlled_register', 'expenses', 'period_locks', 'user_notifications', 'consent_log', 'stock_transfers', 'pharmacy_reviews', 'autonomy_rules', 'autonomy_changes'];

    public static function isScoped(string $table): bool
    {
        return in_array($table, self::SCOPED, true);
    }
}
