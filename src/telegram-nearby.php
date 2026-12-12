<?php

declare(strict_types=1);

/*
 * Standort im Telegram-Chat: Ein verbundener Nutzer schickt seinen Standort, der Bot antwortet
 * mit den günstigsten geöffneten Tankstellen in der Nähe – für die Spritsorte aus der
 * Einstellung der täglichen Zusammenfassung (ohne Einstellung nach E5 sortiert, alle Preise).
 *
 * Der Standort wird nicht gespeichert. Tankerkönig-Antworten werden nur kurz unter
 * data/cache/nearby-*.json zwischengespeichert und danach gelöscht.
 */

const TELEGRAM_NEARBY_COUNT = 5;
const TELEGRAM_NEARBY_RADII = [5, 10, 25];   // km; Tankerkönig erlaubt höchstens 25
const TELEGRAM_NEARBY_MIN_RESULTS = 3;       // weniger Treffer → nächstgrößerer Umkreis
const TELEGRAM_NEARBY_CACHE_TTL = 180;

/**
 * @return list<array> Tankstellen im Umkreis (list.php, alle Sorten, nach Entfernung)
 *
 * @SuppressWarnings("PHPMD.ErrorControlOperator") Eine parallel gelöschte Cache-Datei ist kein Fehler.
 */
function tankerkoenig_nearby(float $latitude, float $longitude, int $radius, int $now): array
{
    // Abgelaufene Einträge löschen, damit keine standortbezogenen Daten liegen bleiben.
    foreach (glob(data_path('cache/nearby-*.json')) ?: [] as $file) {
        if (filemtime($file) < $now - TELEGRAM_NEARBY_CACHE_TTL) {
            @unlink($file);
        }
    }

    // Auf etwa 100 m gerundet: dicht beieinander gesendete Standorte teilen sich die Abfrage.
    $path = data_path('cache/nearby-' . sha1(sprintf('%.3f:%.3f:%d', $latitude, $longitude, $radius)) . '.json');
    if (is_file($path)) {
        $cached = json_file_read($path, null);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $response = tankerkoenig_get('list.php', ['lat' => $latitude, 'lng' => $longitude, 'rad' => $radius, 'sort' => 'dist', 'type' => 'all']);
    $stations = array_values(array_filter($response['stations'] ?? [], 'is_array'));
    station_meta_store($stations);
    json_file_write($path, $stations);

    return $stations;
}

/**
 * @return array{0: string, 1: list<string>} Kopfzeile und Blöcke wie bei /current
 *
 * @SuppressWarnings("PHPMD.CyclomaticComplexity") Bestehende Schuld, beim nächsten Umbau aufteilen.
 * @SuppressWarnings("PHPMD.NPathComplexity")
 */
function telegram_nearby_message(array $user, float $latitude, float $longitude, int $now): array
{
    $fuels = user_fuels($user);
    $sortFuel = count($fuels) === 1 ? $fuels[0] : 'e5';
    $favorites = $user['favorites'] ?? [];

    $radius = TELEGRAM_NEARBY_RADII[0];
    $open = [];
    foreach (TELEGRAM_NEARBY_RADII as $radius) {
        $open = array_values(array_filter(
            tankerkoenig_nearby($latitude, $longitude, $radius, $now),
            static fn (array $station): bool => ($station['isOpen'] ?? false) === true && normalize_price($station[$sortFuel] ?? null) !== null && valid_station_id((string) ($station['id'] ?? '')),
        ));
        if (count($open) >= TELEGRAM_NEARBY_MIN_RESULTS) {
            break;
        }
    }

    $title = '<b>Günstigstes ' . FUEL_LABELS[$sortFuel] . ' in deiner Nähe</b>';
    if ($open === []) {
        return [$title, ["Im Umkreis von {$radius} km hat gerade keine geöffnete Tankstelle einen Preis für " . FUEL_LABELS[$sortFuel] . '. Tankerkönig kennt nur Tankstellen in Deutschland.']];
    }

    usort($open, static fn (array $first, array $second): int => [normalize_price($first[$sortFuel]), (float) ($first['dist'] ?? 0)] <=> [normalize_price($second[$sortFuel]), (float) ($second['dist'] ?? 0)]);
    $blocks = [];
    foreach (array_slice($open, 0, TELEGRAM_NEARBY_COUNT) as $index => $station) {
        $id = (string) $station['id'];
        $prices = [];
        foreach ($fuels as $fuel) {
            $price = normalize_price($station[$fuel] ?? null);
            if ($price !== null) {
                $prices[] = (count($fuels) > 1 ? FUEL_LABELS[$fuel] . ' ' : '') . ($fuel === $sortFuel ? '<b>' . format_price($price) . '</b>' : format_price($price));
            }
        }
        $route = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode(((float) $station['lat']) . ',' . ((float) $station['lng']));
        $blocks[] = ($index + 1) . '. <b>' . telegram_escape(station_label($id)) . '</b>' . (in_array($id, $favorites, true) ? ' ★' : '') . "\n"
            . implode(' · ', $prices) . "\n"
            . number_format((float) ($station['dist'] ?? 0), 1, ',', '') . ' km · <a href="' . htmlspecialchars($route, ENT_QUOTES, 'UTF-8') . '">Route</a>';
    }
    if (count($fuels) > 1) {
        $blocks[] = '<i>Tipp: Unter Menü → Alarme legst du eine Spritsorte fest, dann sortiere ich danach.</i>';
    }

    return [$title . "\nUmkreis {$radius} km · Stand " . date('H:i', $now) . ' Uhr', $blocks];
}

/** Liefert gültige Koordinaten aus einer Telegram-Nachricht (Standort oder Ort/Venue), sonst null. */
function telegram_message_location(array $message): ?array
{
    $location = $message['location'] ?? ($message['venue']['location'] ?? null);
    if (!is_array($location) || !is_numeric($location['latitude'] ?? null) || !is_numeric($location['longitude'] ?? null)) {
        return null;
    }
    $latitude = (float) $location['latitude'];
    $longitude = (float) $location['longitude'];

    return abs($latitude) <= 90 && abs($longitude) <= 180 ? [$latitude, $longitude] : null;
}
