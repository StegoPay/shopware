<?php declare(strict_types=1);

namespace StegoPay\Shopware\Controller;

use Shopware\Core\Framework\Context;
use StegoPay\Shopware\Payment\CryptoPaymentHandler;
use StegoPay\Shopware\Service\StoreFactory;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The buyer's way back from the hosted checkout: GET https://<shop>/api/crypto-checkout/return/<transaction id>.
 * Forwards to the return link Shopware made for that transaction (saved by the payment handler), keeping the
 * cancel flag. It only ever forwards to a link the shop saved itself. The path names no company: the buyer sees it.
 */
#[Route(defaults: ['_routeScope' => ['api']])]
class ReturnController
{
    public const PATH = '/api/crypto-checkout/return/';

    /** @var StoreFactory */
    private $stores;

    public function __construct(StoreFactory $stores)
    {
        $this->stores = $stores;
    }

    #[Route(path: '/api/crypto-checkout/return/{transactionId}', name: 'api.crypto_checkout.return', requirements: ['transactionId' => '[0-9a-f]{32}'],
            defaults: ['auth_required' => false], methods: ['GET'])]
    public function back(string $transactionId, Request $request): Response
    {
        $url = preg_match('/^[0-9a-f]{32}$/', $transactionId) ? $this->stores->create(Context::createCLIContext())->returnUrl($transactionId) : null;
        if ($url === null) {
            return new Response('Not found', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $p = CryptoPaymentHandler::CANCEL_PARAM;
        if ($request->query->get($p) === 'cancelled') {
            $url .= (strpos($url, '?') === false ? '?' : '&') . $p . '=cancelled';
        }
        return new RedirectResponse($url);
    }
}
