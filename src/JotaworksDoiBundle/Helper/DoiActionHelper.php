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

    protected $logger;


    /** 1.4.3: keeps the proof of the confirmation outside of the audit log */
    private $consentStore;

    public function __construct($eventDispatcher, $ipLookupHelper, $pageModel, $emailModel, $auditLogModel, $leadModel, $request, $consentStore = null, $logger = null ) 
    {
        $this->consentStore = $consentStore;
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

    public function applyDoiActions($config) 
    {
        $this->logDoiSuccess($config);            
        $this->updateLead($config);
        $this->removeDNC($config['leadEmail']);           
        $this->identifyLead($config['lead_id']);          
        $this->trackPageHit($config);
        $this->fireWebhook($config);
    }

    public function fireWebhook($config) 
    {        
        $lead = $this->leadModel->getEntity($config['lead_id']);
        if(!$lead)
        {
            return;
        }
                
        $doiEvent = new DoiSuccessful($lead, $config);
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
        $this->eventDispatcher->dispatch(LeadEvents::ON_CLICKTHROUGH_IDENTIFICATION, $event);
    }

    public function removeDNC($email)
    {
        $this->emailModel->removeDoNotContact($email);  
    }

    public function logDoiSuccess($config)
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
        $this->recordConsent($config, (string) $ip);
    }

    /**
     * The audit log above is history and gets cleaned up; this row is the proof. An error does not stop the
     * confirmation: the audit entry exists and jotaworks:doi:import-consents copies it later.
     */
    private function recordConsent($config, string $ip): void
    {
        if (!$this->consentStore) {
            return;
        }
        try {
            if (!$this->consentStore->record((int) $config['lead_id'], $config, $ip) && $this->logger) {
                $this->logger->warning('JotaworksDoi: no contact for DOI proof', ['lead_id' => $config['lead_id']]);
            }
        } catch (\Throwable $e) {
            if ($this->logger) {
                $this->logger->error('JotaworksDoi: storing the DOI proof failed, run jotaworks:doi:import-consents', ['lead_id' => $config['lead_id'], 'exception' => $e->getMessage()]);
            }
        }
    }

    public function updateLead($config) {

        $addTags    = (!empty($config['add_tags'])) ? $config['add_tags'] : [];
        $removeTags = (!empty($config['remove_tags'])) ? $config['remove_tags'] : [];            
        $addTo      = (!empty($config['addToLists'])) ? $config['addToLists']: [];
        $removeFrom = (!empty($config['removeFromLists'])) ? $config['removeFromLists']: [];
        $leadFieldUpdate = (!empty($config['leadFieldUpdate'])) ? $config['leadFieldUpdate']: [];
        $leadFieldUpdateBefore = (!empty($config['leadFieldUpdateBefore'])) ? $config['leadFieldUpdateBefore']: [];

        $lead = $this->leadModel->getEntity($config['lead_id']);
        if(!$lead)
        {
            return;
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
            LeadHelper::leadFieldUpdate($leadFieldUpdate, $this->leadModel, $lead, $ip );               
        }
    }

}