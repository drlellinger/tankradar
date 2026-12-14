# Bedienung

Diese Anleitung beschreibt, wie du Tankradar im Browser und in Telegram benutzt. Wie man Tankradar installiert und einrichtet, steht in der [Deployment-Anleitung](Deployment.md).

- [Anmelden und Konto](#anmelden-und-konto)
- [Tankstellen finden](#tankstellen-finden)
- [Favoriten und Preisverlauf](#favoriten-und-preisverlauf)
- [Preisalarme](#preisalarme)
- [Benachrichtigungen](#benachrichtigungen)
- [Telegram-Bot](#telegram-bot)
- [Verwaltung (für Admins)](#verwaltung-für-admins)

## Anmelden und Konto

Ein Konto bekommst du nur über einen **Einladungslink** von einem Admin. Über den Link wählst du Benutzernamen und Passwort (mindestens 10 Zeichen).

Unter **Menü → Einstellungen** kannst du:

- einen **Anzeigenamen** festlegen, den andere statt deines Benutzernamens sehen,
- dein **Passwort ändern**; andere Geräte werden danach abgemeldet,
- **Telegram** und **Push auf diesem Gerät** verbinden (siehe [Benachrichtigungen](#benachrichtigungen)).

Passwort vergessen? Ein Admin kann dir einen Reset-Link schicken. Er ist 24 Stunden gültig, und nach dem Zurücksetzen bist du auf allen Geräten abgemeldet.

**Als App installieren:** Tankradar lässt sich wie eine App auf dem Startbildschirm ablegen, auf Android und am Desktop über das Browsermenü, auf iPhone und iPad über „Teilen → Zum Home-Bildschirm“.

## Tankstellen finden

Die Startseite zeigt die Tankstellen in deiner Nähe auf einer Karte und als Liste.

- **Standort:** „Meinen Standort nutzen“ fragt den Browser nach deiner Position. „Wohnort laden“ sucht an deinem gespeicherten Wohnort. Den aktuellen Standort speicherst du über „Aktuellen Standort als Wohnort speichern“ als Wohnort.
- **Umkreis:** 5 bis 100 km.
- **Sortierung:** nach Entfernung oder nach E5-Preis.

Ein Tipp auf eine Tankstelle öffnet die **Detailansicht** mit allen Preisen, Öffnungszeiten, Adresse und weiteren Kraftstoffen aus OpenStreetMap.

## Favoriten und Preisverlauf

In der Liste markierst du eine Tankstelle mit ☆ als **Favorit** (★). Favoriten stehen in der Liste immer oben, und Tankradar zeichnet ihre Preise im Hintergrund auf. Favoriten sind auch die Grundlage für `/current`, `/stats` und die tägliche Zusammenfassung.

Für beobachtete Tankstellen, also Favoriten und Tankstellen mit Alarm, zeigt die Detailansicht den **Preisverlauf der letzten 7 Tage**. Beim Überfahren mit Maus oder Finger erscheinen neben den Preisen blass der Preis vom Vortag (Punkt) und der Durchschnitt der 7 Tage davor (Strich), jeweils zur selben Uhrzeit.

## Preisalarme

Alarme legst du in der Detailansicht einer Tankstelle an. Es gibt drei Arten:

- **Preis unter Grenze:** z. B. E10 unter 1,659 €.
- **7-Tage-Tief erreicht:** Der Preis liegt auf oder unter dem Tiefstpreis der letzten 7 Tage.
- **Unter 7-Tage-Schnitt:** Der Preis liegt mindestens X ct unter dem zeitgewichteten Durchschnitt der letzten 7 Tage.

Die beiden Regeln mit 7-Tage-Bezug lösen erst aus, wenn mindestens 2 Tage Preisdaten aufgezeichnet sind. Bis dahin steht beim Alarm „Wartet auf Preisdaten“.

Jeder Alarm meldet sich **nur einmal**. Erneut auslösen kann er erst, wenn der Preis wieder um 2 ct über die Schwelle gestiegen ist. So bekommst du keine Flut von Nachrichten, wenn der Preis um die Schwelle pendelt.

Unter **Menü → Alarme** siehst du alle deine Alarme, kannst sie pausieren oder löschen und siehst, wann der Hintergrund-Worker die Preise zuletzt geprüft hat.

### Tägliche Zusammenfassung

Ebenfalls unter **Menü → Alarme** stellst du eine Uhrzeit für die tägliche Zusammenfassung ein. Sie enthält die Preise deiner Favoriten und Alarm-Tankstellen, die günstigste zuerst. Ein leeres Feld schaltet sie ab.

Der dort gewählte **Kraftstoff** gilt auch für `/current`, `/stats` und die Standortsuche in Telegram. Mit „Alle“ siehst du überall alle Sorten.

## Benachrichtigungen

Alarme und Zusammenfassungen kommen über **Telegram**, über **Web Push** oder über beides. Beides richtest du unter **Menü → Einstellungen → Verknüpfungen** ein. Mit „Testnachricht senden“ prüfst du, ob alles ankommt.

### Telegram verbinden

1. Den Bot in Telegram öffnen, z. B. über „In Telegram öffnen“ unter „Verknüpfungen“.
2. `/start` schicken. Der Bot antwortet mit einem Code wie `ABCD-EFGH`, der 15 Minuten gültig ist.
3. Den Code unter „Verknüpfungen“ eingeben.

`/stop` im Chat oder „Trennen“ im Portal heben die Verbindung wieder auf.

### Web Push

Unter „Push auf diesem Gerät“ auf „Aktivieren“ tippen und die Benachrichtigungen im Browser erlauben. Push gilt pro Gerät und Browser. Auf iPhone und iPad funktioniert Push nur, wenn Tankradar über „Teilen → Zum Home-Bildschirm“ installiert und von dort geöffnet wird.

## Telegram-Bot

| Befehl | Was passiert |
|---|---|
| 📍 Standort schicken | Die 5 günstigsten geöffneten Tankstellen in der Nähe |
| `/current` | Aktuelle Preise deiner Favoriten |
| `/stats` | 7-Tage-Statistik deiner Favoriten |
| `/start` | Code zum Verbinden; in verbundenen Chats die Befehlsliste |
| `/code` | Code, um ein weiteres Tankradar-Konto mit diesem Chat zu verbinden |
| `/stop` | Verbindung trennen |

### Befehle im Detail

- **`/current`** fragt die Preise live bei Tankerkönig ab, die günstigste Tankstelle zuerst, mit Hinweis auf ein 7-Tage-Tief. Unter jedem Preis stehen zum Vergleich der Preis von gestern und der Durchschnitt der letzten 7 Tage, jeweils zur selben Uhrzeit (z. B. „gestern 1,819 € · Ø 7 Tage 1,805 €“). Ein Ergebnis wird 60 Sekunden lang wiederverwendet, damit mehrfaches Tippen keine Flut von Anfragen erzeugt. Ist Tankerkönig nicht erreichbar, zeigt der Bot den zuletzt aufgezeichneten Stand.
- **`/stats`** zeigt je Favorit Durchschnitt, Tiefst- und Höchstpreis der letzten 7 Tage und wie der aktuelle Preis zum Schnitt steht.
- Ist ein Kraftstoff für die [tägliche Zusammenfassung](#tägliche-zusammenfassung) gewählt, zeigen beide nur diesen.
- **Standort:** Schickst du deinen Standort (Büroklammer → Standort), antwortet der Bot mit den 5 günstigsten geöffneten Tankstellen für deine Spritsorte, jeweils mit Entfernung und Routenlink. Ohne gewählte Sorte sortiert er nach E5 und zeigt alle Preise. Gesucht wird im Umkreis von 5 km, bei weniger als 3 Treffern in 10 bzw. 25 km. Der Standort wird nicht gespeichert.

### Mini-App

Der Menü-Button im Chat öffnet Tankradar direkt in Telegram. Ist dein Konto mit Telegram verbunden, bist du dort ohne Passwort angemeldet; `/stop` bzw. „Trennen“ beendet auch diese Anmeldung. Unter Preisalarmen, `/current` und `/stats` erscheint zusätzlich ein Button „In Tankradar öffnen“. Im Telegram-Web-Client im Browser kann die automatische Anmeldung an blockierten Drittanbieter-Cookies scheitern, in den Apps für Smartphone und Desktop funktioniert sie.

Hat der Betreiber das Login-Widget eingeschaltet, kannst du dich auch auf der normalen Anmeldeseite mit „Mit Telegram anmelden“ einloggen, sobald dein Konto verbunden ist.

### Spam-Schutz

Schickt ein Chat mehr als 10 Nachrichten pro Minute oder mehr als 8 sinnlose Nachrichten in 10 Minuten, ignoriert der Bot ihn vorübergehend und sagt einmal Bescheid. Als sinnlos zählen unbekannte Befehle, Freitext, Sticker und Nachrichten aus Gruppen, aber auch `/start` bzw. `/code`, weil jeder Aufruf einen neuen Code erzeugt. Kurz vor dem Limit warnt der Bot.

Die Sperre wächst mit jedem Verstoß: 10 Minuten, 1 Stunde, 1 Tag, danach jeweils 7 Tage. Nach einer Woche ohne Verstoß beginnt die Zählung von vorn. Preisalarme an einen gesperrten, aber verbundenen Chat werden weiter zugestellt. Eine Sperre kann der Betreiber vorzeitig aufheben (siehe [Deployment](Deployment.md#gesperrte-chats-verwalten)).

## Verwaltung (für Admins)

Admins sehen im Menü den Punkt **Verwaltung**. Dort können sie:

- **Einladungen erstellen:** optional mit Notiz, 1, 7 oder 30 Tage gültig. Der Link wird kopiert oder auf dem Handy über „Teilen“ verschickt. Jeder Link funktioniert genau einmal und kann vorher widerrufen werden.
- **Benutzer einsehen:** wer seit wann dabei ist, wer wen eingeladen hat, welche Kanäle und wie viele Alarme aktiv sind.
- **Passwort-Reset-Links erzeugen:** 24 Stunden gültig, einmalig verwendbar. Nach dem Zurücksetzen wird der Benutzer auf allen Geräten abgemeldet.
- **Benutzer löschen:** samt Alarmen, Push-Geräten und Telegram-Verknüpfung. Das eigene Konto lässt sich nicht löschen.

Admin-Rechte vergibt der Betreiber auf der Kommandozeile (siehe [Deployment: Benutzer und Admins](Deployment.md#benutzer-und-admins)).
