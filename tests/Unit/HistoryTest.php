<?php

declare(strict_types=1);

namespace Tankradar\Tests\Unit;

use Tankradar\Tests\TestCase;

final class HistoryTest extends TestCase
{
    private const STATION = 'station-1';

    private static function entry(int $time, ?float $e5, ?float $e10 = null, ?float $diesel = null): array
    {
        return ['t' => $time, 'e5' => $e5, 'e10' => $e10, 'diesel' => $diesel];
    }

    public function testHistoryPathRejectsInvalidStationIds(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        history_path('../users');
    }

    public function testHistorySinceKeepsLastEntryBeforeStart(): void
    {
        $entries = [self::entry(100, 1.8), self::entry(200, 1.7), self::entry(300, 1.6)];

        self::assertSame([200, 300], array_column(history_since($entries, 250), 't'));
        self::assertSame([100, 200, 300], array_column(history_since($entries, 50), 't'));
        self::assertSame([300], array_column(history_since($entries, 400), 't'));
        // Auch bei einem Eintrag genau am Start bleibt der davor erhalten; history_stats schneidet ihn ab.
        self::assertSame([100, 200, 300], array_column(history_since($entries, 200), 't'));
        self::assertSame([], history_since([], 100));
    }

    public function testHistoryStatsIsTimeWeighted(): void
    {
        // 1 Stunde 1,80 €, dann 3 Stunden 1,60 € → Schnitt 1,65 €.
        $entries = [self::entry(0, 1.80), self::entry(3600, 1.60)];

        $stats = history_stats($entries, 'e5', 0, 4 * 3600);

        self::assertSame(['min' => 1.60, 'max' => 1.80, 'avg' => 1.65, 'covered' => 4 * 3600], $stats);
    }

    public function testHistoryStatsCountsPriceValidAtWindowStart(): void
    {
        $entries = [self::entry(-1000, 2.00), self::entry(1000, 1.00)];

        $stats = history_stats($entries, 'e5', 0, 2000);

        self::assertSame(1.5, $stats['avg'] ?? null);
        self::assertSame(2000, $stats['covered'] ?? null);
    }

    public function testHistoryStatsSkipsUnknownPrices(): void
    {
        $entries = [self::entry(0, 1.80, null, null), self::entry(3600, 1.70, null, 1.65)];

        self::assertNull(history_stats($entries, 'e10', 0, 7200));
        self::assertSame(['min' => 1.65, 'max' => 1.65, 'avg' => 1.65, 'covered' => 3600], history_stats($entries, 'diesel', 0, 7200));
        self::assertNull(history_stats([], 'e5', 0, 7200));
    }

    public function testHistoryPriceAtReturnsPriceValidAtTime(): void
    {
        $entries = [self::entry(100, 1.80), self::entry(200, null), self::entry(300, 1.70)];

        self::assertNull(history_price_at($entries, 'e5', 50), 'vor der ersten Aufzeichnung');
        self::assertSame(1.80, history_price_at($entries, 'e5', 100));
        self::assertSame(1.80, history_price_at($entries, 'e5', 199));
        self::assertNull(history_price_at($entries, 'e5', 250), 'Preis zwischenzeitlich unbekannt');
        self::assertSame(1.70, history_price_at($entries, 'e5', 1000));
    }

    public function testHistorySameTimeComparesWithEarlierDaysAtSameClockTime(): void
    {
        $now = mktime(14, 0, 0, 6, 15, 2026);
        $entries = [];
        // Tag -7 bis -1 jeweils von 13:00 bis 15:00 ein Tagespreis, sonst 2,00 €.
        foreach ([7 => 1.70, 6 => 1.72, 5 => 1.74, 4 => 1.76, 3 => 1.78, 2 => 1.80, 1 => 1.82] as $day => $price) {
            $entries[] = self::entry(mktime(13, 0, 0, 6, 15 - $day, 2026), $price);
            $entries[] = self::entry(mktime(15, 0, 0, 6, 15 - $day, 2026), 2.00);
        }

        self::assertSame(['yesterday' => 1.82, 'avg' => 1.76, 'days' => 7], history_same_time($entries, 'e5', $now));
        self::assertSame(['yesterday' => 1.82, 'avg' => 1.81, 'days' => 2], history_same_time(array_slice($entries, 10), 'e5', $now), 'nur zwei Tage aufgezeichnet');
        self::assertSame(['yesterday' => null, 'avg' => null, 'days' => 0], history_same_time($entries, 'e10', $now));
    }

    public function testHistorySameTimeKeepsClockTimeAcrossDaylightSavingChange(): void
    {
        // In der Nacht zum 29.03.2026 beginnt die Sommerzeit: der Vortag hat nur 23 Stunden.
        $now = mktime(12, 0, 0, 3, 29, 2026);
        $entries = [self::entry(mktime(11, 30, 0, 3, 28, 2026), 1.70), self::entry(mktime(12, 30, 0, 3, 28, 2026), 1.90)];

        self::assertSame(1.70, history_same_time($entries, 'e5', $now)['yesterday'], '12:00 Uhr am Vortag, nicht 11:00 Uhr');
    }

    public function testHistoryAppendWritesOnlyChanges(): void
    {
        self::assertTrue(history_append(self::STATION, ['e5' => 1.799, 'e10' => 1.739, 'diesel' => 1.659], 1000));
        self::assertFalse(history_append(self::STATION, ['e5' => 1.799, 'e10' => 1.739, 'diesel' => 1.659], 2000), 'unveränderte Preise');
        self::assertFalse(history_append(self::STATION, ['status' => 'closed'], 2500), 'keine Preise');
        self::assertTrue(history_append(self::STATION, ['e5' => 1.789, 'e10' => 1.739, 'diesel' => 1.659], 3000));

        self::assertSame(
            [self::entry(1000, 1.799, 1.739, 1.659), self::entry(3000, 1.789, 1.739, 1.659)],
            history_entries(self::STATION),
        );
    }

    public function testHistoryEntriesIgnoresBrokenLinesAndNormalizesPrices(): void
    {
        mkdir(data_path('history'));
        file_put_contents(history_path(self::STATION), implode("\n", [
            '{"t":100,"e5":1.7999,"e10":0,"diesel":"1.5"}',
            'kaputt',
            '{"e5":1.5}',
            '',
            '{"t":200,"e5":null}',
        ]));

        self::assertSame(
            [self::entry(100, 1.8, null, 1.5), self::entry(200, null)],
            history_entries(self::STATION),
        );
        self::assertSame([], history_entries('unknown-station'));
    }

    public function testHistoryPruneKeepsPriceValidAtCutoff(): void
    {
        foreach ([100 => 1.9, 200 => 1.8, 300 => 1.7, 400 => 1.6] as $time => $price) {
            history_append(self::STATION, ['e5' => $price], $time);
        }

        history_prune(self::STATION, 250);

        self::assertSame([200, 300, 400], array_column(history_entries(self::STATION), 't'));
    }
}
