<?php

declare(strict_types=1);

// Rolle eines Benutzers setzen: php bin/set-role.php BENUTZERNAME admin|user

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Dieses Skript darf nur über die Kommandozeile ausgeführt werden.\n");
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

$username = trim($argv[1] ?? '');
$role = $argv[2] ?? '';
if ($username === '' || !in_array($role, ['admin', 'user'], true)) {
    fwrite(STDERR, "Aufruf: php bin/set-role.php BENUTZERNAME admin|user\n");
    exit(1);
}

$found = json_file_update(data_path('users.json'), [], static function (array &$users) use ($username, $role): bool {
    foreach ($users as &$user) {
        if (strcasecmp((string) ($user['username'] ?? ''), $username) === 0) {
            if ($role === 'admin') {
                $user['role'] = 'admin';
            } else {
                unset($user['role']);
            }

            return true;
        }
    }
    unset($user);

    return false;
});

if (!$found) {
    fwrite(STDERR, "Benutzer '$username' nicht gefunden.\n");
    exit(1);
}
fwrite(STDOUT, "Benutzer '$username' ist jetzt " . ($role === 'admin' ? 'Admin' : 'normaler Benutzer') . ".\n");
