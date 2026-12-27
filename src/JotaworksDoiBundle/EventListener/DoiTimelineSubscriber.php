<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\EventListener;

use Doctrine\DBAL\Connection;
use Mautic\LeadBundle\Entity\TimelineTrait;
use Mautic\LeadBundle\Event\LeadTimelineEvent;
use Mautic\LeadBundle\LeadEvents;
use MauticPlugin\JotaworksDoiBundle\Service\ConsentStore;
use MauticPlugin\JotaworksDoiBundle\Service\RequestStore;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Contact timeline: "DOI mail sent" (jw_doi_request) and "DOI confirmed" (jw_doi_consent). Both come from the
 * plugin's own tables, so the cleanup does not remove them.
 */
class DoiTimelineSubscriber implements EventSubscriberInterface
{
    use TimelineTrait;

    public const SENT      = 'jwdoi.sent';
    public const CONFIRMED = 'jwdoi.confirmed';

    private Connection $db;

    private RequestStore $requests;

    private ConsentStore $consents;

    private TranslatorInterface $translator;

    public function __construct(Connection $db, RequestStore $requests, ConsentStore $consents, TranslatorInterface $translator)
    {
        $this->db         = $db;
        $this->requests   = $requests;
        $this->consents   = $consents;
        $this->translator = $translator;
    }

    public static function getSubscribedEvents(): array
    {
        return [LeadEvents::TIMELINE_ON_GENERATE => ['onTimelineGenerate', 0]];
    }

    public function onTimelineGenerate(LeadTimelineEvent $event): void
    {
        $this->addEntries($event, self::SENT, $this->requests->tableExists(), RequestStore::TABLE, 'date_sent', 'ri-mail-send-line');
        $this->addEntries($event, self::CONFIRMED, $this->consents->tableExists(), ConsentStore::TABLE, 'date_added', 'ri-mail-check-line');
    }

    private function addEntries(LeadTimelineEvent $event, string $type, bool $available, string $table, string $dateColumn, string $icon): void
    {
        $name = $this->translator->trans('jw.doi.timeline.'.substr($type, 6));
        $event->addEventType($type, $name);
        if (!$available || !$event->isApplicable($type)) {
            return;
        }

        $query = $this->db->createQueryBuilder()
            ->select('t.id, t.lead_id, t.'.$dateColumn.' AS date_added')
            ->from(MAUTIC_TABLE_PREFIX.$table, 't')
            ->where('t.'.$dateColumn.' IS NOT NULL');
        if (self::SENT === $type) {
            $query->addSelect('e.id AS email_id, e.name AS email_name')
                ->leftJoin('t', MAUTIC_TABLE_PREFIX.'emails', 'e', 'e.id = t.email_id');
        }
        if ($event->getLeadId()) {
            $query->andWhere('t.lead_id = :leadId')->setParameter('leadId', $event->getLeadId());
        }

        $result = $this->getTimelineResults($query, $event->getQueryOptions(), 't.id', 't.'.$dateColumn, [], ['date_added'], null, null, 't.lead_id');
        $event->addToCounter($type, $result);
        if ($event->isEngagementCount()) {
            return;
        }

        foreach ($result['results'] ?? [] as $row) {
            $event->addEvent([
                'event'      => $type,
                'eventId'    => $type.$row['id'],
                'eventLabel' => empty($row['email_name']) ? $name : $name.': '.$row['email_name'],
                'eventType'  => $name,
                'timestamp'  => $row['date_added'],
                'icon'       => $icon,
                'contactId'  => $row['lead_id'],
            ]);
        }
    }
}
