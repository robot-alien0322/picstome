<?php

// Eugene fork: AGPL-3.0 section 13 - offer the running source to network users.
return [
    'source_url' => env('PICSTOME_SOURCE_URL', 'https://github.com/robot-alien0322/picstome/tree/eugene/sets'),

    // Exact brand accent (hex) for client pages; overrides the preset color. Empty = use the preset.
    'brand_hex' => env('PICSTOME_BRAND_HEX'),

    // Client pages ignore the visitor's dark mode and always render light.
    'force_light' => (bool) env('PICSTOME_FORCE_LIGHT', false),

    // Client galleries look and behave like eugenebellau.com: justified rows with a margin,
    // and a framed photo viewer on near-black.
    'website_style' => (bool) env('PICSTOME_WEBSITE_STYLE', false),

    // Client page theme: system (follow the visitor), light, or dark. force_light=true still means light.
    'client_theme' => env('PICSTOME_CLIENT_THEME', 'system'),

    // Storage box: for unlimited teams, show the size of the disk holding this path as "Total"
    // (Garage keeps photos under /var/lib/garage/data on the root disk). Empty = keep "Unlimited".
    'storage_disk_path' => env('PICSTOME_STORAGE_DISK_PATH', '/'),

    // Resize grid/viewer images on this server (/img/...) instead of the external CDN (wsrv.nl).
    'local_images' => (bool) env('PICSTOME_LOCAL_IMAGES', false),

    // Self-hosted: galleries never expire on their own (upstream caps free/lifetime galleries at one
    // year and deletes them after). A date set by hand on a gallery still applies.
    'unlimited_retention' => (bool) env('PICSTOME_UNLIMITED_RETENTION', true),

    // Times shown to the photographer (gallery activity, email CSV) in this zone. Storage stays UTC.
    // Empty = app.timezone.
    'display_timezone' => env('PICSTOME_DISPLAY_TIMEZONE') ?: env('APP_TIMEZONE', 'UTC'),

    // R2 tiering (galleries:tier): active galleries get a copy on Cloudflare R2 for downloads; home (Garage)
    // keeps everything. Hourly: quiet-for-a-while new uploads go up, galleries idle for active_days come home.
    'r2_tiering' => [
        'enabled' => (bool) env('PICSTOME_R2_TIERING', false),
        'disk' => 'r2',
        'home_disk' => 's3',
        'active_days' => (int) env('PICSTOME_R2_ACTIVE_DAYS', 90),
        'quiet_minutes' => (int) env('PICSTOME_R2_QUIET_MINUTES', 120),
    ],

    // Client ZIPs (full size + Web & Social) prepared ahead of time: "Prepare downloads" button, and
    // automatically for shared, downloadable galleries once uploads have been quiet (galleries:prepare-downloads).
    'prepare_downloads' => [
        'auto' => (bool) env('PICSTOME_AUTO_PREPARE_DOWNLOADS', true),
        'variants' => ['all', 'all@web'],
        'quiet_minutes' => (int) env('PICSTOME_R2_QUIET_MINUTES', 120),
        'active_days' => (int) env('PICSTOME_R2_ACTIVE_DAYS', 90),
    ],

    // Print store (Prodigi lab). PRODIGI_ENV=sandbox|live; sandbox orders are never printed or billed.
    'prints' => [
        'enabled' => (bool) env('PICSTOME_PRINTS', false),
        'prodigi' => [
            'env' => env('PRODIGI_ENV', 'sandbox'),
            'key' => env('PRODIGI_API_KEY'),
        ],
        // Stripe account for print checkouts (same account as the website store; a restricted key is fine).
        'stripe_secret' => env('PRINTS_STRIPE_SECRET', env('STRIPE_SECRET')),
        'stripe_webhook_secret' => env('PRINTS_STRIPE_WEBHOOK_SECRET'),
        // Prodigi shipping level for client orders: Budget | Standard | Express
        'shipping_method' => env('PRINTS_SHIPPING_METHOD', 'Budget'),
        // Public base URL the lab downloads print files from (defaults to APP_URL).
        'file_base_url' => env('PRINTS_FILE_BASE_URL'),
        // Stripe Tax at checkout (sales tax from the shipping address; set up registrations in Stripe).
        'stripe_tax' => (bool) env('PRINTS_STRIPE_TAX', false),
        // Hours the client has to add prints or cancel for a full refund before the order goes to the lab.
        'cancel_hours' => (int) env('PRINTS_CANCEL_HOURS', 72),
        // After that window (and once Stripe has released the money), send to the lab without waiting for approval.
        'auto_submit' => (bool) env('PRINTS_AUTO_SUBMIT', true),
    ],

    // How many image renders may run at once (web requests + queue workers together).
    'render_slots' => (int) env('PICSTOME_RENDER_SLOTS', 2),
];
