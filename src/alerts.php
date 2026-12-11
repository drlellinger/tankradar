<?php

declare(strict_types=1);

/*
 * Preisalarme liegen in data/alerts.json:
 * {id, user_id, station_id, fuel, type, value, enabled, armed, last_triggered_at, last_price, created_at}
 *
 * type "below":     Preis <= value (€)
 * type "week_low":  Preis <= Tiefstpreis der letzten 7 Tage
 * type "under_avg": Preis <= 7-Tage-Durchschnitt − value (€)
 *
 * Ein Alarm löst einmal aus und wird erst wieder scharf, wenn der Preis um
 * alert_rearm_margin über die Auslöseschwelle gestiegen ist (keine Benachrichtigungsflut).
 */

const ALERT_TYPES = ['below', 'week_low', 'under_avg'];
const ALERT_WINDOW_SECONDS = 7 * 86400;
const ALERT_MIN_COVERAGE_SECONDS = 2 * 86400;

function alerts_all(): array
{
    return json_file_read(data_path('alerts.json'), []);
}

function alerts_for_user(string $userId): array
{
    return array_values(array_filter(alerts_all(), static fn (array $alert): bool => ($alert['user_id'] ?? '') === $userId));
}

/**
 * Auslöseschwelle eines Alarms anhand der Historie *vor* dem aktuellen Preis.
 * null = noch nicht genug Daten.
 */
function alert_target(array $alert, array $historyEntries, int $now): ?float
{
    if ($alert['type'] === 'below') {
        return (float) $alert['value'];
    }

    $stats = history_stats($historyEntries, $alert['fuel'], $now - ALERT_WINDOW_SECONDS, $now);
    if ($stats === null || $stats['covered'] < ALERT_MIN_COVERAGE_SECONDS) {
        return null;
    }

    return match ($alert['type']) {
        'week_low' => $stats['min'],
        'under_avg' => round($stats['avg'] - (float) $alert['value'], 3),
        default => null,
    };
}

/**
 * Aktualisiert den Zustand des Alarms und gibt true zurück, wenn benachrichtigt werden soll.
 */
function alert_evaluate(array &$alert, ?float $price, ?float $target, int $now): bool
{
    if ($price === null || !($alert['enabled'] ?? true)) {
        return false;
    }

    // Auch ohne Schwelle (Historie noch zu kurz) den aktuellen Preis für die Anzeige merken.
    $alert['last_price'] = $price;
    $alert['last_target'] = $target;
    if ($target === null) {
        return false;
    }

    $margin = (float) config_value('alert_rearm_margin', 0.02);
    $armed = $alert['armed'] ?? true;

    if ($armed && $price <= $target + 0.0005) {
        $alert['armed'] = false;
        $alert['last_triggered_at'] = $now;
        $alert['triggered_price'] = $price;

        return true;
    }

    if (!$armed && $price >= $target + $margin - 0.0005) {
        $alert['armed'] = true;
    }

    return false;
}

function alert_description(array $alert): string
{
    $fuel = FUEL_LABELS[$alert['fuel']] ?? $alert['fuel'];

    return match ($alert['type']) {
        'below' => $fuel . ' unter ' . format_price((float) $alert['value']),
        'week_low' => $fuel . ' auf 7-Tage-Tief',
        'under_avg' => $fuel . ' ' . number_format((float) $alert['value'] * 100, 1, ',', '') . ' ct unter 7-Tage-Schnitt',
        default => $fuel,
    };
}

function alert_message(array $alert, string $stationLabel, float $price, float $target): array
{
    $fuel = FUEL_LABELS[$alert['fuel']] ?? $alert['fuel'];
    $detail = match ($alert['type']) {
        'below' => 'Deine Grenze: ' . format_price($target),
        'week_low' => 'Bisheriges 7-Tage-Tief: ' . format_price($target),
        'under_avg' => 'Schwelle (Schnitt − ' . number_format((float) $alert['value'] * 100, 1, ',', '') . ' ct): ' . format_price($target),
        default => '',
    };

    return [
        'title' => $fuel . ' für ' . format_price($price),
        'body' => $stationLabel . "\n" . $detail,
        'tag' => 'alert-' . $alert['id'],
    ];
}
