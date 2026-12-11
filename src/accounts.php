<?php

declare(strict_types=1);

/*
 * Konten, Rollen, Einladungen und Passwort-Reset-Links.
 *
 * users.json:   {id, username, password_hash, role?, created_at?, invited_by?, session_version?, …}
 * invites.json: {id, type: invite|reset, code, user_id?, note, created_by, created_at, expires_at, used_at?, used_by?}
 *
 * Einladungen erzeugt nur ein Admin. Zum Admin wird man ausschließlich über die Kommandozeile
 * (bin/create-user.php --admin, bin/set-role.php).
 */

const USERNAME_PATTERN = '/^[A-Za-z0-9._-]{2,64}$/';
const PASSWORD_MIN_LENGTH = 10;
const INVITE_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
const INVITE_VALIDITY_DAYS = [1, 7, 30];
const RESET_VALIDITY_SECONDS = 86400;

const DISPLAY_NAME_MAX_LENGTH = 40;

/** Anzeigename für Menschen; fällt auf den Benutzernamen zurück. */
function user_display_name(array $user): string
{
    $name = trim((string) ($user['display_name'] ?? ''));

    return $name !== '' ? $name : (string) ($user['username'] ?? '');
}

function normalize_display_name(string $name): string
{
    $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $name));
    if (mb_strlen($name) > DISPLAY_NAME_MAX_LENGTH) {
        throw new InvalidArgumentException('Der Anzeigename darf höchstens ' . DISPLAY_NAME_MAX_LENGTH . ' Zeichen lang sein.');
    }

    return $name;
}

/**
 * Ändert das eigene Passwort. Andere Sitzungen werden abgemeldet, die aktuelle bleibt bestehen.
 */
function change_own_password(string $userId, string $current, string $password, string $confirmation): void
{
    $user = user_find($userId);
    if ($user === null || !password_verify($current, (string) ($user['password_hash'] ?? ''))) {
        throw new InvalidArgumentException('Das aktuelle Passwort ist nicht korrekt.');
    }
    validate_new_password($password, $confirmation);

    $updated = user_update($userId, static function (array &$stored) use ($password): array {
        $stored['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        $stored['session_version'] = (int) ($stored['session_version'] ?? 0) + 1;

        return $stored;
    });
    $_SESSION['session_version'] = $updated['session_version'];
}

function user_is_admin(?array $user): bool
{
    return ($user['role'] ?? '') === 'admin';
}

function username_taken(string $username, array $users): bool
{
    foreach ($users as $user) {
        if (strcasecmp((string) ($user['username'] ?? ''), $username) === 0) {
            return true;
        }
    }

    return false;
}

function validate_new_password(string $password, string $confirmation): void
{
    if (mb_strlen($password) < PASSWORD_MIN_LENGTH) {
        throw new InvalidArgumentException('Das Passwort muss mindestens ' . PASSWORD_MIN_LENGTH . ' Zeichen lang sein.');
    }
    if (!hash_equals($password, $confirmation)) {
        throw new InvalidArgumentException('Die Passwörter stimmen nicht überein.');
    }
}

/* ---------- Sitzung ---------- */

function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['session_version'] = (int) ($user['session_version'] ?? 0);
}

/**
 * Prüft, ob die Sitzung noch zu einem existierenden Benutzer gehört und nicht durch einen
 * Passwort-Reset ungültig wurde.
 */
function session_user_valid(): bool
{
    if (empty($_SESSION['user_id'])) {
        return false;
    }
    $user = user_find((string) $_SESSION['user_id']);

    return $user !== null && (int) ($user['session_version'] ?? 0) === (int) ($_SESSION['session_version'] ?? 0);
}

function logout_session(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/* ---------- Rate-Limit für nicht angemeldete Formulare ---------- */

/**
 * Zählt einen Versuch für (Aktion, IP) und wirft eine Ausnahme, wenn das Limit erreicht ist.
 */
function rate_limit_hit(string $action, int $maxAttempts = 10, int $windowSeconds = 900): void
{
    $key = hash('sha256', $action . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'cli'));
    $now = time();
    $blocked = json_file_update(data_path('rate-limits.json'), [], static function (array &$limits) use ($key, $now, $maxAttempts, $windowSeconds): bool {
        $limits = array_filter($limits, static fn (array $entry): bool => $entry['since'] > $now - $windowSeconds);
        $entry = $limits[$key] ?? ['count' => 0, 'since' => $now];
        $entry['count']++;
        $limits[$key] = $entry;

        return $entry['count'] > $maxAttempts;
    });
    if ($blocked) {
        throw new RuntimeException('Zu viele Versuche. Bitte in 15 Minuten erneut probieren.');
    }
}

function rate_limit_reset(string $action): void
{
    $key = hash('sha256', $action . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'cli'));
    json_file_update(data_path('rate-limits.json'), [], static function (array &$limits) use ($key): void {
        unset($limits[$key]);
    });
}

/* ---------- Einladungen & Reset-Links ---------- */

function invite_generate_code(): string
{
    $code = '';
    for ($i = 0; $i < 20; $i++) {
        $code .= INVITE_CODE_ALPHABET[random_int(0, strlen(INVITE_CODE_ALPHABET) - 1)];
    }

    return $code;
}

function invites_all(): array
{
    return json_file_read(data_path('invites.json'), []);
}

/**
 * Legt eine Einladung (type invite) oder einen Reset-Link (type reset, mit user_id) an.
 */
function invite_create(string $type, string $createdBy, int $validSeconds, string $note = '', ?string $userId = null): array
{
    $now = time();
    $invite = [
        'id' => bin2hex(random_bytes(8)),
        'type' => $type,
        'code' => invite_generate_code(),
        'user_id' => $userId,
        'note' => mb_substr(trim($note), 0, 80),
        'created_by' => $createdBy,
        'created_at' => $now,
        'expires_at' => $now + $validSeconds,
    ];

    json_file_update(data_path('invites.json'), [], static function (array &$invites) use ($invite, $now, $type, $userId): void {
        // Lange abgelaufene oder eingelöste Einträge aufräumen; pro Benutzer nur ein offener Reset-Link.
        $invites = array_values(array_filter($invites, static fn (array $entry): bool =>
            max($entry['expires_at'], $entry['used_at'] ?? 0) > $now - 30 * 86400
            && !($type === 'reset' && $entry['type'] === 'reset' && $entry['user_id'] === $userId && empty($entry['used_at']))));
        $invites[] = $invite;
    });

    return $invite;
}

function invite_find_valid(string $type, string $code): ?array
{
    if ($code === '') {
        return null;
    }
    foreach (invites_all() as $invite) {
        if ($invite['type'] === $type && hash_equals($invite['code'], $code) && empty($invite['used_at']) && $invite['expires_at'] > time()) {
            return $invite;
        }
    }

    return null;
}

function invite_delete(string $inviteId): bool
{
    return json_file_update(data_path('invites.json'), [], static function (array &$invites) use ($inviteId): bool {
        $before = count($invites);
        $invites = array_values(array_filter($invites, static fn (array $entry): bool => $entry['id'] !== $inviteId));

        return count($invites) < $before;
    });
}

/**
 * Markiert einen Code atomar als eingelöst. Gibt den Eintrag zurück oder null, wenn er
 * (inzwischen) ungültig ist.
 */
function invite_consume(string $type, string $code, string $usedBy): ?array
{
    return json_file_update(data_path('invites.json'), [], static function (array &$invites) use ($type, $code, $usedBy): ?array {
        foreach ($invites as &$invite) {
            if ($invite['type'] === $type && hash_equals($invite['code'], $code) && empty($invite['used_at']) && $invite['expires_at'] > time()) {
                $invite['used_at'] = time();
                $invite['used_by'] = $usedBy;

                return $invite;
            }
        }
        unset($invite);

        return null;
    });
}

function app_base_url(): string
{
    $configured = config_value('base_url');
    if ($configured !== null) {
        return rtrim((string) $configured, '/') . '/';
    }

    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $directory = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');

    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $directory . '/';
}

function invite_url(array $invite): string
{
    return app_base_url() . ($invite['type'] === 'reset' ? 'reset.php' : 'register.php') . '?code=' . rawurlencode($invite['code']);
}

/* ---------- Registrierung, Passwort setzen, Löschen ---------- */

/**
 * Registriert einen Benutzer mit Einladungscode und gibt ihn zurück.
 */
function register_with_invite(string $code, string $username, string $password, string $confirmation): array
{
    if (!preg_match(USERNAME_PATTERN, $username)) {
        throw new InvalidArgumentException('Der Benutzername darf 2–64 Zeichen lang sein und nur Buchstaben, Ziffern, Punkt, Binde- und Unterstrich enthalten.');
    }
    validate_new_password($password, $confirmation);
    if (invite_find_valid('invite', $code) === null) {
        throw new InvalidArgumentException('Die Einladung ist ungültig, abgelaufen oder wurde bereits verwendet.');
    }

    $user = [
        'id' => bin2hex(random_bytes(16)),
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'favorites' => [],
        'home' => null,
        'created_at' => time(),
    ];

    json_file_update(data_path('users.json'), [], static function (array &$users) use ($user): void {
        if (username_taken($user['username'], $users)) {
            throw new InvalidArgumentException('Dieser Benutzername ist schon vergeben.');
        }
        $users[] = $user;
    });

    $invite = invite_consume('invite', $code, $user['id']);
    if ($invite === null) {
        // Code wurde parallel eingelöst: Konto wieder entfernen.
        user_delete($user['id']);
        throw new InvalidArgumentException('Die Einladung wurde gerade bereits verwendet.');
    }

    user_update($user['id'], static function (array &$stored) use ($invite): void {
        $stored['invited_by'] = $invite['created_by'];
    });

    return user_find($user['id']) ?? $user;
}

/**
 * Setzt ein neues Passwort über einen Reset-Link. Alle bestehenden Sitzungen des Benutzers enden.
 */
function reset_password_with_code(string $code, string $password, string $confirmation): array
{
    validate_new_password($password, $confirmation);
    $invite = invite_find_valid('reset', $code);
    if ($invite === null || user_find((string) $invite['user_id']) === null) {
        throw new InvalidArgumentException('Der Link ist ungültig, abgelaufen oder wurde bereits verwendet.');
    }
    if (invite_consume('reset', $code, (string) $invite['user_id']) === null) {
        throw new InvalidArgumentException('Der Link wurde gerade bereits verwendet.');
    }

    return user_update((string) $invite['user_id'], static function (array &$user) use ($password): array {
        $user['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        $user['session_version'] = (int) ($user['session_version'] ?? 0) + 1;

        return $user;
    });
}

/**
 * Löscht ein Konto samt Alarmen, Push-Abos und offenen Reset-Links.
 */
function user_delete(string $userId): bool
{
    $deleted = json_file_update(data_path('users.json'), [], static function (array &$users) use ($userId): bool {
        $before = count($users);
        $users = array_values(array_filter($users, static fn (array $user): bool => ($user['id'] ?? '') !== $userId));

        return count($users) < $before;
    });
    if (!$deleted) {
        return false;
    }

    json_file_update(data_path('alerts.json'), [], static function (array &$alerts) use ($userId): void {
        $alerts = array_values(array_filter($alerts, static fn (array $alert): bool => ($alert['user_id'] ?? '') !== $userId));
    });
    json_file_update(data_path('push-subscriptions.json'), [], static function (array &$subscriptions) use ($userId): void {
        $subscriptions = array_values(array_filter($subscriptions, static fn (array $entry): bool => ($entry['user_id'] ?? '') !== $userId));
    });
    json_file_update(data_path('invites.json'), [], static function (array &$invites) use ($userId): void {
        $invites = array_values(array_filter($invites, static fn (array $entry): bool => !($entry['type'] === 'reset' && $entry['user_id'] === $userId)));
    });

    return true;
}
