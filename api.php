<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
require_login(true);

header('Content-Type: application/json; charset=utf-8');

/**
 * Schickt die JSON-Antwort und beendet die Anfrage.
 *
 * @SuppressWarnings("PHPMD.ExitExpression") Antwort ist das Ende jeder API-Anfrage.
 */
function respond(array $payload): never
{
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function require_post(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new InvalidArgumentException('Diese Aktion erfordert POST.');
    }
}

function input_coordinates(int $type): array
{
    $latitude = filter_input($type, 'latitude', FILTER_VALIDATE_FLOAT);
    $longitude = filter_input($type, 'longitude', FILTER_VALIDATE_FLOAT);
    if ($latitude === false || $longitude === false || $latitude === null || $longitude === null) {
        throw new InvalidArgumentException('Standort fehlt oder ist ungültig.');
    }

    return [$latitude, $longitude];
}

function input_station_id(int $type, string $name = 'station_id'): string
{
    $stationId = trim((string) filter_input($type, $name));
    if (!valid_station_id($stationId)) {
        throw new InvalidArgumentException('Ungültige Tankstellen-ID.');
    }

    return $stationId;
}

function cached_json(string $cachePath, int $ttl, callable $producer): array
{
    if (is_file($cachePath) && filemtime($cachePath) + $ttl > time()) {
        $cached = json_file_read($cachePath, null);
        if (is_array($cached)) {
            return $cached;
        }
    }

    $result = $producer();
    json_file_write($cachePath, $result);

    return $result;
}

function alert_view(array $alert): array
{
    return [
        'id' => $alert['id'],
        'station_id' => $alert['station_id'],
        'station_label' => station_label($alert['station_id']),
        'fuel' => $alert['fuel'],
        'type' => $alert['type'],
        'description' => alert_description($alert),
        'enabled' => $alert['enabled'] ?? true,
        'armed' => $alert['armed'] ?? true,
        'last_price' => $alert['last_price'] ?? null,
        'last_target' => $alert['last_target'] ?? null,
        'last_triggered_at' => $alert['last_triggered_at'] ?? null,
    ];
}

function settings_view(array $user): array
{
    $worker = json_file_read(data_path('worker-status.json'), null);
    try {
        $pushPublicKey = vapid_keys()['public_key'];
    } catch (Throwable) {
        $pushPublicKey = null;
    }

    return [
        'ok' => true,
        'telegram' => [
            'configured' => telegram_configured(),
            'linked' => !empty($user['telegram_chat_id']),
            'bot_username' => telegram_bot_username(),
            'bot_running' => (int) (telegram_state()['last_poll_at'] ?? 0) > time() - 180,
        ],
        'push' => [
            'public_key' => $pushPublicKey,
            'endpoints' => array_column(push_subscriptions_for_user((string) $user['id']), 'endpoint'),
        ],
        'username' => $user['username'],
        'display_name' => trim((string) ($user['display_name'] ?? '')),
        'summary_time' => $user['summary_time'] ?? '',
        'summary_fuel' => $user['summary_fuel'] ?? '',
        'worker' => is_array($worker) ? [
            'last_run_at' => $worker['last_run_at'] ?? null,
            'stations' => $worker['stations'] ?? 0,
            'errors' => array_slice($worker['errors'] ?? [], 0, 3),
        ] : null,
        'now' => time(),
    ];
}

function require_admin(array $user): void
{
    if (!user_is_admin($user)) {
        http_response_code(403);
        throw new RuntimeException('Nur für Admins.');
    }
}

function admin_overview(string $adminId): array
{
    $users = users_all();
    $names = array_column($users, 'username', 'id');
    $alertCounts = array_count_values(array_column(alerts_all(), 'user_id'));
    $pushCounts = array_count_values(array_column(json_file_read(data_path('push-subscriptions.json'), []), 'user_id'));
    $now = time();

    $userViews = array_map(static fn (array $user): array => [
        'id' => $user['id'],
        'username' => $user['username'],
        'display_name' => user_display_name($user),
        'admin' => user_is_admin($user),
        'self' => $user['id'] === $adminId,
        'created_at' => $user['created_at'] ?? null,
        'invited_by' => isset($user['invited_by']) ? ($names[$user['invited_by']] ?? 'gelöschter Benutzer') : null,
        'telegram' => !empty($user['telegram_chat_id']),
        'push_devices' => $pushCounts[$user['id']] ?? 0,
        'alerts' => $alertCounts[$user['id']] ?? 0,
    ], $users);
    usort($userViews, static fn (array $first, array $second): int => strcasecmp($first['username'], $second['username']));

    $invites = invites_all();
    usort($invites, static fn (array $first, array $second): int => $second['created_at'] <=> $first['created_at']);
    $inviteViews = array_map(static function (array $invite) use ($names, $now): array {
        $state = !empty($invite['used_at']) ? 'used' : ($invite['expires_at'] <= $now ? 'expired' : 'open');

        return [
            'id' => $invite['id'],
            'type' => $invite['type'],
            'state' => $state,
            'note' => $invite['note'],
            'url' => $state === 'open' ? invite_url($invite) : null,
            'for_user' => $invite['type'] === 'reset' ? ($names[$invite['user_id']] ?? 'gelöschter Benutzer') : null,
            'created_by' => $names[$invite['created_by']] ?? 'gelöschter Benutzer',
            'created_at' => $invite['created_at'],
            'expires_at' => $invite['expires_at'],
            'used_by' => isset($invite['used_by']) ? ($names[$invite['used_by']] ?? 'gelöschter Benutzer') : null,
            'used_at' => $invite['used_at'] ?? null,
        ];
    }, $invites);

    return ['ok' => true, 'users' => $userViews, 'invites' => $inviteViews, 'validity_days' => INVITE_VALIDITY_DAYS, 'now' => $now];
}

try {
    $action = (string) ($_GET['action'] ?? '');
    $user = current_user();
    if ($user === null) {
        throw new RuntimeException('Benutzer nicht gefunden.');
    }
    $userId = (string) $user['id'];

    switch ($action) {
        case 'profile':
            require_post();
            [$latitude, $longitude] = input_coordinates(INPUT_POST);
            user_update($userId, static function (array &$storedUser) use ($latitude, $longitude): void {
                $storedUser['home'] = ['latitude' => $latitude, 'longitude' => $longitude];
            });
            respond(['ok' => true]);

        case 'favorites':
            require_post();
            $stationId = input_station_id(INPUT_POST);
            $favorites = user_update($userId, static function (array &$storedUser) use ($stationId): array {
                $favorites = $storedUser['favorites'] ?? [];
                $favorites = in_array($stationId, $favorites, true)
                    ? array_values(array_diff($favorites, [$stationId]))
                    : [...$favorites, $stationId];
                $storedUser['favorites'] = $favorites;

                return $favorites;
            });
            respond(['ok' => true, 'favorites' => $favorites]);

        case 'details':
            $stationId = input_station_id(INPUT_GET, 'id');
            $result = cached_json(data_path('cache/detail-' . $stationId . '.json'), 900, static function () use ($stationId): array {
                $response = tankerkoenig_get('detail.php', ['id' => $stationId]);
                if (is_array($response['station'] ?? null)) {
                    station_meta_store([$response['station']]);
                }

                return $response;
            });
            respond($result);

        case 'osm':
            [$latitude, $longitude] = input_coordinates(INPUT_GET);
            $radius = filter_input(INPUT_GET, 'radius', FILTER_VALIDATE_INT, ['options' => ['default' => 10, 'min_range' => 1, 'max_range' => 25]]);
            $cacheKey = sha1('osm:' . round($latitude, 3) . ':' . round($longitude, 3) . ':' . $radius);
            respond(cached_json(data_path('cache/' . $cacheKey . '.json'), 3600, static function () use ($latitude, $longitude, $radius): array {
                $query = '[out:json][timeout:20];nwr["amenity"="fuel"](around:' . ($radius * 1000) . ',' . $latitude . ',' . $longitude . ');out center tags;';
                $response = http_request(
                    'POST',
                    (string) config_value('overpass_url', 'https://overpass-api.de/api/interpreter'),
                    ['Content-Type' => 'application/x-www-form-urlencoded'],
                    http_build_query(['data' => $query]),
                    20,
                );
                $decoded = json_decode($response['body'], true);
                if (!is_array($decoded)) {
                    throw new RuntimeException('OpenStreetMap ist momentan nicht erreichbar.');
                }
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
                }, $decoded['elements'] ?? []);

                return ['ok' => true, 'stations' => $stations];
            }));

        case 'stations':
            [$latitude, $longitude] = input_coordinates(INPUT_GET);
            $radius = filter_input(INPUT_GET, 'radius', FILTER_VALIDATE_INT, ['options' => ['default' => 10, 'min_range' => 1, 'max_range' => 100]]);
            $cacheKey = sha1($latitude . ':' . $longitude . ':' . $radius);
            respond(cached_json(data_path('cache/' . $cacheKey . '.json'), (int) config_value('cache_ttl_seconds', 300), static function () use ($latitude, $longitude, $radius): array {
                $response = tankerkoenig_get('list.php', [
                    'lat' => $latitude,
                    'lng' => $longitude,
                    'rad' => $radius,
                    'sort' => 'dist',
                    'type' => 'all',
                ]);
                station_meta_store($response['stations'] ?? []);

                return $response;
            }));

        case 'history':
            $stationId = input_station_id(INPUT_GET, 'id');
            $now = time();
            $since = $now - 7 * 86400;
            $entries = history_entries($stationId);
            $stats = [];
            foreach (HISTORY_FUELS as $fuel) {
                $stats[$fuel] = history_stats($entries, $fuel, $since, $now);
            }
            $watched = in_array($stationId, $user['favorites'] ?? [], true)
                || array_filter(alerts_for_user($userId), static fn (array $alert): bool => $alert['station_id'] === $stationId) !== [];
            // Einträge ab 7 Tage vor dem Diagrammbeginn, damit der Tooltip auch am linken Rand
            // „gestern“ und den Schnitt der letzten 7 Tage zur selben Uhrzeit kennt.
            respond(['ok' => true, 'since' => $since, 'now' => $now, 'entries' => history_since($entries, $since - 7 * 86400), 'stats' => $stats, 'watched' => $watched]);

        case 'alerts':
            respond(['ok' => true, 'alerts' => array_map('alert_view', alerts_for_user($userId))]);

        case 'alerts-create':
            require_post();
            $stationId = input_station_id(INPUT_POST);
            $fuel = (string) ($_POST['fuel'] ?? '');
            $type = (string) ($_POST['type'] ?? '');
            if (!array_key_exists($fuel, FUEL_LABELS) || !in_array($type, ALERT_TYPES, true)) {
                throw new InvalidArgumentException('Ungültiger Kraftstoff oder Alarmtyp.');
            }
            $value = 0.0;
            if ($type === 'below') {
                $value = filter_input(INPUT_POST, 'threshold', FILTER_VALIDATE_FLOAT, ['options' => ['min_range' => 0.5, 'max_range' => 5]]);
                if (!is_float($value)) {
                    throw new InvalidArgumentException('Bitte eine Preisgrenze zwischen 0,50 € und 5,00 € angeben.');
                }
            } elseif ($type === 'under_avg') {
                $cents = filter_input(INPUT_POST, 'offset_cents', FILTER_VALIDATE_FLOAT, ['options' => ['min_range' => 0.1, 'max_range' => 50]]);
                if (!is_float($cents)) {
                    throw new InvalidArgumentException('Bitte einen Abstand zwischen 0,1 und 50 ct angeben.');
                }
                $value = round($cents / 100, 4);
            }
            if (count(alerts_for_user($userId)) >= 50) {
                throw new RuntimeException('Maximal 50 Alarme pro Benutzer.');
            }
            try {
                station_meta($stationId, true);
            } catch (Throwable) {
                // Stammdaten sind nur für die Anzeige nötig – der Worker holt sie später nach.
            }
            $alert = [
                'id' => bin2hex(random_bytes(8)),
                'user_id' => $userId,
                'station_id' => $stationId,
                'fuel' => $fuel,
                'type' => $type,
                'value' => round($value, 4),
                'enabled' => true,
                'armed' => true,
                'created_at' => time(),
            ];
            json_file_update(data_path('alerts.json'), [], static function (array &$alerts) use ($alert): void {
                $alerts[] = $alert;
            });
            respond(['ok' => true, 'alert' => alert_view($alert), 'has_channel' => user_has_channel($user)]);

        case 'alerts-update':
        case 'alerts-delete':
            require_post();
            $alertId = (string) ($_POST['id'] ?? '');
            $enabled = filter_input(INPUT_POST, 'enabled', FILTER_VALIDATE_BOOLEAN);
            $found = json_file_update(data_path('alerts.json'), [], static function (array &$alerts) use ($action, $alertId, $userId, $enabled): bool {
                foreach ($alerts as $index => &$alert) {
                    if ($alert['id'] !== $alertId || $alert['user_id'] !== $userId) {
                        continue;
                    }
                    if ($action === 'alerts-delete') {
                        array_splice($alerts, $index, 1);
                    } else {
                        $alert['enabled'] = $enabled === true;
                        $alert['armed'] = true;
                    }

                    return true;
                }
                unset($alert);

                return false;
            });
            if (!$found) {
                throw new InvalidArgumentException('Alarm nicht gefunden.');
            }
            respond(['ok' => true]);

        case 'settings':
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $summaryTime = trim((string) ($_POST['summary_time'] ?? ''));
                $summaryFuel = (string) ($_POST['summary_fuel'] ?? '');
                if ($summaryTime !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $summaryTime)) {
                    throw new InvalidArgumentException('Ungültige Uhrzeit.');
                }
                if ($summaryFuel !== '' && !array_key_exists($summaryFuel, FUEL_LABELS)) {
                    throw new InvalidArgumentException('Ungültiger Kraftstoff.');
                }
                $user = user_update($userId, static function (array &$storedUser) use ($summaryTime, $summaryFuel): array {
                    $storedUser['summary_time'] = $summaryTime;
                    $storedUser['summary_fuel'] = $summaryFuel;

                    return $storedUser;
                });
            }
            respond(settings_view($user));

        case 'telegram-link':
            require_post();
            if (!telegram_configured()) {
                throw new RuntimeException('Telegram ist auf diesem Server nicht eingerichtet.');
            }
            $chatId = telegram_redeem_code($userId, (string) ($_POST['code'] ?? ''));
            try {
                telegram_send($chatId, 'Hallo ' . user_display_name($user) . '!', 'Tankradar ist verbunden. Ab jetzt bekommst du hier deine Preisalarme. Mit /stop trennst du die Verbindung.'
                    . (telegram_portal_markup() !== null ? ' Über den Menü-Button unten links öffnest du Tankradar direkt in Telegram, ohne Passwort.' : ''), telegram_portal_markup());
            } catch (Throwable) {
                // Verknüpfung gilt trotzdem; Versandfehler zeigt die Testnachricht.
            }
            respond(settings_view(user_find($userId) ?? $user));

        case 'account':
            require_post();
            $displayName = normalize_display_name((string) ($_POST['display_name'] ?? ''));
            $user = user_update($userId, static function (array &$storedUser) use ($displayName): array {
                if ($displayName === '') {
                    unset($storedUser['display_name']);
                } else {
                    $storedUser['display_name'] = $displayName;
                }

                return $storedUser;
            });
            respond(settings_view($user) + ['display_label' => user_display_name($user)]);

        case 'password-change':
            require_post();
            rate_limit_hit('password-change', 10);
            change_own_password($userId, (string) ($_POST['current_password'] ?? ''), (string) ($_POST['password'] ?? ''), (string) ($_POST['password_confirmation'] ?? ''));
            respond(['ok' => true]);

        case 'telegram-unlink':
            require_post();
            $user = user_update($userId, static function (array &$storedUser): array {
                unset($storedUser['telegram_chat_id'], $storedUser['telegram_link']);

                return $storedUser;
            });
            respond(settings_view($user));

        case 'push-subscribe':
            require_post();
            $subscription = json_decode((string) file_get_contents('php://input'), true);
            $endpoint = (string) ($subscription['endpoint'] ?? '');
            $keys = $subscription['keys'] ?? null;
            if (!webpush_endpoint_allowed($endpoint) || !is_string($keys['p256dh'] ?? null) || !is_string($keys['auth'] ?? null)) {
                throw new InvalidArgumentException('Ungültiges oder nicht unterstütztes Push-Abonnement.');
            }
            json_file_update(data_path('push-subscriptions.json'), [], static function (array &$subscriptions) use ($userId, $endpoint, $keys): void {
                $subscriptions = array_values(array_filter($subscriptions, static fn (array $entry): bool => $entry['endpoint'] !== $endpoint));
                $subscriptions[] = [
                    'user_id' => $userId,
                    'endpoint' => $endpoint,
                    'keys' => ['p256dh' => $keys['p256dh'], 'auth' => $keys['auth']],
                    'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
                    'created_at' => time(),
                ];
            });
            respond(settings_view($user));

        case 'push-unsubscribe':
            require_post();
            push_subscription_remove((string) ($_POST['endpoint'] ?? ''), $userId);
            respond(settings_view($user));

        case 'admin-overview':
            require_admin($user);
            respond(admin_overview($userId));

        case 'admin-invite-create':
            require_post();
            require_admin($user);
            $days = (int) ($_POST['days'] ?? 7);
            if (!in_array($days, INVITE_VALIDITY_DAYS, true)) {
                throw new InvalidArgumentException('Ungültige Gültigkeitsdauer.');
            }
            $invite = invite_create('invite', $userId, $days * 86400, (string) ($_POST['note'] ?? ''));
            respond(['ok' => true, 'url' => invite_url($invite), 'expires_at' => $invite['expires_at']]);

        case 'admin-invite-delete':
            require_post();
            require_admin($user);
            if (!invite_delete((string) ($_POST['id'] ?? ''))) {
                throw new InvalidArgumentException('Eintrag nicht gefunden.');
            }
            respond(['ok' => true]);

        case 'admin-reset-create':
            require_post();
            require_admin($user);
            $target = user_find((string) ($_POST['user_id'] ?? ''));
            if ($target === null) {
                throw new InvalidArgumentException('Benutzer nicht gefunden.');
            }
            $invite = invite_create('reset', $userId, RESET_VALIDITY_SECONDS, '', (string) $target['id']);
            respond(['ok' => true, 'url' => invite_url($invite), 'username' => $target['username'], 'expires_at' => $invite['expires_at']]);

        case 'admin-user-delete':
            require_post();
            require_admin($user);
            $targetId = (string) ($_POST['user_id'] ?? '');
            if ($targetId === $userId) {
                throw new InvalidArgumentException('Du kannst dein eigenes Konto nicht löschen.');
            }
            if (!user_delete($targetId)) {
                throw new InvalidArgumentException('Benutzer nicht gefunden.');
            }
            respond(['ok' => true]);

        case 'notify-test':
            require_post();
            if (!user_has_channel($user)) {
                throw new RuntimeException('Noch kein Benachrichtigungskanal eingerichtet.');
            }
            $result = notify_user($user, ['title' => 'Tankradar-Test', 'body' => 'So sehen deine Preisalarme aus.', 'tag' => 'test']);
            if ($result['sent'] === 0) {
                throw new RuntimeException('Versand fehlgeschlagen: ' . implode('; ', $result['errors']));
            }
            respond(['ok' => true, 'sent' => $result['sent'], 'errors' => $result['errors']]);
    }

    throw new InvalidArgumentException('Unbekannte Aktion.');
} catch (Throwable $exception) {
    if (http_response_code() < 400) {
        http_response_code(400);
    }
    respond(['ok' => false, 'error' => $exception->getMessage()]);
}
