#!/bin/sh
# Ruft den Worker regelmäßig auf. Tankerkönig erlaubt automatische Abfragen höchstens alle 5 Minuten.
INTERVAL="${WORKER_INTERVAL_SECONDS:-600}"
if [ "$INTERVAL" -lt 300 ]; then
    INTERVAL=300
fi

trap 'echo "Tankradar-Worker beendet."; exit 0' TERM INT WINCH

echo "Tankradar-Worker gestartet, Intervall ${INTERVAL}s."
while true; do
    php /var/www/html/bin/worker.php &
    wait $! || echo "Worker-Lauf mit Fehlern beendet."
    sleep "$INTERVAL" &
    wait $!
done
