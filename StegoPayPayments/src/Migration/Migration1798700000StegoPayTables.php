<?php declare(strict_types=1);

namespace StegoPay\Shopware\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;
use StegoPay\Shopware\ShopwareStore;

/** The payments started, the payment ids already applied, and the cached exchange rates. */
class Migration1798700000StegoPayTables extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798700000;
    }

    public function update(Connection $connection): void
    {
        foreach (ShopwareStore::schema() as $sql) {
            $connection->executeStatement($sql);
        }
    }
}
