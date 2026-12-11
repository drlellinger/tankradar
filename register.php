<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

$code = trim((string) ($_POST['code'] ?? $_GET['code'] ?? ''));
$username = trim((string) ($_POST['username'] ?? ''));
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        rate_limit_hit('register', 10);
        $user = register_with_invite($code, $username, (string) ($_POST['password'] ?? ''), (string) ($_POST['password_confirmation'] ?? ''));
        login_user($user);
        header('Location: app.php');
        exit;
    } catch (RuntimeException | InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    }
}

$inviteValid = invite_find_valid('invite', $code) !== null;
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tankradar · Registrierung</title>
    <?= icon_links() ?>
    <link rel="stylesheet" href="<?= asset_url('assets/app.css') ?>">
</head>
<body class="auth-page">
    <main class="auth-card" aria-labelledby="register-title">
        <img class="auth-logo" src="<?= logo_url() ?>" alt="" width="72" height="72">
        <p class="eyebrow">Einladung</p>
        <h1 id="register-title">Konto anlegen</h1>
        <?php if ($error !== null): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
        <?php if (!$inviteValid): ?>
            <?php if ($error === null): ?><p class="error" role="alert">Diese Einladung ist ungültig, abgelaufen oder wurde bereits verwendet. Bitte frage nach einer neuen.</p><?php endif; ?>
            <p><a class="quiet-button" href="index.php">Zur Anmeldung</a></p>
        <?php else: ?>
            <p class="muted">Du wurdest zu Tankradar eingeladen. Wähle einen Benutzernamen und ein Passwort.</p>
            <form method="post" class="stack">
                <input type="hidden" name="code" value="<?= $escape($code) ?>">
                <label>Benutzername<input name="username" value="<?= $escape($username) ?>" autocomplete="username" pattern="[A-Za-z0-9._\-]{2,64}" title="2–64 Zeichen: Buchstaben, Ziffern, Punkt, Binde- und Unterstrich" required></label>
                <label>Passwort<input type="password" name="password" autocomplete="new-password" minlength="<?= PASSWORD_MIN_LENGTH ?>" required></label>
                <label>Passwort wiederholen<input type="password" name="password_confirmation" autocomplete="new-password" minlength="<?= PASSWORD_MIN_LENGTH ?>" required></label>
                <button class="primary-button" type="submit">Konto anlegen</button>
            </form>
            <p class="muted hint">Mindestens <?= PASSWORD_MIN_LENGTH ?> Zeichen. Schon ein Konto? <a href="index.php">Anmelden</a></p>
        <?php endif; ?>
    </main>
</body>
</html>
