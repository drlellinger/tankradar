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

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[character]);
}

function setStatus(message, error = false) {
    statusElement.textContent = message;
    statusElement.classList.toggle('is-error', error);
}

/* ---------- Toasts (kurze Rückmeldungen) ----------
   Offene Modal-Dialoge liegen in der obersten Ebene und machen den Rest der Seite inaktiv.
   Der Toast-Bereich hängt sich deshalb in den gerade offenen Dialog, sonst an <body>. */
const toastRegion = document.createElement('div');
toastRegion.className = 'toast-region';
toastRegion.setAttribute('aria-live', 'polite');
document.body.append(toastRegion);

function toast(message, error = false) {
    if (!message) return;
    const host = [...document.querySelectorAll('dialog[open]')].find((dialog) => dialog.matches(':modal')) || document.body;
    if (toastRegion.parentElement !== host) host.append(toastRegion);
    const item = document.createElement('div');
    item.className = `toast${error ? ' is-error' : ''}`;
    item.setAttribute('role', error ? 'alert' : 'status');
    item.innerHTML = `<span class="toast-icon" aria-hidden="true">${error ? '!' : '✓'}</span><span class="toast-text"></span><button type="button" class="toast-close" aria-label="Meldung schließen">×</button>`;
    item.querySelector('.toast-text').textContent = message;
    const remove = () => {
        if (!item.isConnected || item.classList.contains('is-leaving')) return;
        item.classList.add('is-leaving');
        window.setTimeout(() => item.remove(), 200);
    };
    let timer = window.setTimeout(remove, error ? 8000 : 4000);
    item.addEventListener('pointerenter', () => window.clearTimeout(timer));
    item.addEventListener('pointerleave', () => { timer = window.setTimeout(remove, 2500); });
    item.querySelector('.toast-close').addEventListener('click', remove);
    toastRegion.append(item);
    while (toastRegion.children.length > 3) toastRegion.firstElementChild.remove();
}

/* Schließt sich der Dialog, wandern noch sichtbare Toasts zurück auf die Seite. */
document.querySelectorAll('dialog').forEach((dialog) => dialog.addEventListener('close', () => {
    if (toastRegion.parentElement === dialog) document.body.append(toastRegion);
}));

/** Überzeile über der Überschrift: Ladezustand und Trefferzahl. */
function setResultSummary(message) {
    document.querySelector('#result-summary').textContent = message;
}

/* Preise wie an der Zapfsäule: dritte Nachkommastelle hochgestellt, nicht gerundet (1,75⁹).
   priceText() ist die Variante für reinen Text (aria-label, Eingabefelder): 1,759 € */
function priceParts(price) {
    const [euros, decimals] = (Math.round(Number(price) * 1000) / 1000).toFixed(3).split('.');
    return { main: `${euros},${decimals.slice(0, 2)}`, sup: decimals.slice(2) };
}

function priceHtml(price) {
    const { main, sup } = priceParts(price);
    return `${main}<sup class="price-sup">${sup}</sup>`;
}

function priceText(price) {
    const { main, sup } = priceParts(price);
    return `${main}${sup} €`;
}

/* Für bereits escapten Server-Text (z. B. Alarmbeschreibung „E10 unter 1,699 €“) */
function supPrices(html) {
    return html.replace(/(\d+,\d\d)(\d)(?=\s?€)/g, '$1<sup class="price-sup">$2</sup>');
}

function priceLabel(price) {
    if (price === true) return 'verfügbar';
    return price === null || price === undefined || price === false ? '–' : `${priceHtml(price)} € / l`;
}

const fuelTypes = [
    { keys: ['e5'], label: 'E5', className: 'fuel-e5', divisor: 1 },
    { keys: ['e10'], label: 'E10', className: 'fuel-e10', divisor: 1 },
    { keys: ['diesel'], label: 'Diesel', className: 'fuel-diesel', divisor: 1 },
    { keys: ['lpg', 'lpg_price', 'lpgAvailable'], label: 'LPG', className: 'fuel-other', divisor: 10 },
    { keys: ['cng', 'cng_kg', 'cng_price', 'cngAvailable'], label: 'CNG', className: 'fuel-other', divisor: 10 },
    { keys: ['lng_kg', 'lng_price', 'lngAvailable'], label: 'LNG', className: 'fuel-other', divisor: 10 },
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
    if (typeof value === 'string') return value.replace(/\bausser\b/gi, 'außer');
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
    if (typeof openingTimes === 'string') return `<div class="opening-row"><span>Öffnungszeiten</span><strong>${openingText(openingTimes)}</strong></div>`;
    const entries = openingEntries(openingTimes);
    if (!entries.length) return '<p class="muted">Keine Öffnungszeiten verfügbar.</p>';
    return entries.map(([day, value]) => `<div class="opening-row"><span>${weekdayLabels[String(day).toLowerCase()] || day}</span><strong>${openingText(value)}</strong></div>`).join('');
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
        const address = `${details.street || station.street || ''} ${details.houseNumber || station.houseNumber || ''}, ${details.postCode || station.postCode || ''} ${details.place || station.place || ''}`;
        stationDetails.innerHTML = `<h2>${escapeHtml(details.name || station.name)}</h2><p class="muted">${escapeHtml(address)}</p><div class="fuel-bubbles">${fuelBubbles(details)}</div>`
            + '<h3>Preisverlauf · 7 Tage</h3><div class="history-chart" data-history><p class="muted">Verlauf wird geladen …</p></div>'
            + '<h3>Preisalarm</h3><div data-station-alerts></div>'
            + `<h3>Öffnungszeiten</h3><div class="opening-list">${openingRows(openingTimes)}</div>`;
        loadStationWatch(details);
    } catch (error) {
        stationDetails.innerHTML = `<p class="error">${escapeHtml(error.message)}</p>`;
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

/* Skeleton-Platzhalter für Texte, Buttons und Zeilen in Dialogen */
function skeletonText(...widths) {
    return `<span class="skeleton-group" aria-hidden="true">${widths.map((width) => `<span class="skeleton" style="width:${width}%"></span>`).join('')}</span>`;
}

function skeletonPill() {
    return '<span class="skeleton skeleton-pill" aria-hidden="true"></span>';
}

function skeletonRows(count = 3) {
    const row = (index) => `<div class="alert-row skeleton-row" aria-hidden="true"><div class="skeleton-body">`
        + `<span class="skeleton" style="width:${[58, 46, 64][index % 3]}%"></span><span class="skeleton" style="width:${[78, 70, 84][index % 3]}%"></span>`
        + `<span class="skeleton" style="width:${[40, 52, 34][index % 3]}%"></span></div>${skeletonPill()}</div>`;
    return `<span class="visually-hidden">Wird geladen …</span>${Array.from({ length: count }, (_, index) => row(index)).join('')}`;
}

function renderListSkeleton(count = 5) {
    const item = '<div class="station-item skeleton-item" aria-hidden="true"><div class="skeleton-body">'
        + '<span class="skeleton skeleton-title"></span><span class="skeleton skeleton-line"></span>'
        + '<div class="skeleton-bubbles"><span class="skeleton skeleton-bubble"></span><span class="skeleton skeleton-bubble"></span><span class="skeleton skeleton-bubble"></span></div>'
        + '<span class="skeleton skeleton-meta"></span></div><span class="skeleton skeleton-star"></span></div>';
    listElement.innerHTML = `<span class="visually-hidden">Tankstellen werden geladen …</span>${item.repeat(count)}`;
    listElement.setAttribute('aria-busy', 'true');
}

function clearListSkeleton() {
    if (listElement.getAttribute('aria-busy') !== 'true') return;
    listElement.replaceChildren();
    listElement.removeAttribute('aria-busy');
}

function renderStations(stations) {
    activeMarkers.forEach((marker) => marker.remove());
    activeMarkers = [];
    listElement.replaceChildren();
    listElement.removeAttribute('aria-busy');

    stations.forEach((station) => {
        const marker = L.marker([station.lat, station.lng]).addTo(map);
        const openLabel = station.isOpen === false ? 'Geschlossen' : 'Geöffnet';
        marker.bindPopup(`<strong>${escapeHtml(station.name)}</strong><br>${openLabel}<br>${fuelPopup(station)}`);
        marker.on('click', () => showStationDetails(station));
        activeMarkers.push(marker);

        const item = document.createElement('article');
        item.className = 'station-item';
        const favorite = config.favorites.includes(station.id);
        item.innerHTML = `<div><h2>${escapeHtml(station.name)}</h2><p>${escapeHtml(`${station.street} ${station.houseNumber || ''}, ${station.postCode} ${station.place}`)}</p><div class="fuel-bubbles">${fuelBubbles(station)}</div><p class="station-meta">${station.dist ? `${Number(station.dist).toFixed(1)} km · ` : ''}${openLabel}</p></div><button class="favorite-button${favorite ? ' is-favorite' : ''}" aria-label="Favorit umschalten" title="Favorit umschalten">${favorite ? '★' : '☆'}</button>`;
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
        setResultSummary('');
        clearListSkeleton();
        setStatus('Bitte Standort erlauben oder zuerst einen Wohnort speichern.', true);
        return;
    }
    setStatus('');
    setResultSummary('Preise werden geladen …');
    renderListSkeleton();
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
        setResultSummary(`${stations.length} ${stations.length === 1 ? 'Tankstelle' : 'Tankstellen'} im Umkreis von ${radius} km`);
    } catch (error) {
        setResultSummary('');
        clearListSkeleton();
        setStatus(error.name === 'AbortError' ? 'Die Tankstellensuche hat zu lange gedauert.' : error.message, true);
    } finally {
        window.clearTimeout(timeout);
    }
}

/* ---------- Sucheinstellungen (Dropdown) ---------- */

const radiusSelect = document.querySelector('#radius');
const sortSelect = document.querySelector('#sort-order');
const homeButton = document.querySelector('#home-button');
const searchButton = document.querySelector('#search-button');
const searchPanel = document.querySelector('#search-panel');
let locationSource = config.home ? 'home' : null;

// Umkreis und Sortierung merkt sich der Browser.
for (const [select, key] of [[radiusSelect, 'tankradar.radius'], [sortSelect, 'tankradar.sort']]) {
    try {
        const stored = localStorage.getItem(key);
        if (stored && [...select.options].some((option) => option.value === stored)) select.value = stored;
    } catch {
        // localStorage nicht verfügbar (z. B. privater Modus) – Standardwerte nutzen.
    }
    select.addEventListener('change', () => {
        try { localStorage.setItem(key, select.value); } catch { /* ignorieren */ }
        updateSearchSummary();
        search();
    });
}

function updateSearchSummary() {
    const source = { home: 'Wohnort', gps: 'Mein Standort' }[locationSource] || 'Standort wählen';
    document.querySelector('#search-summary').textContent = `${source} · ${radiusSelect.value} km · ${sortSelect.selectedOptions[0].textContent}`;
    homeButton.disabled = !config.home;
}

function setSearchPanelOpen(open) {
    searchPanel.hidden = !open;
    searchButton.setAttribute('aria-expanded', String(open));
}

searchButton.addEventListener('click', () => setSearchPanelOpen(searchPanel.hidden));
document.addEventListener('click', (event) => { if (!searchPanel.hidden && !event.target.closest('.search-menu')) setSearchPanelOpen(false); });
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !searchPanel.hidden) {
        setSearchPanelOpen(false);
        searchButton.focus();
    }
});

homeButton.addEventListener('click', () => {
    activeLocation = config.home;
    locationSource = 'home';
    saveHomeButton.hidden = true;
    setSearchPanelOpen(false);
    updateSearchSummary();
    search();
});
document.querySelector('#locate-button').addEventListener('click', () => {
    setResultSummary('Standort wird ermittelt …');
    renderListSkeleton();
    navigator.geolocation.getCurrentPosition((position) => {
        activeLocation = { latitude: position.coords.latitude, longitude: position.coords.longitude };
        locationSource = 'gps';
        saveHomeButton.hidden = false;
        setSearchPanelOpen(false);
        updateSearchSummary();
        search();
    }, () => {
        setResultSummary('');
        clearListSkeleton();
        setStatus('Der Standort konnte nicht ermittelt werden.', true);
    });
});
saveHomeButton.addEventListener('click', async () => {
    const body = new URLSearchParams(activeLocation);
    const response = await fetch('api.php?action=profile', { method: 'POST', body });
    if ((await response.json()).ok) {
        config.home = activeLocation;
        locationSource = 'home';
        saveHomeButton.hidden = true;
        updateSearchSummary();
        toast('Wohnort gespeichert. Beim nächsten Öffnen wird dort gesucht.');
    }
});
updateSearchSummary();
document.querySelector('#close-dialog').addEventListener('click', () => stationDialog.close());
if (activeLocation) search();

/* ---------- Gemeinsame Helfer für Alarme & Benachrichtigungen ---------- */

const fuelNames = { e5: 'Super E5', e10: 'Super E10', diesel: 'Diesel' };
const chartFuels = [
    { key: 'e5', label: 'E5', className: 'series-e5' },
    { key: 'e10', label: 'E10', className: 'series-e10' },
    { key: 'diesel', label: 'Diesel', className: 'series-diesel' },
];
const alertsDialog = document.querySelector('#alerts-dialog');
let currentSettings = null;

async function api(action, { method = 'GET', params = {}, form = null, json = null } = {}) {
    const query = new URLSearchParams({ action, ...params });
    const options = { method };
    if (form) options.body = new URLSearchParams(form);
    if (json) {
        options.body = JSON.stringify(json);
        options.headers = { 'Content-Type': 'application/json' };
    }
    const response = await fetch(`api.php?${query}`, options);
    let result;
    try {
        result = await response.json();
    } catch {
        throw new Error(`Server liefert keine gültige JSON-Antwort (HTTP ${response.status}).`);
    }
    if (!response.ok || !result.ok) throw new Error(result.error || result.message || `Serverfehler (HTTP ${response.status}).`);
    return result;
}

function formatEuro(price) {
    return `${priceHtml(price)} €`;
}

function formatDateTime(timestamp) {
    return new Date(timestamp * 1000).toLocaleString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
}

function relativeTime(timestamp, now = Date.now() / 1000) {
    const minutes = Math.round((now - timestamp) / 60);
    if (minutes < 1) return 'gerade eben';
    if (minutes < 60) return `vor ${minutes} min`;
    const hours = Math.round(minutes / 60);
    return hours < 48 ? `vor ${hours} h` : `vor ${Math.round(hours / 24)} Tagen`;
}

/* ---------- Preisverlauf (SVG-Stufendiagramm) ---------- */

function priceAt(entries, fuel, time) {
    let price = null;
    for (const entry of entries) {
        if (entry.t > time) break;
        price = entry[fuel];
    }
    return price;
}

function entriesSince(entries, since) {
    const start = entries.findIndex((entry) => entry.t >= since);
    if (start === -1) return entries.slice(-1);
    return entries.slice(Math.max(start - 1, 0));
}

/* Vergleich zur selben Uhrzeit: Preis vor einem Tag und Ø der letzten 7 Tage (wie history_same_time). */
function sameTimeReference(entries, fuel, time, days = 7) {
    const prices = [];
    let yesterday = null;
    for (let day = 1; day <= days; day++) {
        const date = new Date(time * 1000);
        date.setDate(date.getDate() - day);
        const price = priceAt(entries, fuel, date.getTime() / 1000);
        if (price === null) continue;
        if (day === 1) yesterday = price;
        prices.push(price);
    }
    const avg = prices.length >= 2 ? prices.reduce((sum, price) => sum + price, 0) / prices.length : null;
    return { yesterday, avg, days: prices.length };
}

function niceStep(range) {
    return [0.01, 0.02, 0.05, 0.1, 0.2, 0.5].find((step) => range / step <= 5) || 1;
}

function renderHistoryChart(container, history) {
    const { since, now, stats, watched } = history;
    const referenceEntries = history.entries;
    const entries = entriesSince(referenceEntries, since);
    const fuels = chartFuels.filter((fuel) => entries.some((entry) => entry[fuel.key] !== null));
    if (!entries.length || !fuels.length) {
        container.innerHTML = `<p class="muted">${watched
            ? 'Noch keine Daten. Der Hintergrund-Worker zeichnet die Preise ab jetzt auf.'
            : 'Der Verlauf wird aufgezeichnet, sobald diese Tankstelle ein Favorit ist oder einen Alarm hat.'}</p>`;
        return;
    }

    const width = 440;
    const height = 200;
    const margin = { top: 10, right: 50, bottom: 24, left: 44 };
    const plotWidth = width - margin.left - margin.right;
    const plotHeight = height - margin.top - margin.bottom;
    const prices = entries.flatMap((entry) => fuels.map((fuel) => entry[fuel.key])).filter((price) => price !== null);
    const step = niceStep(Math.max(Math.max(...prices) - Math.min(...prices), 0.02));
    const yMin = Math.floor((Math.min(...prices) - step / 4) / step) * step;
    const yMax = Math.ceil((Math.max(...prices) + step / 4) / step) * step;
    const x = (time) => margin.left + ((Math.max(time, since) - since) / (now - since)) * plotWidth;
    const y = (price) => margin.top + (1 - (price - yMin) / (yMax - yMin)) * plotHeight;

    let grid = '';
    for (let value = yMin; value <= yMax + 1e-9; value += step) {
        grid += `<line class="chart-grid" x1="${margin.left}" x2="${width - margin.right}" y1="${y(value)}" y2="${y(value)}"/>`
            + `<text class="chart-axis" x="${margin.left - 6}" y="${y(value) + 4}" text-anchor="end">${value.toLocaleString('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</text>`;
    }
    const midnight = new Date(since * 1000);
    midnight.setHours(24, 0, 0, 0);
    for (let day = midnight; day.getTime() / 1000 < now; day = new Date(day.getTime() + 86400000)) {
        const dayX = x(day.getTime() / 1000);
        grid += `<line class="chart-tick" x1="${dayX}" x2="${dayX}" y1="${height - margin.bottom}" y2="${height - margin.bottom + 4}"/>`;
        const labelX = x(day.getTime() / 1000 + 43200);
        if (labelX < width - margin.right) {
            grid += `<text class="chart-axis" x="${labelX}" y="${height - 6}" text-anchor="middle">${day.toLocaleDateString('de-DE', { weekday: 'short' })}</text>`;
        }
    }
    grid += `<line class="chart-baseline" x1="${margin.left}" x2="${width - margin.right}" y1="${height - margin.bottom}" y2="${height - margin.bottom}"/>`;

    const endLabels = [];
    const lines = fuels.map((fuel) => {
        let path = '';
        let previousY = null;
        entries.forEach((entry, index) => {
            const price = entry[fuel.key];
            const startX = x(entry.t);
            const endX = x(entries[index + 1]?.t ?? now);
            if (price === null) {
                previousY = null;
                return;
            }
            path += previousY === null ? `M${startX},${y(price)}` : `V${y(price)}`;
            path += `H${endX}`;
            previousY = y(price);
        });
        const last = priceAt(entries, fuel.key, now);
        if (last !== null) endLabels.push({ fuel, price: last, y: y(last) });
        return `<path class="chart-line ${fuel.className}" d="${path}"/>`;
    }).join('');

    // Endbeschriftungen: Überlappungen durch Mindestabstand vermeiden.
    endLabels.sort((first, second) => first.y - second.y);
    endLabels.forEach((label, index) => {
        if (index > 0) label.y = Math.max(label.y, endLabels[index - 1].y + 13);
    });
    const labels = endLabels.map((label) => `<text class="chart-end-label" x="${width - margin.right + 6}" y="${label.y + 4}">${priceParts(label.price).main}<tspan class="chart-sup" dy="-4">${priceParts(label.price).sup}</tspan></text>`).join('');

    const summary = fuels.map((fuel) => stats[fuel.key] ? `${fuel.label} zwischen ${priceText(stats[fuel.key].min)} und ${priceText(stats[fuel.key].max)}` : '').filter(Boolean).join(', ');
    container.innerHTML = `<div class="chart-legend">${fuels.map((fuel) => `<span><i class="legend-swatch ${fuel.className}"></i>${fuel.label}</span>`).join('')}</div>`
        + `<div class="chart-frame"><svg viewBox="0 0 ${width} ${height}" role="img" aria-label="Preisverlauf der letzten 7 Tage: ${escapeHtml(summary)}">${grid}${lines}${labels}`
        + `<g class="chart-hover" hidden><line class="chart-crosshair" y1="${margin.top}" y2="${height - margin.bottom}"/>`
        + fuels.map((fuel) => `<line class="chart-ref-avg ${fuel.className}"/><circle class="chart-ref-dot ${fuel.className}" r="3.5"/>`).join('')
        + `${fuels.map((fuel) => `<circle class="chart-dot ${fuel.className}" r="4"/>`).join('')}</g>`
        + `<rect class="chart-hit" x="${margin.left}" y="${margin.top}" width="${plotWidth}" height="${plotHeight}"/></svg><div class="chart-tooltip" hidden></div></div>`
        + `<details class="chart-table"><summary>Werte als Tabelle</summary><table><thead><tr><th>Kraftstoff</th><th>Aktuell</th><th>Tief</th><th>Ø</th><th>Hoch</th></tr></thead><tbody>${fuels.map((fuel) => {
            const fuelStats = stats[fuel.key];
            const current = priceAt(entries, fuel.key, now);
            return `<tr><th>${fuel.label}</th><td>${current === null ? '–' : formatEuro(current)}</td><td>${fuelStats ? formatEuro(fuelStats.min) : '–'}</td><td>${fuelStats ? formatEuro(fuelStats.avg) : '–'}</td><td>${fuelStats ? formatEuro(fuelStats.max) : '–'}</td></tr>`;
        }).join('')}</tbody></table></details>`;

    const svg = container.querySelector('svg');
    const hover = svg.querySelector('.chart-hover');
    const crosshair = svg.querySelector('.chart-crosshair');
    const dots = [...svg.querySelectorAll('.chart-dot')];
    const refDots = [...svg.querySelectorAll('.chart-ref-dot')];
    const refAvgs = [...svg.querySelectorAll('.chart-ref-avg')];
    // Blasse Marker auf dem Fadenkreuz: Punkt = gestern, Strich = Ø 7 Tage, jeweils zur selben Uhrzeit.
    const placeMarker = (element, price, attributes) => {
        element.style.display = price === null ? 'none' : '';
        if (price !== null) Object.entries(attributes(y(price))).forEach(([name, value]) => element.setAttribute(name, value));
    };
    const tooltip = container.querySelector('.chart-tooltip');
    const hit = svg.querySelector('.chart-hit');
    const hide = () => { hover.toggleAttribute('hidden', true); tooltip.hidden = true; };
    hit.addEventListener('pointermove', (event) => {
        const point = svg.createSVGPoint();
        point.x = event.clientX;
        point.y = event.clientY;
        const local = point.matrixTransform(svg.getScreenCTM().inverse());
        const time = since + ((Math.min(Math.max(local.x, margin.left), width - margin.right) - margin.left) / plotWidth) * (now - since);
        const hoverX = x(time);
        crosshair.setAttribute('x1', hoverX);
        crosshair.setAttribute('x2', hoverX);
        const rows = fuels.map((fuel, index) => {
            const price = priceAt(entries, fuel.key, time);
            dots[index].style.display = price === null ? 'none' : '';
            if (price !== null) {
                dots[index].setAttribute('cx', hoverX);
                dots[index].setAttribute('cy', y(price));
            }
            const reference = sameTimeReference(referenceEntries, fuel.key, time);
            placeMarker(refDots[index], reference.yesterday, (refY) => ({ cx: hoverX, cy: refY }));
            placeMarker(refAvgs[index], reference.avg, (refY) => ({ x1: hoverX - 7, x2: hoverX + 7, y1: refY, y2: refY }));
            const refParts = [
                reference.yesterday === null ? '' : `<span><i class="ref-swatch-dot"></i>gestern ${priceHtml(reference.yesterday)}</span>`,
                reference.avg === null ? '' : `<span><i class="ref-swatch-avg"></i>Ø ${reference.days} T. ${priceHtml(reference.avg)}</span>`,
            ].filter(Boolean).join('');
            return `<div><i class="legend-swatch ${fuel.className}"></i>${fuel.label}<strong>${price === null ? '–' : formatEuro(price)}</strong></div>`
                + (refParts ? `<div class="chart-tooltip-ref ${fuel.className}">${refParts}</div>` : '');
        }).join('');
        hover.toggleAttribute('hidden', false);
        tooltip.innerHTML = `<p>${formatDateTime(time)}</p>${rows}`;
        tooltip.hidden = false;
        const frame = container.querySelector('.chart-frame').getBoundingClientRect();
        const left = event.clientX - frame.left;
        tooltip.style.left = `${Math.min(Math.max(left + 12, 0), frame.width - tooltip.offsetWidth)}px`;
        tooltip.style.top = '0px';
        if (left + 12 + tooltip.offsetWidth > frame.width) tooltip.style.left = `${Math.max(left - 12 - tooltip.offsetWidth, 0)}px`;
    });
    hit.addEventListener('pointerleave', hide);
}

/* ---------- Alarme in der Detailansicht ---------- */

async function loadStationWatch(station) {
    const chartContainer = stationDetails.querySelector('[data-history]');
    const alertsContainer = stationDetails.querySelector('[data-station-alerts]');
    const [historyResult, alertsResult] = await Promise.allSettled([
        api('history', { params: { id: station.id } }),
        api('alerts'),
    ]);
    if (!chartContainer.isConnected) return;
    if (historyResult.status === 'fulfilled') {
        renderHistoryChart(chartContainer, historyResult.value);
    } else {
        chartContainer.innerHTML = `<p class="error">${escapeHtml(historyResult.reason.message)}</p>`;
    }
    const stationAlerts = alertsResult.status === 'fulfilled' ? alertsResult.value.alerts.filter((alert) => alert.station_id === station.id) : [];
    renderStationAlerts(alertsContainer, station, stationAlerts);
}

function renderStationAlerts(container, station, stationAlerts) {
    const offered = Object.keys(fuelNames).filter((fuel) => station[fuel] !== null && station[fuel] !== undefined && station[fuel] !== false);
    const fuels = offered.length ? offered : Object.keys(fuelNames);
    const suggestion = (fuel) => (Number(station[fuel]) > 0 ? Math.floor((Number(station[fuel]) - 0.03) * 100) / 100 + 0.009 : 1.699).toFixed(3);

    container.innerHTML = `${stationAlerts.length ? `<ul class="alert-chips">${stationAlerts.map((alert) => `<li>${supPrices(escapeHtml(alert.description))}${alert.enabled ? '' : ' · pausiert'}<button type="button" class="chip-remove" data-delete="${escapeHtml(alert.id)}" aria-label="Alarm löschen">×</button></li>`).join('')}</ul>` : ''}
        <form class="alert-form">
            <label>Kraftstoff<select name="fuel">${fuels.map((fuel) => `<option value="${fuel}">${fuelNames[fuel]}</option>`).join('')}</select></label>
            <label>Regel<select name="type"><option value="below">Preis unter Grenze</option><option value="week_low">7-Tage-Tief erreicht</option><option value="under_avg">Unter 7-Tage-Schnitt</option></select></label>
            <label data-for="below">Grenze in €<input name="threshold" type="number" inputmode="decimal" step="0.001" min="0.5" max="5" value="${suggestion(fuels[0])}"></label>
            <label data-for="under_avg" hidden>Abstand in ct<input name="offset_cents" type="number" inputmode="decimal" step="0.1" min="0.1" max="50" value="3"></label>
            <button class="primary-button" type="submit">Alarm anlegen</button>
        </form>
        <p class="muted hint" data-hint hidden>Regeln mit 7-Tage-Bezug brauchen mindestens 2 Tage aufgezeichnete Preise, bevor sie auslösen können.</p>
        <p class="status" data-form-status role="status"></p>`;

    const form = container.querySelector('form');
    const formStatus = container.querySelector('[data-form-status]');
    const syncFields = () => {
        container.querySelectorAll('[data-for]').forEach((field) => { field.hidden = field.dataset.for !== form.type.value; });
        container.querySelector('[data-hint]').hidden = form.type.value === 'below';
    };
    form.type.addEventListener('change', syncFields);
    form.fuel.addEventListener('change', () => { form.threshold.value = suggestion(form.fuel.value); });
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const data = new FormData(form);
        data.set('station_id', station.id);
        try {
            const result = await api('alerts-create', { method: 'POST', form: data });
            refreshAlertCount();
            await loadStationWatch(station);
            const notice = container.querySelector('[data-form-status]');
            notice.textContent = result.has_channel ? 'Alarm angelegt.' : 'Alarm angelegt. Richte unter Menü → Einstellungen noch Telegram oder Push ein, damit du benachrichtigt wirst.';
        } catch (error) {
            formStatus.textContent = error.message;
            formStatus.classList.add('is-error');
        }
    });
    container.querySelectorAll('[data-delete]').forEach((button) => button.addEventListener('click', async () => {
        await api('alerts-delete', { method: 'POST', form: { id: button.dataset.delete } });
        refreshAlertCount();
        loadStationWatch(station);
    }));
    syncFields();
}

/* ---------- Dialoge „Alarme“ und „Einstellungen“ ---------- */

const settingsDialog = document.querySelector('#settings-dialog');

function setSettingsStatus(message, error = false) {
    toast(message, error);
}

function setAlertsStatus(message, error = false) {
    toast(message, error);
}

async function refreshAlertCount() {
    try {
        const { alerts } = await api('alerts');
        const active = alerts.filter((alert) => alert.enabled).length;
        document.querySelectorAll('#alerts-count, #menu-alerts-count').forEach((badge) => {
            badge.textContent = active;
            badge.hidden = active === 0;
        });
        return alerts;
    } catch {
        return [];
    }
}

function renderAlertsList(alerts) {
    const list = document.querySelector('#alerts-list');
    if (!alerts.length) {
        list.innerHTML = '<p class="muted">Noch keine Alarme.</p>';
        return;
    }
    list.innerHTML = alerts.map((alert) => {
        let state = 'Wartet auf Preisdaten';
        if (!alert.enabled) state = 'Pausiert';
        else if (!alert.armed && alert.last_triggered_at) state = `Ausgelöst ${relativeTime(alert.last_triggered_at)}, wieder aktiv bei steigendem Preis`;
        else if (alert.last_price !== null && alert.last_target !== null) state = `Aktiv · aktuell ${formatEuro(alert.last_price)}, Schwelle ${formatEuro(alert.last_target)}`;
        else if (alert.last_price !== null) state = `Aktiv · aktuell ${formatEuro(alert.last_price)}, sammelt noch Verlaufsdaten`;
        return `<article class="alert-row${alert.enabled ? '' : ' is-paused'}"><div><strong>${supPrices(escapeHtml(alert.description))}</strong><p>${escapeHtml(alert.station_label)}</p><p class="muted">${state}</p></div>`
            + `<div class="alert-actions"><button type="button" class="quiet-button" data-toggle="${escapeHtml(alert.id)}" data-enabled="${alert.enabled ? '0' : '1'}">${alert.enabled ? 'Pausieren' : 'Aktivieren'}</button>`
            + `<button type="button" class="quiet-button danger" data-remove="${escapeHtml(alert.id)}">Löschen</button></div></article>`;
    }).join('');
    list.querySelectorAll('[data-toggle]').forEach((button) => button.addEventListener('click', async () => {
        await api('alerts-update', { method: 'POST', form: { id: button.dataset.toggle, enabled: button.dataset.enabled } });
        renderAlertsList(await refreshAlertCount());
    }));
    list.querySelectorAll('[data-remove]').forEach((button) => button.addEventListener('click', async () => {
        await api('alerts-delete', { method: 'POST', form: { id: button.dataset.remove } });
        renderAlertsList(await refreshAlertCount());
    }));
}

function renderWorkerStatus(settings) {
    const element = document.querySelector('#worker-status');
    const worker = settings.worker;
    element.classList.remove('is-error');
    if (!worker || !worker.last_run_at) {
        element.textContent = 'Der Hintergrund-Worker ist noch nie gelaufen. Richte den Cronjob ein (siehe README).';
        element.classList.add('is-error');
        return;
    }
    const stale = settings.now - worker.last_run_at > 30 * 60;
    element.textContent = `Worker zuletzt ${relativeTime(worker.last_run_at, settings.now)} · ${worker.stations} Tankstellen beobachtet${worker.errors.length ? ` · Fehler: ${worker.errors.join('; ')}` : ''}${stale ? ' · Läuft der Cronjob noch?' : ''}`;
    element.classList.toggle('is-error', stale || worker.errors.length > 0);
}

function renderTelegram(settings) {
    const state = document.querySelector('#telegram-state');
    const actions = document.querySelector('#telegram-actions');
    const telegram = settings.telegram;
    actions.replaceChildren();
    if (!telegram.configured) {
        state.textContent = 'Auf diesem Server nicht eingerichtet (Bot-Token in der Konfiguration fehlt).';
        return;
    }
    const botUrl = telegram.bot_username ? `https://t.me/${encodeURIComponent(telegram.bot_username)}` : '';
    if (telegram.linked) {
        state.innerHTML = botUrl ? `Verbunden mit <a href="${botUrl}" target="_blank" rel="noopener">@${escapeHtml(telegram.bot_username)}</a>` : 'Verbunden';
        actions.innerHTML = (botUrl ? `<a class="channel-button telegram-open" href="${botUrl}" target="_blank" rel="noopener">Chat öffnen</a>` : '')
            + '<button type="button" class="channel-button danger-button" data-action="unlink">Trennen</button>';
        actions.querySelector('[data-action="unlink"]').addEventListener('click', async () => applySettings(await api('telegram-unlink', { method: 'POST' })));
        return;
    }

    const bot = botUrl ? `<a href="${botUrl}" target="_blank" rel="noopener">@${escapeHtml(telegram.bot_username)}</a>` : 'den Tankradar-Bot';
    state.innerHTML = (botUrl
        ? `Öffne ${bot} in Telegram, tippe auf <b>Starten</b> (oder schicke <code>/start</code>) und gib den Code hier ein.`
        : `Schicke <code>/start</code> an ${bot} und gib den Code hier ein.`)
        + (telegram.bot_running ? '' : '<br><span class="is-error">Der Bot-Dienst antwortet gerade nicht. Läuft bin/telegram-bot.php?</span>');
    actions.innerHTML = (botUrl ? `<a class="channel-button telegram-open" href="${botUrl}" target="_blank" rel="noopener">In Telegram öffnen</a>` : '')
        + '<form class="telegram-code-form"><input name="code" placeholder="ABCD-EFGH" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" maxlength="12" aria-label="Telegram-Code" required><button type="submit" class="secondary-button">Verbinden</button></form>';
    actions.querySelector('form').addEventListener('submit', async (event) => {
        event.preventDefault();
        try {
            applySettings(await api('telegram-link', { method: 'POST', form: new FormData(event.target) }));
            setSettingsStatus('Telegram ist verbunden.');
        } catch (error) {
            setSettingsStatus(error.message, true);
        }
    });
}

function pushSupported() {
    return window.isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
}

function urlBase64ToUint8Array(base64) {
    const padded = (base64 + '='.repeat((4 - (base64.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
    return Uint8Array.from(atob(padded), (character) => character.charCodeAt(0));
}

async function renderPush(settings) {
    const state = document.querySelector('#push-state');
    const actions = document.querySelector('#push-actions');
    actions.replaceChildren();
    if (!pushSupported()) {
        const ios = /iPhone|iPad|iPod/.test(navigator.userAgent);
        state.textContent = !window.isSecureContext
            ? 'Benötigt HTTPS.'
            : ios ? 'Auf iPhone/iPad: Tankradar zuerst über „Teilen → Zum Home-Bildschirm“ installieren und von dort öffnen.' : 'Dieser Browser unterstützt keine Push-Nachrichten.';
        return;
    }
    if (!settings.push.public_key) {
        state.textContent = 'Server konnte keine VAPID-Schlüssel erzeugen (OpenSSL prüfen).';
        return;
    }
    if (Notification.permission === 'denied') {
        state.textContent = 'Benachrichtigungen sind für diese Seite im Browser blockiert.';
        return;
    }
    const registration = await navigator.serviceWorker.ready;
    const subscription = await registration.pushManager.getSubscription();
    const active = subscription && settings.push.endpoints.includes(subscription.endpoint);
    const others = settings.push.endpoints.length - (active ? 1 : 0);
    state.textContent = (active ? 'Aktiv' : 'Nicht aktiv') + (others > 0 ? ` · ${others} weitere${others === 1 ? 's' : ''} Gerät${others === 1 ? '' : 'e'}` : '');
    const button = document.createElement('button');
    button.type = 'button';
    button.className = active ? 'channel-button danger-button' : 'secondary-button';
    button.textContent = active ? 'Deaktivieren' : 'Aktivieren';
    button.addEventListener('click', async () => {
        try {
            if (active) {
                await subscription.unsubscribe();
                applySettings(await api('push-unsubscribe', { method: 'POST', form: { endpoint: subscription.endpoint } }));
                return;
            }
            if (await Notification.requestPermission() !== 'granted') throw new Error('Benachrichtigungen wurden nicht erlaubt.');
            if (subscription) await subscription.unsubscribe();
            const created = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlBase64ToUint8Array(settings.push.public_key) });
            applySettings(await api('push-subscribe', { method: 'POST', json: created.toJSON() }));
            setSettingsStatus('Push-Benachrichtigungen sind auf diesem Gerät aktiv.');
        } catch (error) {
            setSettingsStatus(error.message, true);
        }
    });
    actions.append(button);
}

function applySettings(settings) {
    currentSettings = settings;
    renderWorkerStatus(settings);
    renderTelegram(settings);
    renderPush(settings);
    document.querySelector('#summary-time').value = settings.summary_time || '';
    document.querySelector('#summary-fuel').value = settings.summary_fuel || '';
}

async function openAlertsDialog() {
    setAlertsStatus('');
    document.querySelector('#worker-status').innerHTML = skeletonText(72);
    document.querySelector('#alerts-list').innerHTML = skeletonRows(2);
    if (!currentSettings) setFieldsLoading(summaryFields, true);
    alertsDialog.showModal();
    try {
        const [settings, alerts] = await Promise.all([api('settings'), refreshAlertCount()]);
        applySettings(settings);
        renderAlertsList(alerts);
    } catch (error) {
        setAlertsStatus(error.message, true);
    } finally {
        setFieldsLoading(summaryFields, false);
    }
}

/* Formularfelder, deren Wert vom Server kommt: bis zum Laden als Skeleton gesperrt */
const settingsFields = ['#display-name'].map((selector) => document.querySelector(selector));
const summaryFields = ['#summary-time', '#summary-fuel'].map((selector) => document.querySelector(selector));

function setFieldsLoading(fields, loading) {
    fields.forEach((field) => {
        field.classList.toggle('is-skeleton', loading);
        field.disabled = loading;
        field.toggleAttribute('aria-busy', loading);
    });
}

async function openSettingsDialog() {
    setSettingsStatus('');
    alertsDialog.close();
    if (!currentSettings) {
        for (const channel of ['telegram', 'push']) {
            document.querySelector(`#${channel}-state`).innerHTML = skeletonText(88, 60);
            document.querySelector(`#${channel}-actions`).innerHTML = skeletonPill();
        }
        setFieldsLoading(settingsFields, true);
    }
    settingsDialog.showModal();
    try {
        const settings = await api('settings');
        applySettings(settings);
        document.querySelector('#display-name').value = settings.display_name || '';
    } catch (error) {
        setSettingsStatus(error.message, true);
    } finally {
        setFieldsLoading(settingsFields, false);
    }
}

alertsDialog.querySelector('[data-close]').addEventListener('click', () => alertsDialog.close());
settingsDialog.querySelector('[data-close]').addEventListener('click', () => settingsDialog.close());
document.querySelectorAll('[data-open="alerts"]').forEach((button) => button.addEventListener('click', openAlertsDialog));
document.querySelectorAll('[data-open="settings"]').forEach((button) => button.addEventListener('click', openSettingsDialog));

const helpDialog = document.querySelector('#help-dialog');
document.querySelector('[data-open="help"]').addEventListener('click', () => helpDialog.showModal());
helpDialog.querySelector('[data-close]').addEventListener('click', () => helpDialog.close());

document.querySelector('#profile-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
        const result = await api('account', { method: 'POST', form: new FormData(event.target) });
        document.querySelectorAll('[data-display-name]').forEach((element) => { element.textContent = result.display_label; });
        document.querySelector('#display-name').value = result.display_name || '';
        setSettingsStatus(result.display_name ? `Anzeigename gespeichert: ${result.display_name}` : 'Anzeigename entfernt, es wird dein Benutzername angezeigt.');
    } catch (error) {
        setSettingsStatus(error.message, true);
    }
});

document.querySelector('#password-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
        await api('password-change', { method: 'POST', form: new FormData(event.target) });
        event.target.reset();
        setSettingsStatus('Passwort geändert. Andere Geräte wurden abgemeldet.');
    } catch (error) {
        setSettingsStatus(error.message, true);
    }
});

/* ---------- Menü ---------- */

const menuButton = document.querySelector('#menu-button');
const mainMenu = document.querySelector('#main-menu');

function setMenuOpen(open) {
    mainMenu.hidden = !open;
    menuButton.setAttribute('aria-expanded', String(open));
    if (open) mainMenu.querySelector('button, a')?.focus();
}

menuButton.addEventListener('click', () => setMenuOpen(mainMenu.hidden));
mainMenu.addEventListener('click', (event) => { if (event.target.closest('button, a')) setMenuOpen(false); });
document.addEventListener('click', (event) => { if (!mainMenu.hidden && !event.target.closest('.menu-wrap')) setMenuOpen(false); });
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !mainMenu.hidden) {
        setMenuOpen(false);
        menuButton.focus();
    }
});
mainMenu.addEventListener('keydown', (event) => {
    if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
    event.preventDefault();
    const items = [...mainMenu.querySelectorAll('button, a')];
    const index = items.indexOf(document.activeElement);
    items[(index + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length].focus();
});
document.querySelector('#test-notification').addEventListener('click', async () => {
    try {
        const result = await api('notify-test', { method: 'POST' });
        setSettingsStatus(`Testnachricht an ${result.sent === 1 ? 'einen Kanal' : `${result.sent} Kanäle`} gesendet.${result.errors.length ? ` Fehler: ${result.errors.join('; ')}` : ''}`, result.errors.length > 0);
    } catch (error) {
        setSettingsStatus(error.message, true);
    }
});
document.querySelector('#summary-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
        applySettings(await api('settings', { method: 'POST', form: new FormData(event.target) }));
        setAlertsStatus(currentSettings.summary_time ? `Zusammenfassung täglich um ${currentSettings.summary_time} Uhr.` : 'Tägliche Zusammenfassung ist aus.');
    } catch (error) {
        setAlertsStatus(error.message, true);
    }
});

if ('serviceWorker' in navigator && window.isSecureContext) {
    navigator.serviceWorker.register('sw.js').catch(() => {});
}
refreshAlertCount();

/* ---------- Verwaltung (nur Admins) ---------- */

const adminDialog = document.querySelector('#admin-dialog');
if (adminDialog) {
    const shareBox = document.querySelector('#share-box');
    const shareUrl = document.querySelector('#share-url');
    const shareNative = document.querySelector('#share-native');
    let shareText = '';

    const setAdminStatus = (message, error = false) => toast(message, error);
    const formatDate = (timestamp) => new Date(timestamp * 1000).toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' });
    const formatDateTime = (timestamp) => new Date(timestamp * 1000).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });

    const showShare = (label, url, text) => {
        shareBox.hidden = false;
        document.querySelector('#share-label').textContent = label;
        shareUrl.value = url;
        shareText = text;
        shareNative.hidden = !navigator.share;
        shareBox.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    };

    document.querySelector('#share-copy').addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(shareUrl.value);
        } catch {
            shareUrl.select();
            document.execCommand('copy');
        }
        setAdminStatus('Link kopiert.');
    });
    shareNative.addEventListener('click', () => navigator.share({ title: 'Tankradar', text: shareText, url: shareUrl.value }).catch(() => {}));

    const renderInvites = (invites) => {
        const list = document.querySelector('#invite-list');
        if (!invites.length) {
            list.innerHTML = '<p class="muted">Noch keine Einladungen.</p>';
            return;
        }
        list.innerHTML = invites.map((invite) => {
            const title = invite.type === 'reset' ? `Passwort-Reset für ${invite.for_user}` : (invite.note || 'Einladung');
            let state = `Offen · gültig bis ${formatDateTime(invite.expires_at)}`;
            if (invite.state === 'used') state = invite.type === 'reset' ? `Verwendet am ${formatDateTime(invite.used_at)}` : `Eingelöst von ${invite.used_by} am ${formatDate(invite.used_at)}`;
            if (invite.state === 'expired') state = 'Abgelaufen';
            const actions = invite.state === 'open'
                ? `<button type="button" class="quiet-button" data-show="${escapeHtml(invite.id)}">Link</button><button type="button" class="quiet-button danger" data-revoke="${escapeHtml(invite.id)}">Widerrufen</button>`
                : `<button type="button" class="quiet-button" data-revoke="${escapeHtml(invite.id)}">Entfernen</button>`;
            return `<article class="alert-row${invite.state === 'open' ? '' : ' is-paused'}"><div><strong>${escapeHtml(title)}</strong><p>${escapeHtml(state)}</p><p class="muted">Erstellt von ${escapeHtml(invite.created_by)} am ${formatDate(invite.created_at)}</p></div><div class="alert-actions">${actions}</div></article>`;
        }).join('');
        list.querySelectorAll('[data-show]').forEach((button) => button.addEventListener('click', () => {
            const invite = invites.find((entry) => entry.id === button.dataset.show);
            const isReset = invite.type === 'reset';
            showShare(isReset ? `Reset-Link für ${invite.for_user}, gültig bis ${formatDateTime(invite.expires_at)}` : `Einladung${invite.note ? ` (${invite.note})` : ''}, gültig bis ${formatDateTime(invite.expires_at)}`, invite.url,
                isReset ? 'Hier kannst du dein Tankradar-Passwort neu setzen:' : 'Du bist zu Tankradar eingeladen:');
        }));
        list.querySelectorAll('[data-revoke]').forEach((button) => button.addEventListener('click', async () => {
            await api('admin-invite-delete', { method: 'POST', form: { id: button.dataset.revoke } });
            if (shareBox.hidden === false) shareBox.hidden = true;
            loadAdmin();
        }));
    };

    const renderUsers = (users) => {
        const list = document.querySelector('#user-list');
        list.innerHTML = users.map((user) => {
            const badges = `${user.admin ? '<span class="role-badge">Admin</span>' : ''}${user.self ? '<span class="role-badge is-self">Du</span>' : ''}`;
            const origin = [user.created_at ? `Seit ${formatDate(user.created_at)}` : null, user.invited_by ? `eingeladen von ${user.invited_by}` : null].filter(Boolean).join(', ');
            const channels = [user.telegram ? 'Telegram' : null, user.push_devices ? `${user.push_devices} Push-Gerät${user.push_devices === 1 ? '' : 'e'}` : null, `${user.alerts} Alarm${user.alerts === 1 ? '' : 'e'}`].filter(Boolean).join(' · ');
            return `<article class="alert-row"><div><strong>${escapeHtml(user.username)}</strong>${badges}${origin ? `<p>${escapeHtml(origin)}</p>` : ''}<p class="muted">${escapeHtml(channels)}</p></div>`
                + `<div class="alert-actions"><button type="button" class="quiet-button" data-reset="${escapeHtml(user.id)}">Reset-Link</button>${user.self ? '' : `<button type="button" class="quiet-button danger" data-delete-user="${escapeHtml(user.id)}" data-name="${escapeHtml(user.username)}">Löschen</button>`}</div></article>`;
        }).join('');
        list.querySelectorAll('[data-reset]').forEach((button) => button.addEventListener('click', async () => {
            try {
                const result = await api('admin-reset-create', { method: 'POST', form: { user_id: button.dataset.reset } });
                showShare(`Reset-Link für ${result.username}, gültig bis ${formatDateTime(result.expires_at)}. Ein älterer offener Link ist damit ungültig.`, result.url, 'Hier kannst du dein Tankradar-Passwort neu setzen:');
                loadAdmin();
            } catch (error) {
                setAdminStatus(error.message, true);
            }
        }));
        list.querySelectorAll('[data-delete-user]').forEach((button) => button.addEventListener('click', async () => {
            if (!window.confirm(`${button.dataset.name} wirklich löschen? Alarme, Push-Geräte und die Telegram-Verknüpfung werden ebenfalls entfernt.`)) return;
            try {
                await api('admin-user-delete', { method: 'POST', form: { user_id: button.dataset.deleteUser } });
                setAdminStatus(`${button.dataset.name} wurde gelöscht.`);
                loadAdmin();
            } catch (error) {
                setAdminStatus(error.message, true);
            }
        }));
    };

    async function loadAdmin() {
        try {
            const overview = await api('admin-overview');
            renderInvites(overview.invites);
            renderUsers(overview.users);
        } catch (error) {
            setAdminStatus(error.message, true);
        }
    }

    document.querySelector('#invite-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const data = new FormData(event.target);
        try {
            const result = await api('admin-invite-create', { method: 'POST', form: data });
            const note = String(data.get('note') || '').trim();
            showShare(`Einladung${note ? ` (${note})` : ''}, gültig bis ${formatDateTime(result.expires_at)}. Der Link funktioniert genau einmal.`, result.url, 'Du bist zu Tankradar eingeladen:');
            event.target.reset();
            setAdminStatus('');
            loadAdmin();
        } catch (error) {
            setAdminStatus(error.message, true);
        }
    });

    document.querySelector('[data-open="admin"]').addEventListener('click', () => {
        setAdminStatus('');
        shareBox.hidden = true;
        document.querySelector('#invite-list').innerHTML = skeletonRows(2);
        document.querySelector('#user-list').innerHTML = skeletonRows(3);
        adminDialog.showModal();
        loadAdmin();
    });
    adminDialog.querySelector('[data-close]').addEventListener('click', () => adminDialog.close());
}

/* Klick auf den abgedunkelten Hintergrund schließt den Dialog. Nur wenn der Klick dort
   auch begonnen hat, damit ein Markieren von Text im Dialog ihn nicht versehentlich schließt. */
document.querySelectorAll('dialog').forEach((dialog) => {
    const outside = (event) => {
        if (event.target !== dialog) return false;
        const rect = dialog.getBoundingClientRect();
        return event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom;
    };
    let startedOutside = false;
    dialog.addEventListener('pointerdown', (event) => { startedOutside = outside(event); });
    dialog.addEventListener('click', (event) => {
        if (startedOutside && outside(event)) dialog.close();
        startedOutside = false;
    });
});
