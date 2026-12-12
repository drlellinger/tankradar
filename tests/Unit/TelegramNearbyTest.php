<?php

declare(strict_types=1);

namespace Tankradar\Tests\Unit;

use Tankradar\Tests\TestCase;

/**
 * Die Standortsuche wird über den Cache von tankerkoenig_nearby() mit Testdaten versorgt,
 * so dass kein Test Tankerkönig abfragt.
 */
final class TelegramNearbyTest extends TestCase
{
    private const LAT = 52.52;
    private const LNG = 13.405;

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time();
    }

    private function cacheNearby(int $radius, array $stations): void
    {
        $this->writeData('cache/nearby-' . sha1(sprintf('%.3f:%.3f:%d', self::LAT, self::LNG, $radius)) . '.json', $stations);
    }

    private static function station(string $id, float $dist, ?float $e5, ?float $e10 = null, ?float $diesel = null, bool $open = true): array
    {
        return ['id' => $id, 'name' => 'Station ' . $id, 'lat' => 52.5, 'lng' => 13.4, 'dist' => $dist, 'isOpen' => $open, 'e5' => $e5 ?? false, 'e10' => $e10 ?? false, 'diesel' => $diesel ?? false];
    }

    public function testMessageLocationAcceptsLocationAndVenue(): void
    {
        self::assertSame([52.52, 13.405], telegram_message_location(['location' => ['latitude' => 52.52, 'longitude' => 13.405]]));
        self::assertSame([48.1, 11.5], telegram_message_location(['venue' => ['location' => ['latitude' => '48.1', 'longitude' => '11.5']]]));
    }

    public function testMessageLocationRejectsInvalidCoordinates(): void
    {
        self::assertNull(telegram_message_location(['text' => '/start']));
        self::assertNull(telegram_message_location(['location' => ['latitude' => 91, 'longitude' => 13]]));
        self::assertNull(telegram_message_location(['location' => ['latitude' => 52, 'longitude' => -181]]));
        self::assertNull(telegram_message_location(['location' => ['latitude' => 'Berlin', 'longitude' => 13]]));
        self::assertNull(telegram_message_location(['location' => 'Berlin']));
    }

    public function testCheapestOpenStationsForChosenFuel(): void
    {
        $this->writeData('stations-cache.json', [
            'cheap' => ['name' => 'Freie Tankstelle', 'brand' => '', 'street' => 'Hauptstr. 1', 'place' => '10115 Berlin'],
            'mid' => ['name' => 'Station', 'brand' => 'Aral', 'street' => '', 'place' => '10115 Berlin'],
        ]);
        $this->cacheNearby(5, [
            self::station('mid', 1.2, 1.80, null, 1.70),
            self::station('far', 4.5, 1.70, null, 1.70),
            self::station('cheap', 3.1, 1.90, null, 1.60),
            self::station('closed', 0.5, 1.50, null, 1.50, false),
            self::station('no-diesel', 0.7, 1.50),
        ]);

        [$header, $blocks] = telegram_nearby_message(['summary_fuel' => 'diesel', 'favorites' => ['far']], self::LAT, self::LNG, $this->now);

        self::assertStringStartsWith('<b>Günstigstes Diesel in deiner Nähe</b>', $header);
        self::assertStringContainsString('Umkreis 5 km', $header);
        self::assertCount(3, $blocks, 'geschlossene und Tankstellen ohne Diesel fehlen');
        self::assertStringStartsWith("1. <b>Freie Tankstelle, Hauptstr. 1</b>\n<b>1,600 €</b>\n3,1 km", $blocks[0]);
        self::assertStringStartsWith('2. <b>Aral, 10115 Berlin</b>', $blocks[1], 'gleicher Preis: die nähere zuerst');
        self::assertStringStartsWith('3. <b>Tankstelle far</b> ★', $blocks[2], 'Favorit markiert');
        self::assertStringContainsString('<a href="https://www.google.com/maps/dir/?api=1&amp;destination=52.5%2C13.4">Route</a>', $blocks[0]);
    }

    public function testWithoutFuelSettingAllPricesAreShownAndSortedByE5(): void
    {
        $this->cacheNearby(5, [
            self::station('a', 1.0, 1.85, 1.79, 1.69),
            self::station('b', 2.0, 1.75, null, 1.72),
            self::station('c', 3.0, 1.80, 1.74, null),
        ]);

        [$header, $blocks] = telegram_nearby_message([], self::LAT, self::LNG, $this->now);

        self::assertStringStartsWith('<b>Günstigstes Super E5 in deiner Nähe</b>', $header);
        self::assertCount(4, $blocks);
        self::assertStringContainsString("Super E5 <b>1,750 €</b> · Diesel 1,720 €\n", $blocks[0]);
        self::assertStringContainsString('Super E5 <b>1,800 €</b> · Super E10 1,740 €', $blocks[1]);
        self::assertStringContainsString('Tipp:', $blocks[3]);
    }

    public function testRadiusGrowsWhenTooFewStationsAreOpen(): void
    {
        $this->cacheNearby(5, [self::station('a', 1.0, 1.85)]);
        $this->cacheNearby(10, [self::station('a', 1.0, 1.85), self::station('b', 7.0, 1.75), self::station('c', 9.0, 1.80)]);

        [$header, $blocks] = telegram_nearby_message(['summary_fuel' => 'e5'], self::LAT, self::LNG, $this->now);

        self::assertStringContainsString('Umkreis 10 km', $header);
        self::assertCount(3, $blocks);
    }

    public function testAtMostFiveStations(): void
    {
        $stations = [];
        for ($i = 1; $i <= 8; $i++) {
            $stations[] = self::station('s' . $i, $i, 1.70 + $i / 100);
        }
        $this->cacheNearby(5, $stations);

        [, $blocks] = telegram_nearby_message(['summary_fuel' => 'e5'], self::LAT, self::LNG, $this->now);

        self::assertCount(5, $blocks);
        self::assertStringStartsWith('5. <b>Tankstelle s5</b>', $blocks[4]);
    }

    public function testNoOpenStationAnywhere(): void
    {
        foreach (TELEGRAM_NEARBY_RADII as $radius) {
            $this->cacheNearby($radius, [self::station('closed', 1.0, 1.70, null, null, false)]);
        }

        [$header, $blocks] = telegram_nearby_message(['summary_fuel' => 'e10'], self::LAT, self::LNG, $this->now);

        self::assertSame('<b>Günstigstes Super E10 in deiner Nähe</b>', $header);
        self::assertSame(['Im Umkreis von 25 km hat gerade keine geöffnete Tankstelle einen Preis für Super E10. Tankerkönig kennt nur Tankstellen in Deutschland.'], $blocks);
    }

    public function testExpiredCacheFilesAreDeleted(): void
    {
        $this->cacheNearby(5, [self::station('a', 1.0, 1.70), self::station('b', 1.0, 1.70), self::station('c', 1.0, 1.70)]);
        $old = data_path('cache/nearby-old.json');
        file_put_contents($old, '[]');
        touch($old, $this->now - TELEGRAM_NEARBY_CACHE_TTL - 1);

        tankerkoenig_nearby(self::LAT, self::LNG, 5, $this->now);

        self::assertFileDoesNotExist($old);
    }
}
