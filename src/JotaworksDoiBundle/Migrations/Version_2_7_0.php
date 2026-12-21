<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

/**
 * 2.7.0: log of category (list) unsubscribes. A fresh install creates the table from the entity
 * metadata (ListUnsubscribeLog); this migration covers updates (mautic:plugins:reload).
 */
class Version_2_7_0 extends AbstractMigration
{
    private string $table = 'jw_doi_list_unsubscribe';

    protected function isApplicable(Schema $schema): bool
    {
        return !$schema->hasTable($this->concatPrefix($this->table));
    }

    protected function up(): void
    {
        $table = $this->concatPrefix($this->table);
        $this->addSql("CREATE TABLE {$table} (
            id INT AUTO_INCREMENT NOT NULL,
            lead_id INT NOT NULL,
            category_id INT NOT NULL,
            email_id INT DEFAULT NULL,
            action VARCHAR(191) NOT NULL,
            channel VARCHAR(191) NOT NULL,
            scope VARCHAR(191) NOT NULL,
            date_added DATETIME NOT NULL,
            INDEX jw_doi_list_unsub_lead (lead_id),
            INDEX jw_doi_list_unsub_category (category_id, date_added),
            INDEX jw_doi_list_unsub_email (email_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB ROW_FORMAT = DYNAMIC");
    }
}
