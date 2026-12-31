<?php declare(strict_types=1);

namespace StegoPay\Shopware\Service;

use StegoPay\Shopware\ShopwareStore;

/** Builds the Store for one request, with the context Shopware gave it (or a system context for webhooks). */
final class StoreFactory
{
    /** @var object[] */
    private $deps;

    public function __construct($connection, $stateMachineRegistry, $orderRepository, $orderTransactionRepository, $systemConfig, $logger)
    {
        $this->deps = [$connection, $stateMachineRegistry, $orderRepository, $orderTransactionRepository, $systemConfig, $logger];
    }

    /** @param object $context Shopware\Core\Framework\Context */
    public function create($context): ShopwareStore
    {
        [$db, $states, $orders, $transactions, $config, $logger] = $this->deps;
        return new ShopwareStore($db, $states, $orders, $transactions, $config, $logger, $context);
    }
}
