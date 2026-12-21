<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\MonitoredEmail;

use Mautic\EmailBundle\MonitoredEmail\Exception\UnsubscriptionNotFound;
use Mautic\EmailBundle\MonitoredEmail\Message;
use Mautic\EmailBundle\MonitoredEmail\Processor\Unsubscribe;
use Mautic\EmailBundle\MonitoredEmail\Processor\Unsubscription\Parser;
use Mautic\EmailBundle\MonitoredEmail\Search\ContactFinder;
use MauticPlugin\JotaworksDoiBundle\Entity\ListUnsubscribeLog;
use MauticPlugin\JotaworksDoiBundle\Service\OneClickUnsubscribeService;
use Psr\Log\LoggerInterface;

/**
 * Decorates Mautic's mailto unsubscribe processor (2.7.0).
 *
 * The unsubscribe mail to <mailbox>+unsubscribe_<hash>@<domain> names the stat. When the email of that stat
 * uses the mode "category", only its category is unsubscribed. Every other case (mode not "category", no
 * stat, email without category, any error) goes to the core processor, which sets the global DNC as before.
 *
 * Extends Unsubscribe because ProcessUnsubscribeSubscriber type-hints the class. The parent constructor is
 * not called on purpose: all core work is delegated to the inner (decorated) service.
 */
class MailtoUnsubscribeProcessor extends Unsubscribe
{
    public function __construct(
        private Unsubscribe $inner,
        private ContactFinder $finder,
        private OneClickUnsubscribeService $service,
        private LoggerInterface $log,
    ) {
    }

    public function process(Message $message): bool
    {
        try {
            if ($this->processCategory($message)) {
                return true;
            }
        } catch (\Throwable $e) {
            $this->log->error('JotaworksDoi: mailto category unsubscribe failed, handing over to core', ['exception' => $e->getMessage()]);
        }

        return $this->inner->process($message);
    }

    private function processCategory(Message $message): bool
    {
        try {
            $unsubscription = (new Parser($message))->parse();
        } catch (UnsubscriptionNotFound) {
            return false;
        }

        $stat = $this->finder->find($unsubscription->getContactEmail(), $unsubscription->getUnsubscriptionAddress())->getStat();
        if (!$stat || !$stat->getLead() || !$this->service->handlesAllPaths($stat->getEmail())) {
            return false;
        }

        $this->service->unsubscribe($stat, ListUnsubscribeLog::CHANNEL_MAILTO);

        return true;
    }
}
