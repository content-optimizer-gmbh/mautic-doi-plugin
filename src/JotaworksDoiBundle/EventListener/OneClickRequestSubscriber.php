<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\EventListener;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Helper\MailHashHelper;
use Mautic\EmailBundle\Model\EmailModel;
use MauticPlugin\JotaworksDoiBundle\Entity\ListUnsubscribeLog;
use MauticPlugin\JotaworksDoiBundle\Service\CategoryUnsubscriber;
use MauticPlugin\JotaworksDoiBundle\Service\OneClickUnsubscribeService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Requests to the route mautic_email_unsubscribe, before PublicController::unsubscribeAction() runs.
 *
 * 1. RFC 8058 one-click POST (body List-Unsubscribe=One-Click, 2.4.0): applies the configured mode at once,
 *    without a further question (the RFC requires that). Link scanners do not send this POST.
 * 2. Visible unsubscribe link (GET, 2.7.0), only when the email's mode is "category": shows a page with a
 *    button instead of unsubscribing at once, because link scanners open links with GET. The button posts
 *    jw_list_unsub=list|domain back to the same URL (3.). HEAD requests change nothing.
 * Everything else (other modes, preference page, core form posts) is left to core.
 *
 * Validation: unknown idHash -> 404; one-click: missing address or hash in the URL -> 400; address not the
 * one of the stat or wrong hash -> 403 (the link page checks address and hash only when the URL has them,
 * like core). If the plugin fails unexpectedly on one-click, the request falls through to core, which blocks
 * the contact (no unsubscribe gets lost).
 */
class OneClickRequestSubscriber implements EventSubscriberInterface
{
    public const ROUTE = 'mautic_email_unsubscribe';

    /** Form field of the button on the link page. */
    public const PAGE_FIELD = 'jw_list_unsub';

    public function __construct(
        private OneClickUnsubscribeService $service,
        private EmailModel $emailModel,
        private CoreParametersHelper $coreParametersHelper,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        private CategoryUnsubscriber $categories,
        private Environment $twig,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // after the router (32) and the firewall (8), before the controller
        return [KernelEvents::REQUEST => ['onKernelRequest', 4]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || self::ROUTE !== $request->attributes->get('_route')) {
            return;
        }

        if ($this->isOneClick($request)) {
            $this->handleOneClick($event, $request);

            return;
        }

        if ($request->isMethod(Request::METHOD_GET) || $this->isPagePost($request)) {
            $this->handleLinkPage($event, $request);
        }
    }

    private function handleOneClick(RequestEvent $event, Request $request): void
    {
        $stat = $this->findStat($request);
        if (!$stat) {
            $event->setResponse(new Response($this->translator->trans('mautic.email.stat_record.not_found'), Response::HTTP_NOT_FOUND));

            return;
        }

        $urlEmail   = (string) $request->attributes->get('urlEmail', '');
        $secretHash = (string) $request->attributes->get('secretHash', '');
        if ('' === $urlEmail || '' === $secretHash) {
            $event->setResponse(new Response('Bad Request', Response::HTTP_BAD_REQUEST));

            return;
        }

        if (!$this->addressMatches($urlEmail, $secretHash, (string) $stat->getEmailAddress())) {
            $this->logger->warning('JotaworksDoi: one-click unsubscribe with wrong address or hash', ['stat_id' => $stat->getId()]);
            $event->setResponse(new Response('Forbidden', Response::HTTP_FORBIDDEN));

            return;
        }

        try {
            $this->service->unsubscribe($stat, ListUnsubscribeLog::CHANNEL_ONECLICK);
        } catch (\Throwable $e) {
            // leave it to core (PublicController::oneClickUnsubscribe sets DNC reason 1)
            $this->logger->error('JotaworksDoi: one-click unsubscribe failed, handing over to core', ['exception' => $e->getMessage()]);

            return;
        }

        $event->setResponse(new Response($this->translator->trans('mautic.lead.do.not.contact_unsubscribed')));
    }

    /**
     * Link page of the mode "category". Any other mode, an email without category or an unknown stat
     * goes to core unchanged.
     */
    private function handleLinkPage(RequestEvent $event, Request $request): void
    {
        $stat  = $this->findStat($request);
        $email = $stat?->getEmail();
        if (!$stat || !$this->service->handlesAllPaths($email)) {
            return;
        }

        $urlEmail   = (string) $request->attributes->get('urlEmail', '');
        $secretHash = (string) $request->attributes->get('secretHash', '');
        if ('' !== $urlEmail && !$this->addressMatches($urlEmail, $secretHash, (string) $stat->getEmailAddress())) {
            $event->setResponse(new Response('Forbidden', Response::HTTP_FORBIDDEN));

            return;
        }

        $state = 'confirm';
        if ($this->isPagePost($request)) {
            try {
                $state = $this->applyPageChoice($stat, (string) $request->request->get(self::PAGE_FIELD));
            } catch (\Throwable $e) {
                // let core handle it: the contact asked to unsubscribe, core blocks
                $this->logger->error('JotaworksDoi: link page unsubscribe failed, handing over to core', ['exception' => $e->getMessage()]);

                return;
            }
        }

        $event->setResponse($this->renderPage($request, $stat, $state));
    }

    /**
     * @return string page state after the action: done_list | done_domain
     */
    private function applyPageChoice(Stat $stat, string $choice): string
    {
        if ('domain' === $choice) {
            $this->service->unsubscribeSenderDomain($stat, ListUnsubscribeLog::CHANNEL_LINK);

            return 'done_domain';
        }
        $this->service->unsubscribe($stat, ListUnsubscribeLog::CHANNEL_LINK);

        return 'done_list';
    }

    private function renderPage(Request $request, Stat $stat, string $state): Response
    {
        $email    = $stat->getEmail();
        $category = $email?->getCategory();
        $lead     = $stat->getLead();
        $domain   = $email ? $this->categories->senderDomain($email) : '';
        // Not a newsletter (DOI, confirmation mails): the page offers only "all newsletters of <domain>" (2.9.0).
        $isNewsletter = $category && $this->categories->isNewsletterCategory((int) $category->getId());
        if ('confirm' === $state && $lead && $isNewsletter && $this->categories->isUnsubscribed($lead, (int) $category->getId())) {
            $state = 'done_list';
        }
        if ('done_list' === $state && !$isNewsletter) {
            $state = 'done_domain';
        }

        $html = $this->twig->render('@JotaworksDoi/Unsubscribe/category.html.twig', [
            'state'    => $state,
            'list'     => $isNewsletter ? $category->getTitle() : '',
            'domain'   => $domain,
            'address'  => $this->maskAddress((string) $stat->getEmailAddress()),
            'action'   => $request->getUri(),
            'field'    => self::PAGE_FIELD,
            'locale'   => substr((string) $request->getLocale(), 0, 2),
        ]);

        return new Response($html, Response::HTTP_OK, ['X-Robots-Tag' => 'noindex', 'Cache-Control' => 'no-store']);
    }

    private function findStat(Request $request): ?Stat
    {
        $idHash = (string) $request->attributes->get('idHash', '');
        $stat   = '' !== $idHash ? $this->emailModel->getEmailStatus($idHash) : null;

        return $stat instanceof Stat ? $stat : null;
    }

    /** Same condition as PublicController::unsubscribeAction(). */
    private function isOneClick(Request $request): bool
    {
        return $request->isMethod(Request::METHOD_POST) && 'One-Click' === $request->get('List-Unsubscribe');
    }

    private function isPagePost(Request $request): bool
    {
        return $request->isMethod(Request::METHOD_POST) && $request->request->has(self::PAGE_FIELD);
    }

    /** The URL address must be the address of the stat and its HMAC must match (MailHashHelper, secret_key). */
    private function addressMatches(string $urlEmail, string $secretHash, string $statAddress): bool
    {
        if ('' !== $statAddress && 0 !== strcasecmp($urlEmail, $statAddress)) {
            return false;
        }

        return hash_equals(
            MailHashHelper::getEmailHashForSecret($urlEmail, (string) $this->coreParametersHelper->get('secret_key')),
            $secretHash
        );
    }

    /** m***@example.com: shows whose subscription it is without printing the full address. */
    private function maskAddress(string $address): string
    {
        $at = strrpos($address, '@');
        if (false === $at || $at < 1) {
            return '';
        }

        return substr($address, 0, 1).'***'.substr($address, $at);
    }
}
