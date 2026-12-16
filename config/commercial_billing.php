<?php

return [
    'enabled' => env('COMMERCIAL_BILLING_ENABLED', false),
    'scheduled_collection' => env('COMMERCIAL_SCHEDULED_COLLECTION_ENABLED', false),
    'test_invoice_discounts' => env('COMMERCIAL_TEST_INVOICE_DISCOUNTS_ENABLED', false),
    // Deferred collection: invoices are finalized without being charged, then auto-collected on a
    // custom future due date using the customer's saved default payment method (off-session).
    'collection_days_until_due' => (int) env('COMMERCIAL_DAYS_UNTIL_DUE', 7),
    'collection_max_attempts' => (int) env('COMMERCIAL_COLLECTION_MAX_ATTEMPTS', 3),
    'collection_retry_hours' => array_values(array_filter(array_map('trim', explode(',', (string) env('COMMERCIAL_COLLECTION_RETRY_HOURS', '24,48'))))),
    'mode' => env('STRIPE_MODE', 'test'),
    'key' => env('STRIPE_KEY'),
    'secret' => env('STRIPE_SECRET'),
    'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    'portal_configuration' => env('STRIPE_COMMERCIAL_PORTAL_CONFIGURATION'),
    'merchant_name' => env('COMMERCIAL_BILLING_MERCHANT_NAME'),
    'invoice_issuer' => [
        'registered_office' => env('COMMERCIAL_INVOICE_REGISTERED_OFFICE', "C/O Cwa Lockkeepers Cottage,\nUnit 36 Hazlemere Marina, London, EN9 1FJ."),
        'company_number' => env('COMMERCIAL_INVOICE_COMPANY_NUMBER', '13810836'),
        'vat_number' => env('COMMERCIAL_INVOICE_VAT_NUMBER', 'GB768987T'),
        'website' => env('COMMERCIAL_INVOICE_WEBSITE', 'www.business.motono.com'),
        'email' => env('COMMERCIAL_INVOICE_EMAIL', 'cs.business@motonos.com'),
    ],
    'tax_notice' => env('COMMERCIAL_BILLING_TAX_NOTICE'),
    'hub_booking_fee_vat_bps' => env('COMMERCIAL_HUB_BOOKING_FEE_VAT_BPS'),
    'api_version' => env('COMMERCIAL_BILLING_API_VERSION', '2024-06-20'),
    'webhook_api_version' => env('COMMERCIAL_BILLING_WEBHOOK_API_VERSION'),
    /*
     * Phase 7 (invoicing, VAT and financial adjustments) feature gates. Every gate defaults to
     * false so a deployment keeps the previous behaviour until the related commercial and tax
     * policies have been approved. A gate is only switched on after the settings it depends on
     * (approved tax configuration, supplier VAT number, document numbering formats) exist; the
     * services abort 503 naming the missing approval otherwise. Live execution additionally
     * requires mode === 'live' plus the existing 'enabled' flag.
     */
    'phase7' => [
        'invoice_ledger' => env('COMMERCIAL_P7_LEDGER', false),       // write invoice_items + ledger entries
        'tax_enabled' => env('COMMERCIAL_P7_TAX_ENABLED', false),     // apply tax rates; false => outside_scope, rate 0
        'mid_period_prorate' => env('COMMERCIAL_P7_PRORATE', false),  // complete capacity-charge writes
        'settlement_ledger' => env('COMMERCIAL_P7_SETTLEMENTS', false), // accept Connect payment/fee records
        'documents' => env('COMMERCIAL_P7_DOCUMENTS', false),         // credit/debit notes, receipts, statements
        'auto_collect' => env('COMMERCIAL_P7_AUTO_COLLECT', false),   // allow new zero/credit-applied collection paths
    ],
];
