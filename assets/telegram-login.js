// Anmeldung über Telegram (siehe src/telegram-auth.php).
(() => {
    const status = document.querySelector('#telegram-login-status');
    const showStatus = (message, error = false) => {
        if (!status) return;
        status.textContent = message;
        status.hidden = !message;
        status.classList.toggle('error', error);
    };

    async function login(payload) {
        const response = await fetch('telegram-login.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
        });
        const result = await response.json().catch(() => ({}));
        if (!response.ok || !result.ok) throw new Error(result.error || `Anmeldung über Telegram fehlgeschlagen (HTTP ${response.status}).`);
        window.location.replace(result.redirect || 'app.php');
    }

    // a) Mini-App: Telegram hängt die signierten Startdaten als #tgWebAppData=… an die Adresse.
    const initData = new URLSearchParams(window.location.hash.slice(1)).get('tgWebAppData');
    if (document.body.hasAttribute('data-telegram-mini-app') && initData) {
        document.body.classList.add('is-telegram');
        // Das Telegram-Skript nur innerhalb von Telegram laden (Ladeanzeige beenden, volle Höhe).
        const script = document.createElement('script');
        script.src = 'https://telegram.org/js/telegram-web-app.js';
        script.onload = () => { window.Telegram?.WebApp?.ready(); window.Telegram?.WebApp?.expand(); };
        document.head.append(script);
        showStatus('Anmeldung über Telegram …');
        login({ mode: 'web_app', init_data: initData }).catch((error) => showStatus(error.message, true));
    }

    // b) Login-Widget: Telegram ruft diese Funktion nach der Bestätigung auf.
    window.onTelegramAuth = (user) => {
        showStatus('Anmeldung über Telegram …');
        login({ mode: 'widget', auth: user }).catch((error) => showStatus(error.message, true));
    };
})();
