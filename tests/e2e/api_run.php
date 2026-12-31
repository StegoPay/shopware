<?php
/**
 * The plugin's payment handler and webhook controller, with Shopware's real classes but the shop's database
 * stood in by SQLite (tests/adapter_tests.php), against the real StegoPay API in test mode.
 *
 * Usage: SHOPWARE_AUTOLOAD=<vendor/autoload.php with shopware/core 6.7> STEGOPAY_TEST_KEY=... STEGOPAY_TEST_WEBHOOK_SECRET=... \
 *        php tests/e2e/api_run.php
 * Keys are read from the environment and never printed. Moves no coins: the payment is marked paid with the test API.
 */

error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });

$key = (string) getenv('STEGOPAY_TEST_KEY');
$secret = (string) getenv('STEGOPAY_TEST_WEBHOOK_SECRET');
if ($key === '' || $secret === '' || !getenv('SHOPWARE_AUTOLOAD')) {
    fwrite(STDERR, "set SHOPWARE_AUTOLOAD, STEGOPAY_TEST_KEY and STEGOPAY_TEST_WEBHOOK_SECRET\n");
    exit(2);
}
require getenv('SHOPWARE_AUTOLOAD');
$src = __DIR__ . '/../../StegoPayPayments/src/';
foreach (['Core/Money', 'Core/Client', 'Core/Store', 'Core/Logic', 'ShopwareStore'] as $f) {
    require $src . $f . '.php';
}
// the unit suites, for their stand-ins; their own results are tests/run.php's business
ob_start();
require __DIR__ . '/../core_tests.php';
require __DIR__ . '/../adapter_tests.php';
require __DIR__ . '/../shopware_classes.php';
ob_end_clean();
if ($fail) {
    echo "unit tests fail: run php tests/run.php first\n";
    exit(1);
}
$pass = 0;

use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Context;
use StegoPay\Shopware\Controller\WebhookController;
use StegoPay\Shopware\Core\Client;
use StegoPay\Shopware\Payment\CryptoPaymentHandler;
use StegoPay\Shopware\Service\StoreFactory;
use Symfony\Component\HttpFoundation\Request;

$w = swWorld();
swConfigWith($w, ['liveApiKey' => '', 'liveWebhookSecret' => '', 'testMode' => true, 'testApiKey' => $key, 'testWebhookSecret' => $secret, 'acceptLate' => true]);
$factory = new StoreFactory($w->db, $w->states, $w->orders, $w->transactions, $w->config, $w->logger);
$handler = new CryptoPaymentHandler($factory, $w->config);
$controller = new WebhookController($factory, $w->config, new SwTestLogger());
$api = new Client('https://api.stegopay.com', $key);
$ctx = Context::createCLIContext();
$return = 'https://shop.example/payment/finalize-transaction?_sw_payment_token=e2e';
$pid = null;

function send(WebhookController $c, string $type, string $pid, string $secret, int $age = 0): array
{
    $ts = (string) (time() - $age);
    $raw = json_encode(['event_id' => 'evt_' . bin2hex(random_bytes(6)), 'type' => $type, 'created_at' => gmdate('c'), 'data' => ['payment_id' => $pid]]);
    $r = $c->webhook(new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST', 'HTTP_X_STEGO_TIMESTAMP' => $ts,
        'HTTP_X_STEGO_SIGNATURE' => hash_hmac('sha256', $ts . '.' . $raw, $secret)], $raw));
    return [$r->getStatusCode(), $r->getContent()];
}

t('pay(): a payment on the test API for the order transaction, and the buyer sent to it', function () use ($handler, $ctx, $return, $api, $w, &$pid) {
    $r = $handler->pay(new Request(), new PaymentTransactionStruct(TX, $return), $ctx, null);
    preg_match('#/checkout/(pay_[A-Za-z0-9_-]+)$#', $r->getTargetUrl(), $m);
    $pid = $m[1] ?? null;
    eq(is_string($pid), true, 'redirect ' . $r->getTargetUrl());
    $p = $api->getPayment($pid);
    $rate = $w->db->fetchOne("SELECT rate FROM stegopay_rate WHERE currency = 'EUR'");
    echo "     payment $pid: {$p['amount_usd']} USD for 52.00 EUR at the ECB rate $rate, status {$p['status']}\n";
    eq($p['amount_usd'], StegoPay\Shopware\Core\Money::toUsd('52.00', (string) $rate));
    eq($p['metadata'], ['amount' => '52.00', 'currency' => 'EUR', 'order_id' => TX, 'order_key' => $w->st->orderKey(TX)]);
    eq([$p['description'], $p['status'], $p['success_url'], $p['cancel_url']], ['Order #10007', 'open', $return, $return . '&crypto_checkout=cancelled']);
});
t('pay() again (buyer pressed back and tried again): the same checkout', function () use ($handler, $ctx, $return, &$pid) {
    $r = $handler->pay(new Request(), new PaymentTransactionStruct(TX, $return), $ctx, null);
    eq($r->getTargetUrl(), 'https://stegopay.com/checkout/' . $pid);
});
t('webhooks: bad signature and stale timestamp get 401; "paid" while still open changes nothing', function () use ($controller, $secret, $w, &$pid) {
    eq(send($controller, 'payment.paid', $pid, 'not-the-secret'), [401, 'bad signature']);
    eq(send($controller, 'payment.paid', $pid, $secret, 400), [401, 'bad signature']);
    eq(send($controller, 'payment.paid', $pid, $secret), [200, 'noted']);
    eq([swState($w), $w->states->calls], ['open', []]);
});
t('marked paid with the test API: the paid webhook marks the transaction paid once, payment id on it; repeats change nothing', function () use ($controller, $secret, $key, $api, $w, &$pid) {
    $ch = curl_init('https://api.stegopay.com/v1/test/payments/' . $pid . '/pay');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key], CURLOPT_TIMEOUT => 30]);
    $out = json_decode((string) curl_exec($ch), true);
    eq($out['status'] ?? null, 'paid', 'test pay');
    eq($api->getPayment($pid)['status'], 'paid');
    eq(send($controller, 'payment.paid', $pid, $secret), [200, 'ok']);
    eq(send($controller, 'payment.paid', $pid, $secret), [200, 'already recorded']);
    eq(send($controller, 'payment.paid_late', $pid, $secret), [200, 'already recorded']);
    eq([swState($w), count($w->states->calls), swFields($w, 'order_transaction', TX)], ['paid', 1, ['stegopay_payment_id' => $pid]]);
    echo '     state history note: ', $w->states->calls[0][2], "\n";
});
t('the buyer then comes back through the cancel link: nothing is cancelled (the payment went through)', function () use ($handler, $ctx) {
    $handler->finalize(new Request(['crypto_checkout' => 'cancelled']), new PaymentTransactionStruct(TX), $ctx);
    eq(true, true);
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
