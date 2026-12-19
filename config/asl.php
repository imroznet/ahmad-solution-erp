<?php

return [

    'company' => [
        'legal_name' => 'Ahmad Solution Ltd.',
        'country' => 'Bangladesh',
        'currency' => 'BDT',
        'currency_symbol' => '৳',
    ],

    /*
    | Comma-separated proxy addresses. Leave empty unless HTTPS is terminated
    | in front of PHP. Do not use "*" on shared hosting.
    */
    /*
    | Private document uploads. Sizes are kilobytes. Keep the file limit below
    | the host upload_max_filesize and post_max_size (20M in public/.user.ini).
    */
    'documents' => [
        'max_kilobytes' => (int) env('DOCUMENT_MAX_KILOBYTES', 10240),
        'max_files' => 5,
        'extensions' => ['pdf', 'jpg', 'jpeg', 'png'],
        'mimes' => ['application/pdf', 'image/jpeg', 'image/png'],
        'logo_max_kilobytes' => (int) env('LOGO_MAX_KILOBYTES', 2048),
        'logo_extensions' => ['jpg', 'jpeg', 'png'],
        'logo_mimes' => ['image/jpeg', 'image/png'],
        'signature_max_kilobytes' => (int) env('SIGNATURE_MAX_KILOBYTES', 2048),
        'signature_extensions' => ['png'],
        'signature_mimes' => ['image/png'],
    ],

    /*
    | Quotation arithmetic and share-link limits. Tax is not calculated.
    | Quantity allows 4 decimal places. Money stays at poisha (2 decimal places).
    */
    'quotations' => [
        'number_prefix' => 'QT',
        'quantity_scale' => 4,
        'max_quantity' => '9999999.9999',
        'max_unit_price' => '99999999.99',
        'max_lines' => 50,
        'share_default_days' => 14,
        'share_max_days' => 90,
        'read_per_minute' => 30,
        'read_ip_per_minute' => 60,
        'respond_per_hour' => 5,
        'respond_ip_per_minute' => 10,
        'tax_notice' => 'Tax is excluded from the amounts on this quotation. Tax is subject to confirmation and is not calculated here. This document is not a tax invoice, a Mushak form, or a delivery challan.',
    ],

    /*
    | Public document verification. The code is a path segment, like a share link.
    */
    'verification' => [
        'read_per_minute' => 30,
        'read_ip_per_minute' => 60,
    ],

    /*
    | Employee records and ID-card verification. The QR code printed on an ID
    | card opens the public verification page. Which fields that page shows is
    | chosen on the verification visibility screen, not here. Photo sizes are
    | kilobytes, like the document upload limits above.
    */
    'employees' => [
        'code_prefix' => 'AS',
        'photo_max_kilobytes' => (int) env('EMPLOYEE_PHOTO_MAX_KILOBYTES', 2048),
        'photo_extensions' => ['jpg', 'jpeg', 'png'],
        'photo_mimes' => ['image/jpeg', 'image/png'],
    ],

    /*
    | Delivery challans and commercial invoices. Numbers are assigned when the
    | document is issued, not when the draft is saved. Tax is not calculated.
    | A challan is not an invoice. A commercial invoice is not a Mushak form.
    */
    'delivery_challans' => [
        'number_prefix' => 'DC',
        'notice' => 'This delivery challan is not a commercial invoice, a tax invoice, or a Mushak form. Generating this PDF does not record dispatch or receipt.',
    ],

    'commercial_invoices' => [
        'number_prefix' => 'CI',
        'notice' => 'This is a commercial invoice. Tax is excluded and is not calculated. This document is not a tax invoice or a Mushak form.',
    ],

    'mushak' => [
        'number_prefix' => 'M63',
    ],

    /*
    | Manual journals. The number is JE-{Asia/Dhaka year}-{sequence}.
    | A posted journal is not edited. Bank accounts are not seeded.
    */
    'journals' => [
        'number_prefix' => 'JE',
    ],

    /*
    | Customer receipts. The number is RCPT-{Asia/Dhaka year}-{sequence}.
    | A recorded receipt is not edited. The correction is a void.
    */
    'receipts' => [
        'number_prefix' => 'RCPT',
    ],

    /*
    | Supplier payments. The number is PAYM-{Asia/Dhaka year}-{sequence}.
    | A recorded payment is not edited. The correction is a void.
    */
    'payments' => [
        'number_prefix' => 'PAYM',
    ],

    /*
    | The public site (ahmad.com.bd) is a separate application with its own
    | database. It reads this flag file. Set the same absolute path on both
    | applications. An empty value keeps the flag inside this application's
    | storage, which the public site does not read.
    */
    'public_site' => [
        'maintenance_file' => env('PUBLIC_SITE_MAINTENANCE_FILE', ''),
        'name' => 'Ahmad Solution Ltd.',
        'recaptcha_site_key' => env('RECAPTCHA_SITE_KEY', ''),
        'recaptcha_secret_key' => env('RECAPTCHA_SECRET_KEY', ''),
    ],

    'trusted_proxies' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('TRUSTED_PROXIES', '')),
    ))),

];
