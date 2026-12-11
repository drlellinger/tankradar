<?php

declare(strict_types=1);

/*
 * Web Push ohne externe Bibliotheken:
 * - VAPID-Authentifizierung (RFC 8292) mit ES256-signiertem JWT
 * - Payload-Verschlüsselung aes128gcm (RFC 8291 / RFC 8188)
 * Das VAPID-Schlüsselpaar wird beim ersten Bedarf in data/vapid.json erzeugt.
 */

const WEBPUSH_ALLOWED_HOST_SUFFIXES = ['.googleapis.com', '.mozilla.com', '.push.apple.com', '.notify.windows.com'];

function base64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode(string $data): string
{
    $decoded = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
    if ($decoded === false) {
        throw new InvalidArgumentException('Ungültige Base64url-Daten.');
    }

    return $decoded;
}

function ec_generate_key(): OpenSSLAsymmetricKey
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if ($key === false) {
        throw new RuntimeException('EC-Schlüssel konnte nicht erzeugt werden: ' . (string) openssl_error_string());
    }

    return $key;
}

/** Unkomprimierter P-256-Punkt (65 Byte: 0x04 || X || Y). */
function ec_public_point(OpenSSLAsymmetricKey $key): string
{
    $details = openssl_pkey_get_details($key);

    return "\x04" . str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
}

/** PEM (SubjectPublicKeyInfo) aus einem unkomprimierten P-256-Punkt. */
function ec_public_pem(string $point): string
{
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;

    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** DER-kodierte ECDSA-Signatur in das von JWS verlangte Rohformat r || s (64 Byte). */
function ecdsa_der_to_raw(string $der): string
{
    $offset = 2;
    if ((ord($der[1]) & 0x80) !== 0) {
        $offset += ord($der[1]) & 0x7f;
    }

    $raw = '';
    for ($part = 0; $part < 2; $part++) {
        if (ord($der[$offset]) !== 0x02) {
            throw new RuntimeException('Unerwartetes Signaturformat.');
        }
        $length = ord($der[$offset + 1]);
        $value = ltrim(substr($der, $offset + 2, $length), "\0");
        $raw .= str_pad($value, 32, "\0", STR_PAD_LEFT);
        $offset += 2 + $length;
    }

    return $raw;
}

/**
 * @return array{public_key: string, private_key_pem: string}
 */
function vapid_keys(): array
{
    $path = data_path('vapid.json');
    $keys = json_file_read($path, []);
    if (!empty($keys['public_key']) && !empty($keys['private_key_pem'])) {
        return $keys;
    }

    return json_file_update($path, [], static function (array &$data): array {
        if (empty($data['public_key']) || empty($data['private_key_pem'])) {
            $key = ec_generate_key();
            openssl_pkey_export($key, $pem);
            $data = ['public_key' => base64url_encode(ec_public_point($key)), 'private_key_pem' => $pem, 'created_at' => time()];
        }

        return $data;
    });
}

function vapid_authorization(string $endpoint): string
{
    $keys = vapid_keys();
    $parts = parse_url($endpoint);
    $audience = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $flags = JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
    $signingInput = base64url_encode(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], $flags))
        . '.' . base64url_encode(json_encode([
            'aud' => $audience,
            'exp' => time() + 12 * 3600,
            'sub' => (string) config_value('push_subject', 'mailto:admin@example.org'),
        ], $flags));

    $privateKey = openssl_pkey_get_private($keys['private_key_pem']);
    if ($privateKey === false || !openssl_sign($signingInput, $derSignature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('VAPID-Signatur fehlgeschlagen.');
    }

    return 'vapid t=' . $signingInput . '.' . base64url_encode(ecdsa_der_to_raw($derSignature)) . ', k=' . $keys['public_key'];
}

/** Verschlüsselt eine Nachricht für ein Abonnement (Content-Encoding: aes128gcm). */
function webpush_encrypt(string $payload, string $userPublicKey, string $authSecret): string
{
    $userPublic = base64url_decode($userPublicKey);
    $auth = base64url_decode($authSecret);
    if (strlen($userPublic) !== 65 || $userPublic[0] !== "\x04" || strlen($auth) !== 16) {
        throw new InvalidArgumentException('Ungültiges Push-Abonnement.');
    }

    $localKey = ec_generate_key();
    $localPublic = ec_public_point($localKey);
    $peerKey = openssl_pkey_get_public(ec_public_pem($userPublic));
    if ($peerKey === false) {
        throw new InvalidArgumentException('Öffentlicher Schlüssel des Abonnements ist ungültig.');
    }
    $sharedSecret = openssl_pkey_derive($peerKey, $localKey);
    if ($sharedSecret === false) {
        throw new RuntimeException('ECDH-Schlüsselvereinbarung fehlgeschlagen.');
    }

    $ikm = hash_hkdf('sha256', $sharedSecret, 32, "WebPush: info\x00" . $userPublic . $localPublic, $auth);
    $salt = random_bytes(16);
    $contentKey = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

    $tag = '';
    $ciphertext = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $contentKey, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($ciphertext === false) {
        throw new RuntimeException('Push-Nachricht konnte nicht verschlüsselt werden.');
    }

    return $salt . pack('N', 4096) . chr(strlen($localPublic)) . $localPublic . $ciphertext . $tag;
}

function webpush_endpoint_allowed(string $endpoint): bool
{
    $parts = parse_url($endpoint);
    if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
        return false;
    }
    $host = '.' . strtolower($parts['host']);
    foreach (WEBPUSH_ALLOWED_HOST_SUFFIXES as $suffix) {
        if (str_ends_with($host, $suffix)) {
            return true;
        }
    }

    return false;
}

/**
 * Sendet eine Push-Nachricht. Rückgabe: HTTP-Status des Push-Dienstes
 * (201 = angenommen, 404/410 = Abonnement abgelaufen).
 */
function webpush_send(array $subscription, array $message): int
{
    $endpoint = (string) ($subscription['endpoint'] ?? '');
    if (!webpush_endpoint_allowed($endpoint)) {
        throw new InvalidArgumentException('Push-Endpunkt wird nicht unterstützt.');
    }

    $body = webpush_encrypt(
        json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        (string) ($subscription['keys']['p256dh'] ?? ''),
        (string) ($subscription['keys']['auth'] ?? ''),
    );

    $response = http_request('POST', $endpoint, [
        'Authorization' => vapid_authorization($endpoint),
        'TTL' => '86400',
        'Urgency' => 'normal',
        'Content-Type' => 'application/octet-stream',
        'Content-Encoding' => 'aes128gcm',
        'Content-Length' => (string) strlen($body),
    ], $body, 10);

    return $response['status'];
}
