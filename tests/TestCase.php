<?php

declare(strict_types=1);

namespace Tankradar\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Basis für alle Tests: eigenes, leeres Datenverzeichnis pro Test und eine Konfiguration,
 * die nach jedem Test wiederhergestellt wird.
 */
abstract class TestCase extends BaseTestCase
{
    protected string $dataDir;

    private array $configBackup;

    /** Einmal berechnet: password_hash() ist mit bcrypt absichtlich langsam. */
    private static ?string $passwordHash = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configBackup = $GLOBALS['config'];
        $this->dataDir = sys_get_temp_dir() . '/tankradar-test-' . bin2hex(random_bytes(6));
        mkdir($this->dataDir, 0700, true);
        $GLOBALS['config']['data_dir'] = $this->dataDir;
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    }

    protected function tearDown(): void
    {
        $GLOBALS['config'] = $this->configBackup;
        $_SESSION = [];
        $this->removeDirectory($this->dataDir);
        parent::tearDown();
    }

    protected function setConfig(string $key, mixed $value): void
    {
        $GLOBALS['config'][$key] = $value;
    }

    protected function writeData(string $file, mixed $value): void
    {
        json_file_write(data_path($file), $value);
    }

    protected function readData(string $file): mixed
    {
        return json_file_read(data_path($file), null);
    }

    /** Legt einen Benutzer an und gibt ihn zurück. */
    protected function createUser(array $overrides = []): array
    {
        $user = $overrides + [
            'id' => 'user-' . bin2hex(random_bytes(4)),
            'username' => 'tester' . bin2hex(random_bytes(2)),
            'password_hash' => self::$passwordHash ??= password_hash('geheimes-passwort', PASSWORD_DEFAULT),
            'favorites' => [],
            'home' => null,
        ];
        json_file_update(data_path('users.json'), [], static function (array &$users) use ($user): void {
            $users[] = $user;
        });

        return $user;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
