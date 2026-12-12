<?php

declare(strict_types=1);

function tankerkoenig_get(string $endpoint, array $params): array
{
    $params['apikey'] = (string) config_value('tankerkonig_api_key', '');
    $baseUrl = rtrim((string) config_value('tankerkoenig_base_url', 'https://creativecommons.tankerkoenig.de/json'), '/') . '/';
    $response = http_request('GET', $baseUrl . $endpoint . '?' . http_build_query($params), [], null, 8);
    $decoded = json_decode($response['body'], true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Tankerkönig liefert keine gültige Antwort (HTTP ' . $response['status'] . ').');
    }
    if (($decoded['ok'] ?? false) !== true) {
        throw new RuntimeException((string) ($decoded['message'] ?? 'Tankerkönig hat die Anfrage abgelehnt.'));
    }

    return $decoded;
}

/**
 * Aktuelle Preise für beliebig viele Tankstellen (prices.php nimmt max. 10 IDs je Anfrage).
 *
 * @param list<string> $stationIds
 * @return array<string, array{status: string, e5: ?float, e10: ?float, diesel: ?float}>
 */
function tankerkoenig_prices(array $stationIds): array
{
    $result = [];
    $stationIds = array_values(array_unique(array_filter($stationIds, 'valid_station_id')));
    foreach (array_chunk($stationIds, 10) as $chunk) {
        $response = tankerkoenig_get('prices.php', ['ids' => implode(',', $chunk)]);
        foreach ($response['prices'] ?? [] as $stationId => $entry) {
            $result[(string) $stationId] = [
                'status' => (string) ($entry['status'] ?? 'unknown'),
                'e5' => normalize_price($entry['e5'] ?? null),
                'e10' => normalize_price($entry['e10'] ?? null),
                'diesel' => normalize_price($entry['diesel'] ?? null),
            ];
        }
    }

    return $result;
}

/** Wie lange ein Live-Abruf (z. B. für /current) wiederverwendet wird. */
const LIVE_PRICES_MAX_AGE = 60;

/**
 * Aktuelle Preise auf Abruf: fragt Tankerkönig direkt, verwendet aber Ergebnisse, die
 * jünger als LIVE_PRICES_MAX_AGE Sekunden sind, erneut – so lösen mehrere Befehle kurz
 * hintereinander keine zusätzlichen Anfragen aus.
 *
 * @param list<string> $stationIds
 * @return array{prices: array<string, array{status: string, e5: ?float, e10: ?float, diesel: ?float}>, fetched_at: int}
 */
function tankerkoenig_prices_live(array $stationIds, int $now): array
{
    $path = data_path('live-prices.json');
    $cache = json_file_read($path, []);
    $missing = array_values(array_filter($stationIds, static fn (string $id): bool => ($cache[$id]['t'] ?? 0) < $now - LIVE_PRICES_MAX_AGE));

    if ($missing !== []) {
        $fetched = tankerkoenig_prices($missing);
        json_file_update($path, [], static function (array &$data) use ($fetched, $missing, $now): void {
            foreach ($data as $id => $entry) {
                if (($entry['t'] ?? 0) < $now - 3600) {
                    unset($data[$id]);
                }
            }
            foreach ($missing as $id) {
                $data[$id] = ['t' => $now, 'price' => $fetched[$id] ?? null];
            }
        });
        foreach ($missing as $id) {
            $cache[$id] = ['t' => $now, 'price' => $fetched[$id] ?? null];
        }
    }

    $prices = [];
    $fetchedAt = $now;
    foreach ($stationIds as $id) {
        if (isset($cache[$id]['price'])) {
            $prices[$id] = $cache[$id]['price'];
            $fetchedAt = min($fetchedAt, (int) $cache[$id]['t']);
        }
    }

    return ['prices' => $prices, 'fetched_at' => $fetchedAt];
}

function normalize_price(mixed $value): ?float
{
    return is_numeric($value) && (float) $value > 0 ? round((float) $value, 3) : null;
}

/**
 * Stammdaten (Name, Adresse) aus dem lokalen Cache; fehlende werden optional per detail.php geholt.
 */
function station_meta(string $stationId, bool $fetchIfMissing = false): ?array
{
    $cache = json_file_read(data_path('stations-cache.json'), []);
    if (isset($cache[$stationId]) || !$fetchIfMissing) {
        return $cache[$stationId] ?? null;
    }

    $response = tankerkoenig_get('detail.php', ['id' => $stationId]);
    if (!is_array($response['station'] ?? null)) {
        return null;
    }
    station_meta_store([$response['station']]);

    return station_meta($stationId);
}

/**
 * @param list<array> $stations Tankerkönig-Stationen aus list.php oder detail.php
 */
function station_meta_store(array $stations): void
{
    $entries = [];
    foreach ($stations as $station) {
        $stationId = (string) ($station['id'] ?? '');
        if (!valid_station_id($stationId)) {
            continue;
        }
        $clean = static fn (string $value): string => trim((string) preg_replace('/\s+/u', ' ', $value));
        $entries[$stationId] = [
            'name' => $clean((string) ($station['name'] ?? '')),
            'brand' => $clean((string) ($station['brand'] ?? '')),
            'street' => $clean(($station['street'] ?? '') . ' ' . ($station['houseNumber'] ?? '')),
            'place' => $clean(($station['postCode'] ?? '') . ' ' . ($station['place'] ?? '')),
            'updated_at' => time(),
        ];
    }
    if ($entries === []) {
        return;
    }

    json_file_update(data_path('stations-cache.json'), [], static function (array &$cache) use ($entries): void {
        foreach ($entries as $stationId => $entry) {
            $cache[$stationId] = $entry;
        }
    });
}

function station_label(string $stationId, ?array $meta = null): string
{
    $meta ??= station_meta($stationId);
    if ($meta === null) {
        return 'Tankstelle ' . substr($stationId, 0, 8);
    }

    $name = $meta['brand'] !== '' ? $meta['brand'] : $meta['name'];
    $location = $meta['street'] !== '' ? $meta['street'] : $meta['place'];

    return trim($name . ($location !== '' ? ', ' . $location : ''));
}
