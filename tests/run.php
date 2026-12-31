<?php
/**
 * Tests without Shopware: the shared logic against fakes, then the Shopware adapter against stand-ins for DBAL
 * (in-memory SQLite), the state machine, repositories, system config and logger. Run: php tests/run.php
 */

error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });

$src = __DIR__ . '/../StegoPayPayments/src/';
foreach (['Core/Money', 'Core/Client', 'Core/Store', 'Core/Logic', 'ShopwareStore'] as $f) {
    require $src . $f . '.php';
}

// With SHOPWARE_AUTOLOAD (a Composer autoloader with shopware/core 6.7 and its Symfony packages), also the
// Shopware-facing classes against Shopware's own.
$shopware = getenv('SHOPWARE_AUTOLOAD');
if ($shopware) {
    require $shopware;
}

require __DIR__ . '/core_tests.php';
require __DIR__ . '/adapter_tests.php';
if ($shopware) {
    require __DIR__ . '/shopware_classes.php';
} else {
    echo "(Shopware class checks skipped: set SHOPWARE_AUTOLOAD to run them)\n";
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
