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
class ConsentStore extends ContactTableStore
{
    public const TABLE = 'jw_doi_consent';

    /** @var object|null Mautic's CoreParametersHelper */
    private $parameters;

    public function __construct(Connection $db, $parameters = null, ?string $prefix = null)
    {
        parent::__construct($db, $prefix);
        $this->parameters = $parameters;
    }

    protected function tableName(): string
    {
        return self::TABLE;
    }

    protected function columnSql(string $leadIdType): string
    {
        $name = $this->table();

        return "audit_log_id BIGINT UNSIGNED DEFAULT NULL,
            date_added DATETIME NOT NULL,
            ip_address VARCHAR(191) DEFAULT '' NOT NULL,
            details LONGTEXT NOT NULL,
            INDEX {$name}_date (date_added),
            UNIQUE INDEX {$name}_audit (audit_log_id),";
    }

    /**
     * True if a confirmation with this DOI hash is stored for the contact.
     */
    public function isConfirmed(int $leadId, string $hash): bool
    {
        return false !== $this->db->fetchOne(
            'SELECT 1 FROM '.$this->table().' WHERE lead_id = ? AND details LIKE ? LIMIT 1',
            [$leadId, '%'.serialize('hash').serialize($hash).'%']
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
