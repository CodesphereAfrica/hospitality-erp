<?php

return [
    'vendor' => 'CodeSphere Africa',
    'backup_key' => env('BACKUP_KEY'),
    'db_tools_path' => env('DB_TOOLS_PATH'),
    'backup_keep' => (int) env('BACKUP_KEEP', 14),
    // Hosts on a private network that may be used as the RRA VSDC address, comma separated.
    'vsdc_private_hosts' => array_filter(array_map('trim', explode(',', (string) env('VSDC_PRIVATE_HOSTS', '')))),
    'trusted_proxies' => env('TRUSTED_PROXIES') === '*' ? '*' : array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '')))),
    'demo_password' => env('DEMO_PASSWORD'),
    'locales' => ['en' => 'English', 'fr' => 'Français', 'rw' => 'Ikinyarwanda'],
];
