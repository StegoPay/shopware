<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use StegoPay\Shopware\Controller\ReturnController;
use StegoPay\Shopware\Controller\WebhookController;
use StegoPay\Shopware\Payment\CryptoPaymentHandler;
use StegoPay\Shopware\Service\StoreFactory;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();

    $services->set(StoreFactory::class)
        ->args([
            service(Connection::class),
            service(StateMachineRegistry::class),
            service('order.repository'),
            service('order_transaction.repository'),
            service(SystemConfigService::class),
            service('logger'),
        ]);

    // the service id is the handler identifier stored on the payment method
    $services->set(CryptoPaymentHandler::class)
        ->args([service(StoreFactory::class), service(SystemConfigService::class)])
        ->tag('shopware.payment.method');

    $services->set(WebhookController::class)
        ->public()
        ->args([service(StoreFactory::class), service(SystemConfigService::class), service('logger')])
        ->tag('controller.service_arguments');

    $services->set(ReturnController::class)
        ->public()
        ->args([service(StoreFactory::class)])
        ->tag('controller.service_arguments');
};
