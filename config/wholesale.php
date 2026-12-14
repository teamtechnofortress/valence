<?php

/*
| Market defaults (spec Section 1) and build-wide constants.
| Everything here is a DEFAULT applied when a business is created; each business
| can change it in Settings. Nothing in application code reads the VAT figure
| from here at calculation time — tax always comes from the business's tax records.
*/
return [
    'brand' => env('APP_NAME', 'Drinks Wholesale App'),
    'html_lang' => 'en-NG',

    // Business code, e.g. INK-AB12CD34 (spec Section 3).
    'business_code_prefix' => env('BUSINESS_CODE_PREFIX', 'INK'),

    'defaults' => [
        'currency' => 'NGN',
        'timezone' => 'Africa/Lagos',
        'date_format' => 'DD/MM/YYYY',
        'time_format' => '24h',
        'country' => 'NG',
        'business_type' => 'Retail Store',
        // Seeded ONCE as the first tax record of a new business; fully editable afterwards.
        'tax_name' => 'VAT',
        'tax_rate' => 7.5,
        'tax_active' => false, // client's rule: no VAT on sales
        'tax_mode' => 'exclusive',
    ],

    'date_formats' => [
        'DD/MM/YYYY' => 'd/m/Y',
        'MM/DD/YYYY' => 'm/d/Y',
        'YYYY-MM-DD' => 'Y-m-d',
    ],
    'time_formats' => [
        '24h' => 'H:i',
        '12h' => 'h:i A',
    ],

    'timezones' => ['Africa/Lagos'],

    'business_types' => ['Retail Store', 'Wholesale', 'Distributor'],

    'store_types' => ['RETAIL', 'WAREHOUSE'],

    // Nigerian states + FCT (spec Section 1).
    'states' => [
        'Abia', 'Adamawa', 'Akwa Ibom', 'Anambra', 'Bauchi', 'Bayelsa', 'Benue', 'Borno',
        'Cross River', 'Delta', 'Ebonyi', 'Edo', 'Ekiti', 'Enugu', 'FCT - Abuja', 'Gombe',
        'Imo', 'Jigawa', 'Kaduna', 'Kano', 'Katsina', 'Kebbi', 'Kogi', 'Kwara', 'Lagos',
        'Nasarawa', 'Niger', 'Ogun', 'Ondo', 'Osun', 'Oyo', 'Plateau', 'Rivers', 'Sokoto',
        'Taraba', 'Yobe', 'Zamfara',
    ],

    // Payment methods (client's list). Businesses may add custom ones in Settings.
    // Bank accounts an invoice can ask to be paid into. Their details are typed in under Invoices → Payment Accounts.
    // VAT a supplier charges on goods plus excise, used on Record New Purchase.
    'purchase_vat' => '7.5',

    'invoice_accounts' => ['Moniepoint - Valence 1', 'Moniepoint - Valence 2', 'Moniepoint - Valence 4', 'Moniepoint - Valence 5', 'Moniepoint - Valence 6', 'UBA POS'],

    'payment_methods' => [
        'Cash', 'Bank Transfer',
        'Moniepoint - Valence 1', 'Moniepoint - Valence 2', 'Moniepoint - Valence 4', 'Moniepoint - Valence 5', 'Moniepoint - Valence 6',
        'Wallet', 'Split Payment', 'Credit Sale', 'First Bank', 'UBA', 'UBA POS',
    ],

    'order_channels' => ['Walk-in', 'Phone', 'Website', 'WhatsApp', 'Instagram', 'Other'],

    // Stock units for products (spec Section 9). The first is the default.
    'product_units' => ['Piece', 'Pack', 'Carton', 'Crate', 'Cases', 'Bottle', 'Can', 'Bag', 'kg', 'Litre'],

    // Bulk-sale units for crate/pack/unit pricing tiers (spec Section 9).
    'bulk_units' => ['Pack', 'Carton', 'Crate', 'Dozen', 'Case'],

    'min_password_length' => 8,
    'authorization_code_ttl_minutes' => 15,
    'online_window_minutes' => 5,
];
