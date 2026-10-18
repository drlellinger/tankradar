<?php

declare(strict_types=1);

$configPath = dirname(__DIR__) . '/config.php';
if (!is_file($configPath)) {
    throw new RuntimeException('Tankradar ist nicht konfiguriert: config.php fehlt. Bitte config.example.php nach config.php kopieren und den Tankerkönig-API-Key eintragen.');
}

$config = require $configPath;
if (!is_array($config) || empty($config['session_name'])) {
    throw new RuntimeException('Tankradar-Konfiguration ist ungültig: config.php muss ein gültiges Konfigurationsarray mit session_name zurückgeben.');
}

session_name($config['session_name']);
session_set_cookie_params([
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
]);
session_start();

function json_file_read(string $path, mixed $fallback): mixed
{
    if (!is_file($path)) {
        return $fallback;
    }

    $contents = file_get_contents($path);
    $decoded = json_decode($contents ?: '', true);

    return is_array($decoded) ? $decoded : $fallback;
}

function json_file_write(string $path, mixed $value): void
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
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        fflush($handle);
        flock($handle, LOCK_UN);
    } finally {
        fclose($handle);
    }
}

function data_path(string $file): string
{
    return dirname(__DIR__) . '/data/' . $file;
}

function require_login(): void
{
    if (empty($_SESSION['user_id'])) {
        header('Location: index.php');
        exit;
    }
}

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    foreach (json_file_read(data_path('users.json'), []) as $user) {
        if (($user['id'] ?? '') === $_SESSION['user_id']) {
            return $user;
        }
    }

    return null;
}
