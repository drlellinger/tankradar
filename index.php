<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

if (session_user_valid()) {
    header('Location: app.php');
    exit;
}

$error = null;
$notice = match ($_GET['notice'] ?? '') {
    'password' => 'Dein Passwort wurde geändert. Bitte melde dich neu an.',
    default => null,
};
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    try {
        rate_limit_hit('login', 10);
        foreach (users_all() as $user) {
            if (strcasecmp((string) ($user['username'] ?? ''), $username) === 0 && password_verify($password, $user['password_hash'] ?? '')) {
                rate_limit_reset('login');
                login_user($user);
                header('Location: app.php');
                exit;
            }
        }
        $error = 'Benutzername oder Passwort ist nicht korrekt.';
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }
}

// Anmeldung über Telegram: automatisch in der Mini-App, optional per Login-Widget.
$telegramMiniApp = telegram_mini_app_enabled();
$telegramWidgetBot = telegram_login_widget_enabled() ? telegram_bot_username() : null;
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tankradar · Anmeldung</title>
    <?= icon_links() ?>
    <link rel="stylesheet" href="<?= asset_url('assets/app.css') ?>">
</head>
<body class="auth-page"<?= $telegramMiniApp ? ' data-telegram-mini-app' : '' ?>>
    <main class="auth-card" aria-labelledby="login-title">
        <img class="auth-logo" src="<?= logo_url() ?>" alt="" width="72" height="72">
        <h1 id="login-title">Tankradar</h1>
        <p class="muted">Verfolge den besten Preis von Tankstellen in deiner Nähe.</p>
        <?php if ($notice !== null): ?><p class="notice" role="status"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <?php if ($error !== null): ?><p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <form method="post" class="stack">
            <label>Benutzername<input name="username" autocomplete="username" required></label>
            <label>Passwort<input type="password" name="password" autocomplete="current-password" required></label>
            <button class="primary-button" type="submit">Anmelden</button>
        </form>
        <?php if ($telegramMiniApp || $telegramWidgetBot !== null): ?>
        <p id="telegram-login-status" class="telegram-login-status" role="status" hidden></p>
        <?php endif; ?>
        <?php if ($telegramWidgetBot !== null): ?>
        <div class="telegram-login">
            <span class="auth-divider">oder</span>
            <script async src="https://telegram.org/js/telegram-widget.js?22" data-telegram-login="<?= htmlspecialchars($telegramWidgetBot, ENT_QUOTES, 'UTF-8') ?>" data-size="large" data-radius="11" data-userpic="false" data-onauth="onTelegramAuth(user)"></script>
            <p class="muted hint">Funktioniert, sobald Telegram in deinem Konto verbunden ist.</p>
        </div>
        <?php endif; ?>
    </main>
    <?php if ($telegramMiniApp || $telegramWidgetBot !== null): ?>
    <script src="<?= asset_url('assets/telegram-login.js') ?>"></script>
    <?php endif; ?>
</body>
</html>
