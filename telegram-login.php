<?php

declare(strict_types=1);

// Anmeldung über Telegram (Mini-App oder Login-Widget), siehe src/telegram-auth.php.

require __DIR__ . '/src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$fail = static function (int $status, string $message): never {
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $fail(405, 'Nur POST ist erlaubt.');
}
// Nur Anfragen von der eigenen Seite (Schutz vor untergeschobenen Anmeldungen).
$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
if ($origin !== null && strcasecmp((string) parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : ''), (string) ($_SERVER['HTTP_HOST'] ?? '')) !== 0) {
    $fail(403, 'Ungültige Herkunft der Anfrage.');
}

try {
    rate_limit_hit('telegram-login', 20);
    $input = json_decode((string) file_get_contents('php://input'), true);
    $now = time();
    $telegramUser = match ($input['mode'] ?? null) {
        'web_app' => telegram_mini_app_enabled() ? telegram_verify_web_app_data((string) ($input['init_data'] ?? ''), $now) : $fail(403, 'Die Anmeldung über die Telegram-Mini-App ist abgeschaltet.'),
        'widget' => telegram_login_widget_enabled() ? telegram_verify_login_widget($input['auth'] ?? null, $now) : $fail(403, 'Die Anmeldung mit Telegram ist abgeschaltet.'),
        default => $fail(400, 'Unbekannte Anmeldeart.'),
    };
    if ($telegramUser === null) {
        $fail(401, 'Die Anmeldedaten von Telegram sind ungültig oder abgelaufen. Bitte erneut versuchen.');
    }

    login_user(telegram_login_user_for($telegramUser['id']));
    echo json_encode(['ok' => true, 'redirect' => 'app.php']);
} catch (RuntimeException $exception) {
    $fail(403, $exception->getMessage());
}
