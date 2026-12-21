<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\EventListener;

use Mautic\FormBundle\Event\FormBuilderEvent;
use Mautic\FormBundle\Event\SubmissionEvent;
use Mautic\FormBundle\FormEvents;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\JotaworksDoiBundle\Entity\ListUnsubscribeLog;
use MauticPlugin\JotaworksDoiBundle\Form\Type\CategoryUnsubscribeActionType;
use MauticPlugin\JotaworksDoiBundle\Service\CategoryUnsubscriber;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Form action "Von Newsletter-Kategorien abmelden" (2.7.0): category (list) unsubscribe from a web form,
 * replaces "change segments" (lead.changelist) in unsubscribe forms. No DNC, segments stay untouched.
 */
class CategoryFormActionSubscriber implements EventSubscriberInterface
{
    public const ACTION = 'jw.doi.category.unsubscribe';

    public function __construct(
        private CategoryUnsubscriber $categories,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            FormEvents::FORM_ON_BUILD            => ['onFormBuild', 0],
            FormEvents::ON_EXECUTE_SUBMIT_ACTION => ['onSubmit', 0],
        ];
    }

    public function onFormBuild(FormBuilderEvent $event): void
    {
        $event->addSubmitAction(self::ACTION, [
            'group'       => 'mautic.lead.lead.submitaction',
            'label'       => 'jw.doi.form.action.category_unsubscribe',
            'description' => 'jw.doi.form.action.category_unsubscribe.descr',
            'formType'    => CategoryUnsubscribeActionType::class,
            'eventName'   => FormEvents::ON_EXECUTE_SUBMIT_ACTION,
        ]);
    }

    public function onSubmit(SubmissionEvent $event): void
    {
        if (!$event->checkContext(self::ACTION)) {
            return;
        }

        $lead = $event->getSubmission()->getLead();
        if (!$lead instanceof Lead || !$lead->getId()) {
            return;
        }

        $config = $event->getActionConfig();
        $ids    = $this->chosenCategories($event, (string) ($config['category_field'] ?? ''));
        if ([] === $ids) {
            $ids = array_map('intval', (array) ($config['categories'] ?? []));
        }
        if ([] === $ids) {
            $this->logger->warning('JotaworksDoi: category unsubscribe form action without categories', ['form_id' => $event->getForm()->getId()]);

            return;
        }

        $this->categories->unsubscribe($lead, $ids, ListUnsubscribeLog::CHANNEL_FORM);
    }

    /**
     * @return int[] category IDs submitted in the configured form field (empty when not set or not filled)
     */
    private function chosenCategories(SubmissionEvent $event, string $alias): array
    {
        $alias = trim($alias);
        if ('' === $alias) {
            return [];
        }
        $value = $event->getResults()[$alias] ?? null;
        if (is_string($value)) {
            $value = preg_split('/[,|]/', $value) ?: [];
        }

        return array_values(array_filter(array_map('intval', (array) $value)));
    }
}
