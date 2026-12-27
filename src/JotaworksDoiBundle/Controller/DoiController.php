<?php

/*
 * @copyright   2014 Mautic Contributors. All rights reserved
 * @author      Mautic
 *
 * @link        http://mautic.org
 *
 * @license     GNU/GPLv3 http://www.gnu.org/licenses/gpl-3.0.html
 */

namespace MauticPlugin\JotaworksDoiBundle\Controller;

use Mautic\CoreBundle\Controller\FormController;
use Mautic\CoreBundle\Helper\EncryptionHelper;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\JotaworksDoiBundle\Helper\Base64Helper;
use Mautic\MessengerBundle\Queue\QueueService;
use MauticPlugin\JotaworksDoiBundle\QueueEvents;
use MauticPlugin\JotaworksDoiBundle\QueueName;
use MauticPlugin\JotaworksDoiBundle\Helper\DoiActionHelper;
use MauticPlugin\JotaworksDoiBundle\Helper\NotHumanClickHelper;
use MauticPlugin\JotaworksDoiBundle\Service\ConfirmationService;
use MauticPlugin\JotaworksDoiBundle\Service\DelayedConfirmationService;
use MauticPlugin\JotaworksDoiBundle\Service\RequestStore;

use Doctrine\Persistence\ManagerRegistry;
use Mautic\CoreBundle\Controller\AbstractFormController;
use Mautic\CoreBundle\Factory\ModelFactory;
use Mautic\CoreBundle\Helper\CookieHelper;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions as SecurityPermissions;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\CoreBundle\Translation\Translator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * Class DoiController.
 */
class DoiController extends AbstractFormController
{
    protected EncryptionHelper $encryptionHelper;
    protected LeadModel $leadModel;
    protected DoiActionHelper $doiActionHelper;
    protected NotHumanClickHelper $notHumanClickHelper;
    protected DelayedConfirmationService $delayedConfirmation;

    public function __construct(
        protected ManagerRegistry $doctrine,
        protected ModelFactory $modelFactory,
        UserHelper $userHelper,
        protected CoreParametersHelper $coreParametersHelper,
        protected EventDispatcherInterface $dispatcher,
        protected Translator $translator,
        private FlashBag $flashBag,
        private ?RequestStack $requestStack,
        SecurityPermissions $security, // not promoted: assigned by the parent constructor (7.1: ?CorePermissions, 7.2: CorePermissions)
        protected CookieHelper $cookieHelper,
        EncryptionHelper $encryptionHelper,
        LeadModel $leadModel,
        DoiActionHelper $doiActionHelper,
        NotHumanClickHelper $notHumanClickHelper,
        DelayedConfirmationService $delayedConfirmation,
        private ConfirmationService $confirmation,
        private RequestStore $requests
    ) {

        $this->encryptionHelper = $encryptionHelper;
        $this->leadModel = $leadModel;
        $this->doiActionHelper = $doiActionHelper;
        $this->notHumanClickHelper = $notHumanClickHelper;
        $this->delayedConfirmation = $delayedConfirmation;

        parent::__construct(
            $doctrine,
            $modelFactory,
            $userHelper,
            $coreParametersHelper,
            $dispatcher,
            $translator,
            $flashBag,
            $requestStack,
            $security
        );
    }    

    /**
     * Old links carry the encrypted actions themselves.
     *
     * @return array<string, mixed>|null
     */
    private function decryptDoiActions(string $enc): ?array
    {
        try {
            $config = $this->encryptionHelper->decrypt(Base64Helper::prepare_base64_url_decode($enc), true);
        } catch (\Throwable $e) {
            return null;
        }

        return is_array($config) && !empty($config['lead_id']) ? $config : null;
    }

    /**
     * Content of a link: token (2.13.0) or encrypted actions.
     *
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null} config and request row of a token link
     */
    private function resolveLink(string $link): array
    {
        if (!RequestStore::isToken($link)) {
            return [$this->decryptDoiActions($link), null];
        }
        $request = $this->requests->tableExists() ? $this->requests->findByToken($link) : null;
        if (!$request) {
            return [null, null];
        }
        $config               = unserialize($request['config'], ['allowed_classes' => false]);
        $config['lead_id']    = (int) $request['lead_id'];
        $config['request_id'] = (int) $request['id'];

        return [$config, $request];
    }

    private function hintPage(string $reason, int $status): Response
    {
        $response = $this->delegateView([
            'viewParameters'  => ['reason' => $reason],
            'contentTemplate' => '@JotaworksDoi/Doi/expired.html.twig',
        ]);
        $response->setStatusCode($status);

        return $response;
    }

    /**
     * Doi confirmation action
     *
     * @param string $enc token or, for links sent before 2.13.0, the encrypted actions
     */
    public function indexAction($enc = false): Response
    {
        [$config, $request] = $this->resolveLink((string) $enc);
        if (null === $config) {
            return $this->hintPage('invalid', 404);
        }
        if ($request && $this->requests->isExpired($request)) {
            return $this->hintPage('expired', 410);
        }

        // the contact may have been merged since the link was sent
        $leadId = $this->requests->survivingContact((int) $config['lead_id']);
        $lead   = $leadId ? $this->leadModel->getEntity($leadId) : null;
        if (!$lead) {
            return $this->hintPage('invalid', 404);
        }
        $config['lead_id']   = $leadId;
        $config['leadEmail'] = $lead->getEmail();

        // A link confirms once; later clicks only see the success page. Link scanner protection (opt-in plugin
        // setting): apply the actions only after a delay and only if the bait link was not requested.
        if (!$request || RequestStore::CONFIRMED !== $request['status']) {
            if ($this->delayedConfirmation->isEnabled()) {
                $this->delayedConfirmation->dispatch($config);
            } else {
                $leadId = $this->confirmation->confirm($config);
            }
        }

        // Without a success URL in the DOI action a redirect would fail ("Cannot redirect to an empty URL", 500)
        // after the confirmation was already applied; show a plain confirmation page instead.
        $url = trim((string) ($config['url'] ?? ''));
        if ('' === $url) {
            return $this->delegateView([
                'viewParameters'  => [],
                'contentTemplate' => '@JotaworksDoi/Doi/confirmed.html.twig',
            ]);
        }

        // 302: a cached permanent redirect would hide the expiry of the link
        return $this->redirect($this->replaceContactTokens($url, (int) $leadId), 302);
    }

    /**
     * Replaces {contactfield=alias} in the success URL with the URL-encoded value of the confirmed contact,
     * e.g. a personal login link after the confirmation. Unknown fields become empty.
     */
    private function replaceContactTokens(string $url, int $leadId): string
    {
        if (false === strpos($url, '{contactfield=')) {
            return $url;
        }
        $lead   = $this->leadModel->getEntity($leadId);
        $fields = $lead ? $lead->getProfileFields() : [];

        return preg_replace_callback('/\{contactfield=([a-zA-Z0-9_]+)\}/', function (array $m) use ($fields): string {
            $value = $fields[$m[1]] ?? '';

            return rawurlencode(is_scalar($value) ? (string) $value : '');
        }, $url);
    }

    /**
     * Click bait action for email scanning bots
     *
     * @param string $hash
     */
    public function nothumanAction($hash = false)
    {
        $this->notHumanClickHelper->setClick($hash);

        return $this->delegateView([
            'viewParameters'  => [],
            'contentTemplate' => '@JotaworksDoi/Doi/nothuman.html.twig',
        ]);
    }

}
