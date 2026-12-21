<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\CustomContentEvent;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\JotaworksDoiBundle\Service\CategoryUnsubscriber;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Tab "Newsletter-Listen" on the contact page (2.7.0): status of every newsletter category with date and path of
 * the last change. Changing it by hand stays in Mautic's own "Preferences" dialog (categories).
 */
class ContactListTabSubscriber implements EventSubscriberInterface
{
    private const VIEW = '@MauticLead/Lead/lead.html.twig';

    /** @var array<int, list<array<string, mixed>>> rows per contact, computed once for tab and pane */
    private array $rows = [];

    public function __construct(private CategoryUnsubscriber $categories)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [CoreEvents::VIEW_INJECT_CUSTOM_CONTENT => ['inject', 0]];
    }

    public function inject(CustomContentEvent $event): void
    {
        $isTab  = $event->checkContext(self::VIEW, 'tabs');
        $isPane = $event->checkContext(self::VIEW, 'tabs.content');
        if (!$isTab && !$isPane) {
            return;
        }
        $lead = $event->getVars()['lead'] ?? null;
        if (!$lead instanceof Lead || !$lead->getId()) {
            return;
        }

        $id = (int) $lead->getId();
        $this->rows[$id] ??= $this->categories->overview($lead);
        $rows = $this->rows[$id];
        $unsubscribed = count(array_filter($rows, static fn (array $r): bool => !empty($r['unsubscribed'])));

        $event->addTemplate(
            $isTab ? '@JotaworksDoi/Contact/list_tab.html.twig' : '@JotaworksDoi/Contact/list_pane.html.twig',
            ['jwListRows' => $rows, 'jwListUnsubscribed' => $unsubscribed]
        );
    }
}
