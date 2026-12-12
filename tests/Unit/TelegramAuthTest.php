<?php

declare(strict_types=1);

namespace Tankradar\Tests\Unit;

use Tankradar\Tests\TestCase;

final class TelegramAuthTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private const TOKEN = '123456:TEST-TOKEN';

    /** Baut initData wie ein Telegram-Client; $signed bestimmt, welche Felder in die Prüfsumme eingehen. */
    private static function initData(array $fields, ?array $signed = null, string $token = self::TOKEN): string
    {
        $secret = hash_hmac('sha256', $token, 'WebAppData', true);
        $fields['hash'] = hash_hmac('sha256', telegram_data_check_string($signed ?? $fields), $secret);

        return implode('&', array_map(
            static fn (string $key, string $value): string => rawurlencode($key) . '=' . rawurlencode($value),
            array_keys($fields),
            $fields,
        ));
    }

    private static function webAppFields(int $authDate = self::NOW - 60, string $user = '{"id":4242,"first_name":"Anna"}'): array
    {
        return ['query_id' => 'AAH', 'user' => $user, 'auth_date' => (string) $authDate];
    }

    private static function widgetData(array $fields, string $token = self::TOKEN): array
    {
        $fields['hash'] = hash_hmac('sha256', telegram_data_check_string($fields), hash('sha256', $token, true));

        return $fields;
    }

    public function testDataCheckStringIsSortedByKey(): void
    {
        self::assertSame("a=1\nb=2\nc=3", telegram_data_check_string(['c' => '3', 'a' => '1', 'b' => '2']));
    }

    public function testValidWebAppDataReturnsTelegramUser(): void
    {
        self::assertSame(['id' => 4242], telegram_verify_web_app_data(self::initData(self::webAppFields()), self::NOW));
    }

    public function testWebAppDataWithSignatureIsAcceptedWithOrWithoutItInTheHash(): void
    {
        $fields = self::webAppFields() + ['signature' => 'abc'];
        $withoutSignature = self::webAppFields();

        self::assertSame(['id' => 4242], telegram_verify_web_app_data(self::initData($fields), self::NOW));
        self::assertSame(['id' => 4242], telegram_verify_web_app_data(self::initData($fields, $withoutSignature), self::NOW));
    }

    public function testTamperedWebAppDataIsRejected(): void
    {
        $initData = self::initData(self::webAppFields());
        $tampered = str_replace(rawurlencode('4242'), rawurlencode('1'), $initData);

        self::assertNotSame($initData, $tampered);
        self::assertNull(telegram_verify_web_app_data($tampered, self::NOW));
    }

    public function testWebAppDataSignedWithOtherTokenIsRejected(): void
    {
        self::assertNull(telegram_verify_web_app_data(self::initData(self::webAppFields(), null, '999:OTHER'), self::NOW));
    }

    public function testOutdatedOrIncompleteWebAppDataIsRejected(): void
    {
        self::assertNull(telegram_verify_web_app_data(self::initData(self::webAppFields(self::NOW - 7200)), self::NOW), 'zu alt');
        self::assertNull(telegram_verify_web_app_data(self::initData(['auth_date' => (string) self::NOW]), self::NOW), 'ohne user');
        self::assertNull(telegram_verify_web_app_data(self::initData(self::webAppFields(self::NOW, '{"id":"4242"}')), self::NOW), 'id kein int');
        self::assertNull(telegram_verify_web_app_data('user=%7B%7D&auth_date=1', self::NOW), 'ohne hash');
        self::assertNull(telegram_verify_web_app_data('', self::NOW));
    }

    public function testValidLoginWidgetDataReturnsTelegramUser(): void
    {
        $data = self::widgetData(['id' => '4242', 'first_name' => 'Anna', 'auth_date' => (string) (self::NOW - 10)]);

        self::assertSame(['id' => 4242], telegram_verify_login_widget($data, self::NOW));
    }

    public function testLoginWidgetIgnoresUnknownFields(): void
    {
        $data = self::widgetData(['id' => '4242', 'auth_date' => (string) self::NOW]) + ['extra' => 'wird ignoriert'];

        self::assertSame(['id' => 4242], telegram_verify_login_widget($data, self::NOW));
    }

    public function testInvalidLoginWidgetDataIsRejected(): void
    {
        $valid = self::widgetData(['id' => '4242', 'auth_date' => (string) self::NOW]);

        self::assertNull(telegram_verify_login_widget(['id' => '1'] + $valid, self::NOW), 'manipulierte id');
        self::assertNull(telegram_verify_login_widget(self::widgetData(['id' => '4242', 'auth_date' => (string) self::NOW], '999:OTHER'), self::NOW));
        self::assertNull(telegram_verify_login_widget(self::widgetData(['id' => 'abc', 'auth_date' => (string) self::NOW]), self::NOW));
        self::assertNull(telegram_verify_login_widget(self::widgetData(['id' => '4242', 'auth_date' => (string) (self::NOW - 3600)]), self::NOW));
        self::assertNull(telegram_verify_login_widget('kein Array', self::NOW));
        self::assertNull(telegram_verify_login_widget([], self::NOW));
    }

    public function testAuthDateFreshness(): void
    {
        self::assertTrue(telegram_auth_date_fresh(self::NOW - 3599, self::NOW));
        self::assertFalse(telegram_auth_date_fresh(self::NOW - 3600, self::NOW));
        self::assertTrue(telegram_auth_date_fresh((string) (self::NOW + 60), self::NOW), 'kleine Uhrabweichung');
        self::assertFalse(telegram_auth_date_fresh(self::NOW + 61, self::NOW));
        self::assertFalse(telegram_auth_date_fresh('gestern', self::NOW));
    }

    public function testMiniAppUrlRequiresHttps(): void
    {
        self::assertSame('https://tankradar.example.org/', telegram_mini_app_url());

        $this->setConfig('base_url', 'https://tankradar.example.org/sub');
        self::assertSame('https://tankradar.example.org/sub/', telegram_mini_app_url());

        $this->setConfig('base_url', 'http://tankradar.example.org/');
        self::assertNull(telegram_mini_app_url());

        $this->setConfig('base_url', null);
        self::assertNull(telegram_mini_app_url());
    }

    public function testPortalMarkupDependsOnMiniAppSwitch(): void
    {
        self::assertSame(
            ['inline_keyboard' => [[['text' => 'In Tankradar öffnen', 'web_app' => ['url' => 'https://tankradar.example.org/']]]]],
            telegram_portal_markup(),
        );

        $this->setConfig('telegram_mini_app', 'false');
        self::assertNull(telegram_portal_markup());
        self::assertFalse(telegram_mini_app_enabled());
    }

    public function testFeaturesNeedBotToken(): void
    {
        $this->setConfig('telegram_login_widget', 'true');
        self::assertTrue(telegram_login_widget_enabled());

        $this->setConfig('telegram_bot_token', '');
        self::assertFalse(telegram_configured());
        self::assertFalse(telegram_login_widget_enabled());
        self::assertFalse(telegram_mini_app_enabled());
    }

    public function testLoginUserForLinkedTelegramAccount(): void
    {
        $this->createUser(['id' => 'user-1', 'telegram_chat_id' => '4242']);

        self::assertSame('user-1', telegram_login_user_for(4242)['id']);
    }

    public function testLoginFailsWithoutOrWithAmbiguousLink(): void
    {
        $this->createUser(['telegram_chat_id' => '1']);
        $this->createUser(['telegram_chat_id' => '1']);

        try {
            telegram_login_user_for(4242);
            self::fail('Nicht verbundenes Konto darf sich nicht anmelden.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('mit keinem Tankradar-Konto verbunden', $exception->getMessage());
        }

        $this->expectExceptionMessage('mehrere Tankradar-Konten');
        telegram_login_user_for(1);
    }
}
