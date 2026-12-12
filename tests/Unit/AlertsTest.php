<?php

declare(strict_types=1);

namespace Tankradar\Tests\Unit;

use Tankradar\Tests\TestCase;

final class AlertsTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private static function alert(string $type, float $value = 0.0, string $fuel = 'e5'): array
    {
        return ['id' => 'alert-1', 'user_id' => 'user-1', 'station_id' => 'station-1', 'fuel' => $fuel, 'type' => $type, 'value' => $value, 'enabled' => true];
    }

    /** Drei Tage Historie: 1,80 €, 1,70 €, 1,90 € je einen Tag lang. */
    private static function threeDays(): array
    {
        $start = self::NOW - 3 * 86400;

        return [
            ['t' => $start, 'e5' => 1.80, 'e10' => null, 'diesel' => null],
            ['t' => $start + 86400, 'e5' => 1.70, 'e10' => null, 'diesel' => null],
            ['t' => $start + 2 * 86400, 'e5' => 1.90, 'e10' => null, 'diesel' => null],
        ];
    }

    public function testBelowTargetIsTheConfiguredValue(): void
    {
        self::assertSame(1.659, alert_target(self::alert('below', 1.659), [], self::NOW));
    }

    public function testWeekRulesNeedAtLeastTwoDaysOfHistory(): void
    {
        $short = [['t' => self::NOW - 86400, 'e5' => 1.80, 'e10' => null, 'diesel' => null]];

        self::assertNull(alert_target(self::alert('week_low'), $short, self::NOW));
        self::assertNull(alert_target(self::alert('under_avg', 0.03), $short, self::NOW));
    }

    public function testWeekLowTargetIsTheLowestPrice(): void
    {
        self::assertSame(1.70, alert_target(self::alert('week_low'), self::threeDays(), self::NOW));
    }

    public function testUnderAverageTargetSubtractsTheMargin(): void
    {
        // Schnitt 1,80 € minus 3 ct.
        self::assertSame(1.77, alert_target(self::alert('under_avg', 0.03), self::threeDays(), self::NOW));
    }

    public function testAlertTriggersOnceAndRearmsAfterPriceRises(): void
    {
        $alert = self::alert('below', 1.70);

        self::assertTrue(alert_evaluate($alert, 1.699, 1.70, self::NOW));
        self::assertFalse($alert['armed']);
        self::assertSame(self::NOW, $alert['last_triggered_at']);
        self::assertSame(1.699, $alert['triggered_price']);

        self::assertFalse(alert_evaluate($alert, 1.689, 1.70, self::NOW + 600), 'kein zweiter Alarm');
        self::assertFalse(alert_evaluate($alert, 1.719, 1.70, self::NOW + 1200), 'noch nicht 2 ct darüber');
        self::assertFalse($alert['armed']);

        self::assertFalse(alert_evaluate($alert, 1.72, 1.70, self::NOW + 1800));
        self::assertTrue($alert['armed'], '2 ct über der Schwelle wieder scharf');

        self::assertTrue(alert_evaluate($alert, 1.70, 1.70, self::NOW + 2400), 'Preis genau auf der Schwelle');
    }

    public function testRearmMarginIsConfigurable(): void
    {
        $this->setConfig('alert_rearm_margin', 0.05);
        $alert = self::alert('below', 1.70) + ['armed' => false];

        alert_evaluate($alert, 1.72, 1.70, self::NOW);
        self::assertFalse($alert['armed']);

        alert_evaluate($alert, 1.75, 1.70, self::NOW);
        self::assertTrue($alert['armed']);
    }

    public function testDisabledAlertOrMissingPriceNeverTriggers(): void
    {
        $disabled = ['enabled' => false] + self::alert('below', 2.0);
        self::assertFalse(alert_evaluate($disabled, 1.5, 2.0, self::NOW));
        self::assertArrayNotHasKey('last_price', $disabled);

        $alert = self::alert('below', 2.0);
        self::assertFalse(alert_evaluate($alert, null, 2.0, self::NOW));
        self::assertArrayNotHasKey('last_price', $alert);
    }

    public function testMissingTargetStillRemembersCurrentPrice(): void
    {
        $alert = self::alert('week_low');

        self::assertFalse(alert_evaluate($alert, 1.5, null, self::NOW));
        self::assertSame(1.5, $alert['last_price']);
        self::assertNull($alert['last_target']);
    }

    public function testAlertDescription(): void
    {
        self::assertSame('Super E10 unter 1,659 €', alert_description(self::alert('below', 1.659, 'e10')));
        self::assertSame('Diesel auf 7-Tage-Tief', alert_description(self::alert('week_low', 0, 'diesel')));
        self::assertSame('Super E5 3,0 ct unter 7-Tage-Schnitt', alert_description(self::alert('under_avg', 0.03)));
    }

    public function testAlertMessage(): void
    {
        $message = alert_message(self::alert('under_avg', 0.025), 'Aral, Hauptstraße 1', 1.749, 1.755);

        self::assertSame([
            'title' => 'Super E5 für 1,749 €',
            'body' => "Aral, Hauptstraße 1\nSchwelle (Schnitt − 2,5 ct): 1,755 €",
            'tag' => 'alert-alert-1',
        ], $message);
    }

    public function testAlertsForUserFiltersByOwner(): void
    {
        $this->writeData('alerts.json', [
            ['id' => 'a', 'user_id' => 'user-1'],
            ['id' => 'b', 'user_id' => 'user-2'],
            ['id' => 'c', 'user_id' => 'user-1'],
        ]);

        self::assertSame(['a', 'c'], array_column(alerts_for_user('user-1'), 'id'));
        self::assertSame([], alerts_for_user('user-3'));
    }
}
