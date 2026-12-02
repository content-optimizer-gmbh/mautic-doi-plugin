<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\EventListener;

use Doctrine\DBAL\Connection;
use Mautic\MessengerBundle\Message\PageHitNotification;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;

/**
 * Race between a tracked click and a contact merge: the click on the DOI link queues a PageHitNotification
 * for the (new) contact, and the DOI confirmation merges that contact into an older one a second later.
 * When the hit worker runs, the contact is gone and Mautic's handler rejects the message with
 * "Invalid lead id" (InvalidPayloadException → failed queue, click lost). Before the message is handled,
 * this subscriber follows the merge trail in the audit log and points the message at the surviving contact.
 * Works for every merge that leaves an audit_log "merge" entry, not only DOI merges.
 */
class MergedContactHitSubscriber implements EventSubscriberInterface
{
    private const MAX_HOPS = 5;

    public function __construct(
        private Connection $connection,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        if (!class_exists(PageHitNotification::class)) {
            return [];
        }

        return [WorkerMessageReceivedEvent::class => ['onMessageReceived', 0]];
    }

    public function onMessageReceived(WorkerMessageReceivedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof PageHitNotification) {
            return;
        }
        $leadId = $message->getLeadId();
        if (null === $leadId || $this->leadExists($leadId)) {
            return;
        }
        $winnerId = $this->resolveMergeWinner($leadId);
        if (null === $winnerId) {
            return;
        }
        $this->setLeadId($message, $winnerId);
        $this->logger?->info('JotaworksDoi: page hit of merged contact moved to surviving contact', [
            'hit' => $message->getHitId(), 'loser' => $leadId, 'winner' => $winnerId,
        ]);
    }

    private function leadExists(int $leadId): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM '.MAUTIC_TABLE_PREFIX.'leads WHERE id = ?', [$leadId]);
    }

    /**
     * Follows "merged_into" entries (a contact may have been merged more than once) up to a contact that exists.
     */
    private function resolveMergeWinner(int $leadId): ?int
    {
        $current = $leadId;
        for ($hop = 0; $hop < self::MAX_HOPS; ++$hop) {
            $next = $this->mergedInto($current);
            if (null === $next || $next === $current) {
                return null;
            }
            if ($this->leadExists($next)) {
                return $next;
            }
            $current = $next;
        }

        return null;
    }

    private function mergedInto(int $leadId): ?int
    {
        $details = $this->connection->fetchOne(
            'SELECT details FROM '.MAUTIC_TABLE_PREFIX."audit_log WHERE bundle = 'lead' AND object = 'lead'
                AND action = 'merge' AND object_id = ? ORDER BY id DESC LIMIT 1",
            [$leadId]
        );
        if (!is_string($details)) {
            return null;
        }
        $data = @unserialize($details, ['allowed_classes' => false]);

        return is_array($data) && isset($data['merged_into']) ? (int) $data['merged_into'] : null;
    }

    /**
     * PageHitNotification has no setter; the handler receives this very instance, so the private property is
     * changed in place.
     */
    private function setLeadId(PageHitNotification $message, int $leadId): void
    {
        (new \ReflectionProperty(PageHitNotification::class, 'leadId'))->setValue($message, $leadId);
    }
}
