<?php

declare(strict_types=1);

/*
 * Preishistorie: eine JSONL-Datei pro Tankstelle unter data/history/.
 * Jede Zeile ist ein Preiswechsel {"t":unix,"e5":…,"e10":…,"diesel":…}; ein Preis gilt
 * bis zur nächsten Zeile. Unveränderte Preise werden nicht erneut geschrieben.
 */

const HISTORY_FUELS = ['e5', 'e10', 'diesel'];

function history_path(string $stationId): string
{
    if (!valid_station_id($stationId)) {
        throw new InvalidArgumentException('Ungültige Tankstellen-ID.');
    }

    return data_path('history/' . $stationId . '.jsonl');
}

/**
 * @return list<array{t: int, e5: ?float, e10: ?float, diesel: ?float}>
 */
function history_entries(string $stationId): array
{
    $path = history_path($stationId);
    if (!is_file($path)) {
        return [];
    }

    $entries = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $entry = json_decode($line, true);
        if (is_array($entry) && isset($entry['t'])) {
            $entries[] = [
                't' => (int) $entry['t'],
                'e5' => normalize_price($entry['e5'] ?? null),
                'e10' => normalize_price($entry['e10'] ?? null),
                'diesel' => normalize_price($entry['diesel'] ?? null),
            ];
        }
    }

    return $entries;
}

/**
 * Einträge ab $since inklusive des zuletzt davor gültigen Eintrags (der Preis, der zu $since galt).
 */
function history_since(array $entries, int $since): array
{
    $result = [];
    $previous = null;
    foreach ($entries as $entry) {
        if ($entry['t'] < $since) {
            $previous = $entry;
            continue;
        }
        $result[] = $entry;
    }

    return $previous === null ? $result : [$previous, ...$result];
}

function history_append(string $stationId, array $prices, int $time): bool
{
    $entry = ['t' => $time];
    foreach (HISTORY_FUELS as $fuel) {
        $entry[$fuel] = $prices[$fuel] ?? null;
    }
    if ($entry['e5'] === null && $entry['e10'] === null && $entry['diesel'] === null) {
        return false;
    }

    $entries = history_entries($stationId);
    $last = end($entries);
    if ($last !== false && $last['e5'] === $entry['e5'] && $last['e10'] === $entry['e10'] && $last['diesel'] === $entry['diesel']) {
        return false;
    }

    $path = history_path($stationId);
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0700, true);
    }
    file_put_contents($path, json_encode($entry, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);

    return true;
}

function history_prune(string $stationId, int $keepSince): void
{
    $entries = history_entries($stationId);
    $kept = history_since($entries, $keepSince);
    if (count($kept) === count($entries)) {
        return;
    }

    $lines = array_map(static fn (array $entry): string => json_encode($entry, JSON_THROW_ON_ERROR) . "\n", $kept);
    file_put_contents(history_path($stationId), implode('', $lines), LOCK_EX);
}

/** Preis eines Kraftstoffs, der zum Zeitpunkt $time galt; null, wenn davor nichts aufgezeichnet ist. */
function history_price_at(array $entries, string $fuel, int $time): ?float
{
    $price = null;
    foreach ($entries as $entry) {
        if ($entry['t'] > $time) {
            break;
        }
        $price = $entry[$fuel] ?? null;
    }

    return $price;
}

/**
 * Vergleichswerte zur selben Uhrzeit: der Preis vor einem Tag und der Mittelwert der Preise
 * an den letzten $days Tagen, jeweils zur selben Ortszeit (Sommerzeitwechsel berücksichtigt).
 * days = Anzahl der Tage, für die ein Preis bekannt war.
 *
 * @return array{yesterday: ?float, avg: ?float, days: int}
 */
function history_same_time(array $entries, string $fuel, int $time, int $days = 7): array
{
    $prices = [];
    for ($day = 1; $day <= $days; $day++) {
        $price = history_price_at($entries, $fuel, (int) strtotime("-{$day} day", $time));
        if ($price !== null) {
            $prices[$day] = $price;
        }
    }

    return [
        'yesterday' => $prices[1] ?? null,
        'avg' => $prices === [] ? null : round(array_sum($prices) / count($prices), 4),
        'days' => count($prices),
    ];
}

/**
 * Kennzahlen eines Kraftstoffs im Zeitraum [$since, $until]: Tiefst-/Höchstpreis und
 * zeitgewichteter Durchschnitt. covered = Sekunden, für die ein Preis bekannt war.
 *
 * @return array{min: float, max: float, avg: float, covered: int}|null
 */
function history_stats(array $entries, string $fuel, int $since, int $until): ?array
{
    $entries = history_since($entries, $since);
    $min = null;
    $max = null;
    $weighted = 0.0;
    $covered = 0;

    foreach ($entries as $index => $entry) {
        $price = $entry[$fuel] ?? null;
        if ($price === null) {
            continue;
        }
        $start = max($entry['t'], $since);
        $end = min($entries[$index + 1]['t'] ?? $until, $until);
        if ($end <= $start) {
            continue;
        }
        $min = $min === null ? $price : min($min, $price);
        $max = $max === null ? $price : max($max, $price);
        $weighted += $price * ($end - $start);
        $covered += $end - $start;
    }

    if ($covered === 0) {
        return null;
    }

    return ['min' => $min, 'max' => $max, 'avg' => round($weighted / $covered, 4), 'covered' => $covered];
}
