const config = window.TANKRADAR_CONFIG;
const map = L.map('map', { zoomControl: false }).setView([51.1657, 10.4515], 6);
L.control.zoom({ position: 'bottomright' }).addTo(map);
L.tileLayer(config.tileUrl, { attribution: config.tileAttribution, maxZoom: 19 }).addTo(map);

let activeLocation = config.home;
let activeMarkers = [];
const statusElement = document.querySelector('#status');
const listElement = document.querySelector('#station-list');
const saveHomeButton = document.querySelector('#save-home-button');
const stationDialog = document.querySelector('#station-dialog');
const stationDetails = document.querySelector('#station-details');

const weekdayLabels = {
    monday: 'Montag', tuesday: 'Dienstag', wednesday: 'Mittwoch', thursday: 'Donnerstag',
    friday: 'Freitag', saturday: 'Samstag', sunday: 'Sonntag',
    mo: 'Montag', di: 'Dienstag', mi: 'Mittwoch', do: 'Donnerstag', fr: 'Freitag', sa: 'Samstag', so: 'Sonntag',
};

function setStatus(message, error = false) {
    statusElement.textContent = message;
    statusElement.classList.toggle('is-error', error);
}

function priceLabel(price) {
    if (price === true) return 'verfügbar';
    return price === null || price === undefined || price === false ? '–' : `${Number(price).toFixed(2)} € / l`;
}

const fuelTypes = [
    { keys: ['e5'], label: 'E5', className: 'fuel-e5', divisor: 1 },
    { keys: ['e10'], label: 'E10', className: 'fuel-e10', divisor: 1 },
    { keys: ['diesel'], label: 'Diesel', className: 'fuel-diesel', divisor: 1 },
    { keys: ['lpg', 'lpg_price', 'lpgAvailable'], label: 'LPG', className: 'fuel-other', divisor: 10 },
    { keys: ['cng', 'cng_kg', 'cng_price', 'cngAvailable'], label: 'CNG', className: 'fuel-other', divisor: 10 },
    { keys: ['lng', 'lng_kg', 'lng_price', 'lngAvailable'], label: 'LNG', className: 'fuel-other', divisor: 10 },
    { keys: ['hydrogen', 'hydrogen_price'], label: 'Wasserstoff', className: 'fuel-other', divisor: 1 },
];

function fuelPrice(station, fuel) {
    const key = fuel.keys.find((candidate) => station[candidate] !== null && station[candidate] !== undefined && station[candidate] !== false);
    return key === undefined ? null : key.endsWith('Available') ? true : Number(station[key]) / fuel.divisor;
}

function fuelBubbles(station) {
    return fuelTypes
        .filter((fuel) => fuelPrice(station, fuel) !== null)
        .map((fuel) => `<span class="fuel-bubble ${fuel.className}">${fuel.label} <strong>${priceLabel(fuelPrice(station, fuel))}</strong></span>`)
        .join('');
}

function fuelPopup(station) {
    return fuelTypes
        .filter((fuel) => fuelPrice(station, fuel) !== null)
        .map((fuel) => `${fuel.label}: ${priceLabel(fuelPrice(station, fuel))}`)
        .join(' · ');
}

function distanceKm(first, second) {
    const latitudeDistance = (first.latitude - second.lat) * 111;
    const longitudeDistance = (first.longitude - second.lng) * 111 * Math.cos(first.latitude * Math.PI / 180);
    return Math.sqrt(latitudeDistance ** 2 + longitudeDistance ** 2);
}

async function enrichWithOsm(stations, latitude, longitude, radius) {
    try {
        const params = new URLSearchParams({ action: 'osm', latitude, longitude, radius: Math.min(Number(radius), 25) });
        const response = await fetch(`api.php?${params}`);
        const result = await response.json();
        if (!response.ok || !result.ok) return stations;
        return stations.map((station) => {
            const osmStation = (result.stations || [])
                .filter((candidate) => candidate.latitude !== null && candidate.longitude !== null)
                .map((candidate) => ({ candidate, distance: distanceKm(candidate, station) }))
                .sort((first, second) => first.distance - second.distance)[0];
            if (!osmStation || osmStation.distance > .4) return station;
            return {
                ...station,
                name: osmStation.candidate.name || station.name,
                street: osmStation.candidate.street || station.street,
                houseNumber: osmStation.candidate.houseNumber || station.houseNumber,
                postCode: osmStation.candidate.postCode || station.postCode,
                place: osmStation.candidate.place || station.place,
                openingHours: osmStation.candidate.openingHours || station.openingHours,
                cngAvailable: osmStation.candidate.cngAvailable || station.cngAvailable,
                lngAvailable: osmStation.candidate.lngAvailable || station.lngAvailable,
                lpgAvailable: osmStation.candidate.lpgAvailable || station.lpgAvailable,
            };
        });
    } catch {
        return stations;
    }
}

function openingText(value) {
    if (typeof value === 'string') return value;
    if (Array.isArray(value)) return value.map(openingText).join(' · ');
    if (value && typeof value === 'object') {
        const start = value.start || value.from || value.open;
        const end = value.end || value.to || value.close;
        if (start && end) return `${start}–${end}`;
        return Object.values(value).map(openingText).join(' · ');
    }
    return 'Geschlossen';
}

function openingEntries(openingTimes) {
    if (Array.isArray(openingTimes)) {
        return openingTimes.map((entry, index) => [entry.day || entry.text || entry.name || `Tag ${index + 1}`, entry.times || entry.opening || entry]);
    }
    return openingTimes && typeof openingTimes === 'object' ? Object.entries(openingTimes) : [];
}

function openingRows(openingTimes) {
    if (typeof openingTimes === 'string') return `<div class="opening-row"><span>OSM</span><strong>${openingTimes}</strong></div>`;
    const entries = openingEntries(openingTimes);
    if (!entries.length) return '<p class="muted">Keine Öffnungszeiten verfügbar.</p>';
    return entries.map(([day, value]) => `<div class="opening-row"><span>${weekdayLabels[String(day).toLowerCase()] || day}</span><strong>${openingText(value)}</strong></div>`).join('');
}

function todayOpening(openingTimes) {
    if (typeof openingTimes === 'string') {
        if (openingTimes === '24/7') return '24 Stunden';
        const abbreviations = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
        const today = abbreviations[new Date().getDay()];
        const todayEntry = openingTimes.split(';').map((entry) => entry.trim()).find((entry) => entry.startsWith(today) || entry.startsWith('Mo-Fr') && ['Mo', 'Di', 'Mi', 'Do', 'Fr'].includes(today));
        return todayEntry ? todayEntry.replace(/^[^ ]+\s*/, '') : 'Keine Angabe';
    }
    if (!openingTimes || typeof openingTimes !== 'object') return 'Keine Angabe';
    const dayNames = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
    const today = dayNames[new Date().getDay()];
    const aliases = {
        sunday: ['sunday', 'so', 'sonntag'], monday: ['monday', 'mo', 'montag'],
        tuesday: ['tuesday', 'di', 'dienstag'], wednesday: ['wednesday', 'mi', 'mittwoch'],
        thursday: ['thursday', 'do', 'donnerstag'], friday: ['friday', 'fr', 'freitag'],
        saturday: ['saturday', 'sa', 'samstag'],
    };
    const entries = openingEntries(openingTimes);
    const todayValue = entries.find(([day]) => aliases[today].includes(String(day).toLowerCase()))?.[1]
        || openingTimes[today]
        || openingTimes[today.slice(0, 2)];
    return todayValue === undefined ? 'Keine Angabe' : openingText(todayValue);
}

async function showStationDetails(station) {
    stationDetails.innerHTML = '<p class="muted">Details werden geladen …</p>';
    stationDialog.showModal();
    try {
        const response = await fetch(`api.php?action=details&id=${encodeURIComponent(station.id)}`);
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || result.message || 'Details konnten nicht geladen werden.');
        const details = { ...station, ...(result.station || result) };
        const openingTimes = details.openingTimes || details.openingHours || details.opening_hours || result.openingTimes || result.openingHours || result.opening_hours;
        stationDetails.innerHTML = `<p class="eyebrow">Tankstelle</p><h2>${details.name || station.name}</h2><p class="muted">${details.street || station.street} ${details.houseNumber || station.houseNumber}, ${details.postCode || station.postCode} ${details.place || station.place}</p><div class="fuel-bubbles">${fuelBubbles(details)}</div><p class="today-opening"><strong>Heute:</strong> ${todayOpening(openingTimes)}</p><h3>Öffnungszeiten</h3><div class="opening-list">${openingRows(openingTimes)}</div>`;
    } catch (error) {
        stationDetails.innerHTML = `<p class="error">${error.message}</p>`;
    }
}

function sortStations(stations) {
    const sortOrder = document.querySelector('#sort-order').value;
    return stations.sort((first, second) => {
        const firstFavorite = config.favorites.includes(first.id);
        const secondFavorite = config.favorites.includes(second.id);
        if (firstFavorite !== secondFavorite) return firstFavorite ? -1 : 1;
        if (sortOrder === 'price') {
            return (Number(first.e5) || Number.POSITIVE_INFINITY) - (Number(second.e5) || Number.POSITIVE_INFINITY);
        }
        return (Number(first.dist) || Number.POSITIVE_INFINITY) - (Number(second.dist) || Number.POSITIVE_INFINITY);
    });
}

function renderStations(stations) {
    activeMarkers.forEach((marker) => marker.remove());
    activeMarkers = [];
    listElement.replaceChildren();

    stations.forEach((station) => {
        const marker = L.marker([station.lat, station.lng]).addTo(map);
        const openLabel = station.isOpen === false ? 'Geschlossen' : 'Geöffnet';
        marker.bindPopup(`<strong>${station.name}</strong><br>${openLabel}<br>${fuelPopup(station)}`);
        marker.on('click', () => showStationDetails(station));
        activeMarkers.push(marker);

        const item = document.createElement('article');
        item.className = 'station-item';
        const favorite = config.favorites.includes(station.id);
        item.innerHTML = `<div><h2>${station.name}</h2><p>${station.street} ${station.houseNumber}, ${station.postCode} ${station.place}</p><div class="fuel-bubbles">${fuelBubbles(station)}</div><p class="station-meta">${station.dist ? `${Number(station.dist).toFixed(1)} km · ` : ''}${openLabel}</p></div><button class="favorite-button${favorite ? ' is-favorite' : ''}" aria-label="Favorit umschalten" title="Favorit umschalten">${favorite ? '★' : '☆'}</button>`;
        item.querySelector('.favorite-button').addEventListener('click', async () => {
            const body = new URLSearchParams({ station_id: station.id });
            const response = await fetch('api.php?action=favorites', { method: 'POST', body });
            const result = await response.json();
            if (result.ok) {
                config.favorites = result.favorites;
                renderStations(sortStations(stations));
            }
        });
        item.addEventListener('click', (event) => { if (!event.target.closest('button')) showStationDetails(station); });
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
        const stations = sortStations(await enrichWithOsm(result.stations || [], activeLocation.latitude, activeLocation.longitude, radius));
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
document.querySelector('#sort-order').addEventListener('change', search);
document.querySelector('#home-button').addEventListener('click', () => { activeLocation = config.home; search(); });
document.querySelector('#locate-button').addEventListener('click', () => navigator.geolocation.getCurrentPosition((position) => { activeLocation = { latitude: position.coords.latitude, longitude: position.coords.longitude }; saveHomeButton.disabled = false; search(); }, () => setStatus('Der Standort konnte nicht ermittelt werden.', true)));
saveHomeButton.addEventListener('click', async () => { const body = new URLSearchParams(activeLocation); const response = await fetch('api.php?action=profile', { method: 'POST', body }); if ((await response.json()).ok) { config.home = activeLocation; saveHomeButton.disabled = true; setStatus('Wohnort gespeichert.'); } });
document.querySelector('#close-dialog').addEventListener('click', () => stationDialog.close());
if (activeLocation) search();
