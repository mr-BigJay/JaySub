<?php

declare(strict_types=1);

return [
    'app' => [
        'name' => 'پنل مدیریت VPN',
        'url' => 'http://localhost',
        'timezone' => 'Asia/Tehran',
        'debug' => false,
    ],
    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'connect_timeout' => 5,
        'name' => 'vpn_panel',
        'user' => 'vpn_panel',
        'password' => 'change_me',
        'charset' => 'utf8mb4',
    ],
    'security' => [
        'session_name' => 'VPN_PANEL_SESS',
        'csrf_token_key' => 'csrf_token',
        'encryption_key' => 'CHANGE_THIS_32_CHAR_SECRET_KEY!!',
        'login_max_attempts' => 5,
        'login_lockout_minutes' => 15,
    ],
    'worker' => [
        'lock_file' => __DIR__ . '/../storage/worker.lock',
        'interval_seconds' => 60,
    ],
    'paths' => [
        'storage' => __DIR__ . '/../storage',
        'logs' => __DIR__ . '/../logs',
        /** PHP CLI for migration/cron (not php-fpm). Example: /usr/bin/php8.3 */
        'php_cli' => '/usr/bin/php8.3',
    ],
    // Keep writes disabled until the approved production panel IDs are reviewed.
    'outbound_persistence' => [
        'mode' => 'disabled', // disabled | canary | fleet | selected
        'nonproduction_confirmed' => false,
        'production_confirmed' => false,
        'panel_ids' => [], // Fleet requires 8; selected permits any nonempty subset of up to 8 approved IDs.
    ],
    'routing_persistence' => [
        'mode' => 'disabled', // disabled | fleet
        'production_confirmed' => false,
        'panel_ids' => [], // Routing priority swap requires exactly 8 unique panel IDs.
    ],
    // Independent single-panel routing editor; disabled until explicitly configured.
    'routing_single_editor' => ['enabled' => false, 'panel_ids' => []],
    // Shared editor requires explicit opt-in and the above panel allowlist.
    'routing_selected_editor' => ['enabled' => false],
];
