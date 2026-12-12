<p align="center">
  <img src="assets/icon-512.png" alt="Tankradar Logo" width="120" height="120">
</p>

<h1 align="center">Tankradar</h1>

<p align="center">
  <strong>Deine private Spritpreis-App. Selbst gehostet, ohne Tracking, mit Telegram-Bot.</strong>
</p>

<p align="center">
  <a href="https://github.com/drlellinger/tankradar/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/drlellinger/tankradar/actions/workflows/ci.yml/badge.svg"></a>
</p>

---

Tankradar zeigt die aktuellen Spritpreise aller Tankstellen in Deutschland auf einer Karte, beobachtet deine Lieblingstankstellen und meldet sich, sobald der Preis stimmt. Das geht per **Telegram** oder Web Push.

Tankradar läuft **auf deinem eigenen Server**: für dich, deine Familie oder deinen Freundeskreis. Es gibt keine Werbung, kein Tracking und keine Cloud, die deine Bewegungsdaten sammelt.

> [!IMPORTANT]
> **Du brauchst einen eigenen Tankerkönig-API-Key.** Tankradar bezieht alle Preisdaten über die [Tankerkönig-API](https://creativecommons.tankerkoenig.de/), die die Daten der Markttransparenzstelle für Kraftstoffe (MTS-K) bereitstellt. Den Key bekommst du dort nach einer kurzen Registrierung kostenlos. Ohne Key startet Tankradar nicht.

## Highlights

- 🗺️ **Karte & Liste**: Tankstellen im Umkreis, sortiert nach Entfernung oder Preis, ergänzt um Adressen, Öffnungszeiten und alternative Kraftstoffe aus OpenStreetMap
- ⭐ **Favoriten & Wohnort**: deine Stammtankstellen immer im Blick
- 🔔 **Smarte Preisalarme**: unter einer festen Grenze, beim 7-Tage-Tief oder deutlich unter dem 7-Tage-Schnitt
- 📈 **Preisverlauf**: 7-Tage-Verlauf für beobachtete Tankstellen
- 🤖 **Telegram-Bot mit Mini-App**: Preise, Statistiken und Tankstellensuche direkt im Chat ([mehr dazu](#-telegram-tankradar-in-deinem-chat))
- 📱 **Installierbar als Web-App** mit Web-Push-Benachrichtigungen, auch auf iPhone und iPad
- 👥 **Mehrbenutzerfähig**: Zugang nur per Einladungslink, Verwaltung durch Admins
- 🐳 **Schnell installiert**: ein `docker compose up`, keine Datenbank, keine Composer-Abhängigkeiten

## 🤖 Telegram: Tankradar in deinem Chat

Mit dem Telegram-Bot brauchst du die Web-App im Alltag kaum noch. Du hast Tankradar dann immer in der Hosentasche, ohne eine weitere App zu installieren.

| Was du tust | Was Tankradar antwortet |
|---|---|
| 📍 **Standort teilen** | Die 5 günstigsten **geöffneten** Tankstellen in deiner Nähe, mit Preis, Entfernung und Routenlink. Der Suchradius wächst automatisch von 5 über 10 bis 25 km, falls in der Nähe zu wenig zu finden ist. |
| `/current` | Live-Preise deiner Favoriten, die günstigste zuerst, mit Hinweis auf ein 7-Tage-Tief |
| `/stats` | 7-Tage-Statistik je Favorit: Durchschnitt, Tiefst- und Höchstpreis, aktueller Preis im Vergleich zum Schnitt |
| *(automatisch)* | **Preisalarme**, sobald eine deiner Regeln greift, und auf Wunsch eine **tägliche Zusammenfassung** zur Wunschzeit |
| Menü-Button | Öffnet Tankradar als **Mini-App** direkt in Telegram, ohne dass du dich anmelden musst |

**Ohne Passwort angemeldet:** Wer sein Konto mit Telegram verknüpft hat, wird in der Mini-App automatisch angemeldet. Telegram übergibt dafür signierte Nutzerdaten, die dein Server mit dem Bot-Token prüft. Optional gibt es auch auf der normalen Anmeldeseite einen Button „Mit Telegram anmelden“.

**Gegen Missbrauch geschützt:** Preise und Standortsuche gibt es nur für Chats, die mit einem Tankradar-Konto verknüpft sind. Dazu kommt eine eingebaute Spam-Bremse mit stufenweisen Sperren.

**Dein eigener Bot:** Du legst ihn in zwei Minuten bei [@BotFather](https://t.me/BotFather) an. Die Einrichtung ist [weiter unten](#telegram-bot-einrichten) beschrieben.

## 🔒 Datenschutz

Tankradar ist für alle gebaut, die wissen wollen, wo es günstig Sprit gibt, ohne dafür ihre Bewegungsdaten herzugeben.

- **Deine Daten bleiben auf deinem Server.** Benutzer, Favoriten, Alarme und Preishistorie liegen als einfache JSON-Dateien in einem Verzeichnis bzw. Docker-Volume. Es gibt keine Datenbank, keinen externen Account und keine Cloud.
- **Kein Tracking, keine Analytics, keine Werbung.**
- **Dein Standort bleibt bei dir.** Die Abfragen bei Tankerkönig und OpenStreetMap stellt dein Server, nicht dein Gerät. Teilst du im Telegram-Chat deinen Standort, wird er nur für die Suche verwendet und nicht gespeichert. Gespeichert wird nur ein Wohnort, den du selbst festlegst.
- **Geschlossene Benutzergruppe.** Eine öffentliche Registrierung gibt es nicht, neue Benutzer kommen nur per Einladungslink dazu. Anmeldeversuche sind begrenzt, Passwort-Resets laufen über einmalige Links.
- **Nachvollziehbar.** Schlankes PHP ohne Framework und ohne Abhängigkeiten. Du kannst selbst nachlesen, was passiert.

<details>
<summary><strong>Welche externen Dienste werden kontaktiert?</strong></summary>

| Dienst | Wofür | Wer verbindet sich |
|---|---|---|
| Tankerkönig | Preise und Tankstellen | dein Server |
| Overpass (OpenStreetMap) | Adressen, Namen, Öffnungszeiten | dein Server (Endpunkt konfigurierbar) |
| OpenStreetMap-Kachelserver | Kartenbilder | der Browser (Kachel-URL konfigurierbar) |
| unpkg.com | Leaflet-Kartenbibliothek | der Browser |
| Telegram | Bot, Mini-App, Login-Widget | dein Server bzw. Telegram-Client (nur wenn eingerichtet) |
| Push-Dienst des Browsers | Web-Push-Benachrichtigungen | dein Server (nur wenn aktiviert) |

Alles, was du mit dem Bot schreibst, also auch ein geteilter Standort, läuft über die Server von Telegram. Wer das nicht möchte, nutzt Web Push.
</details>

## 🚀 Schnellstart mit Docker

**Voraussetzungen:** Docker mit Compose, ein [Tankerkönig-API-Key](https://creativecommons.tankerkoenig.de/) und für Web Push und die Telegram-Mini-App eine Domain mit HTTPS.

```sh
git clone https://github.com/drlellinger/tankradar.git && cd tankradar
cp .env.example .env            # TANKERKOENIG_API_KEY eintragen, optional TELEGRAM_BOT_TOKEN und BASE_URL
docker compose up -d --build
docker compose exec -it web php bin/create-user.php --admin dein-benutzername
```

Fertig. Web-App, Hintergrund-Worker und Telegram-Bot laufen aus demselben Image als Services `web`, `worker` und `bot`. Alle Daten liegen im Volume `tankradar-data`: Benutzer, Alarme, Preishistorie, VAPID-Schlüssel und Sessions.

Der Container lauscht standardmäßig nur auf `127.0.0.1:8080` (`TANKRADAR_BIND`). Davor gehört ein Reverse-Proxy mit TLS, z. B. Caddy:

```caddyfile
tankradar.example.org {
    reverse_proxy 127.0.0.1:8080
}
```

Der Proxy muss `X-Forwarded-Proto` setzen. Caddy, Traefik und nginx mit Standardkonfiguration tun das. Nur dann bekommt das Session-Cookie das Secure-Flag. Ohne HTTPS gibt es keine Web-Push-Benachrichtigungen; `http://localhost` funktioniert zum Testen.

Weitere Befehle:

```sh
docker compose logs -f worker bot                              # Worker- und Bot-Ausgabe
docker compose exec -u www-data web php bin/worker.php --no-jitter --dry-run
git pull && docker compose up -d --build                       # Update; Logins und Daten bleiben erhalten
```

**Datensicherung:** Es genügt das Volume, z. B. `docker run --rm -v tankradar-data:/data -v "$PWD":/backup alpine tar czf /backup/tankradar-data.tgz -C /data .`

## Telegram-Bot einrichten

1. Bei [@BotFather](https://t.me/BotFather) einen Bot anlegen und das Token in `.env` eintragen (`TELEGRAM_BOT_TOKEN`). Ohne Docker gehört es als `telegram_bot_token` in `config.php`.
2. Den Bot-Dienst starten. Er beantwortet Nachrichten per Long Polling. Mit Docker läuft er automatisch als Service `bot`. Ohne Docker muss `php bin/telegram-bot.php` dauerhaft laufen, z. B. als systemd-Dienst:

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

3. **Verbinden:** `/start` an den Bot schicken. Er antwortet mit einem Code (`ABCD-EFGH`, 15 Minuten gültig), den du im Portal unter „Menü → Einstellungen → Verknüpfungen“ eingibst. `/stop` im Chat trennt die Verbindung wieder.

Für den Bot darf kein Webhook gesetzt sein, und pro Token darf nur ein Bot-Prozess laufen. Ein zweiter, z. B. eine weitere Installation mit demselben Token, führt zu Konflikten.

### Befehle im Detail

- **`/current`** fragt die Preise live bei Tankerkönig ab und ergänzt damit auch die Historie. Ein Ergebnis wird 60 Sekunden lang wiederverwendet, damit mehrfaches Tippen keine Flut von Anfragen erzeugt. Ist Tankerkönig nicht erreichbar, zeigt der Bot den zuletzt vom Worker aufgezeichneten Stand.
- **`/stats`** rechnet mit der aufgezeichneten Historie.
- Ist unter „Menü → Alarme“ ein Kraftstoff für die tägliche Zusammenfassung gewählt, zeigen beide nur diesen.
- **Standort:** Schickt ein verbundener Chat seinen Standort, antwortet der Bot mit den 5 günstigsten geöffneten Tankstellen für die gewählte Spritsorte (ohne Auswahl nach E5 sortiert, mit allen Preisen), jeweils mit Entfernung und Routenlink. Gesucht wird im Umkreis von 5 km, bei weniger als 3 Treffern in 10 bzw. 25 km. Der Standort wird nicht gespeichert; die Antwort von Tankerkönig liegt nur 3 Minuten im Cache. Nicht verbundene Chats bekommen nur den Hinweis, sich zu verbinden.

### Mini-App (Standard)

Ist `base_url` mit `https://` gesetzt, richtet der Bot-Dienst beim Start einen Menü-Button ein, der Tankradar direkt in Telegram öffnet. Unter Preisalarmen, `/current` und `/stats` erscheint zusätzlich ein Button „In Tankradar öffnen“. Wer Telegram in seinem Konto verbunden hat, ist dort automatisch angemeldet: Telegram übergibt signierte Nutzerdaten, die der Server mit dem Bot-Token prüft. Neue Konten entstehen so nicht, und `/stop` bzw. „Trennen“ beendet auch diese Anmeldung. In BotFather ist nichts einzustellen.

Abschalten mit `'telegram_mini_app' => false` (Docker: `TELEGRAM_MINI_APP=false`); der Menü-Button zeigt dann wieder die Befehlsliste. Nach Änderungen an `base_url` oder diesem Schalter den Bot-Dienst neu starten. Im Telegram-Web-Client im Browser kann die Anmeldung an blockierten Drittanbieter-Cookies scheitern, in den Apps für Smartphone und Desktop funktioniert sie.

### Login-Widget (optional)

Mit `'telegram_login_widget' => true` (Docker: `TELEGRAM_LOGIN_WIDGET=true`) erscheint auf der Anmeldeseite der Button „Mit Telegram anmelden“, auch außerhalb von Telegram. Dafür muss die Domain einmalig bei @BotFather hinterlegt werden: `/setdomain`, Bot wählen, Domain eingeben (z. B. `tankradar.example.org`). Pro Bot ist nur eine Domain möglich. Auch hier klappt die Anmeldung nur für bereits verbundene Konten.

### Spam-Schutz

Schickt ein Chat mehr als 10 Nachrichten pro Minute oder mehr als 8 sinnlose Nachrichten in 10 Minuten, ignoriert der Bot ihn vorübergehend und sagt einmal Bescheid. Als sinnlos zählen unbekannte Befehle, Freitext, Sticker und Nachrichten aus Gruppen, aber auch `/start` bzw. `/code`, weil jeder Aufruf einen neuen Code erzeugt. Kurz vor dem Limit warnt der Bot. Die Sperre wächst mit jedem Verstoß: 10 Minuten, 1 Stunde, 1 Tag, danach jeweils 7 Tage. Nach einer Woche ohne Verstoß beginnt die Zählung von vorn. Preisalarme an einen gesperrten, aber verbundenen Chat werden weiter zugestellt. Verwalten:

```bash
sudo -u www-data php bin/telegram-guard.php                 # gesperrte und auffällige Chats
sudo -u www-data php bin/telegram-guard.php unblock CHAT_ID  # Sperre aufheben
```

## Preisalarme & Hintergrund-Worker

Der Worker `bin/worker.php` beobachtet alle Favoriten und alle Tankstellen mit Preisalarm. Er zeichnet die Preise auf und verschickt Benachrichtigungen. Mit Docker läuft er automatisch im Service `worker` (Intervall `WORKER_INTERVAL_SECONDS`, mindestens 300 Sekunden).

### Alarmregeln

In der Detailansicht einer Tankstelle gibt es drei Alarmarten:

- **Preis unter Grenze**: z. B. E10 unter 1,659 €.
- **7-Tage-Tief erreicht**: Der Preis liegt auf oder unter dem Tiefstpreis der letzten 7 Tage.
- **Unter 7-Tage-Schnitt**: Der Preis liegt mindestens X ct unter dem zeitgewichteten Durchschnitt der letzten 7 Tage.

Die beiden Regeln mit 7-Tage-Bezug lösen erst aus, wenn mindestens 2 Tage Preisdaten aufgezeichnet sind. Jeder Alarm meldet sich nur einmal. Erneut auslösen kann er erst, wenn der Preis wieder um `alert_rearm_margin` (Standard 2 ct) über die Schwelle gestiegen ist.

Optional gibt es eine **tägliche Zusammenfassung** zur gewünschten Uhrzeit mit den Preisen aller Favoriten und Alarm-Tankstellen.

### Preisverlauf

Die Detailansicht zeigt den Verlauf der letzten 7 Tage für beobachtete Tankstellen. Gespeichert werden nur Preiswechsel, und zwar in `data/history/<id>.jsonl`. Nach `history_retention_days` Tagen werden die Einträge gelöscht.

### Web Push

Web Push funktioniert ohne zusätzliche Bibliotheken, setzt aber HTTPS und die PHP-Erweiterung `openssl` voraus. Das VAPID-Schlüsselpaar wird beim ersten Aufruf automatisch in `data/vapid.json` erzeugt (Docker: im Volume). Geht diese Datei verloren, muss Push auf allen Geräten neu aktiviert werden. In `config.php` sollte `push_subject` eine echte Kontaktadresse sein. Unter iOS und iPadOS funktioniert Push nur, wenn Tankradar über „Teilen → Zum Home-Bildschirm“ installiert und von dort geöffnet wird.

## Benutzer & Einladungen

Admins sehen im Portal den Punkt **Verwaltung**. Dort können sie:

- **Einladungen erstellen**: optional mit Notiz, 1, 7 oder 30 Tage gültig. Der Link (`register.php?code=…`) wird kopiert oder auf dem Handy über „Teilen“ verschickt. Jeder Link funktioniert genau einmal und kann vorher widerrufen werden.
- **Benutzer einsehen**: wer seit wann dabei ist, wer wen eingeladen hat, welche Kanäle und wie viele Alarme aktiv sind.
- **Passwort-Reset-Links erzeugen**: 24 Stunden gültig, einmalig verwendbar. Nach dem Zurücksetzen wird der Benutzer auf allen Geräten abgemeldet.
- **Benutzer löschen**: samt Alarmen, Push-Geräten und Telegram-Verknüpfung. Das eigene Konto lässt sich nicht löschen.

Admin wird man nur über die Kommandozeile, nie über das Portal:

```sh
php bin/create-user.php --admin name     # neuen Admin anlegen
php bin/set-role.php name admin          # bestehenden Benutzer zum Admin machen
php bin/set-role.php name user           # Admin-Rechte entziehen
```

Die Links werden aus der aufgerufenen Adresse gebildet. Passt die nicht, z. B. hinter einem Proxy, legt `base_url` in `config.php` sie fest, etwa `'base_url' => 'https://tankradar.example.org/'` (Docker: `BASE_URL`). Anmeldung, Registrierung und Passwort-Reset sind auf 10 Versuche pro 15 Minuten und IP-Adresse begrenzt.

## Installation ohne Docker

Voraussetzung ist PHP 8.5 mit der Erweiterung `openssl` hinter Apache oder nginx.

1. `config.example.php` nach `config.php` kopieren und den Tankerkönig-API-Key eintragen.
   Diese Datei wird absichtlich nicht von Git erfasst und muss bei jedem neuen Deployment separat auf den Server übertragen werden.
2. Den ersten Benutzer als Admin per CLI anlegen. Weitere Benutzer lädt der Admin im Portal ein (siehe [Benutzer & Einladungen](#benutzer--einladungen)):

   ```sh
   php bin/create-user.php --admin dein-benutzername
   ```

   Alternativ `data/users.json` anhand von `data/users.example.json` mit einem Benutzer befüllen:

   ```json
   [{"id":"user-1","username":"name","password_hash":"HIER_HASH_EINTRAGEN","favorites":[],"home":null}]
   ```

3. `data/` muss für PHP und für den Worker beschreibbar sein. Besser liegt sie außerhalb des öffentlichen Webroots. Die mitgelieferte `.htaccess` sperrt Apache-Zugriffe auf die Dateien zusätzlich ab.
4. Das Portal per HTTPS betreiben (für Web Push zwingend). Beispielkonfigurationen für Apache und nginx liegen in [`docs/`](docs/). Dort müssen mindestens Domain, Webroot und der PHP-FPM-Socket angepasst werden.
5. Den Cronjob für den Worker einrichten, und zwar als derselbe Benutzer wie PHP-FPM (z. B. `www-data`), damit beide auf `data/` schreiben können:

   ```cron
   */10 * * * * php /var/www/tankradar/bin/worker.php >> /var/log/tankradar-worker.log 2>&1
   ```

6. Optional den [Telegram-Bot](#telegram-bot-einrichten) als systemd-Dienst einrichten.

Der Worker wartet beim Start zufällig bis zu `worker_jitter_seconds` Sekunden, damit Tankerkönig nicht zur vollen Minute abgefragt wird. Er fragt höchstens 10 Tankstellen pro Anfrage über `prices.php` ab. Bitte keine kürzeren Intervalle als 5 Minuten einstellen. Zum Testen:

```sh
php bin/worker.php --no-jitter --dry-run   # nichts senden oder speichern, nur ausgeben
php bin/worker.php --no-jitter --verbose
```

Im Portal zeigt der Dialog „Alarme“, wann der Worker zuletzt gelaufen ist.

## Anpassen

### Icons & Logo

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

Tankradar nutzt Leaflet und OpenStreetMap-Kacheln. Für Adressen, Namen, Öffnungszeiten und alternative Kraftstoffe wird OpenStreetMap über einen konfigurierbaren Overpass-Endpunkt ergänzt. Die Kachel-URL und der Overpass-Endpunkt stehen in `config.php`. Die OpenStreetMap-Attribution muss erhalten bleiben.

## Entwicklung

Unit-Tests (PHPUnit), PHP Mess Detector und ein Syntax-Check laufen mit einem Skript. Ist kein PHP installiert, nutzt es automatisch den Container `php:8.5-cli`. PHPUnit und PHPMD werden als PHAR nach `.tools/` geladen; das Projekt selbst bleibt ohne Composer-Abhängigkeiten.

```sh
scripts/qa.sh            # alles
scripts/qa.sh test       # nur PHPUnit, z. B. scripts/qa.sh test --filter AlertsTest
scripts/qa.sh phpmd      # nur PHP Mess Detector
scripts/qa.sh lint       # nur php -l
```

Die Tests liegen in [`tests/Unit/`](tests/Unit/) und arbeiten mit einem eigenen temporären Datenverzeichnis; Tankerkönig und Telegram fragen sie nie ab. Die PHPMD-Regeln stehen in [`phpmd.xml`](phpmd.xml). Bewusste Ausnahmen sind als `@SuppressWarnings` direkt an der Funktion begründet.

Bei jedem Push und Pull Request führt [GitHub Actions](.github/workflows/ci.yml) Tests und PHPMD aus, baut das Docker-Image und prüft im laufenden Container, dass die Startseite erreichbar ist und Konfiguration und Quellcode gesperrt sind. PHPMD-Funde erscheinen als Anmerkungen im Pull Request.

## Datenquellen

- Spritpreise: [Tankerkönig](https://creativecommons.tankerkoenig.de/) auf Basis der Daten der Markttransparenzstelle für Kraftstoffe (MTS-K), lizenziert unter [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/)
- Karten und Zusatzinformationen: © [OpenStreetMap](https://www.openstreetmap.org/copyright)-Mitwirkende
