<?php declare(strict_types=1);

namespace StegoPay\Shopware;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\DeactivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\Framework\Plugin\Util\PluginIdProvider;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use StegoPay\Shopware\Payment\CryptoPaymentHandler;

/**
 * Installs the "Cryptocurrency" payment method (inactive until the plugin is activated), the "Crypto payment"
 * custom field shown on orders, the "check needed" tag and this shop's store key. Its tables come from the migration.
 */
class StegoPayPayments extends Plugin
{
    public const PAYMENT_METHOD_ID = 'b7c4e2a19d3f4c8e8f1a6d2c5e9b0a37';
    public const TECHNICAL_NAME = 'payment_stegopay_crypto';
    public const FIELD_SET_ID = 'c3d9a8f1e2b74a6c9d0e5f4a3b2c1d0e';
    public const FIELD_SET_RELATION_ID = 'd4e0b9a2f3c85b7d0e1f6a5b4c3d2e1f';
    public const FIELD_ID = 'e5f1c0b3a4d96c8e1f2a7b6c5d4e3f20';

    public function install(InstallContext $installContext): void
    {
        $context = $installContext->getContext();
        $this->upsertPaymentMethod($context, true);
        $this->upsertExtras($context);
    }

    public function update(UpdateContext $updateContext): void
    {
        $context = $updateContext->getContext();
        $this->upsertPaymentMethod($context, false);
        $this->upsertExtras($context);
    }

    public function activate(ActivateContext $activateContext): void
    {
        $this->setActive(true, $activateContext->getContext());
    }

    public function deactivate(DeactivateContext $deactivateContext): void
    {
        $this->setActive(false, $deactivateContext->getContext());
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        // the payment method stays (orders refer to it), switched off
        $this->setActive(false, $uninstallContext->getContext());
        if ($uninstallContext->keepUserData()) {
            return;
        }
        $this->container->get('custom_field_set.repository')->delete([['id' => self::FIELD_SET_ID]], $uninstallContext->getContext());
        $connection = $this->container->get(Connection::class);
        foreach (['stegopay_payment', 'stegopay_claim', 'stegopay_rate', 'stegopay_return'] as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }

    /** @param bool $full also the name and description, which the merchant may have changed since: install only */
    private function upsertPaymentMethod(Context $context, bool $full): void
    {
        $pluginId = $this->container->get(PluginIdProvider::class)->getPluginIdByBaseClass(static::class, $context);
        $data = [
            'id' => self::PAYMENT_METHOD_ID,
            'handlerIdentifier' => CryptoPaymentHandler::class,
            'technicalName' => self::TECHNICAL_NAME,
            'pluginId' => $pluginId,
            'afterOrderEnabled' => true,
        ];
        $repo = $this->container->get('payment_method.repository');
        $exists = $repo->searchIds(new \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria([self::PAYMENT_METHOD_ID]), $context)->getTotal() > 0;
        if ($full || !$exists) {
            $data += ['name' => 'Cryptocurrency', 'description' => 'Pay with USDT, USDC, Bitcoin and other coins.', 'active' => false];
        }
        $repo->upsert([$data], $context);
    }

    private function upsertExtras(Context $context): void
    {
        $this->container->get('custom_field_set.repository')->upsert([[
            'id' => self::FIELD_SET_ID,
            'name' => 'stegopay_crypto',
            'config' => ['label' => ['en-GB' => 'Crypto payment', 'de-DE' => 'Krypto-Zahlung']],
            'relations' => [['id' => self::FIELD_SET_RELATION_ID, 'entityName' => 'order']],
            'customFields' => [[
                'id' => self::FIELD_ID,
                'name' => ShopwareStore::NOTES_FIELD,
                'type' => 'html',
                'config' => [
                    'label' => ['en-GB' => 'Crypto payment notes', 'de-DE' => 'Notizen zur Krypto-Zahlung'],
                    'componentName' => 'sw-text-editor',
                    'customFieldType' => 'textEditor',
                    'customFieldPosition' => 1,
                ],
            ]],
        ]], $context);
        $this->container->get('tag.repository')->upsert([['id' => ShopwareStore::REVIEW_TAG_ID, 'name' => ShopwareStore::REVIEW_TAG_NAME]], $context);
        $config = $this->container->get(SystemConfigService::class);
        if ($config->getString(ShopwareStore::STORE_KEY) === '') {
            $config->set(ShopwareStore::STORE_KEY, bin2hex(random_bytes(32)));
        }
    }

    private function setActive(bool $active, Context $context): void
    {
        $repo = $this->container->get('payment_method.repository');
        if ($repo->searchIds(new \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria([self::PAYMENT_METHOD_ID]), $context)->getTotal() > 0) {
            $repo->update([['id' => self::PAYMENT_METHOD_ID, 'active' => $active]], $context);
        }
    }
}
