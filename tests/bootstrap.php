<?php

declare(strict_types=1);

putenv('TANKRADAR_CONFIG=' . __DIR__ . '/config.php');

require dirname(__DIR__) . '/src/bootstrap.php';

// PHPUnit lädt diese Datei innerhalb einer Methode: Die Konfiguration muss ausdrücklich global werden,
// weil config_value() sie aus $GLOBALS liest.
$GLOBALS['config'] = $config;

require __DIR__ . '/TestCase.php';
