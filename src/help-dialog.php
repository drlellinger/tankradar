<?php
/**
 * Hilfe-Dialog (eingebunden von app.php). Erwartet $user.
 */

declare(strict_types=1);

$rearmCents = rtrim(rtrim(number_format((float) config_value('alert_rearm_margin', 0.02) * 100, 1, ',', ''), '0'), ',');
$retentionDays = (int) config_value('history_retention_days', 30);
?>
<dialog id="help-dialog" class="station-dialog alerts-dialog help-dialog" aria-labelledby="help-title">
    <button class="dialog-close" type="button" data-close aria-label="Schließen">×</button>
    <p class="eyebrow">Hilfe</p>
    <h2 id="help-title">So funktioniert Tankradar</h2>
    <p class="help-lead">Tankradar zeigt dir aktuelle Spritpreise in deiner Nähe und behält deine Tankstellen im Hintergrund im Blick, auch wenn die Seite geschlossen ist.</p>

    <ol class="help-flow">
        <li><strong>Finden</strong><span>Tankstellen in der Nähe suchen und vergleichen</span></li>
        <li><strong>Beobachten</strong><span>Favorit oder Preisalarm setzen</span></li>
        <li><strong>Benachrichtigt werden</strong><span>per Telegram oder Push, wenn der Preis stimmt</span></li>
    </ol>

    <details class="help-section" open>
        <summary>Tankstellen suchen</summary>
        <p>Über den Button rechts über der Karte stellst du die Suche ein:</p>
        <ul>
            <li><b>Meinen Standort nutzen</b> sucht rund um deine aktuelle Position. Dein Browser fragt dafür einmal um Erlaubnis.</li>
            <li><b>Aktuellen Standort als Wohnort speichern</b> merkt sich den Ort. Beim nächsten Öffnen sucht Tankradar dann automatisch dort, und <b>Wohnort laden</b> bringt dich jederzeit zurück.</li>
            <li><b>Umkreis</b> und <b>Sortierung</b> (nach Entfernung oder E5-Preis) merkt sich dein Browser.</li>
        </ul>
        <p>Favoriten stehen in der Liste immer ganz oben. Ein Klick auf eine Tankstelle in der Liste oder auf der Karte öffnet die Details.</p>
    </details>

    <details class="help-section">
        <summary>Preise lesen</summary>
        <p>Preise werden wie an der Zapfsäule angezeigt: Die kleine hochgestellte Ziffer ist die dritte Nachkommastelle. <span class="help-example">1,75<sup class="price-sup">9</sup> €</span> bedeutet also 1,759 € pro Liter.</p>
        <p>Tankstellen in Deutschland müssen Preisänderungen an die Markttransparenzstelle für Kraftstoffe melden. Tankradar bezieht diese Daten über den Dienst Tankerkönig. Es kann daher sein, dass eine ganz frische Änderung erst ein paar Minuten später auftaucht.</p>
    </details>

    <details class="help-section">
        <summary>Favoriten und Preisverlauf</summary>
        <p>Mit dem Stern <b>☆</b> markierst du eine Tankstelle als Favorit. Favoriten stehen oben in der Liste und werden im Hintergrund beobachtet: Tankradar zeichnet ab dann jede Preisänderung auf.</p>
        <p>In den Details einer Tankstelle siehst du den <b>Preisverlauf der letzten 7 Tage</b>. Fahre mit der Maus oder dem Finger über das Diagramm, um die Preise zu einem Zeitpunkt zu sehen. Unter <b>Werte als Tabelle</b> stehen Tief, Durchschnitt und Hoch.</p>
        <p>Ein Verlauf entsteht nur für beobachtete Tankstellen, also Favoriten und Tankstellen mit Preisalarm, und erst ab dem Zeitpunkt, ab dem sie beobachtet werden. Aufgezeichnet wird höchstens <?= $retentionDays ?> Tage zurück.</p>
    </details>

    <details class="help-section">
        <summary>Preisalarme</summary>
        <p>Einen Alarm legst du in den Details einer Tankstelle unter <b>Preisalarm</b> an. Es gibt drei Arten:</p>
        <ul>
            <li><b>Preis unter Grenze:</b> Melde dich, sobald E10 1,69<sup class="price-sup">9</sup> € oder weniger kostet.</li>
            <li><b>7-Tage-Tief erreicht:</b> Melde dich, wenn der Preis so niedrig ist wie seit einer Woche nicht mehr.</li>
            <li><b>Unter 7-Tage-Schnitt:</b> Melde dich, wenn der Preis um einen Betrag (z. B. 3 ct) unter dem Wochendurchschnitt liegt.</li>
        </ul>
        <p>Die beiden letzten Arten brauchen zuerst etwa zwei Tage Preisverlauf. Bis dahin steht beim Alarm „sammelt noch Verlaufsdaten“.</p>
        <p>Damit du nicht bei jeder kleinen Schwankung eine Nachricht bekommst, meldet sich ein Alarm nur einmal. Erst wenn der Preis wieder mindestens <?= $rearmCents ?> ct über die Schwelle gestiegen ist, ist er wieder scharf.</p>
        <p>Alle Alarme siehst du unter <b>Menü → Alarme</b>. Dort kannst du sie pausieren oder löschen. Tankradar prüft die Preise im Hintergrund alle paar Minuten, eine Nachricht kann also etwas nach der eigentlichen Preisänderung kommen.</p>
    </details>

    <details class="help-section">
        <summary>Benachrichtigungen einrichten</summary>
        <p>Damit dich Alarme erreichen, verbinde unter <b>Menü → Einstellungen → Verknüpfungen</b> mindestens einen Kanal. Ohne Kanal laufen deine Alarme zwar, du erfährst aber nur in der Alarmliste davon.</p>
        <p><b>Telegram</b> (empfohlen, funktioniert auf allen Geräten):</p>
        <ol>
            <li>Tippe auf <b>In Telegram öffnen</b> und dann im Chat auf <b>Starten</b>.</li>
            <li>Der Bot antwortet mit einem Code wie <code>ABCD-EFGH</code>. Er ist 15 Minuten gültig.</li>
            <li>Gib den Code in den Einstellungen ein und tippe auf <b>Verbinden</b>.</li>
        </ol>
        <?php if (telegram_mini_app_enabled() && telegram_mini_app_url() !== null): ?>
        <p>Danach kannst du Tankradar auch direkt in Telegram öffnen: über den Menü-Button links neben dem Eingabefeld im Chat oder über <b>In Tankradar öffnen</b> unter einer Nachricht des Bots. Du bist dort automatisch angemeldet, ganz ohne Passwort.</p>
        <?php endif; ?>
        <?php if (telegram_login_widget_enabled()): ?>
        <p>Auch auf der Anmeldeseite kommst du mit <b>Mit Telegram anmelden</b> ohne Passwort hinein.</p>
        <?php endif; ?>
        <p><b>Push</b> gilt immer nur für das Gerät und den Browser, auf dem du es aktivierst. Auf dem iPhone oder iPad musst du Tankradar dafür zuerst über <b>Teilen → Zum Home-Bildschirm</b> hinzufügen und von dort öffnen.</p>
        <p>Mit <b>Testnachricht senden</b> prüfst du, ob alles ankommt. Nachrichten gehen immer an alle verbundenen Kanäle.</p>
    </details>

    <details class="help-section">
        <summary>Tägliche Zusammenfassung</summary>
        <p>Unter <b>Menü → Alarme</b> kannst du eine Uhrzeit festlegen. Einmal am Tag, kurz nach dieser Uhrzeit, bekommst du dann eine Übersicht mit den aktuellen Preisen deiner Favoriten und Alarm-Tankstellen, wahlweise für alle Kraftstoffe oder nur einen. Lässt du die Uhrzeit leer, ist die Zusammenfassung aus. Der gewählte Kraftstoff gilt auch für <code>/current</code> und <code>/stats</code> in Telegram.</p>
    </details>

    <details class="help-section">
        <summary>Dein Konto</summary>
        <ul>
            <li>Der <b>Anzeigename</b> erscheint oben im Menü. Zum Anmelden brauchst du weiterhin deinen Benutzernamen.</li>
            <li>Nach einer <b>Passwortänderung</b> werden alle anderen Geräte abgemeldet.</li>
            <li><b>Passwort vergessen?</b> Ein Admin kann dir einen Link zum Zurücksetzen schicken.</li>
        </ul>
    </details>

    <?php if (user_is_admin($user)): ?>
    <details class="help-section">
        <summary>Verwaltung (nur für Admins)</summary>
        <ul>
            <li><b>Einladungen:</b> Neue Personen können sich nur mit einem Einladungslink registrieren. Jeder Link funktioniert genau einmal und läuft nach der gewählten Zeit ab. Mit der Notiz behältst du den Überblick, für wen er war.</li>
            <li><b>Reset-Links:</b> Hat jemand sein Passwort vergessen, erstellst du in der Benutzerliste einen Link zum Zurücksetzen. Danach sind alle Sitzungen dieser Person abgemeldet.</li>
            <li><b>Benutzer löschen</b> entfernt das Konto samt Alarmen und Push-Abos.</li>
            <li>Admin-Rechte lassen sich nur auf dem Server vergeben (<code>bin/set-role.php</code>), nicht über die Weboberfläche.</li>
        </ul>
    </details>
    <?php endif; ?>
</dialog>
