<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\EventListener;

use Doctrine\DBAL\Connection;
use Mautic\LeadBundle\Event\LeadMergeEvent;
use Mautic\LeadBundle\LeadEvents;
use MauticPlugin\JotaworksDoiBundle\Entity\ListUnsubscribeLog;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps list unsubscribes when Mautic merges two contacts (2.7.0).
 *
 * Mautic's ContactMerger does not move lead_categories; the loser's rows vanish with the loser (FK cascade), and
 * with them every category unsubscribe. A form submission that identifies a tracked visitor merges contacts all the
 * time. Runs on LEAD_POST_MERGE, before the loser is deleted:
 * - a category only the loser has moves to the winner;
 * - a category both have keeps the more recent change (date_added), so an unsubscribe is not lost and a later
 *   re-subscribe is not undone;
 * - the plugin's log rows move to the winner (ContactDeleteSubscriber removes what is still with the loser).
 */
class ContactMergeSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Connection $db,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [LeadEvents::LEAD_POST_MERGE => ['onMerge', 0]];
    }

    public function onMerge(LeadMergeEvent $event): void
    {
        $winner = (int) $event->getVictor()->getId();
        $loser  = (int) $event->getLoser()->getId();
        if (!$winner || !$loser || $winner === $loser) {
            return;
        }

        try {
            $this->db->transactional(function () use ($winner, $loser): void {
                $this->mergeCategories($winner, $loser);
                $this->db->update(MAUTIC_TABLE_PREFIX.ListUnsubscribeLog::TABLE_NAME, ['lead_id' => $winner], ['lead_id' => $loser]);
            });
        } catch (\Throwable $e) {
            $this->logger->error('JotaworksDoi: list unsubscribes not merged from contact '.$loser.' into '.$winner, ['exception' => $e->getMessage()]);
        }
    }

    private function mergeCategories(int $winner, int $loser): void
    {
        $table = MAUTIC_TABLE_PREFIX.'lead_categories';
        $rows  = $this->db->fetchAllAssociative("SELECT * FROM {$table} WHERE lead_id IN (?, ?)", [$winner, $loser]);
        $won   = [];
        foreach ($rows as $row) {
            if ((int) $row['lead_id'] === $winner) {
                $won[(int) $row['category_id']] = $row;
            }
        }

        foreach ($rows as $row) {
            if ((int) $row['lead_id'] !== $loser) {
                continue;
            }
            $categoryId = (int) $row['category_id'];
            $existing   = $won[$categoryId] ?? null;
            if (null === $existing) {
                $this->db->update($table, ['lead_id' => $winner], ['id' => $row['id']]);
                continue;
            }
            if ((string) $row['date_added'] > (string) $existing['date_added']) {
                $this->db->update($table, [
                    'manually_added'   => $row['manually_added'],
                    'manually_removed' => $row['manually_removed'],
                    'date_added'       => $row['date_added'],
                ], ['id' => $existing['id']]);
            }
        }
    }
}
