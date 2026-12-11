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

function telegram_send(string $chatId, string $title, string $body): void
{
    $html = '<b>' . htmlspecialchars($title, ENT_NOQUOTES, 'UTF-8') . "</b>\n" . htmlspecialchars($body, ENT_NOQUOTES, 'UTF-8');
    telegram_send_html($chatId, $html);
}

function telegram_send_html(string $chatId, string $html): void
{
    telegram_api('sendMessage', ['chat_id' => $chatId, 'text' => $html, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true]);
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

/** Beantwortet eine eingehende Bot-Nachricht. */
function telegram_handle_message(array $message): void
{
    $chatId = (string) ($message['chat']['id'] ?? '');
    $text = trim((string) ($message['text'] ?? ''));
    if ($chatId === '' || $text === '') {
        return;
    }
    if (($message['chat']['type'] ?? '') !== 'private') {
        telegram_send_html($chatId, 'Tankradar funktioniert nur im privaten Chat mit dem Bot.');

        return;
    }

    $command = strtolower((string) preg_replace('/@\w+$/', '', strtok($text, " \n")));
    if ($command === '/start' || $command === '/code') {
        $code = telegram_issue_code($chatId, (string) ($message['from']['first_name'] ?? ''));
        $linked = array_column(array_filter(users_all(), static fn (array $user): bool => (string) ($user['telegram_chat_id'] ?? '') === $chatId), 'username');
        telegram_send_html($chatId, "Dein Tankradar-Code:\n\n<code>" . telegram_format_code($code) . "</code>\n\n"
            . 'Gib ihn im Portal unter <b>Menü → Einstellungen → Verknüpfungen</b> ein. Er ist ' . intdiv(TELEGRAM_CODE_TTL_SECONDS, 60) . ' Minuten gültig.'
            . ($linked !== [] ? "\n\nDieser Chat ist bereits verbunden mit: " . htmlspecialchars(implode(', ', $linked), ENT_NOQUOTES, 'UTF-8') . '.' : ''));

        return;
    }
    if ($command === '/stop') {
        $count = telegram_unlink_chat($chatId);
        telegram_send_html($chatId, $count > 0 ? 'Verbindung getrennt. Du bekommst hier keine Preisalarme mehr.' : 'Dieser Chat ist mit keinem Tankradar-Konto verbunden.');

        return;
    }

    telegram_send_html($chatId, "<b>Tankradar</b>\n/start – Code zum Verbinden mit dem Portal\n/stop – Verbindung trennen");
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
            telegram_send((string) $user['telegram_chat_id'], $message['title'], $message['body']);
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
