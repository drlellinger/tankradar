<?php

return [
    'app_name' => 'Tankradar',
    'tankerkonig_api_key' => 'DEIN_TANKERKOENIG_API_KEY',
    'tile_url' => 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
    'tile_attribution' => '&copy; OpenStreetMap-Mitwirkende',
    'overpass_url' => 'https://overpass-api.de/api/interpreter',
    'cache_ttl_seconds' => 300,
    'session_name' => 'tankradar_session',
    // Öffentliche Adresse für Einladungs- und Reset-Links (optional, sonst aus der Anfrage ermittelt).
    // Mit https:// auch Voraussetzung für die Telegram-Mini-App.
    // 'base_url' => 'https://tankradar.example.org/',

    // Icons: Pfad relativ zum Webroot oder absolute URL (PNG, SVG, ICO oder WebP).
    'favicon' => 'assets/icon-32.png',
    'apple_touch_icon' => 'assets/icon-180.png',   // 180 × 180 px, ohne Transparenz
    'logo' => 'assets/icon-192.png',               // Kopfzeile und Anmeldeseiten, quadratisch
    'timezone' => 'Europe/Berlin',

    // Hintergrund-Worker (bin/worker.php)
    'worker_jitter_seconds' => 90,      // zufällige Startverzögerung, damit nicht zur vollen Minute abgefragt wird
    'alert_rearm_margin' => 0.02,       // Alarm wird erst wieder scharf, wenn der Preis 2 ct über der Schwelle liegt
    'history_retention_days' => 30,

    // Telegram: Bot bei @BotFather anlegen und Token eintragen; bin/telegram-bot.php muss dauerhaft laufen.
    'telegram_bot_token' => '',
    'telegram_mini_app' => true,       // Menü-Button im Bot öffnet Tankradar in Telegram, Anmeldung automatisch (braucht base_url mit https://)
    'telegram_login_widget' => false,  // Button „Mit Telegram anmelden“ auf der Anmeldeseite (Domain bei @BotFather mit /setdomain hinterlegen)

    // Web Push: Kontaktadresse für die Push-Dienste (Pflichtangabe nach RFC 8292).
    'push_subject' => 'mailto:admin@example.org',
];
