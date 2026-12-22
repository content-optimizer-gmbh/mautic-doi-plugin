<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Event\CategoryChangeEvent;
use Mautic\LeadBundle\LeadEvents;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\JotaworksDoiBundle\Entity\ListUnsubscribeLog;
use MauticPlugin\JotaworksDoiBundle\Integration\JotaworksDoiIntegration;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Category (list) unsubscribe and re-subscribe (2.7.0).
 *
 * Mautic skips contacts with lead_categories.manually_removed = 1 for the email's category when it
 * sends segment emails (EmailRepository::getCategoryUnsubscribedLeadsQuery) and campaign emails
 * (CampaignSubscriber). Segment memberships stay untouched, so no "manually removed" segment row is
 * left behind and a re-subscribe only has to reset the category.
 *
 * Written with DBAL instead of LeadModel::addToCategory(): with $subscribedFlag = false that method
 * creates missing rows only and leaves an existing subscribed row unchanged.
 */
class CategoryUnsubscriber
{
    public function __construct(
        private EntityManagerInterface $em,
        private EventDispatcherInterface $dispatcher,
        private CoreParametersHelper $coreParametersHelper,
        private LoggerInterface $logger,
        private ?IntegrationHelper $integrationHelper = null,
    ) {
    }

    /**
     * Categories set as lists in the plugin settings (2.10.0). They count as newsletters before the first
     * segment email was sent, and for lists that only consist of campaign emails.
     *
     * @return int[]
     */
    public function configuredLists(): array
    {
        $integration = $this->integrationHelper?->getIntegrationObject(JotaworksDoiIntegration::INTEGRATION_NAME);
        $settings    = $integration instanceof JotaworksDoiIntegration ? $integration->getIntegrationSettings()?->getFeatureSettings() : null;
        $ids         = is_array($settings) ? (array) ($settings[JotaworksDoiIntegration::FEATURE_ONECLICK_LISTS] ?? []) : [];

        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /**
     * @param int[] $categoryIds
     *
     * @return int[] categories that were changed (empty = all were unsubscribed already)
     */
    public function unsubscribe(Lead $lead, array $categoryIds, string $channel, ?int $emailId = null, string $scope = 'list'): array
    {
        $changed = [];
        foreach ($this->existingCategories($categoryIds) as $category) {
            $row = $this->membership($lead, (int) $category->getId());
            if ($row && !empty($row['manually_removed'])) {
                continue;
            }
            $this->writeMembership($lead, (int) $category->getId(), $row, false);
            $this->log($lead, (int) $category->getId(), ListUnsubscribeLog::ACTION_UNSUBSCRIBE, $channel, $emailId, $scope);
            $this->dispatch($lead, $category, false);
            $changed[] = (int) $category->getId();
        }

        return $changed;
    }

    /**
     * Lifts a category unsubscribe (e.g. after a confirmed DOI). Categories without an unsubscribe stay as they are.
     *
     * @param int[] $categoryIds
     *
     * @return int[] categories that were re-subscribed
     */
    public function resubscribe(Lead $lead, array $categoryIds, string $channel, ?int $emailId = null): array
    {
        $changed = [];
        foreach ($this->existingCategories($categoryIds) as $category) {
            $row = $this->membership($lead, (int) $category->getId());
            if (!$row || empty($row['manually_removed'])) {
                continue;
            }
            $this->writeMembership($lead, (int) $category->getId(), $row, true);
            $this->log($lead, (int) $category->getId(), ListUnsubscribeLog::ACTION_RESUBSCRIBE, $channel, $emailId, 'list');
            $this->dispatch($lead, $category, true);
            $changed[] = (int) $category->getId();
        }

        return $changed;
    }

    /**
     * Status per newsletter category for the contact page: categories of published segment emails plus every
     * category the contact has a row for; date and path of the last logged change.
     *
     * @return list<array{id: int, title: string, unsubscribed: bool, date: ?string, channel: ?string, scope: ?string}>
     */
    public function overview(Lead $lead): array
    {
        $p    = MAUTIC_TABLE_PREFIX;
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT c.id, c.title, lc.manually_removed, lc.date_added,
                    (SELECT l.channel FROM {$p}".ListUnsubscribeLog::TABLE_NAME." l
                      WHERE l.lead_id = :lead AND l.category_id = c.id ORDER BY l.id DESC LIMIT 1) AS channel,
                    (SELECT l.scope FROM {$p}".ListUnsubscribeLog::TABLE_NAME." l
                      WHERE l.lead_id = :lead AND l.category_id = c.id ORDER BY l.id DESC LIMIT 1) AS scope,
                    (SELECT l.action FROM {$p}".ListUnsubscribeLog::TABLE_NAME." l
                      WHERE l.lead_id = :lead AND l.category_id = c.id ORDER BY l.id DESC LIMIT 1) AS action
               FROM {$p}categories c
               LEFT JOIN {$p}lead_categories lc ON lc.category_id = c.id AND lc.lead_id = :lead
              WHERE lc.id IS NOT NULL
                 OR c.id IN (:lists)
                 OR c.id IN (SELECT e.category_id FROM {$p}emails e
                              WHERE e.category_id IS NOT NULL AND e.is_published = 1 AND e.email_type = 'list')
              ORDER BY c.title",
            ['lead' => $lead->getId(), 'lists' => $this->configuredLists() ?: [0]],
            ['lists' => ArrayParameterType::INTEGER]
        );

        return array_map(static function (array $r): array {
            $unsubscribed = !empty($r['manually_removed']);
            // The last logged change explains the status only when it points the same way; otherwise the row was
            // changed outside the plugin (Mautic's Preferences dialog, import, API).
            $logged = $unsubscribed
                ? ListUnsubscribeLog::ACTION_UNSUBSCRIBE === $r['action']
                : ListUnsubscribeLog::ACTION_RESUBSCRIBE === $r['action'];
            $channel = $logged ? $r['channel'] : (null !== $r['date_added'] ? 'manual' : null);

            return [
                'id'           => (int) $r['id'],
                'title'        => (string) $r['title'],
                'unsubscribed' => $unsubscribed,
                'date'         => $r['date_added'] ?: null,
                'channel'      => $channel ?: null,
                'scope'        => $logged ? ($r['scope'] ?: null) : null,
            ];
        }, $rows);
    }

    /**
     * Categories of newsletter (segment) emails that were sent at least once (2.8.0). Unsent list emails
     * do not count: a stray draft must not turn a template category (e.g. the DOI mails) into a list.
     *
     * @return int[]
     */
    public function newsletterCategories(): array
    {
        // No cache: workers live long, and a new newsletter category must count from its first send on.
        return $this->loadNewsletterCategories();
    }

    /** True for a category of sent newsletters, false for template categories such as the DOI mails (2.9.0). */
    public function isNewsletterCategory(int $categoryId): bool
    {
        return in_array($categoryId, $this->newsletterCategories(), true);
    }

    /** @return int[] */
    private function loadNewsletterCategories(): array
    {
        $sent = array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT category_id FROM '.MAUTIC_TABLE_PREFIX."emails WHERE category_id IS NOT NULL AND email_type = 'list' AND sent_count > 0"
        ));

        return array_values(array_unique(array_merge($sent, $this->configuredLists())));
    }

    public function isUnsubscribed(Lead $lead, int $categoryId): bool
    {
        $row = $this->membership($lead, $categoryId);

        return $row && !empty($row['manually_removed']);
    }

    /**
     * All categories of published emails that are sent from the same domain as this email
     * (from address of the email, else the system sender mailer_from_email).
     *
     * @return int[]
     */
    public function categoriesOfSenderDomain(Email $email): array
    {
        $domain = $this->senderDomain($email);
        if ('' === $domain) {
            return $email->getCategory() ? [(int) $email->getCategory()->getId()] : [];
        }

        // Newsletters only (segment emails that were sent, published or not): a DOI or event email of the same
        // domain must not be blocked, otherwise a later sign-up could never be confirmed (2.9.0: sent ones only, so a
        // stray unsent draft cannot pull a template category such as the DOI mails in).
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT DISTINCT category_id, from_address FROM ".MAUTIC_TABLE_PREFIX."emails
              WHERE category_id IS NOT NULL
                AND ((email_type = 'list' AND sent_count > 0) OR category_id IN (:lists))",
            ['lists' => $this->configuredLists() ?: [0]],
            ['lists' => ArrayParameterType::INTEGER]
        );
        $ids = [];
        foreach ($rows as $row) {
            if ($this->domainOf((string) $row['from_address']) === $domain) {
                $ids[] = (int) $row['category_id'];
            }
        }
        if ($email->getCategory() && $this->isNewsletterCategory((int) $email->getCategory()->getId())) {
            $ids[] = (int) $email->getCategory()->getId();
        }

        return array_values(array_unique($ids));
    }

    public function senderDomain(Email $email): string
    {
        return $this->domainOf((string) $email->getFromAddress());
    }

    /** Domain of an address; an empty address stands for the system sender. */
    private function domainOf(string $address): string
    {
        $address = trim($address);
        if ('' === $address) {
            $address = (string) $this->coreParametersHelper->get('mailer_from_email');
        }
        $at = strrpos($address, '@');

        return false === $at ? '' : strtolower(substr($address, $at + 1));
    }

    /**
     * @param int[] $categoryIds
     *
     * @return Category[]
     */
    private function existingCategories(array $categoryIds): array
    {
        $categories = [];
        foreach (array_unique(array_map('intval', $categoryIds)) as $id) {
            $category = $id > 0 ? $this->em->find(Category::class, $id) : null;
            if ($category instanceof Category) {
                $categories[] = $category;
            }
        }

        return $categories;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function membership(Lead $lead, int $categoryId): ?array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT id, manually_removed, manually_added FROM '.MAUTIC_TABLE_PREFIX.'lead_categories
              WHERE lead_id = :lead AND category_id = :category ORDER BY id LIMIT 1',
            ['lead' => $lead->getId(), 'category' => $categoryId]
        );

        return $row ?: null;
    }

    /**
     * @param array<string, mixed>|null $row existing membership row
     */
    private function writeMembership(Lead $lead, int $categoryId, ?array $row, bool $subscribed): void
    {
        $conn   = $this->em->getConnection();
        $values = [
            'manually_removed' => $subscribed ? 0 : 1,
            'manually_added'   => $subscribed ? 1 : 0,
            'date_added'       => gmdate('Y-m-d H:i:s'),
        ];
        if ($row) {
            $conn->update(MAUTIC_TABLE_PREFIX.'lead_categories', $values, ['id' => (int) $row['id']]);

            return;
        }
        $conn->insert(MAUTIC_TABLE_PREFIX.'lead_categories', $values + ['lead_id' => $lead->getId(), 'category_id' => $categoryId]);
    }

    private function log(Lead $lead, int $categoryId, string $action, string $channel, ?int $emailId, string $scope): void
    {
        try {
            $this->em->getConnection()->insert(MAUTIC_TABLE_PREFIX.ListUnsubscribeLog::TABLE_NAME, [
                'lead_id'     => $lead->getId(),
                'category_id' => $categoryId,
                'email_id'    => $emailId,
                'action'      => $action,
                'channel'     => $channel,
                'scope'       => $scope,
                'date_added'  => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // The unsubscribe itself is done; a missing log row must not undo it.
            $this->logger->error('JotaworksDoi: list unsubscribe log failed', ['exception' => $e->getMessage()]);
        }
    }

    private function dispatch(Lead $lead, Category $category, bool $added): void
    {
        try {
            $this->dispatcher->dispatch(new CategoryChangeEvent($lead, $category, $added), LeadEvents::LEAD_CATEGORY_CHANGE);
        } catch (\Throwable $e) {
            $this->logger->warning('JotaworksDoi: category change event failed', ['exception' => $e->getMessage()]);
        }
    }

    /**
     * @param int[] $categoryIds
     *
     * @return array<int, string> id => title
     */
    public function titles(array $categoryIds): array
    {
        if ([] === $categoryIds) {
            return [];
        }
        $rows = $this->em->getConnection()->fetchAllKeyValue(
            'SELECT id, title FROM '.MAUTIC_TABLE_PREFIX.'categories WHERE id IN (:ids) ORDER BY title',
            ['ids' => array_map('intval', $categoryIds)],
            ['ids' => ArrayParameterType::INTEGER]
        );

        return array_map('strval', $rows);
    }
}
