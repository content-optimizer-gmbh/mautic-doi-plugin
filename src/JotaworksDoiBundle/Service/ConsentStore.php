<?php

namespace MauticPlugin\JotaworksDoiBundle\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Proof of double opt-in confirmations, kept in the plugin table jw_doi_consent.
 *
 * Mautic's audit_log is emptied by mautic:maintenance:cleanup, so it cannot hold a proof. Rows of this table are
 * removed only together with their contact: the foreign key (ON DELETE CASCADE) also covers bulk deletes by plain
 * SQL, which dispatch no events. On a merge the rows move to the surviving contact.
 *
 * Kept free of Doctrine entities and PHP 8 syntax so that all plugin branches share this file.
 */
class ConsentStore
{
    public const TABLE = 'jw_doi_consent';

    /** @var Connection */
    private $db;

    /** @var string */
    private $prefix;

    /** @var object|null Mautic's CoreParametersHelper */
    private $parameters;

    public function __construct(Connection $db, $parameters = null, ?string $prefix = null)
    {
        $this->db         = $db;
        $this->parameters = $parameters;
        $this->prefix     = $prefix ?? (string) MAUTIC_TABLE_PREFIX;
    }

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

        $table = $this->table();
        $this->db->executeStatement("CREATE TABLE IF NOT EXISTS {$table} (
            id INT UNSIGNED AUTO_INCREMENT NOT NULL,
            lead_id {$idType} NOT NULL,
            audit_log_id BIGINT UNSIGNED DEFAULT NULL,
            date_added DATETIME NOT NULL,
            ip_address VARCHAR(191) DEFAULT '' NOT NULL,
            details LONGTEXT NOT NULL,
            INDEX {$this->prefix}jw_doi_consent_lead (lead_id),
            INDEX {$this->prefix}jw_doi_consent_date (date_added),
            UNIQUE INDEX {$this->prefix}jw_doi_consent_audit (audit_log_id),
            CONSTRAINT {$this->prefix}jw_doi_consent_lead_fk FOREIGN KEY (lead_id)
                REFERENCES {$this->prefix}leads (id) ON DELETE CASCADE,
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB");
    }

    public function tableExists(): bool
    {
        return false !== $this->db->fetchOne(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$this->prefix.self::TABLE]
        );
    }

    /**
     * Stores one confirmation. Call it after the audit log entry was written, so that the row can remember the
     * entry and the import does not copy it a second time.
     *
     * @param array<mixed> $details the DOI configuration of the confirmation, stored like audit_log.details
     *
     * @return bool false if the contact does not exist (any more)
     */
    public function record(int $leadId, array $details, string $ipAddress, ?\DateTimeInterface $confirmedAt = null): bool
    {
        $contactId = $this->survivingContact($leadId);
        if (null === $contactId) {
            return false;
        }

        $date = $confirmedAt ? new \DateTime('@'.$confirmedAt->getTimestamp()) : new \DateTime('now', new \DateTimeZone('UTC'));
        $row  = [
            'lead_id'      => $contactId,
            'audit_log_id' => null,
            'date_added'   => $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'ip_address'   => $this->parameters && $this->parameters->get('anonymize_ip') ? '*.*.*.*' : $ipAddress,
            'details'      => serialize($details),
        ];
        $row['audit_log_id'] = $this->auditLogId($leadId, $row['details']);

        try {
            $this->db->insert($this->table(), $row);
        } catch (UniqueConstraintViolationException $e) {
            // a parallel identical confirmation took the same audit entry
            $row['audit_log_id'] = null;
            $this->db->insert($this->table(), $row);
        }

        return true;
    }

    /**
     * Copies the confirmations that are still in audit_log. Repeatable: every audit entry is copied once.
     * Entries of merged contacts go to the surviving contact, entries of deleted contacts are left out.
     *
     * @return int number of copied confirmations
     */
    public function importFromAuditLog(): int
    {
        $table = $this->table();

        return (int) $this->db->executeStatement(
            "INSERT INTO {$table} (lead_id, audit_log_id, date_added, ip_address, details)
             SELECT t.contact_id, t.id, t.date_added, t.ip_address, t.details
             FROM (
                 SELECT a.id, a.date_added, a.ip_address, a.details,
                     COALESCE(l.id, (SELECT m.contact_id FROM {$this->prefix}contact_merge_records m
                                     WHERE m.merged_id = a.object_id ORDER BY m.id DESC LIMIT 1)) AS contact_id
                 FROM {$this->prefix}audit_log a
                 LEFT JOIN {$this->prefix}leads l ON l.id = a.object_id
                 WHERE a.bundle = 'lead' AND a.object = 'doi' AND a.action = 'confirm_doi'
                     AND NOT EXISTS (SELECT 1 FROM {$table} c WHERE c.audit_log_id = a.id)
             ) t
             WHERE t.contact_id IS NOT NULL"
        );
    }

    public function moveContact(int $fromLeadId, int $toLeadId): void
    {
        $this->db->update($this->table(), ['lead_id' => $toLeadId], ['lead_id' => $fromLeadId]);
    }

    private function table(): string
    {
        return $this->prefix.self::TABLE;
    }

    /**
     * The contact itself or, if it was merged in the meantime, the contact it was merged into.
     */
    private function survivingContact(int $leadId): ?int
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

    private function auditLogId(int $leadId, string $details): ?int
    {
        $id = $this->db->fetchOne(
            'SELECT MAX(id) FROM '.$this->prefix."audit_log
             WHERE bundle = 'lead' AND object = 'doi' AND action = 'confirm_doi' AND object_id = ? AND BINARY details = ?",
            [$leadId, $details]
        );

        return $id ? (int) $id : null;
    }
}
