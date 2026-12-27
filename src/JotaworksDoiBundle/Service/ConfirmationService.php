<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\Service;

use MauticPlugin\JotaworksDoiBundle\Helper\DoiActionHelper;
use Psr\Log\LoggerInterface;

/**
 * Runs the DOI actions of a confirmed link exactly once (immediate click and delayed scanner check alike).
 */
class ConfirmationService
{
    private RequestStore $requests;

    private OldLinkGuard $guard;

    private DoiActionHelper $actions;

    private LoggerInterface $logger;

    public function __construct(RequestStore $requests, OldLinkGuard $guard, DoiActionHelper $actions, LoggerInterface $logger)
    {
        $this->requests = $requests;
        $this->guard    = $guard;
        $this->actions  = $actions;
        $this->logger   = $logger;
    }

    /**
     * @param array<string, mixed>    $config      link content; "request_id" is set for token links
     * @param \DateTimeInterface|null $confirmedAt time of the click when applied later by the worker
     *
     * @return int id of the contact the confirmation belongs to (the survivor after a merge)
     */
    public function confirm(array $config, ?\DateTimeInterface $confirmedAt = null): int
    {
        // new code, but mautic:plugins:reload has not run yet: behave as before
        if (!$this->requests->tableExists()) {
            return (int) ($this->actions->applyDoiActions($config, $confirmedAt) ?? $config['lead_id']);
        }

        $isOldLink = empty($config['request_id']);
        $request   = $isOldLink ? $this->requests->forOldLink($config) : $this->requests->find((int) $config['request_id']);
        if (!$request) {
            return (int) $config['lead_id'];
        }
        $config['lead_id'] = (int) $request['lead_id'];
        $id                = (int) $request['id'];

        if ($this->requests->isExpired($request, $confirmedAt) || !$this->requests->claim($id)) {
            return $config['lead_id'];
        }

        try {
            $objection = $isOldLink ? $this->guard->objection($config, $config['lead_id']) : null;
            if (null !== $objection) {
                $this->requests->block($id);
                $this->logger->info('JotaworksDoi: old DOI link not applied, '.$objection, ['lead_id' => $config['lead_id']]);

                return $config['lead_id'];
            }

            $leadId = (int) ($this->actions->applyDoiActions($config, $confirmedAt) ?? $config['lead_id']);
        } catch (\Throwable $e) {
            $this->requests->release($id);
            throw $e;
        }

        if ($this->actions->hasFailedActions()) {
            $this->requests->release($id);
        } else {
            $this->requests->complete($id, $confirmedAt);
        }

        return $leadId;
    }
}
