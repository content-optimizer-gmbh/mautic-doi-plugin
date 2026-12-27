<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * One row per sent DOI link (jw_doi_request): the link only carries a random token, the row holds the snapshot of
 * the actions. Only the SHA-256 of the token is stored.
 *
 * Kept apart from the proof (jw_doi_consent) on purpose: requests exist for every sent mail, mostly unconfirmed,
 * and hold link state; the proof exists only for confirmations, also for those without a request (import, before
 * 2.13.0), and must not depend on whether requests are ever cleaned up.
 *
 * Old links, which carry the actions themselves, get a row on their first click (keyed by their DOI hash), so that
 * they work only once, too.
 */
class RequestStore extends ContactTableStore
{
    public const TABLE = 'jw_doi_request';

    public const DEFAULT_VALIDITY_DAYS = 30;

    public const PENDING    = 'pending';
    public const PROCESSING = 'processing';
    public const CONFIRMED  = 'confirmed';
    /** old link that must not be applied (already confirmed or unsubscribed since it was sent) */
    public const BLOCKED    = 'blocked';

    /** a claim older than this belongs to a process that died: another click may take over */
    private const STALE_CLAIM_SECONDS = 600;

    private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{22}$/';

    protected function tableName(): string
    {
        return self::TABLE;
    }

    protected function columnSql(string $leadIdType): string
    {
        $name = $this->table();

        return "token_hash CHAR(64) NOT NULL,
            form_id INT DEFAULT NULL,
            submission_id INT DEFAULT NULL,
            campaign_event_id INT DEFAULT NULL,
            email_id INT DEFAULT NULL,
            config LONGTEXT NOT NULL,
            status VARCHAR(12) NOT NULL,
            date_sent DATETIME DEFAULT NULL,
            date_expires DATETIME DEFAULT NULL,
            date_claimed DATETIME DEFAULT NULL,
            date_confirmed DATETIME DEFAULT NULL,
            UNIQUE INDEX {$name}_token (token_hash),
            INDEX {$name}_sent (date_sent),";
    }

    /**
     * Short tokens cannot be confused with old links: those carry an encrypted array and are far longer.
     */
    public static function isToken(string $value): bool
    {
        return 1 === preg_match(self::TOKEN_PATTERN, $value);
    }

    /**
     * Stores a new request and returns the token for the link (128 random bits).
     *
     * @param array<string, mixed> $config actions at the time of sending, as old links carried them
     */
    public function create(array $config): string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $days  = $this->validityDays($config);
        $this->insert(hash('sha256', $token), (int) $config['lead_id'], $config, $this->now(), $days ? $this->now('+'.$days.' days') : null);

        return $token;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByToken(string $token): ?array
    {
        return $this->findBy('token_hash', hash('sha256', $token));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->findBy('id', $id);
    }

    /**
     * Row of an old link, created on its first use.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>|null null if the contact does not exist any more
     */
    public function forOldLink(array $config): ?array
    {
        $leadId = $this->survivingContact((int) $config['lead_id']);
        if (null === $leadId) {
            return null;
        }

        $identity = $config['hash'] ?? null;
        if (!$identity) {
            $identity = serialize(array_diff_key($config, ['leadEmail' => 1]));
        }
        $key = hash('sha256', 'old-link:'.$identity);
        if ($row = $this->findBy('token_hash', $key)) {
            return $row;
        }
        try {
            $this->insert($key, $leadId, $config, null, null);
        } catch (UniqueConstraintViolationException $e) {
            // a parallel click of the same link was faster
        }

        return $this->findBy('token_hash', $key);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function isExpired(array $row, ?\DateTimeInterface $at = null): bool
    {
        if (empty($row['date_expires'])) {
            return false;
        }
        $expires = new \DateTimeImmutable($row['date_expires'], new \DateTimeZone('UTC'));

        return ($at ? $at->getTimestamp() : time()) > $expires->getTimestamp();
    }

    /**
     * Atomic status change: of any number of parallel clicks exactly one gets true and runs the actions.
     */
    public function claim(int $id): bool
    {
        return 1 === (int) $this->db->executeStatement(
            'UPDATE '.$this->table().' SET status = ?, date_claimed = ?
             WHERE id = ? AND (status = ? OR (status = ? AND date_claimed < ?))',
            [self::PROCESSING, $this->now(), $id, self::PENDING, self::PROCESSING, $this->now('-'.self::STALE_CLAIM_SECONDS.' seconds')]
        );
    }

    public function complete(int $id, ?\DateTimeInterface $confirmedAt = null): void
    {
        $date = new \DateTime('@'.($confirmedAt ? $confirmedAt->getTimestamp() : time()));
        $this->db->update($this->table(), ['status' => self::CONFIRMED, 'date_confirmed' => $date->format('Y-m-d H:i:s')], ['id' => $id]);
    }

    public function block(int $id): void
    {
        $this->db->update($this->table(), ['status' => self::BLOCKED], ['id' => $id]);
    }

    /**
     * An action failed: the confirmation is not done, the next click runs it again.
     */
    public function release(int $id): void
    {
        $this->db->update($this->table(), ['status' => self::PENDING, 'date_claimed' => null], ['id' => $id]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function validityDays(array $config): int
    {
        $days = $config['link_validity_days'] ?? null;

        // forms and campaigns saved before 2.13.0 do not have the setting; 0 = unlimited
        return null === $days || '' === $days ? self::DEFAULT_VALIDITY_DAYS : max(0, (int) $days);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function insert(string $tokenHash, int $leadId, array $config, ?string $sent, ?string $expires): void
    {
        $int = static function ($value): ?int {
            return (int) $value > 0 ? (int) $value : null;
        };
        $this->db->insert($this->table(), [
            'lead_id'           => $leadId,
            'token_hash'        => $tokenHash,
            'form_id'           => $int($config['form_id'] ?? null),
            'submission_id'     => $int($config['submission_id'] ?? null),
            'campaign_event_id' => $int($config['campaign_event_id'] ?? null),
            'email_id'          => $int($config['email_id'] ?? null),
            'config'            => serialize($config),
            'status'            => self::PENDING,
            'date_sent'         => $sent,
            'date_expires'      => $expires,
        ]);
    }

    /**
     * @param int|string $value
     *
     * @return array<string, mixed>|null
     */
    private function findBy(string $column, $value): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM '.$this->table().' WHERE '.$column.' = ?', [$value]);

        return $row ?: null;
    }

    private function now(string $modify = 'now'): string
    {
        return (new \DateTime($modify, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
