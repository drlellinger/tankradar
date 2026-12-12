<?php

declare(strict_types=1);

// Tankradar-Telegram-Bot: beantwortet /start (Verbindungscode), /stop, /current (Favoritenpreise)
// und /stats (7-Tage-Statistik der Favoriten) per Long Polling.
// Läuft dauerhaft – mit Docker als Service "bot", sonst z. B. als systemd-Dienst (siehe README).
// Für den Bot darf kein Webhook gesetzt sein; es darf nur ein Bot-Prozess pro Token laufen.

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Dieses Skript darf nur über die Kommandozeile ausgeführt werden.\n");
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

function bot_log(string $message): void
{
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n");
}

if (!telegram_configured()) {
    bot_log('Telegram ist nicht konfiguriert (telegram_bot_token in config.php bzw. TELEGRAM_BOT_TOKEN) – Bot-Dienst ruht.');
    while (true) {
        sleep(3600);
    }
}

$lockHandle = fopen(data_path('telegram-bot.lock'), 'c');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    bot_log('Ein anderer Bot-Prozess läuft bereits – beende.');
    exit(1);
}

$backoff = 1;
$botName = null;
while ($botName === null) {
    try {
        $me = telegram_api('getMe');
        $botName = (string) ($me['username'] ?? '');
        telegram_state_update(['bot_username' => $botName]);
        telegram_api('setMyCommands', ['commands' => TELEGRAM_COMMANDS]);
        bot_log('Bot @' . $botName . ' gestartet.');
        try {
            bot_log(telegram_sync_menu_button());
        } catch (Throwable $exception) {
            bot_log('Menü-Button konnte nicht gesetzt werden: ' . $exception->getMessage());
        }
    } catch (Throwable $exception) {
        bot_log('Start fehlgeschlagen: ' . $exception->getMessage() . " – neuer Versuch in {$backoff}s.");
        sleep($backoff);
        $backoff = min($backoff * 2, 300);
    }
}

$backoff = 1;
while (true) {
    $startedAt = microtime(true);
    try {
        $offset = (int) (telegram_state()['offset'] ?? 0);
        telegram_state_update(['last_poll_at' => time()]);
        $updates = telegram_api('getUpdates', ['offset' => $offset, 'timeout' => 50, 'allowed_updates' => ['message']], 65);
        telegram_state_update(['last_poll_at' => time()]);
        $backoff = 1;

        foreach ($updates ?? [] as $update) {
            // Offset vor der Verarbeitung sichern, damit eine fehlerhafte Nachricht nicht endlos wiederkommt.
            telegram_state_update(['offset' => (int) $update['update_id'] + 1]);
            if (!isset($update['message'])) {
                continue;
            }
            try {
                telegram_handle_message($update['message']);
                bot_log('Nachricht von Chat ' . ($update['message']['chat']['id'] ?? '?') . ': ' . (isset($update['message']['location']) ? '[Standort]' : strtok((string) ($update['message']['text'] ?? ''), " \n")));
            } catch (Throwable $exception) {
                bot_log('Fehler bei Nachricht: ' . $exception->getMessage());
            }
        }

        // Schutz vor Dauerschleifen, falls der Server nicht wirklich lange wartet.
        if (($updates ?? []) === [] && microtime(true) - $startedAt < 1) {
            sleep(1);
        }
    } catch (Throwable $exception) {
        $hint = $exception->getCode() === 409 ? ' (Webhook gesetzt oder zweiter Bot-Prozess aktiv?)' : '';
        bot_log('getUpdates fehlgeschlagen: ' . $exception->getMessage() . $hint . " – neuer Versuch in {$backoff}s.");
        sleep($backoff);
        $backoff = min($backoff * 2, 300);
    }
}
