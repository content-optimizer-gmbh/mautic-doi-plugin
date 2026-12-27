<?php

namespace MauticPlugin\JotaworksDoiBundle\Helper;

use Mautic\LeadBundle\Event\ContactIdentificationEvent;
use Mautic\LeadBundle\LeadEvents;
use MauticPlugin\JotaworksDoiBundle\Event\DoiSuccessful;
use MauticPlugin\JotaworksDoiBundle\Helper\LeadHelper;
use MauticPlugin\JotaworksDoiBundle\DoiEvents;



class DoiActionHelper {

    protected $eventDispatcher;

    protected $ipLookupHelper;

    protected $pageModel;

    protected $emailModel;

    protected $auditLogModel;

    protected $leadModel;

    protected $request; 


    /** @var \Mautic\LeadBundle\Deduplicate\ContactMerger|null */
    protected $contactMerger;

    /** @var \Psr\Log\LoggerInterface|null */
    protected $logger;

    /** 2.7.0: lifts category (list) unsubscribes on confirmation; null in callers that do not pass it */
    private $categoryUnsubscriber;

    /** 2.13.0: an action of the last confirmation failed and was only logged */
    private $actionFailed = false;

    /** 2.12.0: keeps the proof of the confirmation outside of the audit log */
    private $consentStore;

    public function __construct($eventDispatcher, $ipLookupHelper, $pageModel, $emailModel, $auditLogModel, $leadModel, $request, $contactMerger = null, $logger = null, $categoryUnsubscriber = null, $consentStore = null ) 
    {
        $this->consentStore = $consentStore;
        $this->categoryUnsubscriber = $categoryUnsubscriber;
        $this->contactMerger = $contactMerger;
        $this->logger = $logger;
        $this->eventDispatcher = $eventDispatcher;
        $this->ipLookupHelper = $ipLookupHelper;
        $this->pageModel = $pageModel;
        $this->emailModel = $emailModel;
        $this->auditLogModel = $auditLogModel;
        $this->leadModel = $leadModel;
        $this->request = $request->getCurrentRequest();
    }

    public function setRequest($request)
    {
        $this->request = $request;
    }    

    /**
     * @param \DateTimeInterface|null $confirmedAt time of the human click when applied later by the
     *                                         Messenger worker; null = now (immediate confirmation)
     */
    public function applyDoiActions($config, ?\DateTimeInterface $confirmedAt = null) 
    {

        $this->actionFailed = false;
        $this->logDoiSuccess($config, $confirmedAt);
        // the confirmed address may belong to a contact that already exists: merge, go on with the winner
        $config['lead_id'] = $this->updateLead($config, $confirmedAt);
        $this->convertDncToListUnsubscribes($config);
        $this->removeDNC($this->confirmedEmail($config));
        $this->resubscribeCategories($config);
        $this->identifyLead($config['lead_id']);          
        $this->trackPageHit($config);
        $this->fireWebhook($config);

        // the contact that survived a possible merge, e.g. for contact tokens in the success URL
        return $config['lead_id'];
    }

    public function hasFailedActions(): bool
    {
        return $this->actionFailed;
    }

    /**
     * 2.8.0: a contact with an email DNC (unsubscribed, bounced or manual) who confirms a sign-up for a
     * list gets that list only. Before the DNC is removed, the contact is unsubscribed from every
     * newsletter category; resubscribeCategories() then lifts the categories of this DOI action again.
     * Only when the action names re-subscribe categories: without them the DNC removal works as before.
     * Errors are logged; the confirmation itself goes on.
     */
    public function convertDncToListUnsubscribes($config): void
    {
        $keep = array_filter(array_map('intval', (array) ($config['resubscribeCategories'] ?? [])));
        if (!$keep || !$this->categoryUnsubscriber) {
            return;
        }
        try {
            $lead = $this->leadModel->getEntity($config['lead_id']);
            if (!$lead || \Mautic\LeadBundle\Entity\DoNotContact::IS_CONTACTABLE === $this->leadModel->isContactable($lead, 'email')) {
                return;
            }
            $others = array_values(array_diff($this->categoryUnsubscriber->newsletterCategories(), $keep));
            $this->categoryUnsubscriber->unsubscribe($lead, $others, 'doi', null, 'dnc');
        } catch (\Throwable $e) {
            $this->actionFailed = true;
            if ($this->logger) {
                $this->logger->error('JotaworksDoi: converting DNC to list unsubscribes failed', ['exception' => $e->getMessage()]);
            }
        }
    }

    /**
     * 2.7.0: a confirmed sign-up lifts the category unsubscribes chosen in the DOI action
     * ("Kategorien wieder abonnieren"). Errors are logged; the confirmation itself goes on.
     */
    public function resubscribeCategories($config): void
    {
        $ids = array_filter(array_map('intval', (array) ($config['resubscribeCategories'] ?? [])));
        if (!$ids || !$this->categoryUnsubscriber) {
            return;
        }
        try {
            $lead = $this->leadModel->getEntity($config['lead_id']);
            if ($lead) {
                $this->categoryUnsubscriber->resubscribe($lead, $ids, 'doi');
            }
        } catch (\Throwable $e) {
            $this->actionFailed = true;
            if ($this->logger) {
                $this->logger->error('JotaworksDoi: re-subscribe of categories failed', ['exception' => $e->getMessage()]);
            }
        }
    }

    public function fireWebhook($config) 
    {        
        $lead = $this->leadModel->getEntity($config['lead_id']);
        if(!$lead)
        {
            return;
        }
                
        $formId       = isset($config['form_id']) && (int) $config['form_id'] > 0 ? (int) $config['form_id'] : null;
        $submissionId = isset($config['submission_id']) && (int) $config['submission_id'] > 0 ? (int) $config['submission_id'] : null;

        $doiEvent = new DoiSuccessful($lead, $config, $formId, $submissionId);
        $this->eventDispatcher->dispatch($doiEvent, DoiEvents::DOI_SUCCESSFUL);
    }

    public function trackPageHit($config) 
    {

        if($this->request)
        {
            $lead = $this->leadModel->getEntity($config['lead_id']);
            if(!$lead)
            {
                return;
            }

            $this->request->request->set('page_url', $config['url']);
            $this->request->query->set('page_url', $config['url']);            
                    
            $this->pageModel->hitPage(null, $this->request, $code = '200', $lead );            
        }

    }

    public function identifyLead($leadId) 
    {
        $clickthrough = ['leadId' => $leadId ];

        $event = new ContactIdentificationEvent($clickthrough);

        $this->eventDispatcher->dispatch($event, LeadEvents::ON_CLICKTHROUGH_IDENTIFICATION);
    }

    /**
     * 2.9.2: address of the contact after the confirmation. $config['leadEmail'] is read before updateLead(), so with
     * email_validate it is still empty (or an old address) and the DNC of the confirmed contact would stay.
     */
    private function confirmedEmail($config): string
    {
        $lead  = $this->leadModel->getEntity($config['lead_id']);
        $email = $lead ? (string) $lead->getEmail() : '';

        return '' !== $email ? $email : (string) ($config['leadEmail'] ?? '');
    }

    public function removeDNC($email)
    {
        $this->emailModel->removeDoNotContact($email);  
    }

    public function logDoiSuccess($config, ?\DateTimeInterface $confirmedAt = null)
    {
        $ip = $this->ipLookupHelper->getIpAddressFromRequest();
        $log = [
            'bundle'    => 'lead',
            'object'    => 'doi',
            'objectId'  => $config['lead_id'],
            'action'    => 'confirm_doi',
            'details'   => $config,
            'ipAddress' => $ip,
        ];
        $this->auditLogModel->writeToLog($log); 
        $this->recordConsent($config, (string) $ip, $confirmedAt);
    }

    /**
     * The audit log above is history and gets cleaned up; this row is the proof. An error does not stop the
     * confirmation: the audit entry exists and jotaworks:doi:import-consents copies it later.
     */
    private function recordConsent($config, string $ip, ?\DateTimeInterface $confirmedAt): void
    {
        if (!$this->consentStore) {
            return;
        }
        try {
            if (!$this->consentStore->record((int) $config['lead_id'], $config, $ip, $confirmedAt) && $this->logger) {
                $this->logger->warning('JotaworksDoi: no contact for DOI proof', ['lead_id' => $config['lead_id']]);
            }
        } catch (\Throwable $e) {
            if ($this->logger) {
                $this->logger->error('JotaworksDoi: storing the DOI proof failed, run jotaworks:doi:import-consents', ['lead_id' => $config['lead_id'], 'exception' => $e->getMessage()]);
            }
        }
    }

    public function updateLead($config, ?\DateTimeInterface $confirmedAt = null): int {

        $addTags    = (!empty($config['add_tags'])) ? $config['add_tags'] : [];
        $removeTags = (!empty($config['remove_tags'])) ? $config['remove_tags'] : [];            
        $addTo      = (!empty($config['addToLists'])) ? $config['addToLists']: [];
        $removeFrom = (!empty($config['removeFromLists'])) ? $config['removeFromLists']: [];
        $leadFieldUpdate = (!empty($config['leadFieldUpdate'])) ? $config['leadFieldUpdate']: [];
        $leadFieldUpdateBefore = (!empty($config['leadFieldUpdateBefore'])) ? $config['leadFieldUpdateBefore']: [];

        $lead = $this->leadModel->getEntity($config['lead_id']);
        if(!$lead)
        {
            return (int) $config['lead_id'];
        }

        // Change Tags (if any)
        if(!empty($addTags)|| !empty($removeTags)){
            $this->leadModel->modifyTags($lead, $addTags, $removeTags);
        }


        // Add to Lists (if any)
        if (!empty($addTo)) {
            $this->leadModel->addToLists($lead, $addTo);
        }

        // Remove from Lists (if any)
        if (!empty($removeFrom)) {
    	        $this->leadModel->removeFromLists($lead, $removeFrom);
        }       

        //Update lead value (if any)
        if( !empty($leadFieldUpdate) )
        {
            $ip = $this->ipLookupHelper->getIpAddressFromRequest();            
            $skipped = LeadHelper::leadFieldUpdate($leadFieldUpdate, $this->leadModel, $lead, $ip, $confirmedAt );
            if ($skipped && $this->logger) {
                $this->logger->warning('JotaworksDoi: lead_field_update skipped, placeholder not resolved (contact field missing?)',
                    ['lead_id' => $lead->getId(), 'fields' => $skipped]);
            }
        }

        return $this->mergeWithExisting($lead);
    }

    /**
     * Double opt-in with email_validate: the form only stores the address in email_validate, the confirmation copies
     * it to email. If another contact already has that email, both are merged (the older contact wins, Mautic's
     * ContactMerger moves history, tags, segments). Exact match only: no "+suffix" fallback.
     *
     * @return int id of the contact the DOI continues with
     */
    public function mergeWithExisting($lead): int
    {
        $email = (string) $lead->getEmail();
        if ('' === $email || null === $this->contactMerger) {
            return (int) $lead->getId();
        }
        $others = array_filter(
            (array) $this->leadModel->getRepository()->getLeadsByFieldValue('email', $email),
            fn ($other) => (int) $other->getId() !== (int) $lead->getId()
        );
        if (!$others) {
            return (int) $lead->getId();
        }
        usort($others, fn ($a, $b) => $a->getId() <=> $b->getId());
        $winner = $this->contactMerger->merge($others[0], $lead);
        if ($this->logger) {
            $this->logger->info('JotaworksDoi: confirmed contact merged into existing contact', ['loser' => $lead->getId(), 'winner' => $winner->getId()]);
        }

        return (int) $winner->getId();
    }

}
