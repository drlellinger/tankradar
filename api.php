<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

try {
    $action = $_GET['action'] ?? '';
    $user = current_user();
    if ($user === null) {
        throw new RuntimeException('Benutzer nicht gefunden.');
    }

    if ($action === 'profile' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $latitude = filter_input(INPUT_POST, 'latitude', FILTER_VALIDATE_FLOAT);
        $longitude = filter_input(INPUT_POST, 'longitude', FILTER_VALIDATE_FLOAT);
        if ($latitude === false || $longitude === false || $latitude === null || $longitude === null) {
            throw new InvalidArgumentException('Ungültige Koordinaten.');
        }

        $users = json_file_read(data_path('users.json'), []);
        foreach ($users as &$storedUser) {
            if (($storedUser['id'] ?? '') === $user['id']) {
                $storedUser['home'] = ['latitude' => $latitude, 'longitude' => $longitude];
            }
        }
        unset($storedUser);
        json_file_write(data_path('users.json'), $users);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'favorites' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $stationId = trim((string) ($_POST['station_id'] ?? ''));
        if ($stationId === '') {
            throw new InvalidArgumentException('Tankstellen-ID fehlt.');
        }

        $users = json_file_read(data_path('users.json'), []);
        foreach ($users as &$storedUser) {
            if (($storedUser['id'] ?? '') === $user['id']) {
                $favorites = $storedUser['favorites'] ?? [];
                if (in_array($stationId, $favorites, true)) {
                    $favorites = array_values(array_diff($favorites, [$stationId]));
                } else {
                    $favorites[] = $stationId;
                }
                $storedUser['favorites'] = $favorites;
                $user['favorites'] = $favorites;
            }
        }
        unset($storedUser);
        json_file_write(data_path('users.json'), $users);
        echo json_encode(['ok' => true, 'favorites' => $user['favorites'] ?? []]);
        exit;
    }

    if ($action === 'details') {
        $stationId = trim((string) ($_GET['id'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $stationId)) {
            throw new InvalidArgumentException('Ungültige Tankstellen-ID.');
        }

        $cachePath = data_path('cache/detail-' . $stationId . '.json');
        if (is_file($cachePath) && filemtime($cachePath) + 900 > time()) {
            echo file_get_contents($cachePath);
            exit;
        }

        $url = 'https://creativecommons.tankerkoenig.de/json/detail.php?' . http_build_query([
            'id' => $stationId,
            'apikey' => $config['tankerkonig_api_key'],
        ]);
        $context = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true]]);
        $response = file_get_contents($url, false, $context);
        if ($response === false) {
            throw new RuntimeException('Tankstellen-Details sind momentan nicht erreichbar.');
        }
        $decodedResponse = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        if (($decodedResponse['ok'] ?? false) !== true) {
            throw new RuntimeException((string) ($decodedResponse['message'] ?? 'Tankerkönig hat die Detailanfrage abgelehnt.'));
        }
        json_file_write($cachePath, $decodedResponse);
        echo $response;
        exit;
    }

    if ($action === 'osm') {
        $latitude = filter_input(INPUT_GET, 'latitude', FILTER_VALIDATE_FLOAT);
        $longitude = filter_input(INPUT_GET, 'longitude', FILTER_VALIDATE_FLOAT);
        $radius = filter_input(INPUT_GET, 'radius', FILTER_VALIDATE_INT, ['options' => ['default' => 10, 'min_range' => 1, 'max_range' => 25]]);
        if ($latitude === false || $longitude === false || $latitude === null || $longitude === null) {
            throw new InvalidArgumentException('Standort fehlt.');
        }

        $cacheKey = sha1('osm:' . round($latitude, 3) . ':' . round($longitude, 3) . ':' . $radius);
        $cachePath = data_path('cache/' . $cacheKey . '.json');
        if (is_file($cachePath) && filemtime($cachePath) + 3600 > time()) {
            echo file_get_contents($cachePath);
            exit;
        }

        $radiusMeters = $radius * 1000;
        $query = '[out:json][timeout:20];nwr["amenity"="fuel"](around:' . $radiusMeters . ',' . $latitude . ',' . $longitude . ');out center tags;';
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nUser-Agent: Tankradar/1.0 (private portal)\r\n",
                'content' => http_build_query(['data' => $query]),
                'timeout' => 20,
                'ignore_errors' => true,
            ],
        ]);
        $response = file_get_contents($config['overpass_url'] ?? 'https://overpass-api.de/api/interpreter', false, $context);
        if ($response === false) {
            throw new RuntimeException('OpenStreetMap ist momentan nicht erreichbar.');
        }
        $decodedResponse = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        $stations = array_map(static function (array $element): array {
            $tags = $element['tags'] ?? [];
            return [
                'latitude' => $element['lat'] ?? $element['center']['lat'] ?? null,
                'longitude' => $element['lon'] ?? $element['center']['lon'] ?? null,
                'name' => $tags['name'] ?? null,
                'street' => $tags['addr:street'] ?? null,
                'houseNumber' => $tags['addr:housenumber'] ?? null,
                'postCode' => $tags['addr:postcode'] ?? null,
                'place' => $tags['addr:city'] ?? null,
                'openingHours' => $tags['opening_hours'] ?? null,
                'cngAvailable' => ($tags['fuel:cng'] ?? '') === 'yes',
                'lngAvailable' => ($tags['fuel:lng'] ?? '') === 'yes',
                'lpgAvailable' => ($tags['fuel:lpg'] ?? '') === 'yes',
            ];
        }, $decodedResponse['elements'] ?? []);
        $result = ['ok' => true, 'stations' => $stations];
        json_file_write($cachePath, $result);
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'stations') {
        $latitude = filter_input(INPUT_GET, 'latitude', FILTER_VALIDATE_FLOAT);
        $longitude = filter_input(INPUT_GET, 'longitude', FILTER_VALIDATE_FLOAT);
        $radius = filter_input(INPUT_GET, 'radius', FILTER_VALIDATE_INT, ['options' => ['default' => 10, 'min_range' => 1, 'max_range' => 100]]);
        if ($latitude === false || $longitude === false || $latitude === null || $longitude === null) {
            throw new InvalidArgumentException('Standort fehlt.');
        }

        $cacheKey = sha1($latitude . ':' . $longitude . ':' . $radius);
        $cachePath = data_path('cache/' . $cacheKey . '.json');
        if (is_file($cachePath) && filemtime($cachePath) + (int) $config['cache_ttl_seconds'] > time()) {
            echo file_get_contents($cachePath);
            exit;
        }

        $url = 'https://creativecommons.tankerkoenig.de/json/list.php?' . http_build_query([
            'lat' => $latitude,
            'lng' => $longitude,
            'rad' => $radius,
            'sort' => 'dist',
            'type' => 'all',
            'apikey' => $config['tankerkonig_api_key'],
        ]);
        $context = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true]]);
        $response = file_get_contents($url, false, $context);
        if ($response === false) {
            throw new RuntimeException('Tankerkönig ist momentan nicht erreichbar.');
        }
        $decodedResponse = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        if (($decodedResponse['ok'] ?? false) !== true) {
            throw new RuntimeException((string) ($decodedResponse['message'] ?? 'Tankerkönig hat die Anfrage abgelehnt.'));
        }
        json_file_write($cachePath, $decodedResponse);
        echo $response;
        exit;
    }

    throw new InvalidArgumentException('Unbekannte Aktion.');
} catch (Throwable $exception) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $exception->getMessage()]);
}
