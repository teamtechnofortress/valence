<?php

/*
| Settings registry (spec Section 16). Every business setting lives here with its
| type, default and UI label; values are stored per business in the `settings` table
| and fall back to these defaults. Types: bool, int, string, text, select, money
| (stored as integer kobo), list (array of strings).
|
| Settings that belong to later phases' data (crate types,
| price levels, logo/colours, API keys) are NOT here — they ship with their phase.
| No Restaurant / Hotel / Online Shop / Price Checker / Pharmacy switches exist (Section 18).
*/
return [
    'sections' => [
        'Business' => ['business', 'preferences', 'authorization'],
        'Selling' => ['sales_pos', 'tax', 'receipts', 'presale'],
        'Customers' => ['credit', 'customer_fields'],
        'Drinks wholesale' => ['discount_limits', 'crates'],
    ],

    'groups' => [
        'business' => ['label' => 'Business Details', 'custom' => true, 'fields' => []],

        'preferences' => ['label' => 'Preferences', 'fields' => [
            'currency' => ['type' => 'select', 'default' => 'NGN', 'label' => 'Currency', 'options' => ['NGN' => 'Naira (₦)']],
            'timezone' => ['type' => 'select', 'default' => 'Africa/Lagos', 'label' => 'Timezone', 'options' => ['Africa/Lagos' => 'Africa/Lagos (WAT)']],
            'dashboard_tagline' => ['type' => 'string', 'default' => '', 'label' => 'Line under your business name on the dashboard (e.g. Coca-Cola MDP)'],
            'date_format' => ['type' => 'select', 'default' => 'DD/MM/YYYY', 'label' => 'Date format', 'options' => ['DD/MM/YYYY' => 'DD/MM/YYYY', 'MM/DD/YYYY' => 'MM/DD/YYYY', 'YYYY-MM-DD' => 'YYYY-MM-DD']],
            'time_format' => ['type' => 'select', 'default' => '24h', 'label' => 'Time format', 'options' => ['24h' => '24-hour', '12h' => '12-hour']],
            'low_stock_threshold' => ['type' => 'int', 'default' => 10, 'min' => 0, 'label' => 'Low stock alert level'],
            'expiry_alert' => ['type' => 'bool', 'default' => true, 'label' => 'Expiry alert'],
            'expiry_alert_days' => ['type' => 'int', 'default' => 30, 'min' => 1, 'label' => 'Expiry alert window (days)'],
            'barcode' => ['type' => 'bool', 'default' => true, 'label' => 'Barcode'],
            'auto_sku' => ['type' => 'bool', 'default' => true, 'label' => 'Auto SKU'],
            'track_expiry' => ['type' => 'bool', 'default' => true, 'label' => 'Track expiry'],
            'require_expiry' => ['type' => 'bool', 'default' => true, 'label' => 'Require an expiry date on every delivery (when expiry is tracked)'],
            'track_batches' => ['type' => 'bool', 'default' => true, 'label' => 'Track batches'],
            'negative_stock' => ['type' => 'bool', 'default' => false, 'label' => 'Allow negative stock'],
            'sell_below_cost' => ['type' => 'bool', 'default' => false, 'label' => 'Allow selling below cost'],
            'product_variations' => ['type' => 'bool', 'default' => true, 'label' => 'Product variations'],
        ]],

        'authorization' => ['label' => 'Authorization', 'help' => 'Optional 6-digit one-time codes (emailed, valid 15 minutes) required even for permitted users.', 'fields' => [
            'auth_enabled' => ['type' => 'bool', 'default' => false, 'label' => 'Master toggle: require authorization codes'],
            'auth_signin' => ['type' => 'bool', 'default' => false, 'label' => 'Require a code at sign-in'],
            'auth_credit_sale' => ['type' => 'bool', 'default' => false, 'label' => 'Require a code for credit sales'],
            'auth_credit_payment' => ['type' => 'bool', 'default' => false, 'label' => 'Require a code for credit payments'],
            'auth_purchase' => ['type' => 'bool', 'default' => false, 'label' => 'Require a code for purchases'],
        ]],

        'sales_pos' => ['label' => 'Sales & POS', 'fields' => [
            'price_override' => ['type' => 'bool', 'default' => false, 'label' => 'Price override (still needs the Alter Selling Price permission)'],
            'decimal_quantity' => ['type' => 'bool', 'default' => false, 'label' => 'Decimal quantity'],
            'bulk_sale' => ['type' => 'bool', 'default' => true, 'label' => 'Bulk sale (pack / carton / crate)'],
            'cash_register' => ['type' => 'bool', 'default' => true, 'label' => 'Cash register / till'],
            'backdated_sales' => ['type' => 'bool', 'default' => true, 'label' => 'Back-dated sales (still needs the Back-date Sales permission)'],
            'delivery_note' => ['type' => 'bool', 'default' => true, 'label' => 'Delivery note / waybill'],
            'sell_to_wholesale' => ['type' => 'bool', 'default' => true, 'label' => 'Sell to store / wholesale'],
            'product_images' => ['type' => 'bool', 'default' => true, 'label' => 'Product images'],
            'display_mode' => ['type' => 'select', 'default' => 'grid', 'label' => 'POS display mode', 'options' => ['grid' => 'Grid', 'classic' => 'Classic', 'orders' => 'Orders']],
            'customer_display' => ['type' => 'bool', 'default' => true, 'label' => 'Customer display'],
            'enabled_payment_methods' => ['type' => 'list', 'default' => null, 'label' => 'Enabled payment methods', 'options_from' => 'payment_methods'],
            'custom_payment_methods' => ['type' => 'list', 'default' => [], 'label' => 'Custom payment methods (one per line, e.g. PalmPay, Kuda)'],
        ]],

        'tax' => ['label' => 'Tax', 'custom' => true, 'fields' => [
            'tax_mode' => ['type' => 'select', 'default' => 'exclusive', 'label' => 'Tax mode', 'options' => ['exclusive' => 'Exclusive — price + tax = total', 'inclusive' => 'Inclusive — price already contains tax']],
            'show_tax_on_receipt' => ['type' => 'bool', 'default' => true, 'label' => 'Show tax on receipt'],
        ]],

        'receipts' => ['label' => 'Receipts', 'fields' => [
            'receipt_style' => ['type' => 'select', 'default' => 'modern', 'label' => 'Style', 'options' => ['modern' => 'Modern', 'classic' => 'Classic']],
            'receipt_header' => ['type' => 'text', 'default' => '', 'label' => 'Header text'],
            'receipt_footer' => ['type' => 'text', 'default' => '', 'label' => 'Footer text'],
            'tax_id' => ['type' => 'string', 'default' => '', 'label' => 'Tax ID / TIN (optional)'],
            'payment_instructions' => ['type' => 'text', 'default' => '', 'label' => 'Payment instructions / bank details (free text, enter your own)'],
            'receipt_paper_width' => ['type' => 'select', 'default' => '80', 'label' => 'Thermal paper', 'options' => ['58' => '58 mm', '80' => '80 mm']],
            'receipt_margin' => ['type' => 'int', 'default' => 2, 'min' => 0, 'label' => 'Margin (mm)'],
            'receipt_text_size' => ['type' => 'select', 'default' => 'medium', 'label' => 'Text size', 'options' => ['small' => 'Small', 'medium' => 'Medium', 'large' => 'Large']],
            'receipt_print_quality' => ['type' => 'select', 'default' => 'normal', 'label' => 'Print quality', 'options' => ['draft' => 'Draft', 'normal' => 'Normal', 'high' => 'High']],
            'receipt_silent_print' => ['type' => 'bool', 'default' => false, 'label' => 'Silent printing'],
            'receipt_show_logo' => ['type' => 'bool', 'default' => true, 'label' => 'Show logo'],
            'receipt_show_customer' => ['type' => 'bool', 'default' => true, 'label' => 'Show customer details'],
            'receipt_auto_print' => ['type' => 'bool', 'default' => false, 'label' => 'Auto-print after sale'],
        ]],

        'presale' => ['label' => 'Presale & Dockets', 'fields' => [
            'presale_enabled' => ['type' => 'bool', 'default' => true, 'label' => 'Presale codes (each saved cart gets a PS-… code to load it by; stock is not reserved)'],
            'dockets_enabled' => ['type' => 'bool', 'default' => true, 'label' => 'Dockets (slip marked "DOCKET — NOT A RECEIPT"; stock is not reserved)'],
        ]],

        'credit' => ['label' => 'Credit & Reminders', 'fields' => [
            'credit_term_days' => ['type' => 'int', 'default' => 30, 'min' => 0, 'label' => 'Credit term (days)'],
            'reminder_early_days' => ['type' => 'int', 'default' => 3, 'min' => 0, 'label' => 'Early reminder (days before due)'],
            'reminder_overdue_every_days' => ['type' => 'int', 'default' => 7, 'min' => 1, 'label' => 'Overdue reminder every (days)'],
        ]],

        'customer_fields' => ['label' => 'Custom Fields', 'help' => 'Extra details to keep on every customer.', 'custom' => true, 'fields' => []],

        'drivers' => ['label' => 'Drivers', 'help' => 'People who take drinks out. They do not sign in to the app.', 'custom' => true, 'fields' => []],

        'discount_limits' => ['label' => 'Discount Limits', 'custom' => true, 'fields' => []],

        'crates' => ['label' => 'Crates & Stock Count', 'fields' => [
            'stock_adjust_auto_approve_below' => ['type' => 'money', 'default' => 0, 'min' => 0, 'label' => 'Auto-approve stock-count variance value under (₦) — ₦0 means everything needs approval'],
        ]],
    ],
];
