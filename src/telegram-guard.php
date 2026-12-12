<?php

declare(strict_types=1);

/*
 * Schutz des Telegram-Bots vor Spam. Pro Chat wird gezählt:
 *   - jede Nachricht (Flut: zu viele Nachrichten in kurzer Zeit) und
 *   - sinnlose Nachrichten (unbekannte Befehle, Freitext, Sticker, Gruppenchats …) sowie
 *     /start und /code, weil jeder Aufruf einen neuen Verbindungscode erzeugt.
 * Wird ein Limit überschritten, ignoriert der Bot den Chat eine Zeit lang. Jeder weitere
 * Verstoß verlängert die Sperre stufenweise; nach einer Woche ohne Verstoß beginnt es von vorn.
 * Ausgehende Preisalarme an verbundene Chats sind davon nicht betroffen.
 *
 * Zustand: data/telegram-guard.json, Verwaltung per bin/telegram-guard.php.
 */

const TELEGRAM_FLOOD_LIMIT = 10;          // Nachrichten …
const TELEGRAM_FLOOD_WINDOW = 60;         // … pro Minute
const TELEGRAM_NONSENSE_LIMIT = 8;        // sinnlose Nachrichten und /start …
const TELEGRAM_NONSENSE_WINDOW = 600;     // … in 10 Minuten
const TELEGRAM_BLOCK_STEPS = [600, 3600, 86400, 7 * 86400];  // Sperrdauer beim 1., 2., 3., ab 4. Verstoß
const TELEGRAM_STRIKE_RESET = 7 * 86400;  // so lange ohne Verstoß, dann zählen Verstöße wieder ab 0

/**
 * Zählt eine eingehende Nachricht und entscheidet, ob sie verarbeitet werden darf.
 *
 * @return array{status: 'ok'|'blocked'|'new_block', until: int, warn: bool}
 *   blocked   = Chat ist gesperrt, Nachricht still ignorieren
 *   new_block = diese Nachricht hat die Sperre ausgelöst, einmal Bescheid geben
 *   warn      = kurz vor dem Limit für sinnlose Nachrichten
 *
 * @SuppressWarnings("PHPMD.CyclomaticComplexity") Bestehende Schuld, beim nächsten Umbau aufteilen.
 */
function telegram_guard_hit(string $chatId, bool $nonsense, int $now): array
{
    return json_file_update(data_path('telegram-guard.json'), [], static function (array &$chats) use ($chatId, $nonsense, $now): array {
        // Aufräumen: Chats ohne Sperre und ohne Verstoß in der letzten Woche vergessen.
        foreach ($chats as $id => $chat) {
            if (($chat['blocked_until'] ?? 0) < $now && ($chat['last_strike_at'] ?? 0) < $now - TELEGRAM_STRIKE_RESET
                && max([0, ...($chat['hits'] ?? []), ...($chat['nonsense'] ?? [])]) < $now - TELEGRAM_NONSENSE_WINDOW) {
                unset($chats[$id]);
            }
        }

        $chat = $chats[$chatId] ?? ['hits' => [], 'nonsense' => [], 'strikes' => 0, 'blocked_until' => 0, 'last_strike_at' => 0];
        if ($chat['blocked_until'] > $now) {
            return ['status' => 'blocked', 'until' => $chat['blocked_until'], 'warn' => false];
        }

        $chat['hits'] = [...array_values(array_filter($chat['hits'], static fn (int $time): bool => $time > $now - TELEGRAM_FLOOD_WINDOW)), $now];
        $chat['nonsense'] = array_values(array_filter($chat['nonsense'], static fn (int $time): bool => $time > $now - TELEGRAM_NONSENSE_WINDOW));
        if ($nonsense) {
            $chat['nonsense'][] = $now;
        }

        $result = ['status' => 'ok', 'until' => 0, 'warn' => $nonsense && count($chat['nonsense']) >= TELEGRAM_NONSENSE_LIMIT - 2];
        if (count($chat['hits']) > TELEGRAM_FLOOD_LIMIT || count($chat['nonsense']) > TELEGRAM_NONSENSE_LIMIT) {
            if ($chat['last_strike_at'] < $now - TELEGRAM_STRIKE_RESET) {
                $chat['strikes'] = 0;
            }
            $duration = TELEGRAM_BLOCK_STEPS[min($chat['strikes'], count(TELEGRAM_BLOCK_STEPS) - 1)];
            $chat['strikes']++;
            $chat['last_strike_at'] = $now;
            $chat['blocked_until'] = $now + $duration;
            $chat['hits'] = [];
            $chat['nonsense'] = [];
            $result = ['status' => 'new_block', 'until' => $chat['blocked_until'], 'warn' => false];
        }
        $chats[$chatId] = $chat;

        return $result;
    });
}

/** @return array<string, array> Alle bekannten Chats mit Sperr-/Verstoßdaten. */
function telegram_guard_list(): array
{
    return json_file_read(data_path('telegram-guard.json'), []);
}

/** Hebt die Sperre auf und setzt die Verstöße zurück. */
function telegram_guard_unblock(string $chatId): bool
{
    return json_file_update(data_path('telegram-guard.json'), [], static function (array &$chats) use ($chatId): bool {
        if (!isset($chats[$chatId])) {
            return false;
        }
        unset($chats[$chatId]);

        return true;
    });
}

function telegram_guard_block_notice(int $until, int $now): string
{
    $format = $until - $now < 86400 && date('Y-m-d', $until) === date('Y-m-d', $now) ? 'H:i' : 'd.m. H:i';

    return 'Zu viele ungültige oder zu schnelle Anfragen. Der Bot beantwortet diesen Chat bis <b>' . date($format, $until) . ' Uhr</b> nicht mehr.'
        . "\nPreisalarme werden weiterhin zugestellt.";
}
