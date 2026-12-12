<?php

declare(strict_types=1);

// TANKRADAR_CONFIG erlaubt eine andere Konfigurationsdatei, z. B. für die Tests.
$configPath = getenv('TANKRADAR_CONFIG') ?: dirname(__DIR__) . '/config.php';
if (!is_file($configPath)) {
    throw new RuntimeException('Tankradar ist nicht konfiguriert: config.php fehlt. Bitte config.example.php nach config.php kopieren und den Tankerkönig-API-Key eintragen.');
}

$config = require $configPath;
if (!is_array($config) || empty($config['session_name'])) {
    throw new RuntimeException('Tankradar-Konfiguration ist ungültig: config.php muss ein gültiges Konfigurationsarray mit session_name zurückgeben.');
}

date_default_timezone_set((string) ($config['timezone'] ?? 'Europe/Berlin'));

if (PHP_SAPI !== 'cli') {
    session_name($config['session_name']);
    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
    ]);
    session_start();
}

function config_value(string $key, mixed $default = null): mixed
{
    $value = $GLOBALS['config'][$key] ?? null;

    return $value === null || $value === '' ? $default : $value;
}

function json_file_read(string $path, mixed $fallback): mixed
{
    if (!is_file($path)) {
        return $fallback;
    }

    $handle = fopen($path, 'r');
    if ($handle === false) {
        return $fallback;
    }

    try {
        flock($handle, LOCK_SH);
        $contents = stream_get_contents($handle);
        flock($handle, LOCK_UN);
    } finally {
        fclose($handle);
    }

    $decoded = json_decode($contents ?: '', true);

    return is_array($decoded) ? $decoded : $fallback;
}

function json_file_write(string $path, mixed $value): void
{
    json_file_update($path, [], static function (array &$data) use ($value): void {
        $data = $value;
    });
}

/**
 * Liest, verändert und schreibt eine JSON-Datei unter exklusiver Sperre, damit
 * Web-App und Worker sich nicht gegenseitig Änderungen überschreiben.
 *
 * @param callable(array &$data): mixed $mutator
 */
function json_file_update(string $path, array $fallback, callable $mutator): mixed
{
    $directory = dirname($path);
    if (!is_dir($directory)) {
        mkdir($directory, 0700, true);
    }

    $handle = fopen($path, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Speicherdatei konnte nicht geöffnet werden.');
    }

    try {
        flock($handle, LOCK_EX);
        $decoded = json_decode(stream_get_contents($handle) ?: '', true);
        $data = is_array($decoded) ? $decoded : $fallback;
        $result = $mutator($data);
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        fflush($handle);
        flock($handle, LOCK_UN);
    } finally {
        fclose($handle);
    }

    return $result;
}

function data_path(string $file): string
{
    return rtrim((string) config_value('data_dir', dirname(__DIR__) . '/data'), '/') . '/' . $file;
}

/**
 * Bricht die Anfrage ohne gültige Sitzung ab (JSON-Fehler oder Weiterleitung zur Anmeldung).
 *
 * @SuppressWarnings("PHPMD.ExitExpression") Ohne Anmeldung darf nichts weiter ausgeführt werden.
 */
function require_login(bool $json = false): void
{
    if (session_user_valid()) {
        return;
    }

    logout_session();
    if ($json) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Deine Sitzung ist abgelaufen. Bitte neu anmelden.']);
    } else {
        header('Location: index.php');
    }
    exit;
}

function users_all(): array
{
    return json_file_read(data_path('users.json'), []);
}

function user_find(string $userId): ?array
{
    foreach (users_all() as $user) {
        if (($user['id'] ?? '') === $userId) {
            return $user;
        }
    }

    return null;
}

/**
 * @param callable(array &$user): mixed $mutator
 */
function user_update(string $userId, callable $mutator): mixed
{
    return json_file_update(data_path('users.json'), [], static function (array &$users) use ($userId, $mutator): mixed {
        foreach ($users as &$user) {
            if (($user['id'] ?? '') === $userId) {
                return $mutator($user);
            }
        }
        unset($user);

        throw new RuntimeException('Benutzer nicht gefunden.');
    });
}

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    return user_find((string) $_SESSION['user_id']);
}

function valid_station_id(string $stationId): bool
{
    return (bool) preg_match('/^[A-Za-z0-9_-]{1,64}$/', $stationId);
}

function format_price(float $price): string
{
    return number_format($price, 3, ',', '.') . ' €';
}

/**
 * <link>-Tags für Favicon und Apple-Touch-Icon. Pfade (relativ zum Webroot oder absolute URLs)
 * kommen aus config.php ('favicon', 'apple_touch_icon').
 */
/**
 * HTML-escapte URL eines Assets. Lokale Dateien bekommen einen Versionsparameter,
 * damit Browser eine geänderte Datei nicht aus dem Cache zeigen.
 */
function asset_url(string $path): string
{
    $file = dirname(__DIR__) . '/' . ltrim((string) parse_url($path, PHP_URL_PATH), '/');
    if (!preg_match('#^(https?:)?//#', $path) && is_file($file)) {
        $path .= (str_contains($path, '?') ? '&' : '?') . 'v=' . filemtime($file);
    }

    return htmlspecialchars($path, ENT_QUOTES, 'UTF-8');
}

/** Logo für Kopfzeile und Anmeldeseiten (config 'logo'). */
function logo_url(): string
{
    return asset_url((string) config_value('logo', 'assets/icon-192.png'));
}

function icon_links(): string
{
    $types = ['png' => 'image/png', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'webp' => 'image/webp'];

    $favicon = (string) config_value('favicon', 'assets/icon-32.png');
    $appleTouchIcon = (string) config_value('apple_touch_icon', 'assets/icon-180.png');
    $extension = strtolower(pathinfo((string) parse_url($favicon, PHP_URL_PATH), PATHINFO_EXTENSION));
    $type = isset($types[$extension]) ? ' type="' . $types[$extension] . '"' : '';

    return '<link rel="icon" href="' . asset_url($favicon) . '"' . $type . ">\n"
        . '    <link rel="apple-touch-icon" href="' . asset_url($appleTouchIcon) . "\">\n";
}

const FUEL_LABELS = ['e5' => 'Super E5', 'e10' => 'Super E10', 'diesel' => 'Diesel'];

require __DIR__ . '/http.php';
require __DIR__ . '/tankerkoenig.php';
require __DIR__ . '/history.php';
require __DIR__ . '/alerts.php';
require __DIR__ . '/webpush.php';
require __DIR__ . '/notify.php';
require __DIR__ . '/telegram-guard.php';
require __DIR__ . '/telegram-auth.php';
require __DIR__ . '/telegram-nearby.php';
require __DIR__ . '/accounts.php';
