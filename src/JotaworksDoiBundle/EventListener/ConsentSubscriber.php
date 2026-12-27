<?php

namespace MauticPlugin\JotaworksDoiBundle\EventListener;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Mautic\LeadBundle\Event\LeadMergeEvent;
use Mautic\LeadBundle\LeadEvents;
use Mautic\PluginBundle\PluginEvents;
use MauticPlugin\JotaworksDoiBundle\Service\ConsentStore;
use MauticPlugin\JotaworksDoiBundle\Service\RequestStore;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps the DOI proof and the open DOI links with their contact (merge) and sets up its table on plugin install.
 * Deleting needs no listener: the table has a foreign key with ON DELETE CASCADE.
 */
class ConsentSubscriber implements EventSubscriberInterface
{
    /** @var ConsentStore */
    private $consents;

    /** @var RequestStore */
    private $requests;

    public function __construct(ConsentStore $consents, RequestStore $requests)
    {
        $this->consents = $consents;
        $this->requests = $requests;
    }

    public static function getSubscribedEvents()
    {
        return [
            LeadEvents::LEAD_POST_MERGE     => ['onMerge', 10],
            // negative priority: after Mautic has created the plugin's schema
            PluginEvents::ON_PLUGIN_INSTALL => ['onPluginInstallOrUpdate', -10],
        ];
    }

    /**
     * Runs before the loser is deleted. Errors are deliberately not caught: a failed merge is better than a
     * proof that the cascade deletes together with the loser.
     */
    public function onMerge(LeadMergeEvent $event): void
    {
        $winner = (int) $event->getVictor()->getId();
        $loser  = (int) $event->getLoser()->getId();
        if (!$winner || !$loser || $winner === $loser) {
            return;
        }

        foreach ([$this->consents, $this->requests] as $store) {
            try {
                $store->moveContact($loser, $winner);
            } catch (TableNotFoundException $e) {
                // new code, but mautic:plugins:reload has not run yet: there is nothing to move
            }
        }
    }

    /**
     * Also imports the audit log: a plugin that is installed again finds older confirmations there.
     */
    public function onPluginInstallOrUpdate($event): void
    {
        if ('JotaworksDoiBundle' !== $event->getPlugin()->getBundle()) {
            return;
        }
        $this->consents->ensureTable();
        $this->consents->importFromAuditLog();
        $this->requests->ensureTable();
    }
}
