<?php

declare(strict_types=1);

namespace Tankradar\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Tankradar\Tests\TestCase;

final class WebPushTest extends TestCase
{
    /** Rohsignatur r || s zurück in DER, um sie mit openssl_verify zu prüfen. */
    private static function rawToDer(string $raw): string
    {
        $integer = static function (string $value): string {
            $value = ltrim($value, "\0");
            if ($value === '' || (ord($value[0]) & 0x80) !== 0) {
                $value = "\0" . $value;
            }

            return "\x02" . chr(strlen($value)) . $value;
        };
        $body = $integer(substr($raw, 0, 32)) . $integer(substr($raw, 32, 32));

        return "\x30" . chr(strlen($body)) . $body;
    }

    public function testBase64UrlRoundTrip(): void
    {
        $data = random_bytes(65) . "\xfb\xff";
        $encoded = base64url_encode($data);

        self::assertDoesNotMatchRegularExpression('/[+\/=]/', $encoded);
        self::assertSame($data, base64url_decode($encoded));
    }

    public function testBase64UrlDecodeRejectsInvalidInput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        base64url_decode('ä');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function endpoints(): iterable
    {
        yield 'Chrome' => ['https://fcm.googleapis.com/fcm/send/abc', true];
        yield 'Firefox' => ['https://updates.push.services.mozilla.com/wpush/v2/abc', true];
        yield 'Safari' => ['https://web.push.apple.com/abc', true];
        yield 'Edge' => ['https://wns2-par02p.notify.windows.com/w/?token=abc', true];
        yield 'Großschreibung' => ['https://FCM.GoogleAPIs.com/abc', true];
        yield 'ohne HTTPS' => ['http://fcm.googleapis.com/abc', false];
        yield 'fremder Host' => ['https://example.org/push', false];
        yield 'Suffix als Subdomain' => ['https://fcm.googleapis.com.evil.example/abc', false];
        yield 'Suffix ohne Punkt' => ['https://evilgoogleapis.com/abc', false];
        yield 'interne Adresse' => ['https://127.0.0.1/abc', false];
        yield 'kaputt' => ['kein endpunkt', false];
    }

    #[DataProvider('endpoints')]
    public function testEndpointAllowList(string $endpoint, bool $allowed): void
    {
        self::assertSame($allowed, webpush_endpoint_allowed($endpoint));
    }

    public function testPublicPointAndPemRoundTrip(): void
    {
        $key = ec_generate_key();
        $point = ec_public_point($key);

        self::assertSame(65, strlen($point));
        self::assertSame("\x04", $point[0]);

        $public = openssl_pkey_get_public(ec_public_pem($point));
        self::assertNotFalse($public);
        self::assertSame($point, ec_public_point($public));
    }

    public function testDerSignatureConvertsToVerifiableRawSignature(): void
    {
        $key = ec_generate_key();
        $public = openssl_pkey_get_public(ec_public_pem(ec_public_point($key)));
        self::assertNotFalse($public);

        // Mehrere Signaturen, damit auch r/s mit führendem Null-Byte vorkommen.
        for ($i = 0; $i < 20; $i++) {
            openssl_sign('nachricht ' . $i, $der, $key, OPENSSL_ALGO_SHA256);
            $raw = ecdsa_der_to_raw($der);

            self::assertSame(64, strlen($raw));
            self::assertSame(1, openssl_verify('nachricht ' . $i, self::rawToDer($raw), $public, OPENSSL_ALGO_SHA256));
        }
    }

    public function testVapidKeysAreCreatedOnceAndReused(): void
    {
        $keys = vapid_keys();

        self::assertSame(65, strlen(base64url_decode($keys['public_key'])));
        self::assertSame($keys, vapid_keys());
        self::assertFileExists(data_path('vapid.json'));
    }

    public function testVapidAuthorizationIsSignedJwt(): void
    {
        $header = vapid_authorization('https://fcm.googleapis.com:443/fcm/send/abc');

        self::assertMatchesRegularExpression('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $header);
        preg_match('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $header, $match);
        [, $jwtHeader, $jwtPayload, $signature, $publicKey] = $match;

        self::assertSame(['typ' => 'JWT', 'alg' => 'ES256'], json_decode(base64url_decode($jwtHeader), true));
        $claims = json_decode(base64url_decode($jwtPayload), true);
        self::assertSame('https://fcm.googleapis.com:443', $claims['aud']);
        self::assertSame('mailto:test@example.org', $claims['sub']);
        self::assertEqualsWithDelta(time() + 12 * 3600, $claims['exp'], 5);
        self::assertSame(vapid_keys()['public_key'], $publicKey);

        $public = openssl_pkey_get_public(ec_public_pem(base64url_decode($publicKey)));
        self::assertNotFalse($public);
        self::assertSame(1, openssl_verify($jwtHeader . '.' . $jwtPayload, self::rawToDer(base64url_decode($signature)), $public, OPENSSL_ALGO_SHA256));
    }

    public function testEncryptedPayloadCanBeDecryptedBySubscriber(): void
    {
        // Schlüssel des Browsers (Abonnent).
        $subscriberKey = ec_generate_key();
        $subscriberPublic = ec_public_point($subscriberKey);
        $auth = random_bytes(16);
        $payload = '{"title":"Super E5 für 1,699 €","body":"Aral"}';

        $body = webpush_encrypt($payload, base64url_encode($subscriberPublic), base64url_encode($auth));

        // Kopf nach RFC 8188: salt (16) | rs (4) | idlen (1) | keyid (65)
        $salt = substr($body, 0, 16);
        self::assertSame(4096, unpack('N', substr($body, 16, 4))[1]);
        self::assertSame(65, ord($body[20]));
        $serverPublic = substr($body, 21, 65);
        $ciphertext = substr($body, 86, -16);
        $tag = substr($body, -16);

        // Entschlüsseln wie der Browser (RFC 8291).
        $serverKey = openssl_pkey_get_public(ec_public_pem($serverPublic));
        self::assertNotFalse($serverKey);
        $shared = openssl_pkey_derive($serverKey, $subscriberKey);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\x00" . $subscriberPublic . $serverPublic, $auth);
        $contentKey = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);
        $plain = openssl_decrypt($ciphertext, 'aes-128-gcm', $contentKey, OPENSSL_RAW_DATA, $nonce, $tag);

        self::assertSame($payload . "\x02", $plain, 'Klartext mit Padding-Trennzeichen des letzten Datensatzes');
    }

    public function testEncryptRejectsInvalidSubscriptionKeys(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        webpush_encrypt('x', base64url_encode("\x05" . random_bytes(64)), base64url_encode(random_bytes(16)));
    }

    public function testEncryptRejectsShortAuthSecret(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        webpush_encrypt('x', base64url_encode(ec_public_point(ec_generate_key())), base64url_encode(random_bytes(8)));
    }

    public function testSendRefusesUnsupportedEndpoint(): void
    {
        $this->expectExceptionMessage('Push-Endpunkt wird nicht unterstützt.');
        webpush_send(['endpoint' => 'https://example.org/push', 'keys' => []], ['title' => 'x']);
    }
}
