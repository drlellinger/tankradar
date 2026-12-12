<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
require_login();
$user = current_user();
$displayName = user_display_name($user);
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tankradar</title>
    <meta name="theme-color" content="#087f8c">
    <link rel="manifest" href="manifest.webmanifest">
    <?= icon_links() ?>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <link rel="stylesheet" href="<?= asset_url('assets/app.css') ?>">
</head>
<body>
    <header class="topbar">
        <a class="brand" href="app.php"><img class="brand-logo" src="<?= logo_url() ?>" alt="" width="30" height="30">Tankradar</a>
        <div class="menu-wrap">
            <button id="menu-button" class="menu-button" type="button" aria-expanded="false" aria-controls="main-menu">
                <span class="menu-name" data-display-name><?= $escape($displayName) ?></span>
                <span class="burger" aria-hidden="true"><i></i><i></i><i></i></span>
                <span class="visually-hidden">Menü öffnen</span>
                <span id="alerts-count" class="count-badge menu-badge" hidden></span>
            </button>
            <nav id="main-menu" class="main-menu" aria-label="Hauptmenü" hidden>
                <div class="menu-head"><strong data-display-name><?= $escape($displayName) ?></strong><span>@<?= $escape((string) $user['username']) ?></span></div>
                <button type="button" data-open="alerts">Alarme<span id="menu-alerts-count" class="count-badge" hidden></span></button>
                <button type="button" data-open="settings">Einstellungen</button>
                <?php if (user_is_admin($user)): ?><button type="button" data-open="admin">Verwaltung</button><?php endif; ?>
                <button type="button" data-open="help">Hilfe</button>
                <hr>
                <a href="logout.php">Abmelden</a>
            </nav>
        </div>
    </header>
    <main class="shell">
        <section class="hero-row">
            <div class="hero-title">
                <p id="result-summary" class="eyebrow" aria-live="polite"></p>
                <h1>Tankstellen in deiner Nähe</h1>
            </div>
            <div class="search-menu">
                <button id="search-button" class="search-button" type="button" aria-expanded="false" aria-controls="search-panel">
                    <span id="search-summary">Suche einstellen</span><span class="chevron" aria-hidden="true"></span>
                </button>
                <div id="search-panel" class="search-panel" role="group" aria-label="Sucheinstellungen" hidden>
                    <div class="panel-group">
                        <span class="panel-label">Standort</span>
                        <div class="panel-buttons">
                            <button id="locate-button" class="secondary-button" type="button">Meinen Standort nutzen</button>
                            <button id="home-button" class="secondary-button" type="button">Wohnort laden</button>
                        </div>
                        <button id="save-home-button" class="link-button" type="button" hidden>Aktuellen Standort als Wohnort speichern</button>
                    </div>
                    <div class="panel-row">
                        <label>Umkreis<select id="radius"><option value="5">5 km</option><option value="10" selected>10 km</option><option value="25">25 km</option><option value="50">50 km</option><option value="100">100 km</option></select></label>
                        <label>Sortierung<select id="sort-order"><option value="distance">Entfernung</option><option value="price">E5-Preis</option></select></label>
                    </div>
                </div>
            </div>
        </section>
        <p id="status" class="status" role="status">Wähle über „Standort wählen“ einen Standort für die Suche.</p>
        <section class="results-layout">
            <div id="map" aria-label="Karte mit Tankstellen"></div>
            <div id="station-list" class="station-list" aria-live="polite"></div>
        </section>
    </main>
    <dialog id="station-dialog" class="station-dialog">
        <button id="close-dialog" class="dialog-close" type="button" aria-label="Details schließen">×</button>
        <div id="station-details" aria-live="polite"></div>
    </dialog>
    <dialog id="alerts-dialog" class="station-dialog alerts-dialog" aria-labelledby="alerts-title">
        <button class="dialog-close" type="button" data-close aria-label="Schließen">×</button>
        <p class="eyebrow">Hintergrundüberwachung</p>
        <h2 id="alerts-title">Meine Alarme</h2>
        <p id="worker-status" class="worker-status muted"></p>
        <div id="alerts-list" class="alerts-list"><p class="muted">Wird geladen …</p></div>
        <p class="muted hint">Neue Alarme legst du in der Detailansicht einer Tankstelle an. Benachrichtigungskanäle richtest du unter <button type="button" class="link-button" data-open="settings">Einstellungen</button> ein.</p>
        <p id="alerts-status" class="status" role="status"></p>
    </dialog>
    <dialog id="settings-dialog" class="station-dialog alerts-dialog" aria-labelledby="settings-title">
        <button class="dialog-close" type="button" data-close aria-label="Schließen">×</button>
        <p class="eyebrow">Konto</p>
        <h2 id="settings-title">Einstellungen</h2>

        <h3>Profil</h3>
        <form id="profile-form" class="summary-form">
            <label class="grow">Anzeigename<input name="display_name" id="display-name" maxlength="40" autocomplete="nickname" placeholder="<?= $escape((string) $user['username']) ?>"></label>
            <button class="secondary-button" type="submit">Speichern</button>
        </form>
        <p class="muted hint">Angemeldet als <strong>@<?= $escape((string) $user['username']) ?></strong>. Den Benutzernamen zum Anmelden kann nur ein Admin ändern.</p>

        <h3>Verknüpfungen</h3>
        <div class="channel-row">
            <div><strong>Telegram</strong><p id="telegram-state" class="muted">–</p></div>
            <div class="channel-actions" id="telegram-actions"></div>
        </div>
        <div class="channel-row">
            <div><strong>Push auf diesem Gerät</strong><p id="push-state" class="muted">–</p></div>
            <div class="channel-actions" id="push-actions"></div>
        </div>
        <button id="test-notification" class="secondary-button" type="button">Testnachricht senden</button>

        <h3>Tägliche Zusammenfassung</h3>
        <form id="summary-form" class="summary-form">
            <label>Uhrzeit<input type="time" name="summary_time" id="summary-time"></label>
            <label>Kraftstoff<select name="summary_fuel" id="summary-fuel"><option value="">Alle</option><option value="e5">Super E5</option><option value="e10">Super E10</option><option value="diesel">Diesel</option></select></label>
            <button class="secondary-button" type="submit">Speichern</button>
        </form>
        <p class="muted hint">Enthält deine Favoriten und Alarm-Tankstellen. Leeres Feld = keine Zusammenfassung.</p>

        <h3>Passwort ändern</h3>
        <form id="password-form" class="stack password-form">
            <input type="text" name="username" value="<?= $escape((string) $user['username']) ?>" autocomplete="username" hidden>
            <label>Aktuelles Passwort<input type="password" name="current_password" autocomplete="current-password" required></label>
            <label>Neues Passwort<input type="password" name="password" autocomplete="new-password" minlength="<?= PASSWORD_MIN_LENGTH ?>" required></label>
            <label>Neues Passwort wiederholen<input type="password" name="password_confirmation" autocomplete="new-password" minlength="<?= PASSWORD_MIN_LENGTH ?>" required></label>
            <button class="secondary-button" type="submit">Passwort ändern</button>
        </form>
        <p class="muted hint">Mindestens <?= PASSWORD_MIN_LENGTH ?> Zeichen. Andere Geräte werden danach abgemeldet.</p>
        <p id="settings-status" class="status" role="status"></p>
    </dialog>
    <?php if (user_is_admin($user)): ?>
    <dialog id="admin-dialog" class="station-dialog alerts-dialog" aria-labelledby="admin-title">
        <button class="dialog-close" type="button" data-close aria-label="Schließen">×</button>
        <p class="eyebrow">Admin</p>
        <h2 id="admin-title">Verwaltung</h2>

        <h3>Einladung erstellen</h3>
        <form id="invite-form" class="summary-form">
            <label class="grow">Notiz (optional)<input name="note" maxlength="80" placeholder="z. B. für Anna"></label>
            <label>Gültig<select name="days"><option value="1">1 Tag</option><option value="7" selected>7 Tage</option><option value="30">30 Tage</option></select></label>
            <button class="primary-button" type="submit">Erstellen</button>
        </form>
        <div id="share-box" class="share-box" hidden>
            <p id="share-label" class="muted"></p>
            <div class="share-row"><input id="share-url" readonly aria-label="Link"><button id="share-copy" class="secondary-button" type="button">Kopieren</button><button id="share-native" class="secondary-button" type="button" hidden>Teilen</button></div>
        </div>

        <h3>Einladungen &amp; Reset-Links</h3>
        <div id="invite-list" class="alerts-list"><p class="muted">Wird geladen …</p></div>

        <h3>Benutzer</h3>
        <div id="user-list" class="alerts-list"><p class="muted">Wird geladen …</p></div>
        <p id="admin-status" class="status" role="status"></p>
    </dialog>
    <?php endif; ?>
    <?php require __DIR__ . '/src/help-dialog.php'; ?>
    <script>window.TANKRADAR_CONFIG = <?= json_encode(['tileUrl' => $config['tile_url'], 'tileAttribution' => $config['tile_attribution'], 'favorites' => $user['favorites'] ?? [], 'home' => $user['home'] ?? null], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="<?= asset_url('assets/app.js') ?>"></script>
</body>
</html>
