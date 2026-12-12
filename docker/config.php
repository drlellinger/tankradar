<?php

// Konfiguration im Container über Umgebungsvariablen (siehe .env.example).
// Alternativ kann eine eigene config.php nach /var/www/html/config.php gemountet werden.
$env = static function (string $key, mixed $default = null): mixed {
    $value = getenv($key);

    return $value === false || $value === '' ? $default : $value;
};

return [
    'app_name' => 'Tankradar',
    'tankerkonig_api_key' => $env('TANKERKOENIG_API_KEY', ''),
    'tankerkoenig_base_url' => $env('TANKERKOENIG_BASE_URL'),
    'tile_url' => $env('TILE_URL', 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png'),
    'tile_attribution' => $env('TILE_ATTRIBUTION', '&copy; OpenStreetMap-Mitwirkende'),
    'overpass_url' => $env('OVERPASS_URL', 'https://overpass-api.de/api/interpreter'),
    'cache_ttl_seconds' => (int) $env('CACHE_TTL_SECONDS', 300),
    'session_name' => 'tankradar_session',
    'base_url' => $env('BASE_URL'),
    'favicon' => $env('FAVICON', 'assets/icon-32.png'),
    'apple_touch_icon' => $env('APPLE_TOUCH_ICON', 'assets/icon-180.png'),
    'logo' => $env('LOGO', 'assets/icon-192.png'),
    'timezone' => $env('TZ', 'Europe/Berlin'),
    'data_dir' => $env('TANKRADAR_DATA_DIR', '/data'),

    'worker_jitter_seconds' => (int) $env('WORKER_JITTER_SECONDS', 90),
    'alert_rearm_margin' => (float) $env('ALERT_REARM_MARGIN', 0.02),
    'history_retention_days' => (int) $env('HISTORY_RETENTION_DAYS', 30),

    'telegram_bot_token' => $env('TELEGRAM_BOT_TOKEN', ''),
    'telegram_api_url' => $env('TELEGRAM_API_URL'),
    'telegram_mini_app' => $env('TELEGRAM_MINI_APP', 'true'),
    'telegram_login_widget' => $env('TELEGRAM_LOGIN_WIDGET', 'false'),
    'push_subject' => $env('PUSH_SUBJECT', 'mailto:admin@example.org'),
];
