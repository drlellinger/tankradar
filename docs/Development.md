
# Entwicklung

Unit-Tests (PHPUnit), PHP Mess Detector und ein Syntax-Check laufen mit einem Skript. Ist kein PHP installiert, nutzt es automatisch den Container `php:8.5-cli`. PHPUnit und PHPMD werden als PHAR nach `.tools/` geladen; das Projekt selbst bleibt ohne Composer-Abhängigkeiten.

```sh
scripts/qa.sh            # alles
scripts/qa.sh test       # nur PHPUnit, z. B. scripts/qa.sh test --filter AlertsTest
scripts/qa.sh phpmd      # nur PHP Mess Detector
scripts/qa.sh lint       # nur php -l
```

Die Tests liegen in [`tests/Unit/`](tests/Unit/) und arbeiten mit einem eigenen temporären Datenverzeichnis; Tankerkönig und Telegram fragen sie nie ab. Die PHPMD-Regeln stehen in [`phpmd.xml`](phpmd.xml). Bewusste Ausnahmen sind als `@SuppressWarnings` direkt an der Funktion begründet.

Bei jedem Push und Pull Request führt [GitHub Actions](.github/workflows/PHP-Tests.yml) Tests und PHPMD aus, baut das Docker-Image und prüft im laufenden Container, dass die Startseite erreichbar ist und Konfiguration und Quellcode gesperrt sind. PHPMD-Funde erscheinen als Anmerkungen im Pull Request.
