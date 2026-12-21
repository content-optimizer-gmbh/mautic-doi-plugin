<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\EventListener;

use Mautic\EmailBundle\Entity\Stat;
use MauticPlugin\JotaworksDoiBundle\Entity\ListUnsubscribeLog;
use MauticPlugin\JotaworksDoiBundle\Service\OneClickUnsubscribeService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Complaints from JotaworksBounceBundle (event "jotaworks_bounce.complaint", since its 1.4.0), 2.7.0.
 *
 * Only for emails in mode "category" with a category:
 * - opt-out (e.g. Apple Mail's unsubscribe button): unsubscribe from the email's category, like the other paths;
 * - abuse (spam complaint): unsubscribe from every category of the sender domain.
 * The event is then marked as handled, so the bounce plugin sets no DNC. In every other case it stays with the DNC.
 *
 * The event is used by its methods only, so this plugin does not depend on the bounce plugin.
 */
class ComplaintSubscriber implements EventSubscriberInterface
{
    public const EVENT = 'jotaworks_bounce.complaint';

    public function __construct(
        private OneClickUnsubscribeService $service,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [self::EVENT => ['onComplaint', 0]];
    }

    public function onComplaint(object $event): void
    {
        if (!method_exists($event, 'getStat') || !method_exists($event, 'setHandled') || !method_exists($event, 'isOptOut')) {
            return;
        }
        $stat = $event->getStat();
        if (!$stat instanceof Stat || !$stat->getLead() || !$this->service->handlesAllPaths($stat->getEmail())) {
            return;
        }

        try {
            if ($event->isOptOut()) {
                $this->service->unsubscribe($stat, ListUnsubscribeLog::CHANNEL_OPTOUT);
            } else {
                $this->service->unsubscribeSenderDomain($stat, ListUnsubscribeLog::CHANNEL_COMPLAINT);
            }
        } catch (\Throwable $e) {
            // leave it to the bounce plugin, which sets the DNC
            $this->logger->error('JotaworksDoi: complaint list unsubscribe failed, bounce plugin sets the DNC', ['exception' => $e->getMessage()]);

            return;
        }
        $event->setHandled('JotaworksDoi');
    }
}
