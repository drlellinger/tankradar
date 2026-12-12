# Tankradar

Privates, selbst hostbares Tankstellen-Preisportal für PHP 8.5 ohne Datenbank.

## Deployment mit Docker (empfohlen)

Web-App, Hintergrund-Worker und Telegram-Bot laufen aus demselben Image. Alle Daten liegen im Volume `tankradar-data`: Benutzer, Alarme, Preishistorie, VAPID-Schlüssel und Sessions.

```sh
cp .env.example .env            # Tankerkönig-Key und optional Telegram eintragen
docker compose up -d --build
docker compose exec -it web php bin/create-user.php --admin dein-benutzername
```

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

Datensicherung: Es genügt das Volume, z. B. `docker run --rm -v tankradar-data:/data -v "$PWD":/backup alpine tar czf /backup/tankradar-data.tgz -C /data .`

## Einrichtung ohne Docker

1. `config.example.php` nach `config.php` kopieren und den Tankerkönig-API-Key eintragen.
   Diese Datei wird absichtlich nicht von Git erfasst und muss bei jedem neuen Deployment separat auf den Server übertragen werden.
2. Den ersten Benutzer als Admin per CLI anlegen. Weitere Benutzer lädt der Admin im Portal ein (siehe „Benutzer & Einladungen“):

   ```sh
   php bin/create-user.php --admin dein-benutzername
   ```

3. Alternativ `data/users.json` anhand von `data/users.example.json` mit einem Benutzer befüllen:

   ```json
   [{"id":"user-1","username":"name","password_hash":"HIER_HASH_EINTRAGEN","favorites":[],"home":null}]
   ```

4. `data/` muss für PHP und für den Worker beschreibbar sein. Besser liegt sie außerhalb des öffentlichen Webroots. Die mitgelieferte `.htaccess` sperrt Apache-Zugriffe auf die Dateien zusätzlich ab.
5. Das Portal per HTTPS betreiben (für Web Push zwingend).
6. Den Cronjob für den Hintergrund-Worker einrichten (siehe unten).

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

Die Links werden aus der aufgerufenen Adresse gebildet. Passt die nicht, z. B. hinter einem Proxy, legt `base_url` in `config.php` sie fest, etwa `'base_url' => 'https://tankradar.example.org/'`. Anmeldung, Registrierung und Passwort-Reset sind auf 10 Versuche pro 15 Minuten und IP-Adresse begrenzt.

## Preisüberwachung im Hintergrund

Der Worker `bin/worker.php` beobachtet alle Favoriten und alle Tankstellen mit Preisalarm. Er zeichnet die Preise auf und verschickt Benachrichtigungen. Mit Docker läuft er automatisch im Service `worker` (Intervall `WORKER_INTERVAL_SECONDS`, mindestens 300 Sekunden). Ohne Docker muss er per Cron laufen, und zwar als derselbe Benutzer wie PHP-FPM (z. B. `www-data`), damit beide auf `data/` schreiben können:

```cron
*/10 * * * * php /var/www/tankradar/bin/worker.php >> /var/log/tankradar-worker.log 2>&1
```

Der Worker wartet beim Start zufällig bis zu `worker_jitter_seconds` Sekunden, damit Tankerkönig nicht zur vollen Minute abgefragt wird. Er fragt höchstens 10 Tankstellen pro Anfrage über `prices.php` ab. Kürzere Intervalle als 5 Minuten bitte nicht einstellen. Zum Testen:

```sh
php bin/worker.php --no-jitter --dry-run   # nichts senden oder speichern, nur ausgeben
php bin/worker.php --no-jitter --verbose
```

Im Portal zeigt der Dialog „Alarme“, wann der Worker zuletzt gelaufen ist.

### Alarmregeln

In der Detailansicht einer Tankstelle gibt es drei Alarmarten:

- **Preis unter Grenze**: z. B. E10 unter 1,659 €.
- **7-Tage-Tief erreicht**: Der Preis liegt auf oder unter dem Tiefstpreis der letzten 7 Tage.
- **Unter 7-Tage-Schnitt**: Der Preis liegt mindestens X ct unter dem zeitgewichteten Durchschnitt der letzten 7 Tage.

Die beiden Regeln mit 7-Tage-Bezug lösen erst aus, wenn mindestens 2 Tage Preisdaten aufgezeichnet sind. Jeder Alarm meldet sich nur einmal. Erneut auslösen kann er erst, wenn der Preis wieder um `alert_rearm_margin` (Standard 2 ct) über die Schwelle gestiegen ist.

Optional gibt es eine **tägliche Zusammenfassung** zur gewünschten Uhrzeit mit den Preisen aller Favoriten und Alarm-Tankstellen.

### Preisverlauf

Die Detailansicht zeigt den Verlauf der letzten 7 Tage für beobachtete Tankstellen. Gespeichert werden nur Preiswechsel, und zwar in `data/history/<id>.jsonl`. Nach `history_retention_days` Tagen werden die Einträge gelöscht.

### Benachrichtigungen

**Telegram**

1. Bei [@BotFather](https://t.me/BotFather) einen Bot anlegen und das Token in `.env` eintragen (`TELEGRAM_BOT_TOKEN`). Ohne Docker gehört es als `telegram_bot_token` in `config.php`.
2. Der Bot-Dienst beantwortet Nachrichten per Long Polling. Mit Docker läuft er automatisch als Service `bot`. Ohne Docker muss `php bin/telegram-bot.php` dauerhaft laufen, z. B. als systemd-Dienst:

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

3. Verbinden: `/start` an den Bot schicken. Er antwortet mit einem Code (`ABCD-EFGH`, 15 Minuten gültig), den du im Portal unter „Menü → Einstellungen → Verknüpfungen“ eingibst. `/stop` im Chat trennt die Verbindung wieder.
4. Abfragen im Chat: `/current` zeigt die aktuellen Preise deiner Favoriten (günstigste zuerst, mit Hinweis auf ein 7-Tage-Tief), `/stats` die 7-Tage-Statistik je Favorit (Durchschnitt, Tiefst- und Höchstpreis, aktueller Preis im Vergleich zum Schnitt). Ist unter „Menü → Alarme“ ein Kraftstoff für die tägliche Zusammenfassung gewählt, zeigen beide nur diesen. `/current` fragt die Preise dabei live bei Tankerkönig ab (ein Ergebnis wird 60 Sekunden lang wiederverwendet, damit mehrfaches Tippen keine Anfragen-Flut erzeugt) und ergänzt damit auch gleich die Historie. Ist Tankerkönig nicht erreichbar, zeigt der Bot den zuletzt vom Worker aufgezeichneten Stand. `/stats` rechnet mit der aufgezeichneten Historie.
   Schickt ein verbundener Chat seinen Standort, antwortet der Bot mit den 5 günstigsten geöffneten Tankstellen für die gewählte Spritsorte (ohne Auswahl nach E5 sortiert, mit allen Preisen), jeweils mit Entfernung und Routenlink. Gesucht wird im Umkreis von 5 km, bei weniger als 3 Treffern in 10 bzw. 25 km. Der Standort wird nicht gespeichert; die Antwort von Tankerkönig liegt nur 3 Minuten im Cache. Nicht verbundene Chats bekommen nur den Hinweis, sich zu verbinden.
5. Spam-Schutz: Schickt ein Chat mehr als 10 Nachrichten pro Minute oder mehr als 8 sinnlose Nachrichten in 10 Minuten (unbekannte Befehle, Freitext, Sticker, Nachrichten aus Gruppen, aber auch `/start` bzw. `/code`, weil jeder Aufruf einen neuen Code erzeugt), ignoriert der Bot ihn vorübergehend und sagt einmal Bescheid. Kurz vor dem Limit warnt er. Die Sperre wächst mit jedem Verstoß: 10 Minuten, 1 Stunde, 1 Tag, danach jeweils 7 Tage. Nach einer Woche ohne Verstoß beginnt die Zählung von vorn. Preisalarme an einen gesperrten, aber verbundenen Chat werden weiter zugestellt. Verwalten:

   ```bash
   sudo -u www-data php bin/telegram-guard.php                 # gesperrte und auffällige Chats
   sudo -u www-data php bin/telegram-guard.php unblock CHAT_ID  # Sperre aufheben
   ```
6. Mini-App (Standard): Ist `base_url` mit `https://` gesetzt, richtet der Bot-Dienst beim Start einen Menü-Button ein, der Tankradar direkt in Telegram öffnet. Unter Preisalarmen, `/current` und `/stats` erscheint zusätzlich ein Button „In Tankradar öffnen“. Wer Telegram in seinem Konto verbunden hat, ist dort automatisch angemeldet: Telegram übergibt signierte Nutzerdaten, die der Server mit dem Bot-Token prüft. Neue Konten entstehen so nicht, und `/stop` bzw. „Trennen“ beendet auch diese Anmeldung. In BotFather ist nichts einzustellen. Abschalten mit `'telegram_mini_app' => false` (Docker: `TELEGRAM_MINI_APP=false`); der Menü-Button zeigt dann wieder die Befehlsliste. Nach Änderungen an `base_url` oder diesem Schalter den Bot-Dienst neu starten. Im Telegram-Web-Client im Browser kann die Anmeldung an blockierten Drittanbieter-Cookies scheitern, in den Apps für Smartphone und Desktop funktioniert sie.
7. Login-Widget (optional): Mit `'telegram_login_widget' => true` (Docker: `TELEGRAM_LOGIN_WIDGET=true`) erscheint auf der Anmeldeseite der Button „Mit Telegram anmelden“, auch außerhalb von Telegram. Dafür muss die Domain einmalig bei @BotFather hinterlegt werden: `/setdomain`, Bot wählen, Domain eingeben (z. B. `tankradar.example.org`). Pro Bot ist nur eine Domain möglich. Auch hier klappt die Anmeldung nur für bereits verbundene Konten.

Für den Bot darf kein Webhook gesetzt sein, und pro Token darf nur ein Bot-Prozess laufen. Ein zweiter, z. B. eine weitere Installation mit demselben Token, führt zu Konflikten.

**Web Push**

Web Push funktioniert ohne zusätzliche Bibliotheken, setzt aber HTTPS und die PHP-Erweiterung `openssl` voraus. Das VAPID-Schlüsselpaar wird beim ersten Aufruf automatisch in `data/vapid.json` erzeugt (Docker: im Volume). Geht diese Datei verloren, muss Push auf allen Geräten neu aktiviert werden. In `config.php` sollte `push_subject` eine echte Kontaktadresse sein. Unter iOS und iPadOS funktioniert Push nur, wenn Tankradar über „Teilen → Zum Home-Bildschirm“ installiert und von dort geöffnet wird.

## Icons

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

## Karten

Tankradar nutzt Leaflet und OpenStreetMap-Kacheln. Für Adressen, Namen, Öffnungszeiten und alternative Kraftstoffe wird OpenStreetMap über einen konfigurierbaren Overpass-Endpunkt ergänzt. Die Kachel-URL und der Overpass-Endpunkt stehen in `config.php`. Die OpenStreetMap-Attribution muss erhalten bleiben.

## Webserver

Beispielkonfigurationen für Apache und nginx liegen in `docs/`. Dort müssen mindestens Domain, Webroot und der PHP-FPM-Socket an den Server angepasst werden. Tankradar sollte ausschließlich über HTTPS erreichbar sein.
