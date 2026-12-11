<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

if (!empty($_SESSION['user_id'])) {
    header('Location: app.php');
    exit;
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    foreach (json_file_read(data_path('users.json'), []) as $user) {
        if (($user['username'] ?? '') === $username && password_verify($password, $user['password_hash'] ?? '')) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['id'];
            header('Location: app.php');
            exit;
        }
    }

    $error = 'Benutzername oder Passwort ist nicht korrekt.';
}
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tankradar · Anmeldung</title>
    <?= icon_links() ?>
    <link rel="stylesheet" href="assets/app.css">
</head>
<body class="auth-page">
    <main class="auth-card" aria-labelledby="login-title">
        <p class="eyebrow">Privater Preisvergleich</p>
        <h1 id="login-title">Tankradar</h1>
        <p class="muted">Finde den besten Preis in deiner Nähe.</p>
        <?php if ($error !== null): ?><p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <form method="post" class="stack">
            <label>Benutzername<input name="username" autocomplete="username" required></label>
            <label>Passwort<input type="password" name="password" autocomplete="current-password" required></label>
            <button class="primary-button" type="submit">Anmelden</button>
        </form>
    </main>
</body>
</html>
