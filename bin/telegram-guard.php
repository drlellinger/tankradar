<?php

declare(strict_types=1);

// Spam-Schutz des Telegram-Bots verwalten (als Webserver-Benutzer ausführen, z. B. sudo -u www-data):
//   php bin/telegram-guard.php              gesperrte und auffällige Chats anzeigen
//   php bin/telegram-guard.php unblock ID   Sperre eines Chats aufheben und Verstöße zurücksetzen

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Dieses Skript darf nur über die Kommandozeile ausgeführt werden.\n");
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

$action = $argv[1] ?? 'list';

if ($action === 'unblock') {
    $chatId = trim($argv[2] ?? '');
    if ($chatId === '') {
        fwrite(STDERR, "Aufruf: php bin/telegram-guard.php unblock CHAT_ID\n");
        exit(1);
    }
    if (!telegram_guard_unblock($chatId)) {
        fwrite(STDERR, "Chat {$chatId} ist nicht erfasst.\n");
        exit(1);
    }
    echo "Chat {$chatId} ist entsperrt, Verstöße zurückgesetzt.\n";
    exit(0);
}

if ($action !== 'list') {
    fwrite(STDERR, "Aufruf: php bin/telegram-guard.php [list | unblock CHAT_ID]\n");
    exit(1);
}

$now = time();
$chats = array_filter(telegram_guard_list(), static fn (array $chat): bool => ($chat['strikes'] ?? 0) > 0 || ($chat['blocked_until'] ?? 0) > $now);
if ($chats === []) {
    echo "Keine gesperrten oder auffälligen Chats.\n";
    exit(0);
}

uasort($chats, static fn (array $first, array $second): int => ($second['blocked_until'] ?? 0) <=> ($first['blocked_until'] ?? 0));
foreach ($chats as $chatId => $chat) {
    $users = array_column(telegram_users_for_chat((string) $chatId), 'username');
    $strikes = (int) ($chat['strikes'] ?? 0);
    printf(
        "%-16s %-28s %s%s\n",
        $chatId,
        ($chat['blocked_until'] ?? 0) > $now ? 'gesperrt bis ' . date('d.m. H:i', $chat['blocked_until']) : 'nicht gesperrt',
        $strikes === 0 ? 'kein Verstoß' : $strikes . ($strikes === 1 ? ' Verstoß' : ' Verstöße') . ', letzter ' . date('d.m. H:i', (int) $chat['last_strike_at']),
        $users !== [] ? ' · verbunden mit ' . implode(', ', $users) : '',
    );
}
