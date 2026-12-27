<?php

namespace MauticPlugin\JotaworksDoiBundle\Service;

use Doctrine\DBAL\Connection;

/**
 * Base of the plugin tables that belong to a contact: they are deleted with it (ON DELETE CASCADE) and move to the
 * surviving contact on a merge.
 */
abstract class ContactTableStore
{
    /** @var Connection */
    protected $db;

    /** @var string */
    protected $prefix;

    public function __construct(Connection $db, ?string $prefix = null)
    {
        $this->db     = $db;
        $this->prefix = $prefix ?? (string) MAUTIC_TABLE_PREFIX;
    }

    abstract protected function tableName(): string;

    /**
     * Column and index definitions without the primary key and the contact reference.
     */
    abstract protected function columnSql(string $leadIdType): string;

    /**
     * Creates the table if it is missing; an existing table and its rows are never touched.
     */
    public function ensureTable(): void
    {
        if ($this->tableExists()) {
            return;
        }

        // the foreign key needs exactly the type of leads.id (signed in Mautic 4, unsigned since Mautic 5)
        $idType = (string) $this->db->fetchOne(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$this->prefix.'leads', 'id']
        );
        if ('' === $idType) {
            throw new \RuntimeException('JotaworksDoi: column '.$this->prefix.'leads.id not found');
        }

        $name = $this->prefix.$this->tableName();
        $this->db->executeStatement("CREATE TABLE IF NOT EXISTS {$name} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            lead_id {$idType} NOT NULL,
            {$this->columnSql($idType)}
            INDEX {$name}_lead (lead_id),
            CONSTRAINT {$name}_lead_fk FOREIGN KEY (lead_id) REFERENCES {$this->prefix}leads (id) ON DELETE CASCADE,
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB");
    }

    public function tableExists(): bool
    {
        return false !== $this->db->fetchOne(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$this->prefix.$this->tableName()]
        );
    }

    public function moveContact(int $fromLeadId, int $toLeadId): void
    {
        $this->db->update($this->table(), ['lead_id' => $toLeadId], ['lead_id' => $fromLeadId]);
    }

    /**
     * The contact itself or, if it was merged in the meantime, the contact it was merged into.
     */
    public function survivingContact(int $leadId): ?int
    {
        if (false !== $this->db->fetchOne('SELECT 1 FROM '.$this->prefix.'leads WHERE id = ?', [$leadId])) {
            return $leadId;
        }
        $winner = $this->db->fetchOne(
            'SELECT contact_id FROM '.$this->prefix.'contact_merge_records WHERE merged_id = ? ORDER BY id DESC LIMIT 1',
            [$leadId]
        );

        return false === $winner ? null : (int) $winner;
    }

    protected function table(): string
    {
        return $this->prefix.$this->tableName();
    }
}
