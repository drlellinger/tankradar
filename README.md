<p align="center">
  <img src="assets/icon-512.png" alt="Tankradar Logo" width="120" height="120">
</p>

<h1 align="center">Tankradar</h1>

<p align="center">
  <strong>Deine private Spritpreis-App. Selbst gehostet, ohne Tracking, mit Telegram-Bot.</strong>
</p>

<p align="center">
  <a href="https://github.com/drlellinger/tankradar/actions/workflows/PHP-Tests.yml"><img alt="PHP-Tests" src="https://github.com/drlellinger/tankradar/actions/workflows/PHP-Tests.yml/badge.svg?branch=main"></a>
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

| Was du tust                  | Was Tankradar antwortet                                                                                                                                                                                             |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 📍 **Standort teilen** | Die 5 günstigsten **geöffneten** Tankstellen in deiner Nähe, mit Preis, Entfernung und Routenlink. Der Suchradius wächst automatisch von 5 über 10 bis 25 km, falls in der Nähe zu wenig zu finden ist. |
| `/current`                 | Live-Preise deiner Favoriten, die günstigste zuerst, mit 7-Tage-Tief sowie gestern und Ø 7 Tage zur selben Uhrzeit                                                                                                |
| `/stats`                   | 7-Tage-Statistik je Favorit: Durchschnitt, Tiefst- und Höchstpreis, aktueller Preis im Vergleich zum Schnitt                                                                                                       |
| *(automatisch)*            | **Preisalarme**, sobald eine deiner Regeln greift, und auf Wunsch eine **tägliche Zusammenfassung** zur Wunschzeit                                                                                     |
| Menü-Button                 | Öffnet Tankradar als **Mini-App** direkt in Telegram, ohne dass du dich anmelden musst                                                                                                                       |

**Ohne Passwort angemeldet:** Wer sein Konto mit Telegram verknüpft hat, wird in der Mini-App automatisch angemeldet. Optional gibt es auch auf der normalen Anmeldeseite einen Button „Mit Telegram anmelden“.

**Gegen Missbrauch geschützt:** Preise und Standortsuche gibt es nur für Chats, die mit einem Tankradar-Konto verknüpft sind. Dazu kommt eine eingebaute Spam-Bremse mit stufenweisen Sperren.

**Dein eigener Bot:** Du legst ihn in zwei Minuten bei [@BotFather](https://t.me/BotFather) an. Die Einrichtung steht in der [Deployment-Anleitung](docs/Deployment.md#telegram-bot-einrichten), alle Befehle in der [Bedienungsanleitung](docs/Usage.md#telegram-bot).

## 🔒 Datenschutz

Tankradar ist für alle gebaut, die wissen wollen, wo es günstig Sprit gibt, ohne dafür ihre Bewegungsdaten herzugeben.

- **Deine Daten bleiben auf deinem Server.** Benutzer, Favoriten, Alarme und Preishistorie liegen als einfache JSON-Dateien in einem Verzeichnis bzw. Docker-Volume. Es gibt keine Datenbank, keinen externen Account und keine Cloud.
- **Kein Tracking, keine Analytics, keine Werbung.**
- **Dein Standort bleibt bei dir.** Die Abfragen bei Tankerkönig und OpenStreetMap stellt dein Server, nicht dein Gerät. Teilst du im Telegram-Chat deinen Standort, wird er nur für die Suche verwendet und nicht gespeichert. Gespeichert wird nur ein Wohnort, den du selbst festlegst.
- **Geschlossene Benutzergruppe.** Eine öffentliche Registrierung gibt es nicht, neue Benutzer kommen nur per Einladungslink dazu. Anmeldeversuche sind begrenzt, Passwort-Resets laufen über einmalige Links.
- **Nachvollziehbar.** Schlankes PHP ohne Framework und ohne Abhängigkeiten. Du kannst selbst nachlesen, was passiert.

<details>
<summary><strong>Welche externen Dienste werden kontaktiert?</strong></summary>

| Dienst                     | Wofür                           | Wer verbindet sich                                       |
| -------------------------- | -------------------------------- | -------------------------------------------------------- |
| Tankerkönig               | Preise und Tankstellen           | dein Server                                              |
| Overpass (OpenStreetMap)   | Adressen, Namen, Öffnungszeiten | dein Server (Endpunkt konfigurierbar)                    |
| OpenStreetMap-Kachelserver | Kartenbilder                     | der Browser (Kachel-URL konfigurierbar)                  |
| unpkg.com                  | Leaflet-Kartenbibliothek         | der Browser                                              |
| Telegram                   | Bot, Mini-App, Login-Widget      | dein Server bzw. Telegram-Client (nur wenn eingerichtet) |
| Push-Dienst des Browsers   | Web-Push-Benachrichtigungen      | dein Server (nur wenn aktiviert)                         |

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

Fertig: Tankradar läuft auf `http://127.0.0.1:8080`. Web-App, Hintergrund-Worker und Telegram-Bot starten gemeinsam. Für den Betrieb im Internet gehört ein Reverse-Proxy mit HTTPS davor. Wie das geht und wie du Tankradar ohne Docker installierst, steht in der [Deployment-Anleitung](docs/Deployment.md).

## 📖 Dokumentation

- **[Bedienung](docs/Usage.md):** Tankstellen finden, Favoriten, Preisalarme, tägliche Zusammenfassung, Benachrichtigungen, alle Bot-Befehle, Verwaltung für Admins
- **[Deployment](docs/Deployment.md):** Installation mit und ohne Docker, Reverse-Proxy, alle Konfigurationsoptionen, Telegram-Bot, Hintergrund-Worker, Web Push, Admins, eigenes Logo, Updates und Datensicherung
- [Entwicklung:](docs/Development.md) Informationen für Entwickler und alle Interessierten

## Datenquellen

- Spritpreise: [Tankerkönig](https://creativecommons.tankerkoenig.de/) auf Basis der Daten der Markttransparenzstelle für Kraftstoffe (MTS-K), lizenziert unter [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/)
- Karten und Zusatzinformationen: © [OpenStreetMap](https://www.openstreetmap.org/copyright)-Mitwirkende

## Transparenzhinweise

Diese Software wurde mithilfe künstlicher Intelligenz entwickelt.
