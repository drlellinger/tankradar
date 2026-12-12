<?php

// Konfiguration für die Tests. data_dir setzt jeder Test auf ein eigenes temporäres Verzeichnis.
// Tankerkönig und Telegram zeigen auf einen geschlossenen lokalen Port, damit kein Test ins Netz geht.
return [
    'app_name' => 'Tankradar',
    'tankerkonig_api_key' => 'test-key',
    'tankerkoenig_base_url' => 'http://127.0.0.1:9/json',
    'session_name' => 'tankradar_test',
    'base_url' => 'https://tankradar.example.org/',
    'timezone' => 'Europe/Berlin',
    'data_dir' => sys_get_temp_dir() . '/tankradar-tests',
    'alert_rearm_margin' => 0.02,
    'history_retention_days' => 30,
    'telegram_bot_token' => '123456:TEST-TOKEN',
    'telegram_api_url' => 'http://127.0.0.1:9',
    'telegram_mini_app' => true,
    'telegram_login_widget' => false,
    'push_subject' => 'mailto:test@example.org',
];
