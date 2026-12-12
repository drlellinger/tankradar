<?php

declare(strict_types=1);

namespace Tankradar\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Tankradar\Tests\TestCase;

final class BootstrapTest extends TestCase
{
    public function testConfigValueFallsBackToDefaultForMissingAndEmptyValues(): void
    {
        $this->setConfig('empty_value', '');

        self::assertSame('Tankradar', config_value('app_name'));
        self::assertSame('standard', config_value('does_not_exist', 'standard'));
        self::assertSame('standard', config_value('empty_value', 'standard'));
        self::assertNull(config_value('does_not_exist'));
    }

    public function testDataPathUsesConfiguredDirectory(): void
    {
        self::assertSame($this->dataDir . '/users.json', data_path('users.json'));
    }

    public function testJsonFileReadReturnsFallbackForMissingOrBrokenFiles(): void
    {
        self::assertSame(['fallback'], json_file_read(data_path('missing.json'), ['fallback']));

        file_put_contents(data_path('broken.json'), '{kein json');
        self::assertSame([], json_file_read(data_path('broken.json'), []));
    }

    public function testJsonFileUpdateCreatesDirectoriesAndPersistsChanges(): void
    {
        $result = json_file_update(data_path('nested/dir/file.json'), ['count' => 0], static function (array &$data): int {
            $data['count']++;

            return $data['count'];
        });

        self::assertSame(1, $result);
        self::assertSame(['count' => 1], json_file_read(data_path('nested/dir/file.json'), null));

        json_file_update(data_path('nested/dir/file.json'), [], static function (array &$data): void {
            $data['count'] += 41;
        });
        self::assertSame(['count' => 42], json_file_read(data_path('nested/dir/file.json'), null));
    }

    public function testJsonFileWriteReplacesContentAndKeepsUnicode(): void
    {
        json_file_write(data_path('file.json'), ['old' => true]);
        json_file_write(data_path('file.json'), ['name' => 'Tankstelle Müller']);

        self::assertSame(['name' => 'Tankstelle Müller'], json_file_read(data_path('file.json'), null));
        self::assertStringContainsString('Müller', (string) file_get_contents(data_path('file.json')));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function stationIds(): iterable
    {
        yield 'UUID' => ['51d4b55e-a095-1aa0-e100-80009459e03a', true];
        yield 'Unterstrich' => ['station_1', true];
        yield 'leer' => ['', false];
        yield 'Pfad' => ['../users', false];
        yield 'Schrägstrich' => ['a/b', false];
        yield 'Leerzeichen' => ['a b', false];
        yield 'zu lang' => [str_repeat('a', 65), false];
        yield 'maximale Länge' => [str_repeat('a', 64), true];
    }

    #[DataProvider('stationIds')]
    public function testValidStationId(string $stationId, bool $expected): void
    {
        self::assertSame($expected, valid_station_id($stationId));
    }

    public function testFormatPriceUsesGermanNotation(): void
    {
        self::assertSame('1,659 €', format_price(1.659));
        self::assertSame('2,000 €', format_price(2.0));
    }

    /** @return iterable<string, array{mixed, ?float}> */
    public static function prices(): iterable
    {
        yield 'Zahl' => [1.659, 1.659];
        yield 'gerundet' => [1.6589, 1.659];
        yield 'Zeichenkette' => ['1.799', 1.799];
        yield 'null' => [null, null];
        yield 'false (Tankerkönig: Sorte nicht verfügbar)' => [false, null];
        yield 'Null-Preis' => [0, null];
        yield 'negativ' => [-1.5, null];
        yield 'Text' => ['abc', null];
    }

    #[DataProvider('prices')]
    public function testNormalizePrice(mixed $value, ?float $expected): void
    {
        self::assertSame($expected, normalize_price($value));
    }

    public function testAssetUrlAddsVersionToLocalFilesOnly(): void
    {
        self::assertMatchesRegularExpression('/^assets\/icon-192\.png\?v=\d+$/', asset_url('assets/icon-192.png'));
        self::assertSame('https://cdn.example.org/logo.png?a=1&amp;b=2', asset_url('https://cdn.example.org/logo.png?a=1&b=2'));
        self::assertSame('assets/does-not-exist.png', asset_url('assets/does-not-exist.png'));
    }

    public function testIconLinksDetectImageType(): void
    {
        $this->setConfig('favicon', 'https://example.org/favicon.svg');

        $html = icon_links();

        self::assertStringContainsString('rel="icon" href="https://example.org/favicon.svg" type="image/svg+xml"', $html);
        self::assertStringContainsString('rel="apple-touch-icon" href="assets/icon-180.png?v=', $html);
    }

    public function testUserFindAndUpdate(): void
    {
        $user = $this->createUser(['id' => 'user-1', 'username' => 'anna']);

        self::assertSame('anna', user_find('user-1')['username'] ?? null);
        self::assertNull(user_find('unknown'));

        $result = user_update('user-1', static function (array &$stored): string {
            $stored['home'] = ['latitude' => 52.5, 'longitude' => 13.4];

            return 'ok';
        });
        self::assertSame('ok', $result);
        self::assertSame(['latitude' => 52.5, 'longitude' => 13.4], user_find($user['id'])['home'] ?? null);
    }

    public function testUserUpdateThrowsForUnknownUser(): void
    {
        $this->expectException(\RuntimeException::class);
        user_update('unknown', static function (array &$user): void {
        });
    }
}
