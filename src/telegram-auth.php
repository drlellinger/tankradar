<?php

declare(strict_types=1);

/*
 * Anmeldung über Telegram.
 *
 * a) Mini-App (Standard): Der Bot setzt einen Menü-Button, der das Portal im In-App-Browser
 *    öffnet. Telegram übergibt dabei signierte Nutzerdaten (initData), mit denen der Nutzer
 *    automatisch angemeldet wird. Voraussetzung: base_url mit https:// in der Konfiguration.
 * b) Login-Widget (optional, 'telegram_login_widget' => true): Button „Mit Telegram anmelden“
 *    auf der Anmeldeseite. Die Domain muss dafür bei @BotFather mit /setdomain hinterlegt sein.
 *
 * In beiden Fällen klappt die Anmeldung nur für Konten, die bereits per /start-Code mit diesem
 * Telegram-Konto verbunden sind. Neue Konten entstehen so nicht.
 */

/** So alt dürfen signierte Telegram-Daten höchstens sein. */
const TELEGRAM_AUTH_MAX_AGE = 3600;

/** HTTPS-Adresse des Portals für die Mini-App, sonst null (Telegram verlangt HTTPS). */
function telegram_mini_app_url(): ?string
{
    $base = config_value('base_url');
    if (!is_string($base) || !preg_match('#^https://[^/\s]+#i', $base)) {
        return null;
    }

    return rtrim($base, '/') . '/';
}

function telegram_mini_app_enabled(): bool
{
    return telegram_configured() && filter_var(config_value('telegram_mini_app', true), FILTER_VALIDATE_BOOLEAN);
}

function telegram_login_widget_enabled(): bool
{
    return telegram_configured() && filter_var(config_value('telegram_login_widget', false), FILTER_VALIDATE_BOOLEAN);
}

/**
 * Setzt den Menü-Button des Bots: Mini-App, wenn aktiviert und base_url bekannt, sonst die
 * normale Befehlsliste. Gibt eine Zeile fürs Log zurück.
 */
function telegram_sync_menu_button(): string
{
    $url = telegram_mini_app_enabled() ? telegram_mini_app_url() : null;
    telegram_api('setChatMenuButton', ['menu_button' => $url === null
        ? ['type' => 'commands']
        : ['type' => 'web_app', 'text' => (string) config_value('app_name', 'Tankradar'), 'web_app' => ['url' => $url]]]);

    if ($url !== null) {
        return 'Menü-Button öffnet die Mini-App ' . $url;
    }

    return telegram_mini_app_enabled()
        ? 'Mini-App aus: base_url mit https:// fehlt in der Konfiguration.'
        : 'Mini-App ist in der Konfiguration abgeschaltet.';
}

/** Button „In Tankradar öffnen“ unter Bot-Nachrichten (nur mit Mini-App). */
function telegram_portal_markup(): ?array
{
    $url = telegram_mini_app_enabled() ? telegram_mini_app_url() : null;

    return $url === null ? null : ['inline_keyboard' => [[['text' => 'In ' . config_value('app_name', 'Tankradar') . ' öffnen', 'web_app' => ['url' => $url]]]]];
}

/**
 * Prüft die initData einer Mini-App (HMAC-SHA256, Schlüssel aus "WebAppData" und Bot-Token).
 *
 * @return array{id: int}|null Telegram-Nutzer oder null bei ungültigen/veralteten Daten
 *
 * @SuppressWarnings("PHPMD.CyclomaticComplexity") Bestehende Schuld, beim nächsten Umbau aufteilen.
 * @SuppressWarnings("PHPMD.NPathComplexity")
 */
function telegram_verify_web_app_data(string $initData, int $now): ?array
{
    $fields = [];
    foreach (explode('&', $initData) as $pair) {
        if ($pair === '' || !str_contains($pair, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $pair, 2);
        $fields[rawurldecode($key)] = rawurldecode($value);
    }
    $hash = strtolower((string) ($fields['hash'] ?? ''));
    unset($fields['hash']);
    if ($hash === '' || !isset($fields['auth_date'], $fields['user'])) {
        return null;
    }

    $secret = hash_hmac('sha256', (string) config_value('telegram_bot_token'), 'WebAppData', true);
    // Neuere Clients senden zusätzlich "signature"; je nach Version ist sie Teil der Prüfsumme.
    $candidates = [$fields];
    if (isset($fields['signature'])) {
        $withoutSignature = $fields;
        unset($withoutSignature['signature']);
        $candidates[] = $withoutSignature;
    }
    $valid = false;
    foreach ($candidates as $candidate) {
        if (hash_equals(hash_hmac('sha256', telegram_data_check_string($candidate), $secret), $hash)) {
            $valid = true;
            break;
        }
    }
    if (!$valid || !telegram_auth_date_fresh($fields['auth_date'], $now)) {
        return null;
    }

    $user = json_decode($fields['user'], true);

    return is_array($user) && is_int($user['id'] ?? null) ? ['id' => $user['id']] : null;
}

/**
 * Prüft die Daten des Login-Widgets (HMAC-SHA256, Schlüssel = SHA-256 des Bot-Tokens).
 *
 * @return array{id: int}|null
 */
function telegram_verify_login_widget(mixed $data, int $now): ?array
{
    if (!is_array($data)) {
        return null;
    }
    $hash = strtolower((string) ($data['hash'] ?? ''));
    $fields = [];
    foreach (['id', 'first_name', 'last_name', 'username', 'photo_url', 'auth_date'] as $key) {
        if (isset($data[$key]) && is_scalar($data[$key])) {
            $fields[$key] = (string) $data[$key];
        }
    }
    if ($hash === '' || !isset($fields['id'], $fields['auth_date']) || !ctype_digit($fields['id'])) {
        return null;
    }

    $secret = hash('sha256', (string) config_value('telegram_bot_token'), true);
    if (!hash_equals(hash_hmac('sha256', telegram_data_check_string($fields), $secret), $hash)
        || !telegram_auth_date_fresh($fields['auth_date'], $now)) {
        return null;
    }

    return ['id' => (int) $fields['id']];
}

function telegram_data_check_string(array $fields): string
{
    ksort($fields, SORT_STRING);

    return implode("\n", array_map(static fn (string $key, string $value): string => $key . '=' . $value, array_keys($fields), $fields));
}

function telegram_auth_date_fresh(mixed $authDate, int $now): bool
{
    $time = filter_var($authDate, FILTER_VALIDATE_INT);

    return $time !== false && $time > $now - TELEGRAM_AUTH_MAX_AGE && $time <= $now + 60;
}

/**
 * Das Tankradar-Konto, das mit dieser Telegram-ID verbunden ist. Im privaten Chat ist die
 * Chat-ID gleich der Nutzer-ID, deshalb genügt der Vergleich mit telegram_chat_id.
 */
function telegram_login_user_for(int $telegramId): array
{
    $users = telegram_users_for_chat((string) $telegramId);
    if ($users === []) {
        throw new RuntimeException('Dieses Telegram-Konto ist mit keinem Tankradar-Konto verbunden. Melde dich einmal mit Benutzername und Passwort an und verbinde Telegram unter Menü → Einstellungen → Verknüpfungen.');
    }
    if (count($users) > 1) {
        throw new RuntimeException('Mit diesem Telegram-Konto sind mehrere Tankradar-Konten verbunden. Bitte melde dich mit Benutzername und Passwort an.');
    }

    return $users[0];
}
