<?php

declare(strict_types=1);

// Tankradar-Hintergrundworker – per Cron alle 10 Minuten als Webserver-Benutzer aufrufen, z. B.:
//   */10 * * * * php /var/www/tankradar/bin/worker.php >> /var/log/tankradar-worker.log 2>&1
// Der Worker wartet selbst eine zufällige Zeit (worker_jitter_seconds), damit Tankerkönig
// nicht zur vollen Minute abgefragt wird.
//
// Optionen:
//   --no-jitter   ohne zufällige Wartezeit starten (zum Testen)
//   --dry-run     nichts senden und nichts speichern, nur ausgeben
//   --verbose     ausführliche Ausgabe

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Dieses Skript darf nur über die Kommandozeile ausgeführt werden.\n");
    exit(1);
}

require dirname(__DIR__) . '/src/bootstrap.php';

$options = getopt('', ['no-jitter', 'dry-run', 'verbose']);
$dryRun = isset($options['dry-run']);
$verbose = isset($options['verbose']) || $dryRun;

function worker_log(string $message): void
{
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n");
}

$lockHandle = fopen(data_path('worker.lock'), 'c');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    worker_log('Ein anderer Worker-Lauf ist noch aktiv – beende.');
    exit(0);
}

$jitter = (int) config_value('worker_jitter_seconds', 90);
if (!isset($options['no-jitter']) && $jitter > 0) {
    sleep(random_int(0, $jitter));
}

$startedAt = microtime(true);
$now = time();
$status = ['last_run_at' => $now, 'stations' => 0, 'history_changes' => 0, 'alerts_triggered' => 0, 'notifications_sent' => 0, 'errors' => []];

try {
    $users = [];
    foreach (users_all() as $user) {
        $users[(string) $user['id']] = $user;
    }
    $alerts = alerts_all();

    // Beobachtet werden alle Favoriten und alle Tankstellen mit aktivem Alarm.
    $stationIds = [];
    foreach ($users as $user) {
        array_push($stationIds, ...($user['favorites'] ?? []));
    }
    foreach ($alerts as $alert) {
        if (($alert['enabled'] ?? true) && isset($users[$alert['user_id'] ?? ''])) {
            $stationIds[] = $alert['station_id'];
        }
    }
    $stationIds = array_values(array_unique(array_filter($stationIds, 'valid_station_id')));
    $status['stations'] = count($stationIds);

    if ($stationIds === []) {
        worker_log('Keine beobachteten Tankstellen (Favoriten oder Alarme) – nichts zu tun.');
    } else {
        $prices = tankerkoenig_prices($stationIds);
        if ($verbose) {
            worker_log(count($prices) . ' von ' . count($stationIds) . ' Tankstellen mit Preisen geladen.');
        }

        // Fehlende Stammdaten nachladen (begrenzt, um Tankerkönig zu schonen).
        $metaFetches = 0;
        foreach ($stationIds as $stationId) {
            if ($metaFetches < 5 && station_meta($stationId) === null) {
                $metaFetches++;
                try {
                    if (!$dryRun) {
                        station_meta($stationId, true);
                    }
                } catch (Throwable $exception) {
                    $status['errors'][] = 'Stammdaten ' . $stationId . ': ' . $exception->getMessage();
                }
            }
        }

        // Historie vor diesem Lauf: Alarme vergleichen mit dem, was vorher galt.
        $history = [];
        foreach ($stationIds as $stationId) {
            $history[$stationId] = history_entries($stationId);
        }

        // 1. Alarme auswerten
        $notifications = [];
        $evaluate = static function (array &$storedAlerts) use ($users, $prices, $history, $now, &$notifications): void {
            foreach ($storedAlerts as &$alert) {
                $stationId = (string) ($alert['station_id'] ?? '');
                $user = $users[$alert['user_id'] ?? ''] ?? null;
                $current = $prices[$stationId] ?? null;
                if ($user === null || $current === null || $current['status'] !== 'open') {
                    continue;
                }
                $price = $current[$alert['fuel']] ?? null;
                $target = alert_target($alert, $history[$stationId] ?? [], $now);
                if (alert_evaluate($alert, $price, $target, $now)) {
                    $notifications[] = ['user' => $user, 'message' => alert_message($alert, station_label($stationId), $price, $target)];
                }
            }
            unset($alert);
        };
        if ($dryRun) {
            $evaluate($alerts);
        } else {
            json_file_update(data_path('alerts.json'), [], $evaluate);
        }
        $status['alerts_triggered'] = count($notifications);

        // 2. Historie fortschreiben
        foreach ($prices as $stationId => $current) {
            if ($current['status'] === 'open' && !$dryRun && history_append((string) $stationId, $current, $now)) {
                $status['history_changes']++;
            }
        }

        // 3. Tägliche Zusammenfassungen
        $workerState = json_file_read(data_path('worker-state.json'), []);
        $today = date('Y-m-d', $now);
        foreach ($users as $userId => $user) {
            $summaryTime = (string) ($user['summary_time'] ?? '');
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $summaryTime) || ($workerState['summaries'][$userId] ?? '') === $today) {
                continue;
            }
            $scheduledAt = strtotime($today . ' ' . $summaryTime);
            if ($now < $scheduledAt || $now > $scheduledAt + 3 * 3600) {
                continue;
            }
            $message = build_daily_summary($user, $alerts, $prices, $history, $now);
            if ($message !== null) {
                $notifications[] = ['user' => $user, 'message' => $message];
            }
            $workerState['summaries'][$userId] = $today;
        }

        // 4. Versand
        foreach ($notifications as $notification) {
            if ($verbose) {
                worker_log('→ ' . $notification['user']['username'] . ': ' . $notification['message']['title'] . ' | ' . str_replace("\n", ' | ', $notification['message']['body']));
            }
            if ($dryRun) {
                continue;
            }
            $result = notify_user($notification['user'], $notification['message']);
            $status['notifications_sent'] += $result['sent'];
            array_push($status['errors'], ...$result['errors']);
        }

        // 5. Einmal täglich alte Historie aufräumen
        if (!$dryRun && ($workerState['last_prune'] ?? '') !== $today) {
            $keepSince = $now - (int) config_value('history_retention_days', 30) * 86400;
            foreach (glob(data_path('history/*.jsonl')) ?: [] as $file) {
                history_prune(basename($file, '.jsonl'), $keepSince);
            }
            $workerState['last_prune'] = $today;
        }

        if (!$dryRun) {
            json_file_update(data_path('worker-state.json'), [], static function (array &$data) use ($workerState): void {
                $data = array_replace($data, $workerState);
            });
        }
    }
} catch (Throwable $exception) {
    $status['errors'][] = $exception->getMessage();
}

$status['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
if (!$dryRun) {
    json_file_write(data_path('worker-status.json'), $status);
}

worker_log(sprintf(
    '%d Tankstellen, %d Preiswechsel, %d Alarme, %d Nachrichten, %d Fehler (%d ms)',
    $status['stations'],
    $status['history_changes'],
    $status['alerts_triggered'],
    $status['notifications_sent'],
    count($status['errors']),
    $status['duration_ms'],
));
foreach ($status['errors'] as $error) {
    fwrite(STDERR, '  Fehler: ' . $error . "\n");
}

exit($status['errors'] === [] ? 0 : 1);

/**
 * Tagesübersicht: aktuelle Preise der Favoriten und Alarm-Tankstellen, günstigste zuerst.
 *
 * @SuppressWarnings("PHPMD.CyclomaticComplexity") Bestehende Schuld, beim nächsten Umbau aufteilen.
 * @SuppressWarnings("PHPMD.NPathComplexity")
 */
function build_daily_summary(array $user, array $alerts, array $prices, array $history, int $now): ?array
{
    $stationIds = $user['favorites'] ?? [];
    foreach ($alerts as $alert) {
        if (($alert['user_id'] ?? '') === $user['id']) {
            $stationIds[] = $alert['station_id'];
        }
    }
    $stationIds = array_values(array_unique($stationIds));
    $fuel = in_array($user['summary_fuel'] ?? '', HISTORY_FUELS, true) ? $user['summary_fuel'] : null;

    $rows = [];
    foreach ($stationIds as $stationId) {
        $current = $prices[$stationId] ?? null;
        if ($current === null) {
            continue;
        }
        $label = station_label($stationId);
        if ($current['status'] !== 'open') {
            $rows[] = ['sort' => PHP_FLOAT_MAX, 'text' => $label . ': geschlossen'];
            continue;
        }

        $parts = [];
        foreach ($fuel === null ? HISTORY_FUELS : [$fuel] as $fuelKey) {
            $price = $current[$fuelKey];
            if ($price === null) {
                continue;
            }
            $stats = history_stats($history[$stationId] ?? [], $fuelKey, $now - ALERT_WINDOW_SECONDS, $now);
            $isLow = $stats !== null && $stats['covered'] >= ALERT_MIN_COVERAGE_SECONDS && $price <= $stats['min'] + 0.0005;
            $parts[] = ($fuel === null ? FUEL_LABELS[$fuelKey] . ' ' : '') . format_price($price) . ($isLow ? ' (7-Tage-Tief)' : '');
        }
        if ($parts !== []) {
            $rows[] = ['sort' => $current[$fuel ?? 'e5'] ?? PHP_FLOAT_MAX, 'text' => $label . ': ' . implode(' · ', $parts)];
        }
    }

    if ($rows === []) {
        return null;
    }
    usort($rows, static fn (array $first, array $second): int => $first['sort'] <=> $second['sort']);

    return [
        'title' => 'Spritpreise ' . ($fuel !== null ? FUEL_LABELS[$fuel] . ' ' : '') . 'am ' . date('d.m.', $now),
        'body' => implode("\n", array_column($rows, 'text')),
        'tag' => 'daily-summary',
    ];
}
