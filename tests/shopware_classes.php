<?php
/**
 * The plugin's Shopware-facing classes against Shopware's real classes (6.7): the payment handler as Shopware's
 * PaymentProcessor calls it, the webhook controller with a real Symfony Request, the routes and services files
 * through Symfony's own loaders, the plugin's bundle paths and its config.xml against Shopware's schema.
 *
 * Runs from tests/run.php when SHOPWARE_AUTOLOAD names a Composer autoloader that has shopware/core and its
 * Symfony packages, e.g. a shop's vendor/autoload.php.
 */

use Psr\Log\AbstractLogger;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Plugin;
use StegoPay\Shopware\Controller\WebhookController;
use StegoPay\Shopware\Core\Client;
use StegoPay\Shopware\Migration\Migration1798700000StegoPayTables;
use StegoPay\Shopware\Payment\CryptoPaymentHandler;
use StegoPay\Shopware\Service\Settings;
use StegoPay\Shopware\Service\StoreFactory;
use StegoPay\Shopware\StegoPayPayments;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

$swSrc = __DIR__ . '/../StegoPayPayments/src/';
spl_autoload_register(function ($class) use ($swSrc) {
    if (strpos($class, 'StegoPay\\Shopware\\') === 0) {
        $f = $swSrc . str_replace('\\', '/', substr($class, strlen('StegoPay\\Shopware\\'))) . '.php';
        if (is_file($f)) {
            require $f;
        }
    }
});

final class SwTestLogger extends AbstractLogger
{
    public $lines = [];
    public function log($level, string|\Stringable $message, array $context = []): void { $this->lines[] = [$level, (string) $message]; }
}

/** Plugin settings as SystemConfigService::get() returns them (booleans for the switches). */
function swConfigWith(object $w, array $o): void
{
    foreach ($o as $k => $v) {
        $w->config->v[Settings::PREFIX . $k] = $v;
    }
}
function swHandlerWorld(): array
{
    $w = swWorld();
    swConfigWith($w, ['liveApiKey' => 'stego_live_x', 'liveWebhookSecret' => SECRET, 'testMode' => false, 'acceptLate' => true]);
    $api = new FakeApi();
    $clients = function ($base, $key) use ($api) { return new Client($base, $key, $api->transport()); };
    $factory = new StoreFactory($w->db, $w->states, $w->orders, $w->transactions, $w->config, $w->logger);
    // the factory's stores use the real clock and network: a fresh cached rate keeps them off the network
    $w->db->executeStatement("REPLACE INTO stegopay_rate (currency, rate, fetched_at) VALUES ('EUR', '1.0597', :t)", ['t' => time()]);
    $handler = new CryptoPaymentHandler($factory, $w->config, $clients);
    return [$w, $api, $handler, $clients, $factory];
}
const RETURN_URL = 'https://shop.example/payment/finalize-transaction?_sw_payment_token=eyJ0';

t('real classes: the handler extends Shopware\'s AbstractPaymentHandler; controller, migration and plugin load', function () {
    eq(is_subclass_of(CryptoPaymentHandler::class, AbstractPaymentHandler::class), true);
    eq(is_subclass_of(StegoPayPayments::class, Plugin::class), true);
    eq(is_subclass_of(Migration1798700000StegoPayTables::class, MigrationStep::class), true);
    eq((new Migration1798700000StegoPayTables())->getCreationTimestamp(), 1798700000);
    eq(class_exists(WebhookController::class), true);
});
t('real classes: pay() redirects to the checkout, with the return URL and a cancel link on it', function () {
    [$w, $api, $handler] = swHandlerWorld();
    $r = $handler->pay(new Request(), new PaymentTransactionStruct(TX, RETURN_URL), Context::createCLIContext(), null);
    eq(get_class($r), RedirectResponse::class);
    eq($r->getTargetUrl(), 'https://stegopay.com/checkout/pay_test1');
    $body = $api->calls[0][2];
    eq([$body['success_url'], $body['cancel_url']], [RETURN_URL, RETURN_URL . '&crypto_checkout=cancelled']);
    eq([$body['metadata']['order_id'], $body['description']], [TX, 'Order #10007']);
});
t('real classes: pay() when the API is down or the plugin isn\'t set up throws Shopware\'s async-interrupted error', function () {
    [$w, $api, $handler] = swHandlerWorld();
    $api->down = true;
    try {
        $handler->pay(new Request(), new PaymentTransactionStruct(TX, RETURN_URL), Context::createCLIContext(), null);
        throw new Exception('did not throw');
    } catch (PaymentException $e) {
        eq($e->getErrorCode(), PaymentException::PAYMENT_ASYNC_PROCESS_INTERRUPTED);
        eq((bool) preg_match('/unavailable right now/', $e->getMessage()), true);
    }
    [$w, $api, $handler] = swHandlerWorld();
    swConfigWith($w, ['liveApiKey' => '']);
    try {
        $handler->pay(new Request(), new PaymentTransactionStruct(TX, RETURN_URL), Context::createCLIContext(), null);
        throw new Exception('did not throw');
    } catch (PaymentException $e) {
        eq($api->creates(), 0);
    }
});
t('real classes: finalize() back from paying does nothing; back through the cancel link cancels unless coins are on the way', function () {
    [$w, $api, $handler] = swHandlerWorld();
    $ctx = Context::createCLIContext();
    $handler->pay(new Request(), new PaymentTransactionStruct(TX, RETURN_URL), $ctx, null);
    $handler->finalize(new Request(['_sw_payment_token' => 'eyJ0']), new PaymentTransactionStruct(TX), $ctx);
    $cancel = new Request(['_sw_payment_token' => 'eyJ0', 'crypto_checkout' => 'cancelled']);
    foreach (['open' => true, 'expired' => true, 'confirming' => false, 'pending' => false, 'paid' => false] as $status => $cancels) {
        $api->payments['pay_test1']['status'] = $status;
        try {
            $handler->finalize($cancel, new PaymentTransactionStruct(TX), $ctx);
            eq($cancels, false, $status);
        } catch (PaymentException $e) {
            eq([$cancels, $e->getErrorCode()], [true, PaymentException::PAYMENT_CUSTOMER_CANCELED_EXTERNAL], $status);
        }
    }
    $api->down = true;   // can't tell: cancel (a payment that still arrives is put up for review)
    try { $handler->finalize($cancel, new PaymentTransactionStruct(TX), $ctx); throw new Exception('did not throw'); }
    catch (PaymentException $e) { eq($e->getErrorCode(), PaymentException::PAYMENT_CUSTOMER_CANCELED_EXTERNAL); }
});
t('real classes: the webhook controller with real requests: 401 unsigned, 200 once paid, repeats change nothing', function () {
    [$w, $api, $handler, $clients, $factory] = swHandlerWorld();
    $handler->pay(new Request(), new PaymentTransactionStruct(TX, RETURN_URL), Context::createCLIContext(), null);
    $c = new WebhookController($factory, $w->config, new SwTestLogger(), $clients);
    $send = function (string $type, ?string $secret = SECRET, int $age = 0) use ($c) {
        $ts = (string) (time() - $age);
        $raw = json_encode(['event_id' => 'evt_1', 'type' => $type, 'created_at' => gmdate('c'), 'data' => ['payment_id' => 'pay_test1']]);
        $req = new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json',
            'HTTP_X_STEGO_TIMESTAMP' => $ts, 'HTTP_X_STEGO_SIGNATURE' => hash_hmac('sha256', $ts . '.' . $raw, (string) $secret)], $raw);
        $r = $c->webhook($req);
        return [$r->getStatusCode(), $r->getContent(), $r->headers->get('Content-Type')];
    };
    eq($send('payment.paid', 'whsec_wrong'), [401, 'bad signature', 'text/plain; charset=utf-8']);
    eq($send('payment.paid', SECRET, 400)[0], 401);
    eq($send('payment.paid'), [200, 'noted', 'text/plain; charset=utf-8']);   // still open at the API
    eq(swState($w), 'open');
    $api->payments['pay_test1']['status'] = 'paid';
    eq($send('payment.paid')[1], 'ok');
    eq($send('payment.paid')[1], 'already recorded');
    eq([swState($w), count($w->states->calls)], ['paid', 1]);
    $w->db->dead = true;
    eq($send('payment.paid')[0], 500);
});
t('real classes: a webhook signed with the test secret is handled with the test key, whatever the test-mode switch says', function () {
    [$w, $api, $handler, $clients, $factory] = swHandlerWorld();
    swConfigWith($w, ['testApiKey' => 'stego_test_x', 'testWebhookSecret' => 'whsec_test']);
    $handler->pay(new Request(), new PaymentTransactionStruct(TX, RETURN_URL), Context::createCLIContext(), null);
    $api->payments['pay_test1']['status'] = 'paid';
    $keys = [];
    $c = new WebhookController($factory, $w->config, new SwTestLogger(), function ($base, $key) use ($clients, &$keys) { $keys[] = $key; return $clients($base, $key); });
    $ts = (string) time();
    $raw = json_encode(['type' => 'payment.paid', 'data' => ['payment_id' => 'pay_test1']]);
    $r = $c->webhook(new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST', 'HTTP_X_STEGO_TIMESTAMP' => $ts,
        'HTTP_X_STEGO_SIGNATURE' => hash_hmac('sha256', $ts . '.' . $raw, 'whsec_test')], $raw));
    eq([$r->getStatusCode(), $r->getContent(), $keys], [200, 'ok', ['stego_test_x']]);
});
t('real loaders: routes.php gives POST /api/stegopay/webhook, API scope, no login', function () {
    $locator = new Symfony\Component\Config\FileLocator();
    $attr = new class extends Symfony\Component\Routing\Loader\AttributeClassLoader {
        protected function configureRoute(Symfony\Component\Routing\Route $route, ReflectionClass $class, ReflectionMethod $method, object $attr): void
        {
            $route->setDefault('_controller', $class->getName() . '::' . $method->getName());
        }
    };
    $resolver = new Symfony\Component\Config\Loader\LoaderResolver([
        new Symfony\Component\Routing\Loader\PhpFileLoader($locator),
        new Symfony\Component\Routing\Loader\AttributeFileLoader($locator, $attr),
    ]);
    $routes = (new Symfony\Component\Config\Loader\DelegatingLoader($resolver))->load(__DIR__ . '/../StegoPayPayments/src/Resources/config/routes.php');
    $r = $routes->get('api.stegopay.webhook');
    eq([$r->getPath(), $r->getMethods(), $r->getDefault('_routeScope'), $r->getDefault('auth_required'), $r->getDefault('_controller')],
       ['/api/stegopay/webhook', ['POST'], ['api'], false, WebhookController::class . '::webhook']);
    eq(count($routes), 1);
});
t('real loaders: services.php registers the handler under its class name with Shopware\'s payment tag', function () {
    $c = new Symfony\Component\DependencyInjection\ContainerBuilder();
    (new Symfony\Component\DependencyInjection\Loader\PhpFileLoader($c, new Symfony\Component\Config\FileLocator()))
        ->load(__DIR__ . '/../StegoPayPayments/src/Resources/config/services.php');
    eq(array_keys($c->findTaggedServiceIds('shopware.payment.method')), [CryptoPaymentHandler::class]);
    eq($c->getDefinition(WebhookController::class)->isPublic(), true);
    eq(array_keys($c->getDefinition(WebhookController::class)->getTags()), ['controller.service_arguments']);
    eq(array_map('strval', $c->getDefinition(StoreFactory::class)->getArguments()),
       ['Doctrine\DBAL\Connection', 'Shopware\Core\System\StateMachine\StateMachineRegistry', 'order.repository', 'order_transaction.repository',
        'Shopware\Core\System\SystemConfig\SystemConfigService', 'logger']);
});
t('real classes: the plugin bundle finds its config and migrations; composer.json names it', function () {
    $p = new StegoPayPayments(true, realpath(__DIR__ . '/../StegoPayPayments'));
    eq([$p->getName(), $p->getMigrationNamespace()], ['StegoPayPayments', 'StegoPay\Shopware\Migration']);
    eq(is_dir($p->getMigrationPath()), true);
    foreach (['services.php', 'routes.php', 'config.xml'] as $f) {
        eq(is_file($p->getPath() . '/Resources/config/' . $f), true, $f);
    }
    $composer = json_decode(file_get_contents(__DIR__ . '/../StegoPayPayments/composer.json'), true);
    eq([$composer['type'], $composer['extra']['shopware-plugin-class']], ['shopware-platform-plugin', StegoPayPayments::class]);
});
t('real schema: config.xml validates against Shopware\'s config.xsd', function () {
    $core = dirname((new ReflectionClass(Context::class))->getFileName(), 2);
    $doc = new DOMDocument();
    $doc->load(__DIR__ . '/../StegoPayPayments/src/Resources/config/config.xml');
    eq($doc->schemaValidate($core . '/System/SystemConfig/Schema/config.xsd'), true);
});
