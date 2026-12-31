<?php declare(strict_types=1);

namespace StegoPay\Shopware\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;
use StegoPay\Shopware\ShopwareStore;

/** 0.1.1: the saved return links (stegopay_return). The other tables are left as they are (CREATE TABLE IF NOT EXISTS). */
class Migration1798800000StegoPayReturn extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798800000;
    }

    public function update(Connection $connection): void
    {
        foreach (ShopwareStore::schema() as $sql) {
            $connection->executeStatement($sql);
        }
    }
}
