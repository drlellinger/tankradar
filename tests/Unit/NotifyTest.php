<?php

declare(strict_types=1);

namespace Tankradar\Tests\Unit;

use Tankradar\Tests\TestCase;

final class NotifyTest extends TestCase
{
    public function testCodeNormalizationAndFormatting(): void
    {
        self::assertSame('ABCDEFGH', telegram_normalize_code(' abcd-efgh '));
        self::assertSame('ABCD-EFGH', telegram_format_code('ABCDEFGH'));
    }

    public function testIssuedCodeLinksChatToUserOnce(): void
    {
        $user = $this->createUser();
        $code = telegram_issue_code('4242', 'Anna');

        self::assertMatchesRegularExpression('/^[' . TELEGRAM_CODE_ALPHABET . ']{8}$/', $code);
        self::assertSame('4242', telegram_redeem_code($user['id'], strtolower(telegram_format_code($code))));
        self::assertSame('4242', user_find($user['id'])['telegram_chat_id']);
        self::assertArrayNotHasKey('telegram_attempts', user_find($user['id']));

        $this->expectException(\InvalidArgumentException::class);
        telegram_redeem_code($user['id'], $code);
    }

    public function testNewCodeReplacesOlderCodeOfSameChat(): void
    {
        $user = $this->createUser();
        $first = telegram_issue_code('4242', 'Anna');
        $second = telegram_issue_code('4242', 'Anna');
        telegram_issue_code('other', 'Ben');

        $codes = $this->readData('telegram-codes.json');
        self::assertCount(2, $codes, 'ein Code pro Chat');
        self::assertArrayHasKey($second, $codes);
        self::assertArrayNotHasKey($first, $codes);
        self::assertSame('4242', telegram_redeem_code($user['id'], $second));
    }

    public function testExpiredCodeIsRejected(): void
    {
        $user = $this->createUser();
        $this->writeData('telegram-codes.json', ['ABCDEFGH' => ['chat_id' => '4242', 'name' => '', 'expires_at' => time() - 1]]);

        $this->expectException(\InvalidArgumentException::class);
        telegram_redeem_code($user['id'], 'ABCD-EFGH');
    }

    public function testRedeemAttemptsAreLimited(): void
    {
        $user = $this->createUser();
        for ($i = 0; $i < TELEGRAM_MAX_ATTEMPTS; $i++) {
            try {
                telegram_redeem_code($user['id'], 'XXXX-XXXX');
            } catch (\InvalidArgumentException) {
            }
        }
        $code = telegram_issue_code('4242', 'Anna');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Zu viele Versuche');
        telegram_redeem_code($user['id'], $code);
    }

    public function testUnlinkChatRemovesAllLinkedUsers(): void
    {
        $first = $this->createUser(['telegram_chat_id' => '4242']);
        $second = $this->createUser(['telegram_chat_id' => '4242']);
        $other = $this->createUser(['telegram_chat_id' => '1']);

        self::assertCount(2, telegram_users_for_chat('4242'));
        self::assertSame(2, telegram_unlink_chat('4242'));
        self::assertSame(0, telegram_unlink_chat('4242'));
        self::assertArrayNotHasKey('telegram_chat_id', user_find($first['id']));
        self::assertArrayNotHasKey('telegram_chat_id', user_find($second['id']));
        self::assertSame('1', user_find($other['id'])['telegram_chat_id']);
    }

    public function testUserFuels(): void
    {
        self::assertSame(['diesel'], user_fuels(['summary_fuel' => 'diesel']));
        self::assertSame(['e5', 'e10', 'diesel'], user_fuels(['summary_fuel' => '']));
        self::assertSame(['e5', 'e10', 'diesel'], user_fuels(['summary_fuel' => 'lpg']));
        self::assertSame(['e5', 'e10', 'diesel'], user_fuels([]));
    }

    public function testEscapeAndHelp(): void
    {
        self::assertSame('Müller &amp; Söhne &lt;b&gt;"', telegram_escape('Müller & Söhne <b>"'));
        self::assertStringContainsString('/start', telegram_help_html(false));
        self::assertStringNotContainsString('/stop', telegram_help_html(false));
        self::assertStringContainsString('/stop', telegram_help_html(true));
        self::assertStringContainsString('Standort', telegram_help_html(true));
    }

    public function testCommandListMatchesKnownCommands(): void
    {
        foreach (TELEGRAM_COMMANDS as $command) {
            self::assertContains('/' . $command['command'], TELEGRAM_KNOWN_COMMANDS);
        }
    }

    public function testStatsMessage(): void
    {
        $now = time();
        foreach ([3 => 1.80, 2 => 1.70, 1 => 1.90] as $daysAgo => $price) {
            history_append('station-a', ['e5' => $price], $now - $daysAgo * 86400);
        }
        $this->writeData('stations-cache.json', ['station-a' => ['name' => 'A', 'brand' => 'Aral', 'street' => 'Hauptstr. 1', 'place' => '']]);

        [$header, $blocks] = telegram_stats_message(['favorites' => ['station-a', 'station-b', '../ungültig'], 'summary_fuel' => 'e5'], $now);

        self::assertSame('<b>Statistik der letzten 7 Tage · Super E5</b>', $header);
        self::assertSame([
            "<b>Aral, Hauptstr. 1</b>\nØ <b>1,800 €</b> · 1,700–1,900 € · jetzt +10,0 ct\n<i>Daten erst für 3,0 Tage</i>",
            "<b>Tankstelle station-</b>\nNoch keine Preise aufgezeichnet.",
        ], $blocks);
    }

    public function testStatsAndCurrentWithoutFavorites(): void
    {
        self::assertSame([telegram_no_favorites()], telegram_stats_message([], time())[1]);
        self::assertSame(['<b>Aktuelle Preise</b>', [telegram_no_favorites()]], telegram_current_message([], time()));
    }

    public function testCurrentMessageUsesFreshLivePricesAndRecordsThem(): void
    {
        $now = time();
        $this->writeData('live-prices.json', [
            'station-a' => ['t' => $now, 'price' => ['status' => 'open', 'e5' => 1.799, 'e10' => 1.739, 'diesel' => 1.659]],
            'station-b' => ['t' => $now, 'price' => ['status' => 'open', 'e5' => 1.779, 'e10' => null, 'diesel' => 1.699]],
            'station-c' => ['t' => $now, 'price' => ['status' => 'closed', 'e5' => null, 'e10' => null, 'diesel' => null]],
        ]);

        [$header, $blocks] = telegram_current_message(['favorites' => ['station-c', 'station-a', 'station-b'], 'summary_fuel' => 'e5'], $now);

        self::assertSame('<b>Aktuelle Preise Super E5</b>' . "\nStand: " . date('H:i', $now) . ' Uhr', $header);
        self::assertSame([
            "<b>Tankstelle station-</b>\n<b>1,779 €</b>",
            "<b>Tankstelle station-</b>\n<b>1,799 €</b>",
            "<b>Tankstelle station-</b>\nGeschlossen",
        ], $blocks);
        self::assertCount(1, history_entries('station-a'), 'Live-Abruf ergänzt die Historie');
        self::assertSame([], history_entries('station-c'), 'geschlossene Tankstelle wird nicht aufgezeichnet');
    }

    public function testCurrentMessageMarksWeekLow(): void
    {
        $now = time();
        history_append('station-a', ['e5' => 1.80], $now - 3 * 86400);
        history_append('station-a', ['e5' => 1.75], $now - 3600);
        $this->writeData('live-prices.json', ['station-a' => ['t' => $now, 'price' => ['status' => 'open', 'e5' => 1.75, 'e10' => null, 'diesel' => null]]]);

        [, $blocks] = telegram_current_message(['favorites' => ['station-a'], 'summary_fuel' => 'e5'], $now);

        self::assertStringContainsString("<b>1,750 €</b> · 7-Tage-Tief\n", $blocks[0]);
    }

    public function testCurrentMessageShowsYesterdayAndSameTimeAverage(): void
    {
        $now = time();
        foreach ([3 => 1.80, 2 => 1.76, 1 => 1.78] as $day => $price) {
            history_append('station-a', ['e5' => $price], (int) strtotime("-{$day} day", $now) - 600);
        }
        $this->writeData('live-prices.json', ['station-a' => ['t' => $now, 'price' => ['status' => 'open', 'e5' => 1.75, 'e10' => null, 'diesel' => null]]]);

        [$header, $blocks] = telegram_current_message(['favorites' => ['station-a'], 'summary_fuel' => 'e5'], $now);

        self::assertStringEndsWith("\n<i>Darunter: gestern und Ø der letzten Tage, jeweils zur selben Uhrzeit.</i>", $header);
        // Erst seit drei Tagen aufgezeichnet: Ø über drei Tage = (1,80 + 1,76 + 1,78) / 3.
        self::assertSame("<b>Tankstelle station-</b>\n<b>1,750 €</b> · 7-Tage-Tief\n<i>gestern 1,780 · Ø 3 Tage 1,780</i>", $blocks[0]);
    }

    public function testCurrentMessageFallsBackToRecordedPricesWhenTankerkoenigIsDown(): void
    {
        $now = time();
        history_append('station-a', ['e5' => 1.80, 'e10' => 1.75, 'diesel' => 1.65], $now - 600);

        [$header, $blocks] = telegram_current_message(['favorites' => ['station-a']], $now);

        self::assertStringContainsString('Live-Abruf gerade nicht möglich – zuletzt aufgezeichneter Stand von ' . date('H:i', $now - 600) . ' Uhr', $header);
        self::assertSame(["<b>Tankstelle station-</b>\nSuper E5: <b>1,800 €</b>\nSuper E10: <b>1,750 €</b>\nDiesel: <b>1,650 €</b>"], $blocks);
    }

    public function testPushSubscriptionsPerUser(): void
    {
        $this->writeData('push-subscriptions.json', [
            ['user_id' => 'user-1', 'endpoint' => 'https://fcm.googleapis.com/a'],
            ['user_id' => 'user-2', 'endpoint' => 'https://fcm.googleapis.com/b'],
        ]);

        self::assertCount(1, push_subscriptions_for_user('user-1'));

        push_subscription_remove('https://fcm.googleapis.com/b', 'user-1');
        self::assertCount(1, push_subscriptions_for_user('user-2'), 'fremdes Abo bleibt');

        push_subscription_remove('https://fcm.googleapis.com/b');
        self::assertSame([], push_subscriptions_for_user('user-2'));
    }

    public function testUserHasChannel(): void
    {
        self::assertTrue(user_has_channel(['id' => 'user-1', 'telegram_chat_id' => '4242']));
        self::assertFalse(user_has_channel(['id' => 'user-1']));

        $this->writeData('push-subscriptions.json', [['user_id' => 'user-1', 'endpoint' => 'https://fcm.googleapis.com/a']]);
        self::assertTrue(user_has_channel(['id' => 'user-1']));

        $this->setConfig('telegram_bot_token', '');
        self::assertFalse(user_has_channel(['id' => 'user-2', 'telegram_chat_id' => '4242']));
    }

    public function testNotifyUserReportsUnsupportedPushEndpoint(): void
    {
        $this->setConfig('telegram_bot_token', '');
        $this->writeData('push-subscriptions.json', [['user_id' => 'user-1', 'endpoint' => 'https://evil.example.org/push']]);

        $result = notify_user(['id' => 'user-1'], ['title' => 'Test', 'body' => 'Test']);

        self::assertSame(['sent' => 0, 'errors' => ['Push: Push-Endpunkt wird nicht unterstützt.']], $result);
    }
}
