const config = window.TANKRADAR_CONFIG;
const map = L.map('map', { zoomControl: false }).setView([51.1657, 10.4515], 6);
L.control.zoom({ position: 'bottomright' }).addTo(map);
L.tileLayer(config.tileUrl, { attribution: config.tileAttribution, maxZoom: 19 }).addTo(map);

let activeLocation = config.home;
let activeMarkers = [];
const statusElement = document.querySelector('#status');
const listElement = document.querySelector('#station-list');
const saveHomeButton = document.querySelector('#save-home-button');

function setStatus(message, error = false) {
    statusElement.textContent = message;
    statusElement.classList.toggle('is-error', error);
}

function priceLabel(price) {
    return price === null || price === undefined || price === false ? '–' : `${Number(price).toFixed(2)} € / l`;
}

function renderStations(stations) {
    activeMarkers.forEach((marker) => marker.remove());
    activeMarkers = [];
    listElement.replaceChildren();

    stations.forEach((station) => {
        const marker = L.marker([station.lat, station.lng]).addTo(map);
        const openLabel = station.isOpen === false ? 'Geschlossen' : 'Geöffnet';
        marker.bindPopup(`<strong>${station.name}</strong><br>${openLabel}<br>E5: ${priceLabel(station.e5)} · E10: ${priceLabel(station.e10)} · Diesel: ${priceLabel(station.diesel)}`);
        activeMarkers.push(marker);

        const item = document.createElement('article');
        item.className = 'station-item';
        const favorite = config.favorites.includes(station.id);
        item.innerHTML = `<div><h2>${station.name}</h2><p>${station.street} ${station.houseNumber}, ${station.postCode} ${station.place}</p><strong class="price">E5 ${priceLabel(station.e5)}</strong><p class="fuel-prices">E10 ${priceLabel(station.e10)} · Diesel ${priceLabel(station.diesel)} · ${openLabel}</p></div><button class="favorite-button${favorite ? ' is-favorite' : ''}" aria-label="Favorit umschalten" title="Favorit umschalten">${favorite ? '★' : '☆'}</button>`;
        item.querySelector('.favorite-button').addEventListener('click', async () => {
            const body = new URLSearchParams({ station_id: station.id });
            const response = await fetch('api.php?action=favorites', { method: 'POST', body });
            const result = await response.json();
            if (result.ok) {
                config.favorites = result.favorites;
                renderStations(stations);
            }
        });
        item.addEventListener('click', (event) => { if (!event.target.closest('button')) marker.openPopup(); });
        listElement.append(item);
    });
}

async function search() {
    if (!activeLocation) {
        setStatus('Bitte Standort erlauben oder zuerst einen Wohnort speichern.', true);
        return;
    }
    setStatus('Preise werden geladen …');
    const radius = document.querySelector('#radius').value;
    const params = new URLSearchParams({ action: 'stations', latitude: activeLocation.latitude, longitude: activeLocation.longitude, radius });
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 12000);
    try {
        const response = await fetch(`api.php?${params}`, { signal: controller.signal });
        const responseText = await response.text();
        let result;
        try {
            result = JSON.parse(responseText);
        } catch {
            throw new Error(`Server liefert keine gültige JSON-Antwort (HTTP ${response.status}).`);
        }
        if (!response.ok || !result.ok) throw new Error(result.error || result.message || `Serverfehler (HTTP ${response.status}).`);
        const stations = (result.stations || []).sort((first, second) => (Number(first.e5) || Number.POSITIVE_INFINITY) - (Number(second.e5) || Number.POSITIVE_INFINITY));
        renderStations(stations);
        map.setView([activeLocation.latitude, activeLocation.longitude], radius > 25 ? 9 : 11);
        setStatus(`${stations.length} Tankstellen im Umkreis von ${radius} km`);
    } catch (error) {
        setStatus(error.name === 'AbortError' ? 'Die Tankstellensuche hat zu lange gedauert.' : error.message, true);
    } finally {
        window.clearTimeout(timeout);
    }
}

document.querySelector('#radius').addEventListener('change', search);
document.querySelector('#home-button').addEventListener('click', () => { activeLocation = config.home; search(); });
document.querySelector('#locate-button').addEventListener('click', () => navigator.geolocation.getCurrentPosition((position) => { activeLocation = { latitude: position.coords.latitude, longitude: position.coords.longitude }; saveHomeButton.disabled = false; search(); }, () => setStatus('Der Standort konnte nicht ermittelt werden.', true)));
saveHomeButton.addEventListener('click', async () => { const body = new URLSearchParams(activeLocation); const response = await fetch('api.php?action=profile', { method: 'POST', body }); if ((await response.json()).ok) { config.home = activeLocation; saveHomeButton.disabled = true; setStatus('Wohnort gespeichert.'); } });
if (activeLocation) search();
