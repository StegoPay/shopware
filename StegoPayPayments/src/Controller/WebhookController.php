<?php declare(strict_types=1);

namespace StegoPay\Shopware\Controller;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use StegoPay\Shopware\Core\Client;
use StegoPay\Shopware\Core\Logic;
use StegoPay\Shopware\Service\Settings;
use StegoPay\Shopware\Service\StoreFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * StegoPay's signed webhooks: POST https://<shop>/api/stegopay/webhook. No API login (StegoPay can't have one): every
 * request must carry a valid signature from the live or test webhook secret, and a paid payment is read back
 * through the API with our own key before anything changes. Answers 2xx once handled; anything else is retried.
 */
#[Route(defaults: ['_routeScope' => ['api']])]
class WebhookController
{
    /** @var StoreFactory */
    private $stores;
    /** @var SystemConfigService */
    private $config;
    /** @var LoggerInterface */
    private $logger;
    /** @var callable fn(string $apiBase, string $key): Client */
    private $clients;

    /** @param SystemConfigService $config */
    public function __construct(StoreFactory $stores, $config, LoggerInterface $logger, ?callable $clients = null)
    {
        $this->stores = $stores;
        $this->config = $config;
        $this->logger = $logger;
        $this->clients = $clients ?: static function (string $base, string $key): Client {
            return new Client($base, $key);
        };
    }

    #[Route(path: '/api/stegopay/webhook', name: 'api.stegopay.webhook', defaults: ['auth_required' => false], methods: ['POST'])]
    public function webhook(Request $request): Response
    {
        $raw = (string) $request->getContent();
        $ts = $request->headers->get('X-Stego-Timestamp');
        $sig = $request->headers->get('X-Stego-Signature');
        $now = time();
        try {
            $s = Logic::webhookMode(Settings::options($this->config), $raw, $ts, $sig, $now);
            if ($s === null) {
                [$code, $text] = [401, 'bad signature'];
            } else {
                [$code, $text] = Logic::webhook($raw, $ts, $sig, $s, ($this->clients)($s['api'], $s['key']),
                                                $this->stores->create(Context::createCLIContext()), $now);
            }
        } catch (\Throwable $e) {
            $this->logger->error('StegoPay crypto payments: webhook failed: ' . $e->getMessage());
            [$code, $text] = [500, 'error'];
        }
        return new Response($text, $code, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
