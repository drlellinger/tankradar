<?php

declare(strict_types=1);

/* ---------- Telegram ---------- */

/*
 * Verknüpfung: Der Benutzer schickt /start an den Bot. Der Bot-Dienst (bin/telegram-bot.php)
 * antwortet mit einem einmaligen Code, der im Portal eingegeben wird. Codes liegen in
 * data/telegram-codes.json, Bot-Zustand (Offset, Name, letzter Poll) in data/telegram-state.json.
 */

const TELEGRAM_CODE_TTL_SECONDS = 900;
const TELEGRAM_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const TELEGRAM_MAX_ATTEMPTS = 5;

function telegram_configured(): bool
{
    return config_value('telegram_bot_token') !== null;
}

function telegram_api(string $method, array $params = [], int $timeout = 15): mixed
{
    if (!telegram_configured()) {
        throw new RuntimeException('Telegram ist nicht konfiguriert (telegram_bot_token in config.php bzw. TELEGRAM_BOT_TOKEN).');
    }

    $response = http_request(
        'POST',
        rtrim((string) config_value('telegram_api_url', 'https://api.telegram.org'), '/') . '/bot' . config_value('telegram_bot_token') . '/' . $method,
        ['Content-Type' => 'application/json'],
        json_encode($params, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        $timeout,
    );
    $decoded = json_decode($response['body'], true);
    if (!is_array($decoded) || ($decoded['ok'] ?? false) !== true) {
        throw new RuntimeException('Telegram: ' . (string) ($decoded['description'] ?? 'HTTP ' . $response['status']), (int) ($decoded['error_code'] ?? $response['status']));
    }

    return $decoded['result'] ?? null;
}

function telegram_send(string $chatId, string $title, string $body, ?array $markup = null): void
{
    $html = '<b>' . htmlspecialchars($title, ENT_NOQUOTES, 'UTF-8') . "</b>\n" . htmlspecialchars($body, ENT_NOQUOTES, 'UTF-8');
    telegram_send_html($chatId, $html, $markup);
}

/** @param array|null $markup z. B. telegram_portal_markup() für den Button „In Tankradar öffnen“ */
function telegram_send_html(string $chatId, string $html, ?array $markup = null): void
{
    $params = ['chat_id' => $chatId, 'text' => $html, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
    if ($markup !== null) {
        $params['reply_markup'] = $markup;
    }
    telegram_api('sendMessage', $params);
}

function telegram_state(): array
{
    return json_file_read(data_path('telegram-state.json'), []);
}

function telegram_state_update(array $changes): void
{
    json_file_update(data_path('telegram-state.json'), [], static function (array &$state) use ($changes): void {
        $state = array_replace($state, $changes);
    });
}

/**
 * Benutzername des Bots für den t.me-Link. Normalerweise schreibt ihn der
 * Bot-Dienst beim Start; läuft der (noch) nicht, wird einmal getMe gefragt –
 * höchstens alle 10 Minuten, damit die Einstellungsseite nicht bremst.
 */
function telegram_bot_username(): ?string
{
    $valid = static fn (mixed $name): bool => is_string($name) && preg_match('/^[A-Za-z0-9_]{5,32}$/', $name) === 1;
    $state = telegram_state();
    if ($valid($state['bot_username'] ?? null)) {
        return $state['bot_username'];
    }
    if (!telegram_configured() || (int) ($state['bot_username_checked_at'] ?? 0) > time() - 600) {
        return null;
    }
    telegram_state_update(['bot_username_checked_at' => time()]);
    try {
        $name = telegram_api('getMe', [], 5)['username'] ?? null;
    } catch (Throwable) {
        return null;
    }
    if (!$valid($name)) {
        return null;
    }
    telegram_state_update(['bot_username' => $name]);
    return $name;
}

function telegram_normalize_code(string $code): string
{
    return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
}

function telegram_format_code(string $code): string
{
    return substr($code, 0, 4) . '-' . substr($code, 4);
}

/** Erzeugt einen neuen Code für einen Chat (ersetzt einen älteren Code desselben Chats). */
function telegram_issue_code(string $chatId, string $name): string
{
    $code = '';
    for ($i = 0; $i < 8; $i++) {
        $code .= TELEGRAM_CODE_ALPHABET[random_int(0, strlen(TELEGRAM_CODE_ALPHABET) - 1)];
    }

    json_file_update(data_path('telegram-codes.json'), [], static function (array &$codes) use ($code, $chatId, $name): void {
        $now = time();
        $codes = array_filter($codes, static fn (array $entry): bool => $entry['expires_at'] > $now && $entry['chat_id'] !== $chatId);
        $codes[$code] = ['chat_id' => $chatId, 'name' => $name, 'expires_at' => $now + TELEGRAM_CODE_TTL_SECONDS];
    });

    return $code;
}

/**
 * Löst einen Code für den angemeldeten Benutzer ein. Begrenzt Fehlversuche pro Benutzer.
 *
 * @return string Chat-ID
 */
function telegram_redeem_code(string $userId, string $input): string
{
    $code = telegram_normalize_code($input);
    $now = time();

    $attempts = user_update($userId, static function (array &$user) use ($now): array {
        $attempts = $user['telegram_attempts'] ?? ['count' => 0, 'since' => $now];
        if ($attempts['since'] < $now - TELEGRAM_CODE_TTL_SECONDS) {
            $attempts = ['count' => 0, 'since' => $now];
        }
        $attempts['count']++;
        $user['telegram_attempts'] = $attempts;

        return $attempts;
    });
    if ($attempts['count'] > TELEGRAM_MAX_ATTEMPTS) {
        throw new RuntimeException('Zu viele Versuche. Bitte in 15 Minuten erneut probieren.');
    }

    $chatId = json_file_update(data_path('telegram-codes.json'), [], static function (array &$codes) use ($code, $now): ?string {
        $entry = $codes[$code] ?? null;
        unset($codes[$code]);

        return $entry !== null && $entry['expires_at'] > $now ? $entry['chat_id'] : null;
    });
    if ($chatId === null) {
        throw new InvalidArgumentException('Code ungültig oder abgelaufen. Schicke /start an den Bot, um einen neuen zu bekommen.');
    }

    user_update($userId, static function (array &$user) use ($chatId): void {
        $user['telegram_chat_id'] = $chatId;
        unset($user['telegram_attempts'], $user['telegram_link']);
    });

    return $chatId;
}

/** Trennt alle Benutzer, die mit diesem Chat verbunden sind. */
function telegram_unlink_chat(string $chatId): int
{
    return json_file_update(data_path('users.json'), [], static function (array &$users) use ($chatId): int {
        $count = 0;
        foreach ($users as &$user) {
            if ((string) ($user['telegram_chat_id'] ?? '') === $chatId) {
                unset($user['telegram_chat_id']);
                $count++;
            }
        }
        unset($user);

        return $count;
    });
}

/**
 * Beantwortet eine eingehende Bot-Nachricht.
 *
 * @SuppressWarnings("PHPMD.EmptyCatchBlock") Die Tipp-Anzeige (sendChatAction) ist optional.
 * @SuppressWarnings("PHPMD.CyclomaticComplexity") Bestehende Schuld, beim nächsten Umbau aufteilen.
 * @SuppressWarnings("PHPMD.NPathComplexity")
 * @SuppressWarnings("PHPMD.ExcessiveMethodLength")
 */
function telegram_handle_message(array $message): void
{
    $chatId = (string) ($message['chat']['id'] ?? '');
    if ($chatId === '') {
        return;
    }
    $text = trim((string) ($message['text'] ?? ''));
    $private = ($message['chat']['type'] ?? '') === 'private';
    $command = $text === '' ? '' : strtolower((string) preg_replace('/@\w+$/', '', (string) strtok($text, " \n")));

    // Spam-Schutz: Unbekanntes, Gruppen und das Anfordern von Codes zählen gegen das Limit.
    $now = time();
    // /start erzeugt nur in noch nicht verbundenen Chats einen Code; sonst zeigt es die Befehle.
    // Ein Standort zählt nur in verbundenen Chats als gültige Anfrage.
    $location = $private ? telegram_message_location($message) : null;
    $linkedUsers = $private && ($command === '/start' || $location !== null) ? telegram_users_for_chat($chatId) : [];
    $counted = $location !== null
        ? $linkedUsers === []
        : !$private || !in_array($command, TELEGRAM_KNOWN_COMMANDS, true)
            || (in_array($command, TELEGRAM_COUNTED_COMMANDS, true) && !($command === '/start' && $linkedUsers !== []));
    $guard = telegram_guard_hit($chatId, $counted, $now);
    if ($guard['status'] === 'blocked') {
        return;
    }
    if ($guard['status'] === 'new_block') {
        telegram_send_html($chatId, telegram_guard_block_notice($guard['until'], $now));
        if (function_exists('bot_log')) {
            bot_log('Chat ' . $chatId . ' gesperrt bis ' . date('d.m. H:i', $guard['until']) . '.');
        }

        return;
    }
    if ($location !== null) {
        if ($linkedUsers === []) {
            telegram_send_html($chatId, 'Schick mir deinen Standort, sobald dieser Chat mit deinem Tankradar-Konto verbunden ist. Dann zeige ich dir die günstigsten Tankstellen in der Nähe. Zum Verbinden: /start');

            return;
        }
        try {
            telegram_api('sendChatAction', ['chat_id' => $chatId, 'action' => 'find_location'], 5);
        } catch (Throwable) {
        }
        foreach ($linkedUsers as $user) {
            try {
                [$header, $blocks] = telegram_nearby_message($user, $location[0], $location[1], $now);
            } catch (Throwable) {
                $header = '<b>Tankstellen in der Nähe</b>';
                $blocks = ['Die Preise konnten gerade nicht abgerufen werden. Bitte versuche es gleich noch einmal.'];
            }
            if (count($linkedUsers) > 1) {
                $header .= ' · ' . telegram_escape((string) $user['username']);
            }
            telegram_send_blocks($chatId, $header, $blocks, telegram_portal_markup());
        }

        return;
    }
    if ($text === '') {
        return;
    }
    if (!$private) {
        telegram_send_html($chatId, 'Tankradar funktioniert nur im privaten Chat mit dem Bot.');

        return;
    }

    if ($command === '/start' && $linkedUsers !== []) {
        $names = implode(', ', array_map(static fn (array $user): string => '<b>' . telegram_escape(user_display_name($user)) . '</b>', $linkedUsers));
        telegram_send_html($chatId, "Dieser Chat ist bereits mit {$names} verbunden.\n\n" . telegram_help_html(true), telegram_portal_markup());

        return;
    }
    if ($command === '/start' || $command === '/code') {
        $code = telegram_issue_code($chatId, (string) ($message['from']['first_name'] ?? ''));
        $linked = array_column(telegram_users_for_chat($chatId), 'username');
        telegram_send_html($chatId, ($guard['warn'] ? "⚠️ Du hast in kurzer Zeit viele Codes angefordert. Nutze den neuesten – bei weiteren Anfragen ignoriert der Bot diesen Chat vorübergehend.\n\n" : '')
            . "Dein Tankradar-Code:\n\n<code>" . telegram_format_code($code) . "</code>\n\n"
            . 'Gib ihn im Portal unter <b>Menü → Einstellungen → Verknüpfungen</b> ein. Er ist ' . intdiv(TELEGRAM_CODE_TTL_SECONDS, 60) . ' Minuten gültig.'
            . ($linked !== [] ? "\n\nDieser Chat ist bereits verbunden mit: " . htmlspecialchars(implode(', ', $linked), ENT_NOQUOTES, 'UTF-8') . '.' : ''));

        return;
    }
    if ($command === '/stop') {
        $count = telegram_unlink_chat($chatId);
        telegram_send_html($chatId, $count > 0 ? 'Verbindung getrennt. Du bekommst hier keine Preisalarme mehr.' : 'Dieser Chat ist mit keinem Tankradar-Konto verbunden.');

        return;
    }
    if ($command === '/current' || $command === '/stats') {
        $users = telegram_users_for_chat($chatId);
        if ($users === []) {
            telegram_send_html($chatId, 'Dieser Chat ist mit keinem Tankradar-Konto verbunden. Schicke /start, um einen Code zum Verbinden zu bekommen.');

            return;
        }
        if ($command === '/current') {
            try {
                telegram_api('sendChatAction', ['chat_id' => $chatId, 'action' => 'typing'], 5);
            } catch (Throwable) {
            }
        }
        foreach ($users as $user) {
            [$header, $blocks] = $command === '/current' ? telegram_current_message($user, time()) : telegram_stats_message($user, time());
            if (count($users) > 1) {
                $header .= ' · ' . telegram_escape((string) $user['username']);
            }
            telegram_send_blocks($chatId, $header, $blocks, telegram_portal_markup());
        }

        return;
    }

    telegram_send_html($chatId, ($guard['warn'] ? "⚠️ Bitte schicke nur die Befehle unten. Bei weiteren ungültigen Nachrichten ignoriert der Bot diesen Chat vorübergehend.\n\n" : '')
        . telegram_help_html(telegram_users_for_chat($chatId) !== []));
}

/** Befehlsliste; verbundene Chats sehen /code statt /start. */
function telegram_help_html(bool $linked): string
{
    return "<b>Befehle</b>\n/current – aktuelle Preise deiner Favoriten\n/stats – 7-Tage-Statistik deiner Favoriten\n"
        . ($linked
            ? "/code – Code, um ein weiteres Tankradar-Konto zu verbinden\n/stop – Verbindung trennen\nStandort schicken – günstigste Tankstellen in der Nähe"
            : '/start – Code zum Verbinden mit dem Portal');
}

/** Befehle, die nicht als sinnlose Anfrage zählen. */
const TELEGRAM_KNOWN_COMMANDS = ['/start', '/code', '/stop', '/current', '/stats', '/help', '/hilfe'];

/** Gültige Befehle, die trotzdem gegen das Spam-Limit zählen (jeder erzeugt einen neuen Code). */
const TELEGRAM_COUNTED_COMMANDS = ['/start', '/code'];

/** Befehle für das Telegram-Menü (setMyCommands). */
const TELEGRAM_COMMANDS = [
    ['command' => 'current', 'description' => 'Aktuelle Preise deiner Favoriten'],
    ['command' => 'stats', 'description' => '7-Tage-Statistik deiner Favoriten'],
    ['command' => 'start', 'description' => 'Mit Tankradar verbinden bzw. Befehle anzeigen'],
    ['command' => 'stop', 'description' => 'Verbindung trennen'],
];

/** Telegram erlaubt 4096 Zeichen pro Nachricht; etwas Luft für Entities lassen. */
const TELEGRAM_MESSAGE_LIMIT = 4000;

function telegram_escape(string $text): string
{
    return htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');
}

/** @return list<array> Benutzer, die mit diesem Chat verbunden sind. */
function telegram_users_for_chat(string $chatId): array
{
    return array_values(array_filter(users_all(), static fn (array $user): bool => (string) ($user['telegram_chat_id'] ?? '') === $chatId));
}

/** Schickt Kopfzeile und Blöcke; wird die Nachricht zu lang, auf mehrere aufgeteilt. */
function telegram_send_blocks(string $chatId, string $header, array $blocks, ?array $markup = null): void
{
    $message = $header;
    foreach ($blocks as $block) {
        if (mb_strlen($message . "\n\n" . $block) > TELEGRAM_MESSAGE_LIMIT) {
            telegram_send_html($chatId, $message);
            $message = $block;
            continue;
        }
        $message .= "\n\n" . $block;
    }
    telegram_send_html($chatId, $message, $markup);
}

/**
 * Favoriten eines Benutzers mit ihrer aufgezeichneten Historie. Der Worker schreibt jeden
 * Preiswechsel mit; der letzte Eintrag ist also der aktuell gültige Preis.
 *
 * @return list<array{id: string, label: string, entries: list<array>, current: ?array}>
 */
function telegram_favorites(array $user): array
{
    $favorites = [];
    foreach (array_unique(array_filter($user['favorites'] ?? [], static fn (mixed $id): bool => is_string($id) && valid_station_id($id))) as $stationId) {
        $entries = history_entries($stationId);
        $favorites[] = ['id' => $stationId, 'label' => station_label($stationId), 'entries' => $entries, 'current' => $entries === [] ? null : $entries[count($entries) - 1]];
    }

    return $favorites;
}

/** Kraftstoffe aus der Einstellung der Tagesübersicht, ohne Einstellung alle. */
function user_fuels(array $user): array
{
    $fuel = $user['summary_fuel'] ?? '';

    return in_array($fuel, HISTORY_FUELS, true) ? [$fuel] : HISTORY_FUELS;
}

function telegram_no_favorites(): string
{
    return 'Du hast noch keine Favoriten. Markiere Tankstellen im Portal mit ☆, dann zeichnet Tankradar ihre Preise auf.';
}

/**
 * @return array{0: string, 1: list<string>} Kopfzeile und ein Block pro Tankstelle, günstigste zuerst.
 *
 * @SuppressWarnings("PHPMD.EmptyCatchBlock") Die Historie zu ergänzen ist optional, die Antwort geht vor.
 * @SuppressWarnings("PHPMD.CyclomaticComplexity") Bestehende Schuld, beim nächsten Umbau aufteilen.
 * @SuppressWarnings("PHPMD.NPathComplexity")
 */
function telegram_current_message(array $user, int $now): array
{
    $favorites = telegram_favorites($user);
    if ($favorites === []) {
        return ['<b>Aktuelle Preise</b>', [telegram_no_favorites()]];
    }

    // Live bei Tankerkönig abfragen; schlägt das fehl, gilt der zuletzt aufgezeichnete Stand.
    $live = null;
    try {
        $live = tankerkoenig_prices_live(array_column($favorites, 'id'), $now);
    } catch (Throwable) {
        $live = null;
    }

    $fuels = user_fuels($user);
    $rows = [];
    $hasReference = false;
    foreach ($favorites as $favorite) {
        $current = $favorite['current'];
        $closed = false;
        $livePrice = $live['prices'][$favorite['id']] ?? null;
        if ($livePrice !== null) {
            $closed = $livePrice['status'] !== 'open';
            if (!$closed) {
                $current = $livePrice;
                // Der Abruf ergänzt gleich die Historie (nur bei Änderung wird geschrieben).
                try {
                    history_append($favorite['id'], $livePrice, $live['fetched_at']);
                } catch (Throwable) {
                }
            }
        }

        $lines = [];
        foreach ($closed ? [] : $fuels as $fuel) {
            $price = $current[$fuel] ?? null;
            if ($price === null) {
                continue;
            }
            $stats = history_stats($favorite['entries'], $fuel, $now - ALERT_WINDOW_SECONDS, $now);
            $isLow = $stats !== null && $stats['covered'] >= ALERT_MIN_COVERAGE_SECONDS && $price <= $stats['min'] + 0.0005;
            $line = (count($fuels) > 1 ? FUEL_LABELS[$fuel] . ': ' : '') . '<b>' . format_price($price) . '</b>' . ($isLow ? ' · 7-Tage-Tief' : '');
            $reference = telegram_same_time_line($favorite['entries'], $fuel, $now);
            if ($reference !== null) {
                $line .= "\n<i>" . $reference . '</i>';
                $hasReference = true;
            }
            $lines[] = $line;
        }
        $rows[] = [
            'sort' => $closed ? PHP_FLOAT_MAX : ($current[$fuels[0]] ?? PHP_FLOAT_MAX),
            'text' => '<b>' . telegram_escape($favorite['label']) . "</b>\n"
                . ($closed ? 'Geschlossen' : ($lines === [] ? 'Keine Preise verfügbar.' : implode("\n", $lines))),
        ];
    }
    usort($rows, static fn (array $first, array $second): int => $first['sort'] <=> $second['sort']);

    $time = static fn (int $timestamp): string => date(date('Y-m-d', $timestamp) === date('Y-m-d', $now) ? 'H:i' : 'd.m. H:i', $timestamp) . ' Uhr';
    $header = '<b>Aktuelle Preise' . (count($fuels) === 1 ? ' ' . FUEL_LABELS[$fuels[0]] : '') . '</b>';
    if ($live !== null) {
        $header .= "\nStand: " . $time($live['fetched_at']);
    } else {
        // Zeitpunkt des jüngsten aufgezeichneten Preises (Worker oder früheres /current).
        $recorded = 0;
        foreach ($favorites as $favorite) {
            $recorded = max($recorded, (int) ($favorite['current']['t'] ?? 0));
        }
        $header .= "\n<i>Live-Abruf gerade nicht möglich – zuletzt aufgezeichneter Stand"
            . ($recorded > 0 ? ' von ' . $time($recorded) : '') . '.</i>';
    }
    if ($hasReference) {
        $header .= "\n<i>Darunter: gestern und Ø der letzten Tage, jeweils zur selben Uhrzeit.</i>";
    }

    return [$header, array_column($rows, 'text')];
}

/**
 * Vergleichszeile für /current, z. B. „gestern 1,819 · Ø 7 Tage 1,805“; null ohne Daten.
 * Der Durchschnitt erscheint erst ab zwei Tagen, sonst wäre er nur der Vortageswert.
 */
function telegram_same_time_line(array $entries, string $fuel, int $now): ?string
{
    $reference = history_same_time($entries, $fuel, $now);
    $number = static fn (float $price): string => number_format($price, 3, ',', '.');
    $parts = [];
    if ($reference['yesterday'] !== null) {
        $parts[] = 'gestern ' . $number($reference['yesterday']);
    }
    if ($reference['avg'] !== null && $reference['days'] >= 2) {
        $parts[] = 'Ø ' . $reference['days'] . ' Tage ' . $number($reference['avg']);
    }

    return $parts === [] ? null : implode(' · ', $parts);
}

/**
 * @return array{0: string, 1: list<string>} Kopfzeile und ein Block pro Tankstelle.
 *
 * @SuppressWarnings("PHPMD.CyclomaticComplexity") Bestehende Schuld, beim nächsten Umbau aufteilen.
 * @SuppressWarnings("PHPMD.NPathComplexity")
 */
function telegram_stats_message(array $user, int $now): array
{
    $favorites = telegram_favorites($user);
    $fuels = user_fuels($user);
    $header = '<b>Statistik der letzten 7 Tage' . (count($fuels) === 1 ? ' · ' . FUEL_LABELS[$fuels[0]] : '') . '</b>';
    if ($favorites === []) {
        return [$header, [telegram_no_favorites()]];
    }

    $number = static fn (float $price): string => number_format($price, 3, ',', '.');
    $cents = static fn (float $difference): string => ($difference > 0.0005 ? '+' : ($difference < -0.0005 ? '−' : '±')) . number_format(abs($difference) * 100, 1, ',', '') . ' ct';
    $blocks = [];
    foreach ($favorites as $favorite) {
        $lines = [];
        $covered = 0;
        foreach ($fuels as $fuel) {
            $stats = history_stats($favorite['entries'], $fuel, $now - ALERT_WINDOW_SECONDS, $now);
            if ($stats === null) {
                continue;
            }
            $covered = max($covered, $stats['covered']);
            $price = $favorite['current'][$fuel] ?? null;
            $lines[] = (count($fuels) > 1 ? FUEL_LABELS[$fuel] . ': ' : '')
                . 'Ø <b>' . format_price($stats['avg']) . '</b> · ' . $number($stats['min']) . '–' . $number($stats['max']) . ' €'
                . ($price !== null ? ' · jetzt ' . $cents($price - $stats['avg']) : '');
        }
        if ($lines !== [] && $covered < ALERT_WINDOW_SECONDS - 3600) {
            $lines[] = '<i>Daten erst für ' . number_format($covered / 86400, 1, ',', '') . ' Tage</i>';
        }
        $blocks[] = '<b>' . telegram_escape($favorite['label']) . "</b>\n"
            . ($lines === [] ? 'Noch keine Preise aufgezeichnet.' : implode("\n", $lines));
    }

    return [$header, $blocks];
}

/* ---------- Web-Push-Abonnements ---------- */

function push_subscriptions_for_user(string $userId): array
{
    return array_values(array_filter(
        json_file_read(data_path('push-subscriptions.json'), []),
        static fn (array $subscription): bool => ($subscription['user_id'] ?? '') === $userId,
    ));
}

function push_subscription_remove(string $endpoint, ?string $userId = null): void
{
    json_file_update(data_path('push-subscriptions.json'), [], static function (array &$subscriptions) use ($endpoint, $userId): void {
        $subscriptions = array_values(array_filter(
            $subscriptions,
            static fn (array $subscription): bool => $subscription['endpoint'] !== $endpoint || ($userId !== null && $subscription['user_id'] !== $userId),
        ));
    });
}

/* ---------- Versand an alle Kanäle eines Benutzers ---------- */

/**
 * @param array{title: string, body: string, tag?: string, url?: string} $message
 * @return array{sent: int, errors: list<string>}
 */
function notify_user(array $user, array $message): array
{
    $sent = 0;
    $errors = [];
    $message += ['tag' => 'tankradar', 'url' => 'app.php'];

    if (!empty($user['telegram_chat_id']) && telegram_configured()) {
        try {
            telegram_send((string) $user['telegram_chat_id'], $message['title'], $message['body'], telegram_portal_markup());
            $sent++;
        } catch (Throwable $exception) {
            $errors[] = $exception->getMessage();
        }
    }

    foreach (push_subscriptions_for_user((string) $user['id']) as $subscription) {
        try {
            $status = webpush_send($subscription, $message);
            if ($status === 404 || $status === 410) {
                push_subscription_remove($subscription['endpoint']);
            } elseif ($status >= 200 && $status < 300) {
                $sent++;
            } else {
                $errors[] = 'Push-Dienst antwortet mit HTTP ' . $status;
            }
        } catch (Throwable $exception) {
            $errors[] = 'Push: ' . $exception->getMessage();
        }
    }

    return ['sent' => $sent, 'errors' => $errors];
}

function user_has_channel(array $user): bool
{
    return (!empty($user['telegram_chat_id']) && telegram_configured()) || push_subscriptions_for_user((string) $user['id']) !== [];
}
