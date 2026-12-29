<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\MaintenanceEvent;
use Mautic\LeadBundle\Event\LeadEvent;
use Mautic\LeadBundle\LeadEvents;
use MauticPlugin\JotaworksDoiBundle\Entity\ListUnsubscribeLog;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Removes the list unsubscribe log together with its contact (2.13.1). The table has no foreign key.
 * A merge also deletes the loser; ContactMergeSubscriber has moved its rows to the winner by then.
 */
class ContactDeleteSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Connection $db,
        private TranslatorInterface $translator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LeadEvents::LEAD_POST_DELETE         => ['onDelete', 0],
            // after core (0 and -50), which deletes contacts by plain SQL without a delete event
            CoreEvents::MAINTENANCE_CLEANUP_DATA => ['onCleanup', -100],
        ];
    }

    public function onDelete(LeadEvent $event): void
    {
        $id = (int) $event->getLead()->deletedId;
        if (!$id) {
            return;
        }

        try {
            $this->db->delete($this->table(), ['lead_id' => $id]);
        } catch (TableNotFoundException) {
            // new code, but mautic:plugins:reload has not run yet
        }
    }

    public function onCleanup(MaintenanceEvent $event): void
    {
        $from = 'FROM '.$this->table().' u LEFT JOIN '.MAUTIC_TABLE_PREFIX.'leads l ON l.id = u.lead_id WHERE l.id IS NULL';

        try {
            $sql   = ($event->isDryRun() ? 'SELECT COUNT(*) ' : 'DELETE u ').$from;
            $count = $event->isDryRun() ? $this->db->fetchOne($sql) : $this->db->executeStatement($sql);
        } catch (TableNotFoundException) {
            return;
        }

        $event->setStat($this->translator->trans('jw.doi.maintenance.orphaned_unsubscribes'), (int) $count, $sql);
    }

    private function table(): string
    {
        return MAUTIC_TABLE_PREFIX.ListUnsubscribeLog::TABLE_NAME;
    }
}
