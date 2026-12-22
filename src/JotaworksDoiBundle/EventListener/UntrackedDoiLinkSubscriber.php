<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\EventListener;

use Mautic\PageBundle\Event\UntrackableUrlsEvent;
use Mautic\PageBundle\PageEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps the personal DOI links (2.10.0) and links with the contact's uuid (2.11.0) out of the click tracking.
 *
 * Mautic resolves a tracked link once per email and process and reuses the redirect for every further
 * recipient. In a campaign run all reminders would carry the confirmation link of the first contact, so
 * a click would confirm somebody else.
 */
class UntrackedDoiLinkSubscriber implements EventSubscriberInterface
{
    /** {contactfield=uuid}: key of personal pages such as a preference page (2.11.0) */
    private const PERSONAL_TOKENS = ['{doi_url}', '{doi_nothuman}', '{jw_nothuman}', '{contactfield=uuid}'];

    public static function getSubscribedEvents(): array
    {
        return [PageEvents::REDIRECT_DO_NOT_TRACK => ['onUntrackableUrls', 0]];
    }

    public function onUntrackableUrls(UntrackableUrlsEvent $event): void
    {
        foreach (self::PERSONAL_TOKENS as $token) {
            // the list holds regular expressions with "~" as delimiter
            $event->addNonTrackable(preg_quote($token, '~'));
        }
    }
}
