<?php declare(strict_types=1);

namespace StegoPay\Shopware\Payment;

use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use StegoPay\Shopware\Controller\ReturnController;
use StegoPay\Shopware\Core\ApiError;
use StegoPay\Shopware\Core\Client;
use StegoPay\Shopware\Core\Logic;
use StegoPay\Shopware\Service\Settings;
use StegoPay\Shopware\Service\StoreFactory;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The "Cryptocurrency" payment method. pay() sends the buyer to the hosted checkout; the order transaction stays
 * open until StegoPay's signed webhook marks it paid (WebhookController). finalize() runs when the buyer comes back:
 * coming back through the cancel link cancels the transaction (unless coins are already on the way), so Shopware
 * shows the "change payment method" page.
 */
class CryptoPaymentHandler extends AbstractPaymentHandler
{
    /** query parameter on the cancel link (the buyer sees it in the address bar, so it names no company) */
    public const CANCEL_PARAM = 'crypto_checkout';

    /** @var StoreFactory */
    private $stores;
    /** @var SystemConfigService */
    private $config;
    /** @var callable fn(string $apiBase, string $key): Client */
    private $clients;

    /** @param SystemConfigService $config */
    public function __construct(StoreFactory $stores, $config, ?callable $clients = null)
    {
        $this->stores = $stores;
        $this->config = $config;
        $this->clients = $clients ?: static function (string $base, string $key): Client {
            return new Client($base, $key);
        };
    }

    public function supports(PaymentHandlerType $type, string $paymentMethodId, Context $context): bool
    {
        return false;   // no refunds or recurring payments through Shopware
    }

    public function pay(Request $request, PaymentTransactionStruct $transaction, Context $context, ?Struct $validateStruct): ?RedirectResponse
    {
        $id = $transaction->getOrderTransactionId();
        $return = (string) $transaction->getReturnUrl();
        $s = Logic::settings(Settings::options($this->config));
        $store = $this->stores->create($context);
        try {
            $back = self::shortReturn($return, $id);
            if ($back !== $return) {
                $store->saveReturn($id, $return);
            }
            $url = Logic::startPayment($id, [
                'success' => $back,
                'cancel' => $back . (strpos($back, '?') === false ? '?' : '&') . self::CANCEL_PARAM . '=cancelled',
            ], $s, ($this->clients)($s['api'], $s['key']), $store, time());
        } catch (\RuntimeException $e) {
            throw PaymentException::asyncProcessInterrupted($id, $e->getMessage());
        }
        return new RedirectResponse($url);
    }

    /**
     * Shopware's return link carries a signed token, longer than the 500 characters the API takes. The API gets a
     * short link on the same shop instead (ReturnController), which forwards to the saved one. A return link of
     * another shape is used as it is.
     */
    public static function shortReturn(string $return, string $transactionId): string
    {
        $base = strstr($return, '/payment/finalize-transaction', true);
        if ($base === false || !preg_match('#^https?://[^/?\#]+(/[^?\#]*)?$#', $base)) {
            return $return;
        }
        return $base . ReturnController::PATH . $transactionId;
    }

    public function finalize(Request $request, PaymentTransactionStruct $transaction, Context $context): void
    {
        if ($request->query->get(self::CANCEL_PARAM) !== 'cancelled') {
            return;   // back from paying: the webhook marks it paid
        }
        $id = $transaction->getOrderTransactionId();
        $last = $this->stores->create($context)->lastPayment($id);
        if ($last !== null) {
            $s = Logic::settings(Settings::options($this->config));
            try {
                $p = ($this->clients)($s['api'], $s['key'])->getPayment((string) $last['payment_id']);
                if (!in_array($p['status'] ?? '', ['open', 'expired'], true)) {
                    return;   // coins seen or paid: don't cancel, the webhook decides
                }
            } catch (ApiError $e) {
                // can't tell: cancel; a payment that still arrives puts the order up for review
            }
        }
        throw PaymentException::customerCanceled($id, 'The buyer went back from the crypto checkout.');
    }
}
