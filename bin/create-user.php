<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Dieses Skript darf nur über die Kommandozeile ausgeführt werden.\n");
    exit(1);
}

$arguments = array_slice($argv, 1);
$isAdmin = in_array('--admin', $arguments, true);
$username = trim((string) (array_values(array_filter($arguments, static fn (string $argument): bool => !str_starts_with($argument, '--')))[0] ?? ''));
if ($username === '' || !preg_match('/^[A-Za-z0-9._-]{2,64}$/', $username)) {
    fwrite(STDERR, "Aufruf: php bin/create-user.php [--admin] BENUTZERNAME\n");
    exit(1);
}

$password = '';
$terminalMode = trim((string) shell_exec('stty -g 2>/dev/null'));
if ($terminalMode !== '') {
    shell_exec('stty -echo');
}
try {
    fwrite(STDOUT, "Passwort: ");
    $password = trim((string) fgets(STDIN));
    fwrite(STDOUT, "\nPasswort wiederholen: ");
    $confirmation = trim((string) fgets(STDIN));
    fwrite(STDOUT, "\n");
} finally {
    if ($terminalMode !== '') {
        shell_exec('stty ' . escapeshellarg($terminalMode));
    }
}

if ($password === '' || !hash_equals($password, $confirmation)) {
    fwrite(STDERR, "Passwörter sind leer oder stimmen nicht überein.\n");
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

$path = data_path('users.json');
$created = json_file_update($path, [], static function (array &$users) use ($username, $password, $isAdmin): bool {
    if (username_taken($username, $users)) {
        return false;
    }
    $user = [
        'id' => bin2hex(random_bytes(16)),
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'favorites' => [],
        'home' => null,
        'created_at' => time(),
    ];
    if ($isAdmin) {
        $user['role'] = 'admin';
    }
    $users[] = $user;

    return true;
});

if (!$created) {
    fwrite(STDERR, "Dieser Benutzer existiert bereits.\n");
    exit(1);
}

chmod($path, 0600);
// Als root aufgerufen (z. B. docker compose exec): Datei dem Besitzer des Datenverzeichnisses geben,
// damit der Webserver sie weiterhin lesen kann.
if (function_exists('posix_getuid') && posix_getuid() === 0) {
    $owner = fileowner(dirname($path));
    $group = filegroup(dirname($path));
    if ($owner !== false && $owner !== 0) {
        chown($path, $owner);
        chgrp($path, (int) $group);
    }
}
fwrite(STDOUT, ($isAdmin ? 'Admin' : 'Benutzer') . " '$username' wurde angelegt.\n");
