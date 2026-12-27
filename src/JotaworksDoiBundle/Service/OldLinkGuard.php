<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Old links (actions encoded in the URL) stay valid, but must not confirm again and must not undo an unsubscribe
 * that happened after the mail was sent. They carry neither a send date nor a state, so both are read from
 * what Mautic still has. See README "Alte lange Links" for what cannot be detected.
 */
class OldLinkGuard
{
    private Connection $db;

    private ConsentStore $consents;

    public function __construct(Connection $db, ConsentStore $consents)
    {
        $this->db       = $db;
        $this->consents = $consents;
    }

    /**
     * @param array<string, mixed> $config decoded link
     *
     * @return string|null reason why the link must not be applied
     */
    public function objection(array $config, int $leadId): ?string
    {
        $hash = (string) ($config['hash'] ?? '');
        if ('' !== $hash && $this->consents->tableExists() && $this->consents->isConfirmed($leadId, $hash)) {
            return 'already confirmed';
        }

        // send date unknown: every unsubscribe counts as newer than the mail
        $since = $this->sendDate($config, $leadId) ?? '1970-01-01 00:00:00';

        if ($this->blockedSince($config, $leadId, $since)) {
            return 'do not contact added since the mail was sent';
        }
        if ($this->categoryRemovedSince($config, $leadId, $since)) {
            return 'category unsubscribed since the mail was sent';
        }
        if ($this->oneClickSince($leadId, $since)) {
            return 'unsubscribed since the mail was sent';
        }

        return null;
    }

    /**
     * Date of the DOI mail: its email_stats row (found by the bait hash in the tokens), else the form submission.
     *
     * @param array<string, mixed> $config
     */
    public function sendDate(array $config, int $leadId): ?string
    {
        $p          = MAUTIC_TABLE_PREFIX;
        $hash       = (string) ($config['hash'] ?? '');
        $submission = (int) ($config['submission_id'] ?? 0);

        if ('' !== $hash) {
            $where  = ['lead_id = ?'];
            $params = [$leadId];
            if ($submission) {
                $where[] = "(source = 'form' AND source_id = ?)";
                $params[] = $submission;
            }
            // one query per index; an OR over both would scan the whole table
            foreach ($where as $i => $condition) {
                $date = $this->db->fetchOne(
                    "SELECT MIN(date_sent) FROM {$p}email_stats WHERE {$condition} AND tokens LIKE ?",
                    [$params[$i], '%nothuman%'.$hash.'%']
                );
                if ($date) {
                    return (string) $date;
                }
            }
        }

        if ($submission) {
            $date = $this->db->fetchOne("SELECT date_submitted FROM {$p}form_submissions WHERE id = ?", [$submission]);
            if ($date) {
                return (string) $date;
            }
        }

        return null;
    }

    /**
     * The confirmation lifts the e-mail DNC of every contact with this address.
     *
     * @param array<string, mixed> $config
     */
    private function blockedSince(array $config, int $leadId, string $since): bool
    {
        $p = MAUTIC_TABLE_PREFIX;

        return false !== $this->db->fetchOne(
            "SELECT 1 FROM {$p}lead_donotcontact d
             INNER JOIN {$p}leads l ON l.id = d.lead_id
             WHERE d.channel = 'email' AND d.date_added > ?
               AND (l.id = ? OR (? <> '' AND l.email = ?))
             LIMIT 1",
            [$since, $leadId, (string) ($config['leadEmail'] ?? ''), (string) ($config['leadEmail'] ?? '')]
        );
    }

    /**
     * Only categories the link would subscribe again matter.
     *
     * @param array<string, mixed> $config
     */
    private function categoryRemovedSince(array $config, int $leadId, string $since): bool
    {
        $categories = array_filter(array_map('intval', (array) ($config['resubscribeCategories'] ?? [])));
        if (!$categories) {
            return false;
        }

        return false !== $this->db->fetchOne(
            'SELECT 1 FROM '.MAUTIC_TABLE_PREFIX.'lead_categories
             WHERE lead_id = ? AND manually_removed = 1 AND date_added > ? AND category_id IN (?) LIMIT 1',
            [$leadId, $since, $categories],
            [2 => ArrayParameterType::INTEGER]
        );
    }

    /**
     * One-click unsubscribes from segments or campaigns leave no dated row except the plugin's timeline entry.
     * Category unsubscribes are handled by categoryRemovedSince().
     */
    private function oneClickSince(int $leadId, string $since): bool
    {
        return false !== $this->db->fetchOne(
            'SELECT 1 FROM '.MAUTIC_TABLE_PREFIX."lead_event_log
             WHERE lead_id = ? AND bundle = ? AND object = ? AND action = ? AND date_added > ?
               AND properties NOT LIKE '%\"mode\":\"category\"%' AND properties NOT LIKE '%already_applied%'
             LIMIT 1",
            [
                $leadId,
                OneClickUnsubscribeService::LOG_BUNDLE,
                OneClickUnsubscribeService::LOG_OBJECT,
                OneClickUnsubscribeService::LOG_ACTION,
                $since,
            ]
        );
    }
}
