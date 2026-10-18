<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
require_login();
$user = current_user();
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tankradar</title>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <link rel="stylesheet" href="assets/app.css">
</head>
<body>
    <header class="topbar">
        <a class="brand" href="app.php">Tankradar</a>
        <span class="user-label"><?= htmlspecialchars((string) ($user['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
        <a class="quiet-button" href="logout.php">Abmelden</a>
    </header>
    <main class="shell">
        <section class="hero-row">
            <div><p class="eyebrow">Dein Preisradar</p><h1>Tankstellen in deiner Nähe</h1></div>
            <button id="locate-button" class="secondary-button" type="button">Meinen Standort nutzen</button>
        </section>
        <section class="controls" aria-label="Sucheinstellungen">
            <label>Umkreis<select id="radius"><option value="5">5 km</option><option value="10" selected>10 km</option><option value="25">25 km</option><option value="50">50 km</option><option value="100">100 km</option></select></label>
            <label>Sortierung<select id="sort-order"><option value="distance">Entfernung</option><option value="price">E5-Preis</option></select></label>
            <button id="home-button" class="secondary-button" type="button">Wohnort laden</button>
            <button id="save-home-button" class="secondary-button" type="button" disabled>Aktuellen Standort speichern</button>
        </section>
        <p id="status" class="status" role="status">Wähle einen Standort für die Suche.</p>
        <section class="results-layout">
            <div id="map" aria-label="Karte mit Tankstellen"></div>
            <div id="station-list" class="station-list" aria-live="polite"></div>
        </section>
    </main>
    <dialog id="station-dialog" class="station-dialog">
        <button id="close-dialog" class="dialog-close" type="button" aria-label="Details schließen">×</button>
        <div id="station-details" aria-live="polite"></div>
    </dialog>
    <script>window.TANKRADAR_CONFIG = <?= json_encode(['tileUrl' => $config['tile_url'], 'tileAttribution' => $config['tile_attribution'], 'favorites' => $user['favorites'] ?? [], 'home' => $user['home'] ?? null], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="assets/app.js"></script>
</body>
</html>
