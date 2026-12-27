<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;
use MauticPlugin\JotaworksDoiBundle\Service\ConsentStore;

/**
 * 2.12.0: DOI proof in its own table jw_doi_consent, filled from the audit log. ConsentStore holds the only
 * definition of the table (fresh installs use it through ConsentSubscriber). Both steps are repeatable.
 */
class Version_2_12_0 extends AbstractMigration
{
    protected function isApplicable(Schema $schema): bool
    {
        return true;
    }

    public function execute(): void
    {
        // not $this->tablePrefix: Mautic takes that from the environment only, it is empty with a prefix from local.php
        $store = new ConsentStore($this->entityManager->getConnection());
        $store->ensureTable();
        $store->importFromAuditLog();
    }

    protected function up(): void
    {
    }
}
