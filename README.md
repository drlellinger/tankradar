# Tankradar

Privates, selbst hostbares Tankstellen-Preisportal für PHP 8.5 ohne Datenbank.

## Einrichtung

1. `config.example.php` nach `config.php` kopieren und den Tankerkönig-API-Key eintragen.
   Diese Datei wird absichtlich nicht von Git erfasst und muss bei jedem neuen Deployment separat auf den Server übertragen werden.
2. Einen Passwort-Hash erzeugen:

   ```sh
   php -r "echo password_hash('DEIN_PASSWORT', PASSWORD_DEFAULT), PHP_EOL;"
   ```

3. `data/users.json` anhand von `data/users.example.json` mit einem Benutzer befüllen:

   ```json
   [{"id":"user-1","username":"name","password_hash":"HIER_HASH_EINTRAGEN","favorites":[],"home":null}]
   ```

4. `data/` muss für PHP beschreibbar sein. Besser liegt sie außerhalb des öffentlichen Webroots. Die mitgelieferte `.htaccess` sperrt Apache-Zugriffe auf die Dateien zusätzlich ab.
5. Das Portal per HTTPS betreiben.

## Karten

Tankradar nutzt Leaflet und OpenStreetMap-Kacheln. Die Kachel-URL steht in `config.php` und kann später gegen einen Anbieter wie MapTiler oder Stadia Maps ausgetauscht werden. Die OpenStreetMap-Attribution muss erhalten bleiben.

## Webserver

Beispielkonfigurationen für Apache und nginx liegen in `docs/`. Dort müssen mindestens Domain, Webroot und der PHP-FPM-Socket an den Server angepasst werden. Tankradar sollte ausschließlich über HTTPS erreichbar sein.
