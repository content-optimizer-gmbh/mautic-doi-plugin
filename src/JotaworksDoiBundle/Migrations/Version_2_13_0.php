<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;
use MauticPlugin\JotaworksDoiBundle\Service\RequestStore;

/**
 * 2.13.0: table of sent DOI links (short links). Repeatable.
 */
class Version_2_13_0 extends AbstractMigration
{
    protected function isApplicable(Schema $schema): bool
    {
        return true;
    }

    public function execute(): void
    {
        // not $this->tablePrefix, see Version_2_12_0
        (new RequestStore($this->entityManager->getConnection()))->ensureTable();
    }

    protected function up(): void
    {
    }
}
