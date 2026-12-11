<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

$code = trim((string) ($_POST['code'] ?? $_GET['code'] ?? ''));
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        rate_limit_hit('reset', 10);
        reset_password_with_code($code, (string) ($_POST['password'] ?? ''), (string) ($_POST['password_confirmation'] ?? ''));
        logout_session();
        header('Location: index.php?notice=password');
        exit;
    } catch (RuntimeException | InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    }
}

$invite = invite_find_valid('reset', $code);
$account = $invite !== null ? user_find((string) $invite['user_id']) : null;
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tankradar · Neues Passwort</title>
    <?= icon_links() ?>
    <link rel="stylesheet" href="<?= asset_url('assets/app.css') ?>">
</head>
<body class="auth-page">
    <main class="auth-card" aria-labelledby="reset-title">
        <img class="auth-logo" src="<?= logo_url() ?>" alt="" width="72" height="72">
        <p class="eyebrow">Passwort zurücksetzen</p>
        <h1 id="reset-title">Neues Passwort</h1>
        <?php if ($error !== null): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
        <?php if ($account === null): ?>
            <?php if ($error === null): ?><p class="error" role="alert">Dieser Link ist ungültig, abgelaufen oder wurde bereits verwendet.</p><?php endif; ?>
            <p><a class="quiet-button" href="index.php">Zur Anmeldung</a></p>
        <?php else: ?>
            <p class="muted">Für das Konto <strong><?= $escape((string) $account['username']) ?></strong>. Danach wirst du auf allen Geräten abgemeldet.</p>
            <form method="post" class="stack">
                <input type="hidden" name="code" value="<?= $escape($code) ?>">
                <input type="text" name="username" value="<?= $escape((string) $account['username']) ?>" autocomplete="username" hidden>
                <label>Neues Passwort<input type="password" name="password" autocomplete="new-password" minlength="<?= PASSWORD_MIN_LENGTH ?>" required></label>
                <label>Passwort wiederholen<input type="password" name="password_confirmation" autocomplete="new-password" minlength="<?= PASSWORD_MIN_LENGTH ?>" required></label>
                <button class="primary-button" type="submit">Passwort speichern</button>
            </form>
        <?php endif; ?>
    </main>
</body>
</html>
