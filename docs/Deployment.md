# Deployment

Diese Anleitung beschreibt, wie du Tankradar auf deinem eigenen Server installierst, konfigurierst und betreibst. Wie man Tankradar danach benutzt, steht in der [Bedienungsanleitung](Usage.md).

- [Voraussetzungen](#voraussetzungen)
- [Installation mit Docker (empfohlen)](#installation-mit-docker-empfohlen)
- [Installation ohne Docker](#installation-ohne-docker)
- [Konfiguration](#konfiguration)
- [Telegram-Bot einrichten](#telegram-bot-einrichten)
- [Hintergrund-Worker](#hintergrund-worker)
- [Web Push](#web-push)
- [Benutzer und Admins](#benutzer-und-admins)
- [Icons, Logo und Karten anpassen](#icons-logo-und-karten-anpassen)
- [Betrieb: Logs, Updates, Datensicherung](#betrieb-logs-updates-datensicherung)

## Voraussetzungen

- Ein **Tankerkönig-API-Key**. Du bekommst ihn kostenlos nach einer kurzen Registrierung bei [Tankerkönig](https://creativecommons.tankerkoenig.de/). Ohne Key startet Tankradar nicht.
- **Docker mit Compose** oder alternativ PHP 8.5 mit der Erweiterung `openssl` hinter Apache oder nginx.
- Eine **Domain mit HTTPS** für Web Push und die Telegram-Mini-App. Zum Ausprobieren genügt `http://localhost`.
- Optional ein **Telegram-Bot**, angelegt bei [@BotFather](https://t.me/BotFather).

## Installation mit Docker (empfohlen)

```sh
git clone https://github.com/drlellinger/tankradar.git && cd tankradar
cp .env.example .env            # TANKERKOENIG_API_KEY eintragen, optional TELEGRAM_BOT_TOKEN und BASE_URL
docker compose up -d --build
docker compose exec -it web php bin/create-user.php --admin dein-benutzername
```

Web-App, Hintergrund-Worker und Telegram-Bot laufen aus demselben Image als Services `web`, `worker` und `bot`. Alle Daten liegen im Volume `tankradar-data`: Benutzer, Alarme, Preishistorie, VAPID-Schlüssel und Sessions. Eingestellt wird alles in `.env` (siehe [Konfiguration](#konfiguration)).

### Reverse-Proxy mit HTTPS

Der Container lauscht standardmäßig nur auf `127.0.0.1:8080` (`TANKRADAR_BIND`). Davor gehört ein Reverse-Proxy mit TLS, z. B. Caddy:

```caddyfile
tankradar.example.org {
    reverse_proxy 127.0.0.1:8080
}
```

Der Proxy muss `X-Forwarded-Proto` setzen. Caddy, Traefik und nginx mit Standardkonfiguration tun das. Nur dann bekommt das Session-Cookie das Secure-Flag. Ohne HTTPS gibt es keine Web-Push-Benachrichtigungen; `http://localhost` funktioniert zum Testen.

Trage die öffentliche Adresse außerdem als `BASE_URL` in `.env` ein. Daraus entstehen Einladungs- und Reset-Links, und die Telegram-Mini-App braucht sie.

## Installation ohne Docker

1. `config.example.php` nach `config.php` kopieren und den Tankerkönig-API-Key eintragen.
   Diese Datei wird absichtlich nicht von Git erfasst und muss bei jedem neuen Deployment separat auf den Server übertragen werden.
2. Den ersten Benutzer als Admin per CLI anlegen. Weitere Benutzer lädt der Admin im Portal ein (siehe [Bedienung: Verwaltung](Usage.md#verwaltung-für-admins)):

   ```sh
   php bin/create-user.php --admin dein-benutzername
   ```

   Alternativ `data/users.json` anhand von `data/users.example.json` mit einem Benutzer befüllen:

   ```json
   [{"id":"user-1","username":"name","password_hash":"HIER_HASH_EINTRAGEN","favorites":[],"home":null}]
   ```

3. `data/` muss für PHP und für den Worker beschreibbar sein. Besser liegt sie außerhalb des öffentlichen Webroots. Die mitgelieferte `.htaccess` sperrt Apache-Zugriffe auf die Dateien zusätzlich ab.
4. Das Portal per HTTPS betreiben (für Web Push zwingend). Beispielkonfigurationen für [Apache](apache-vhost.conf) und [nginx](nginx-server.conf) liegen in diesem Verzeichnis. Dort müssen mindestens Domain, Webroot und der PHP-FPM-Socket angepasst werden.
5. Den [Hintergrund-Worker](#hintergrund-worker) als Cronjob einrichten.
6. Optional den [Telegram-Bot](#telegram-bot-einrichten) als systemd-Dienst einrichten.

## Konfiguration

Mit Docker stellst du alles über Umgebungsvariablen in `.env` ein (Vorlage: `.env.example`). Ohne Docker gelten die Schlüssel in `config.php` (Vorlage: `config.example.php`).

| `.env` | `config.php` | Bedeutung | Standard |
|---|---|---|---|
| `TANKERKOENIG_API_KEY` | `tankerkonig_api_key` | Tankerkönig-API-Key (Pflicht) | – |
| `BASE_URL` | `base_url` | Öffentliche Adresse, z. B. `https://tankradar.example.org/`. Grundlage für Einladungs- und Reset-Links, mit `https://` Voraussetzung für die Mini-App | aus der Anfrage ermittelt |
| `TANKRADAR_BIND` | – | Adresse und Port, unter denen der Container erreichbar ist | `127.0.0.1:8080` |
| `TZ` | `timezone` | Zeitzone | `Europe/Berlin` |
| `TELEGRAM_BOT_TOKEN` | `telegram_bot_token` | Token von @BotFather; leer = kein Telegram | leer |
| `TELEGRAM_MINI_APP` | `telegram_mini_app` | Menü-Button öffnet Tankradar als Mini-App | `true` |
| `TELEGRAM_LOGIN_WIDGET` | `telegram_login_widget` | Button „Mit Telegram anmelden“ auf der Anmeldeseite | `false` |
| `PUSH_SUBJECT` | `push_subject` | Kontaktadresse für die Web-Push-Dienste | `mailto:admin@example.org` |
| `WORKER_INTERVAL_SECONDS` | – (Cron-Intervall) | Abstand der Worker-Läufe, mindestens 300 | `600` |
| `WORKER_JITTER_SECONDS` | `worker_jitter_seconds` | Zufällige Startverzögerung des Workers | `90` |
| `ALERT_REARM_MARGIN` | `alert_rearm_margin` | So weit (in €) muss der Preis über die Schwelle steigen, bevor ein Alarm wieder auslöst | `0.02` |
| `HISTORY_RETENTION_DAYS` | `history_retention_days` | Aufbewahrung der Preishistorie in Tagen | `30` |
| `FAVICON`, `APPLE_TOUCH_ICON`, `LOGO` | `favicon`, `apple_touch_icon`, `logo` | Eigene Icons (siehe [Anpassen](#icons-logo-und-karten-anpassen)) | mitgelieferte Icons |
| `TILE_URL`, `TILE_ATTRIBUTION` | `tile_url`, `tile_attribution` | Kachelserver der Karte | OpenStreetMap |
| `OVERPASS_URL` | `overpass_url` | Overpass-Endpunkt für Zusatzinfos aus OpenStreetMap | `overpass-api.de` |

## Telegram-Bot einrichten

1. Bei [@BotFather](https://t.me/BotFather) einen Bot anlegen und das Token in `.env` eintragen (`TELEGRAM_BOT_TOKEN`). Ohne Docker gehört es als `telegram_bot_token` in `config.php`.
2. Den Bot-Dienst starten. Er beantwortet Nachrichten per Long Polling, du brauchst also weder einen Webhook noch einen offenen Port. Mit Docker läuft er automatisch als Service `bot`. Ohne Docker muss `php bin/telegram-bot.php` dauerhaft laufen, z. B. als systemd-Dienst:

   ```ini
   # /etc/systemd/system/tankradar-bot.service
   [Unit]
   Description=Tankradar Telegram-Bot
   After=network-online.target
   Wants=network-online.target

   [Service]
   User=www-data
   Group=www-data
   ExecStart=/usr/bin/php /var/www/tankradar/bin/telegram-bot.php
   Restart=always
   RestartSec=10

   [Install]
   WantedBy=multi-user.target
   ```

   Aktivieren mit `sudo systemctl daemon-reload && sudo systemctl enable --now tankradar-bot`, Ausgabe mit `journalctl -u tankradar-bot -f`.

3. Jeder Benutzer verbindet danach seinen Chat selbst mit seinem Konto (siehe [Bedienung: Telegram verbinden](Usage.md#telegram-verbinden)).

Für den Bot darf kein Webhook gesetzt sein, und pro Token darf nur ein Bot-Prozess laufen. Ein zweiter, z. B. eine weitere Installation mit demselben Token, führt zu Konflikten.

### Mini-App

Ist `base_url` mit `https://` gesetzt, richtet der Bot-Dienst beim Start einen Menü-Button ein, der Tankradar direkt in Telegram öffnet. In BotFather ist dafür nichts einzustellen. Wer Telegram in seinem Konto verbunden hat, ist dort automatisch angemeldet: Telegram übergibt signierte Nutzerdaten, die der Server mit dem Bot-Token prüft. Neue Konten entstehen so nicht.

Abschalten mit `'telegram_mini_app' => false` (Docker: `TELEGRAM_MINI_APP=false`); der Menü-Button zeigt dann wieder die Befehlsliste. Nach Änderungen an `base_url` oder diesem Schalter den Bot-Dienst neu starten.

### Login-Widget (optional)

Mit `'telegram_login_widget' => true` (Docker: `TELEGRAM_LOGIN_WIDGET=true`) erscheint auf der Anmeldeseite der Button „Mit Telegram anmelden“, auch außerhalb von Telegram. Dafür muss die Domain einmalig bei @BotFather hinterlegt werden: `/setdomain`, Bot wählen, Domain eingeben (z. B. `tankradar.example.org`). Pro Bot ist nur eine Domain möglich. Auch hier klappt die Anmeldung nur für bereits verbundene Konten.

### Gesperrte Chats verwalten

Der Bot sperrt Chats, die ihn mit Nachrichten fluten (Regeln siehe [Bedienung: Spam-Schutz](Usage.md#spam-schutz)). Gesperrte Chats lassen sich auf der Kommandozeile ansehen und freigeben:

```sh
sudo -u www-data php bin/telegram-guard.php                 # gesperrte und auffällige Chats
sudo -u www-data php bin/telegram-guard.php unblock CHAT_ID  # Sperre aufheben
```

Mit Docker: `docker compose exec -u www-data web php bin/telegram-guard.php`.

## Hintergrund-Worker

Der Worker `bin/worker.php` beobachtet alle Favoriten und alle Tankstellen mit Preisalarm. Er zeichnet die Preise auf und verschickt Alarme und tägliche Zusammenfassungen. Mit Docker läuft er automatisch im Service `worker` (Intervall `WORKER_INTERVAL_SECONDS`, mindestens 300 Sekunden).

Ohne Docker läuft er per Cron, und zwar als derselbe Benutzer wie PHP-FPM (z. B. `www-data`), damit beide auf `data/` schreiben können:

```cron
*/10 * * * * php /var/www/tankradar/bin/worker.php >> /var/log/tankradar-worker.log 2>&1
```

Der Worker wartet beim Start zufällig bis zu `worker_jitter_seconds` Sekunden, damit Tankerkönig nicht zur vollen Minute abgefragt wird. Er fragt höchstens 10 Tankstellen pro Anfrage über `prices.php` ab. Bitte keine kürzeren Intervalle als 5 Minuten einstellen. Zum Testen:

```sh
php bin/worker.php --no-jitter --dry-run   # nichts senden oder speichern, nur ausgeben
php bin/worker.php --no-jitter --verbose
```

Im Portal zeigt der Dialog „Alarme“, wann der Worker zuletzt gelaufen ist.

Die Preishistorie liegt in `data/history/<id>.jsonl`; gespeichert werden nur Preiswechsel. Nach `history_retention_days` Tagen werden die Einträge gelöscht.

## Web Push

Web Push funktioniert ohne zusätzliche Bibliotheken, setzt aber HTTPS und die PHP-Erweiterung `openssl` voraus. Das VAPID-Schlüsselpaar wird beim ersten Aufruf automatisch in `data/vapid.json` erzeugt (Docker: im Volume). Geht diese Datei verloren, muss Push auf allen Geräten neu aktiviert werden. `push_subject` sollte eine echte Kontaktadresse sein.

## Benutzer und Admins

Den ersten Admin legst du bei der Installation an. Alle weiteren Benutzer lädt ein Admin im Portal per Link ein (siehe [Bedienung: Verwaltung](Usage.md#verwaltung-für-admins)). Admin wird man nur über die Kommandozeile, nie über das Portal:

```sh
php bin/create-user.php --admin name     # neuen Admin anlegen
php bin/set-role.php name admin          # bestehenden Benutzer zum Admin machen
php bin/set-role.php name user           # Admin-Rechte entziehen
```

Mit Docker jeweils mit `docker compose exec -it web` davor.

Einladungs- und Reset-Links werden aus der aufgerufenen Adresse gebildet. Passt die nicht, z. B. hinter einem Proxy, legt `base_url` sie fest, etwa `'base_url' => 'https://tankradar.example.org/'` (Docker: `BASE_URL`). Anmeldung, Registrierung und Passwort-Reset sind auf 10 Versuche pro 15 Minuten und IP-Adresse begrenzt.

## Icons, Logo und Karten anpassen

### Icons und Logo

Favicon, Apple-Touch-Icon und das Logo in Kopfzeile und Anmeldeseiten lassen sich in `config.php` ändern (`favicon`, `apple_touch_icon`, `logo`). Mit Docker geht das über `FAVICON`, `APPLE_TOUCH_ICON` und `LOGO` in `.env`. Erlaubt sind Pfade relativ zum Webroot oder absolute URLs; PNG, SVG, ICO und WebP werden erkannt. Das Apple-Touch-Icon sollte 180 × 180 px groß sein und keine Transparenz haben.

Unter Docker müssen eigene Dateien in den Container gemountet werden, z. B. in `compose.override.yaml`:

```yaml
services:
  web:
    volumes:
      - ./branding:/var/www/html/branding:ro
```

Dazu in `.env`: `FAVICON=branding/favicon.png` und `APPLE_TOUCH_ICON=branding/apple-touch-icon.png`.

Das Icon der installierten Web-App und der Push-Benachrichtigungen kommt aus `manifest.webmanifest` bzw. `assets/icon-192.png` und `assets/icon-512.png`. Diese Dateien bei Bedarf direkt ersetzen.

### Karten

Tankradar nutzt Leaflet und OpenStreetMap-Kacheln. Für Adressen, Namen, Öffnungszeiten und alternative Kraftstoffe wird OpenStreetMap über einen konfigurierbaren Overpass-Endpunkt ergänzt. Kachel-URL und Overpass-Endpunkt stehen in `config.php` (Docker: `TILE_URL`, `OVERPASS_URL`). Die OpenStreetMap-Attribution muss erhalten bleiben.

## Betrieb: Logs, Updates, Datensicherung

```sh
docker compose logs -f worker bot                              # Worker- und Bot-Ausgabe
docker compose exec -u www-data web php bin/worker.php --no-jitter --dry-run
git pull && docker compose up -d --build                       # Update; Logins und Daten bleiben erhalten
```

**Datensicherung:** Es genügt das Volume, z. B.:

```sh
docker run --rm -v tankradar-data:/data -v "$PWD":/backup alpine tar czf /backup/tankradar-data.tgz -C /data .
```

Ohne Docker sicherst du das Verzeichnis `data/` und deine `config.php`.
