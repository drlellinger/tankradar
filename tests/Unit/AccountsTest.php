<?php

declare(strict_types=1);

namespace Tankradar\Tests\Unit;

use Tankradar\Tests\TestCase;

final class AccountsTest extends TestCase
{
    private const PASSWORD = 'ein-langes-passwort';

    public function testDisplayName(): void
    {
        self::assertSame('Anna', user_display_name(['username' => 'anna', 'display_name' => ' Anna ']));
        self::assertSame('anna', user_display_name(['username' => 'anna', 'display_name' => '']));
        self::assertSame('anna', user_display_name(['username' => 'anna']));
    }

    public function testNormalizeDisplayNameCollapsesWhitespaceAndControlCharacters(): void
    {
        self::assertSame('Anna Maria', normalize_display_name("  Anna \t\n\u{0007} Maria "));
        self::assertSame(str_repeat('ä', DISPLAY_NAME_MAX_LENGTH), normalize_display_name(str_repeat('ä', DISPLAY_NAME_MAX_LENGTH)));

        $this->expectException(\InvalidArgumentException::class);
        normalize_display_name(str_repeat('a', DISPLAY_NAME_MAX_LENGTH + 1));
    }

    public function testUsernameTakenIgnoresCase(): void
    {
        $users = [['username' => 'Anna'], ['username' => 'ben']];

        self::assertTrue(username_taken('anna', $users));
        self::assertTrue(username_taken('BEN', $users));
        self::assertFalse(username_taken('carla', $users));
    }

    public function testPasswordRules(): void
    {
        validate_new_password(self::PASSWORD, self::PASSWORD);

        try {
            validate_new_password('kurz', 'kurz');
            self::fail('Zu kurzes Passwort akzeptiert.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('mindestens 10 Zeichen', $exception->getMessage());
        }

        $this->expectExceptionMessage('stimmen nicht überein');
        validate_new_password(self::PASSWORD, self::PASSWORD . 'x');
    }

    public function testUserIsAdmin(): void
    {
        self::assertTrue(user_is_admin(['role' => 'admin']));
        self::assertFalse(user_is_admin(['role' => 'user']));
        self::assertFalse(user_is_admin([]));
        self::assertFalse(user_is_admin(null));
    }

    public function testInviteCodeAlphabetAndLength(): void
    {
        $code = invite_generate_code();

        self::assertSame(20, strlen($code));
        self::assertMatchesRegularExpression('/^[' . INVITE_CODE_ALPHABET . ']+$/', $code);
        self::assertNotSame($code, invite_generate_code());
    }

    public function testRegistrationWithInvite(): void
    {
        $admin = $this->createUser(['role' => 'admin']);
        $invite = invite_create('invite', $admin['id'], 86400, '  Für Anna  ');

        self::assertSame('Für Anna', $invite['note']);
        self::assertSame('https://tankradar.example.org/register.php?code=' . $invite['code'], invite_url($invite));
        self::assertNotNull(invite_find_valid('invite', $invite['code']));

        $user = register_with_invite($invite['code'], 'anna', self::PASSWORD, self::PASSWORD);

        self::assertSame('anna', $user['username']);
        self::assertSame($admin['id'], $user['invited_by']);
        self::assertTrue(password_verify(self::PASSWORD, $user['password_hash']));
        self::assertNull(invite_find_valid('invite', $invite['code']), 'Einladung nur einmal nutzbar');

        $this->expectExceptionMessage('ungültig, abgelaufen oder wurde bereits verwendet');
        register_with_invite($invite['code'], 'ben', self::PASSWORD, self::PASSWORD);
    }

    public function testRegistrationRejectsTakenUsernameWithoutUsingInvite(): void
    {
        $this->createUser(['username' => 'Anna']);
        $invite = invite_create('invite', 'admin', 86400);

        try {
            register_with_invite($invite['code'], 'anna', self::PASSWORD, self::PASSWORD);
            self::fail('Doppelter Benutzername akzeptiert.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('schon vergeben', $exception->getMessage());
        }

        self::assertNotNull(invite_find_valid('invite', $invite['code']), 'Einladung bleibt gültig');
    }

    public function testRegistrationRejectsInvalidUsername(): void
    {
        $invite = invite_create('invite', 'admin', 86400);

        $this->expectExceptionMessage('Der Benutzername darf');
        register_with_invite($invite['code'], 'a b', self::PASSWORD, self::PASSWORD);
    }

    public function testExpiredOrRevokedInvitesAreInvalid(): void
    {
        $expired = invite_create('invite', 'admin', -1);
        $revoked = invite_create('invite', 'admin', 86400);

        self::assertTrue(invite_delete($revoked['id']));
        self::assertFalse(invite_delete($revoked['id']));
        self::assertNull(invite_find_valid('invite', $expired['code']));
        self::assertNull(invite_find_valid('invite', $revoked['code']));
        self::assertNull(invite_find_valid('invite', ''));
    }

    public function testInviteTypesAreSeparate(): void
    {
        $user = $this->createUser();
        $reset = invite_create('reset', 'admin', RESET_VALIDITY_SECONDS, '', $user['id']);

        self::assertNull(invite_find_valid('invite', $reset['code']));
        self::assertSame('https://tankradar.example.org/reset.php?code=' . $reset['code'], invite_url($reset));
    }

    public function testPasswordResetEndsAllSessions(): void
    {
        $user = $this->createUser(['session_version' => 3]);
        $old = invite_create('reset', 'admin', RESET_VALIDITY_SECONDS, '', $user['id']);
        $reset = invite_create('reset', 'admin', RESET_VALIDITY_SECONDS, '', $user['id']);

        self::assertNull(invite_find_valid('reset', $old['code']), 'nur ein offener Reset-Link pro Benutzer');

        $updated = reset_password_with_code($reset['code'], 'neues-passwort-123', 'neues-passwort-123');

        self::assertSame(4, $updated['session_version']);
        self::assertTrue(password_verify('neues-passwort-123', user_find($user['id'])['password_hash']));

        $this->expectException(\InvalidArgumentException::class);
        reset_password_with_code($reset['code'], 'neues-passwort-456', 'neues-passwort-456');
    }

    public function testChangeOwnPasswordKeepsCurrentSession(): void
    {
        $user = $this->createUser(['password_hash' => password_hash(self::PASSWORD, PASSWORD_DEFAULT)]);
        $_SESSION = ['user_id' => $user['id'], 'session_version' => 0];

        change_own_password($user['id'], self::PASSWORD, 'anderes-passwort', 'anderes-passwort');

        self::assertSame(1, $_SESSION['session_version']);
        self::assertTrue(session_user_valid());

        $this->expectExceptionMessage('aktuelle Passwort ist nicht korrekt');
        change_own_password($user['id'], self::PASSWORD, 'drittes-passwort', 'drittes-passwort');
    }

    public function testSessionValidity(): void
    {
        $user = $this->createUser(['session_version' => 2]);

        self::assertFalse(session_user_valid(), 'ohne Sitzung');

        $_SESSION = ['user_id' => $user['id'], 'session_version' => 1];
        self::assertFalse(session_user_valid(), 'veraltete Sitzung');

        $_SESSION['session_version'] = 2;
        self::assertTrue(session_user_valid());
        self::assertSame($user['id'], current_user()['id'] ?? null);

        $_SESSION['user_id'] = 'gelöscht';
        self::assertFalse(session_user_valid());
    }

    public function testUserDeleteRemovesAllRelatedData(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $this->writeData('alerts.json', [['id' => 'a', 'user_id' => $user['id']], ['id' => 'b', 'user_id' => $other['id']]]);
        $this->writeData('push-subscriptions.json', [['user_id' => $user['id'], 'endpoint' => 'x'], ['user_id' => $other['id'], 'endpoint' => 'y']]);
        invite_create('reset', 'admin', RESET_VALIDITY_SECONDS, '', $user['id']);
        $invite = invite_create('invite', $user['id'], 86400);

        self::assertTrue(user_delete($user['id']));
        self::assertFalse(user_delete($user['id']));

        self::assertNull(user_find($user['id']));
        self::assertNotNull(user_find($other['id']));
        self::assertSame(['b'], array_column($this->readData('alerts.json'), 'id'));
        self::assertSame(['y'], array_column($this->readData('push-subscriptions.json'), 'endpoint'));
        self::assertSame([$invite['id']], array_column(invites_all(), 'id'), 'Einladungen des Benutzers bleiben gültig');
    }

    public function testRateLimitPerActionAndAddress(): void
    {
        for ($i = 0; $i < 10; $i++) {
            rate_limit_hit('login');
        }
        rate_limit_hit('register');

        $_SERVER['REMOTE_ADDR'] = '198.51.100.1';
        rate_limit_hit('login');

        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        try {
            rate_limit_hit('login');
            self::fail('11. Versuch nicht blockiert.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Zu viele Versuche', $exception->getMessage());
        }

        rate_limit_reset('login');
        rate_limit_hit('login');
        $this->addToAssertionCount(1);
    }

    public function testAppBaseUrlWithoutConfiguration(): void
    {
        $this->setConfig('base_url', null);
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['HTTP_HOST'] = 'tanken.local';
        $_SERVER['SCRIPT_NAME'] = '/tankradar/api.php';

        try {
            self::assertSame('https://tanken.local/tankradar/', app_base_url());

            $_SERVER['HTTPS'] = 'off';
            $_SERVER['SCRIPT_NAME'] = '/index.php';
            self::assertSame('http://tanken.local/', app_base_url());
        } finally {
            unset($_SERVER['HTTPS'], $_SERVER['HTTP_HOST'], $_SERVER['SCRIPT_NAME']);
        }
    }
}
