<?php

declare(strict_types=1);

namespace Tankradar\Tests\Unit;

use Tankradar\Tests\TestCase;

final class TelegramGuardTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private const CHAT = '4242';

    /** Schickt $count Nachrichten im selben Moment und gibt das letzte Ergebnis zurück. */
    private static function hits(int $count, bool $nonsense, int $now, string $chat = self::CHAT): array
    {
        $result = [];
        for ($i = 0; $i < $count; $i++) {
            $result = telegram_guard_hit($chat, $nonsense, $now);
        }

        return $result;
    }

    public function testFloodLimitBlocksForTenMinutes(): void
    {
        self::assertSame(['status' => 'ok', 'until' => 0, 'warn' => false], self::hits(10, false, self::NOW));

        self::assertSame(['status' => 'new_block', 'until' => self::NOW + 600, 'warn' => false], telegram_guard_hit(self::CHAT, false, self::NOW));
        self::assertSame('blocked', telegram_guard_hit(self::CHAT, false, self::NOW + 599)['status']);
        self::assertSame('ok', telegram_guard_hit(self::CHAT, false, self::NOW + 600)['status']);
    }

    public function testMessagesOutsideTheWindowDoNotCount(): void
    {
        self::hits(10, false, self::NOW);

        self::assertSame('ok', self::hits(10, false, self::NOW + 60)['status']);
    }

    public function testNonsenseWarnsBeforeBlocking(): void
    {
        self::assertFalse(self::hits(5, true, self::NOW)['warn']);
        self::assertTrue(telegram_guard_hit(self::CHAT, true, self::NOW + 1)['warn'], '6. sinnlose Nachricht');
        self::assertTrue(self::hits(2, true, self::NOW + 2)['warn']);

        self::assertSame('new_block', telegram_guard_hit(self::CHAT, true, self::NOW + 3)['status'], '9. sinnlose Nachricht');
    }

    public function testValidMessagesDoNotWarn(): void
    {
        self::hits(7, true, self::NOW);

        self::assertFalse(telegram_guard_hit(self::CHAT, false, self::NOW + 1)['warn']);
    }

    public function testBlockDurationGrowsWithEachStrike(): void
    {
        $now = self::NOW;
        foreach ([600, 3600, 86400, 7 * 86400, 7 * 86400] as $expected) {
            $result = self::hits(11, false, $now);
            self::assertSame('new_block', $result['status']);
            self::assertSame($now + $expected, $result['until']);
            $now = $result['until'];
        }
    }

    public function testStrikesResetAfterAQuietWeek(): void
    {
        self::hits(11, false, self::NOW);
        $later = self::NOW + 600 + 7 * 86400 + 1;

        self::assertSame($later + 600, self::hits(11, false, $later)['until']);
    }

    public function testGuardOnlyAffectsTheOffendingChat(): void
    {
        self::hits(11, false, self::NOW);

        self::assertSame('ok', telegram_guard_hit('other-chat', false, self::NOW)['status']);
    }

    public function testUnblockRemovesChat(): void
    {
        self::hits(11, false, self::NOW);
        self::assertArrayHasKey(self::CHAT, telegram_guard_list());

        self::assertTrue(telegram_guard_unblock(self::CHAT));
        self::assertFalse(telegram_guard_unblock(self::CHAT));
        self::assertArrayNotHasKey(self::CHAT, telegram_guard_list());
        self::assertSame('ok', telegram_guard_hit(self::CHAT, false, self::NOW)['status']);
    }

    public function testInactiveChatsAreForgotten(): void
    {
        telegram_guard_hit(self::CHAT, false, self::NOW);
        telegram_guard_hit('other-chat', false, self::NOW + 601);

        self::assertSame(['other-chat'], array_keys(telegram_guard_list()));
    }

    public function testBlockNotice(): void
    {
        $now = (int) strtotime('2026-12-12 10:00:00');

        self::assertStringContainsString('bis <b>10:10 Uhr</b>', telegram_guard_block_notice($now + 600, $now));
        self::assertStringContainsString('bis <b>13.12. 10:00 Uhr</b>', telegram_guard_block_notice($now + 86400, $now));
        self::assertStringContainsString('Preisalarme werden weiterhin zugestellt.', telegram_guard_block_notice($now + 600, $now));
    }
}
