<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Dieses Skript darf nur über die Kommandozeile ausgeführt werden.\n");
    exit(1);
}

$username = trim($argv[1] ?? '');
if ($username === '' || !preg_match('/^[A-Za-z0-9._-]{2,64}$/', $username)) {
    fwrite(STDERR, "Aufruf: php bin/create-user.php BENUTZERNAME\n");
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

$path = dirname(__DIR__) . '/data/users.json';
$users = is_file($path) ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : [];
if (!is_array($users)) {
    fwrite(STDERR, "data/users.json enthält kein gültiges Benutzer-Array.\n");
    exit(1);
}

foreach ($users as $user) {
    if (($user['username'] ?? '') === $username) {
        fwrite(STDERR, "Dieser Benutzer existiert bereits.\n");
        exit(1);
    }
}

$users[] = [
    'id' => bin2hex(random_bytes(16)),
    'username' => $username,
    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    'favorites' => [],
    'home' => null,
];

if (!is_dir(dirname($path))) {
    mkdir(dirname($path), 0700, true);
}
file_put_contents($path, json_encode($users, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX);
chmod($path, 0600);
fwrite(STDOUT, "Benutzer '$username' wurde angelegt.\n");
