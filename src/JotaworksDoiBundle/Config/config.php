<?php

return [
    'name'        => 'JotaWorks Double-Opt-In',
    'description' => 'Adds a robust and flexible way to add a double-opt-in process (DOI) to any form in Mautic.',
    'version'     => '2.13.1',
    'author'      => 'Sebastian Fahrenkrog (Content Optimizer GmbH)',
    'parameters' => [
        // Messenger transport for the delayed DOI confirmation (link scanner protection).
        // sync:// ignores the delay. For the protection to work set an async DSN in
        // config/local.php, e.g. 'doctrine://default?queue_name=jotaworks_doi', and run
        // a worker: bin/console messenger:consume jotaworks_doi (see README.md).
        'messenger_dsn_jotaworks_doi' => 'sync://',
    ],
    'services' => [
        'events' => [
            'jw.mautic.email.formbundle.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\FormSubscriber::class,
                'arguments' => [
                    '@jw.doi.email.service',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            // 2.10.0: personal DOI links are never click-tracked (Mautic would reuse the first recipient's link)
            'jw.doi.untracked_link.subscriber' => [
                'class' => \MauticPlugin\JotaworksDoiBundle\EventListener\UntrackedDoiLinkSubscriber::class,
                'tags'  => ['kernel.event_subscriber']
            ],
            // 2.3.0: bait link {jw_nothuman} in every sent mail when the link scanner protection is on
            'jw.doi.linkscanner.bait.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\LinkScannerBaitSubscriber::class,
                'arguments' => [
                    '@jw.doi.delayed_confirmation',
                    '@jw.doi.email.service',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            // 2.4.0: configurable RFC 8058 one-click unsubscribe
            'jw.doi.oneclick.request.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\OneClickRequestSubscriber::class,
                'arguments' => [
                    '@jw.doi.oneclick.service',
                    '@mautic.email.model.email',
                    '@mautic.helper.core_parameters',
                    '@translator',
                    '@monolog.logger.mautic',
                    '@jw.doi.category_unsubscriber',
                    '@twig',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            // 2.7.0: form action "Von Newsletter-Kategorien abmelden"
            'jw.doi.category.form_action.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\CategoryFormActionSubscriber::class,
                'arguments' => [
                    '@jw.doi.category_unsubscriber',
                    '@monolog.logger.mautic',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            // 2.7.0: complaints of JotaworksBounceBundle become list unsubscribes in mode "category"
            'jw.doi.complaint.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\ComplaintSubscriber::class,
                'arguments' => [
                    '@jw.doi.oneclick.service',
                    '@monolog.logger.mautic',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            // 2.7.0: keep list unsubscribes when contacts are merged (Mautic drops lead_categories of the loser)
            'jw.doi.contact.merge.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\ContactMergeSubscriber::class,
                'arguments' => ['@database_connection', '@monolog.logger.mautic'],
                'tags'      => ['kernel.event_subscriber']
            ],
            // 2.13.1: the list unsubscribe log goes with its contact (delete, mautic:maintenance:cleanup)
            'jw.doi.contact.delete.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\ContactDeleteSubscriber::class,
                'arguments' => ['@database_connection', '@translator'],
                'tags'      => ['kernel.event_subscriber']
            ],
            // 2.12.0: DOI proof follows a merge; table setup on plugin install
            'jw.doi.consent.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\ConsentSubscriber::class,
                'arguments' => ['@jw.doi.consent_store', '@jw.doi.request_store'],
                'tags'      => ['kernel.event_subscriber']
            ],
            // 2.13.0: "DOI mail sent" and "DOI confirmed" in the contact timeline
            'jw.doi.timeline.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\DoiTimelineSubscriber::class,
                'arguments' => ['@database_connection', '@jw.doi.request_store', '@jw.doi.consent_store', '@translator'],
                'tags'      => ['kernel.event_subscriber']
            ],
            // 2.7.0: tab "Newsletter-Listen" on the contact page
            'jw.doi.contact.list_tab.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\ContactListTabSubscriber::class,
                'arguments' => ['@jw.doi.category_unsubscriber'],
                'tags'      => ['kernel.event_subscriber']
            ],
            // 2.6.1: page hit queued for a contact that the DOI merge deleted moves to the surviving contact
            'jw.doi.merged_contact_hit.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\MergedContactHitSubscriber::class,
                'arguments' => [
                    '@doctrine.dbal.default_connection',
                    '@monolog.logger.mautic',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            'jw.doi.oneclick.header.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\ListUnsubscribeHeaderSubscriber::class,
                'arguments' => [
                    '@router',
                    '@mautic.helper.core_parameters',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            'jw.doi.unsubscribe_rule.email.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\UnsubscribeRuleEmailSubscriber::class,
                'arguments' => [
                    '@jw.doi.unsubscribe_rule.store',
                    '@monolog.logger.mautic',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            'jw.doi.oneclick.timeline.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\OneClickTimelineSubscriber::class,
                'arguments' => [
                    '@doctrine.orm.entity_manager',
                    '@translator',
                    '@router',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            'jw.mautic.campaign.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\CampaignSubscriber::class,
                'arguments' => [
                    '@jw.doi.email.service',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            'jw.mautic.email.report.doi' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\DoiReportSubscriber::class,
                'arguments' => [
                    '@mautic.lead.reportbundle.fields_builder',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            'jw.mautic.webhook.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\WebhookSubscriber::class,
                'arguments' => [
                    '@mautic.webhook.model.webhook',
                ],
                'tags'      => ['kernel.event_subscriber']
            ],
            'jw.mautic.queue.subscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\EventListener\QueueSubscriber::class,
                'arguments' => [
                    '@monolog.logger.mautic',
                    '@jw.doi.actionhelper',
                    '@jw.doi.nothumanclickhelper'
                ],
                'tags'      => ['kernel.event_subscriber']
            ]
        ],
        'forms' => [
            'jw.mautic.form.type.jw_emailsend_list' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Form\Type\EmailSendType::class,
                'arguments' => [
                    '@router',
                    '@translator'
                ],
                'tags'      => ['form.type']
            ],
            'jw.doi.form.type.category_unsubscribe_action' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Form\Type\CategoryUnsubscribeActionType::class,
                'tags'      => ['form.type']
            ],
        ],
        'helpers' => [
            'jw.doi.actionhelper' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Helper\DoiActionHelper::class,
                'arguments' => [
                    '@event_dispatcher',
                    '@mautic.helper.ip_lookup',
                    '@mautic.page.model.page',
                    '@mautic.email.model.email',
                    '@mautic.core.model.auditlog',
                    '@mautic.lead.model.lead',
                    '@request_stack',
                    '@mautic.lead.merger',
                    '@monolog.logger.mautic',
                    '@jw.doi.category_unsubscriber',
                    '@jw.doi.consent_store',
                ]
            ],
            'jw.doi.nothumanclickhelper' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Helper\NotHumanClickHelper::class,
                'arguments' => ['@mautic.helper.paths']
            ],
            'jw.doi.email.service' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Service\DoiEmailService::class,
                'arguments' => [
                    '@router',
                    '@mautic.helper.encryption',
                    '@mautic.email.model.email',
                    '@mautic.lead.model.lead',
                    '@mautic.tracker.contact',
                    '@event_dispatcher',
                    '@jw.doi.request_store',
                ]
            ]
        ],
        'other' => [
            // 2.13.0: short links (table jw_doi_request), each confirming once
            'jw.doi.request_store' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Service\RequestStore::class,
                'arguments' => ['@database_connection']
            ],
            'jw.doi.old_link_guard' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Service\OldLinkGuard::class,
                'arguments' => ['@database_connection', '@jw.doi.consent_store']
            ],
            'jw.doi.confirmation' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Service\ConfirmationService::class,
                'arguments' => ['@jw.doi.request_store', '@jw.doi.old_link_guard', '@jw.doi.actionhelper', '@monolog.logger.mautic']
            ],
            // 2.12.0: proof of DOI confirmations (table jw_doi_consent)
            'jw.doi.consent_store' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Service\ConsentStore::class,
                'arguments' => ['@database_connection', '@mautic.helper.core_parameters']
            ],
            'jw.doi.consent_import.command' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Command\ImportConsentsCommand::class,
                'arguments' => ['@jw.doi.consent_store'],
                'tag'       => 'console.command'
            ],
            // 2.4.0: one-click unsubscribe rules and actions
            'jw.doi.unsubscribe_rule.store' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Service\UnsubscribeRuleStore::class,
                'arguments' => ['@doctrine.orm.entity_manager']
            ],
            'jw.doi.oneclick.service' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Service\OneClickUnsubscribeService::class,
                'arguments' => [
                    '@mautic.helper.integration',
                    '@jw.doi.unsubscribe_rule.store',
                    '@mautic.email.model.email',
                    '@mautic.lead.model.lead',
                    '@mautic.lead.model.field',
                    '@mautic.campaign.model.campaign',
                    '@mautic.campaign.membership.manager',
                    '@doctrine.orm.entity_manager',
                    '@doctrine',
                    '@translator',
                    '@monolog.logger.mautic',
                    '@jw.doi.category_unsubscriber',
                ]
            ],
            // 2.7.0: category (list) unsubscribe
            'jw.doi.category_unsubscriber' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Service\CategoryUnsubscriber::class,
                'arguments' => [
                    '@doctrine.orm.entity_manager',
                    '@event_dispatcher',
                    '@mautic.helper.core_parameters',
                    '@monolog.logger.mautic',
                    '@mautic.helper.integration',
                ]
            ],
            // 2.7.0: mailto unsubscribe follows the mode "category"; everything else goes to the core processor
            'jw.doi.mailto_unsubscribe.processor' => [
                'class'            => \MauticPlugin\JotaworksDoiBundle\MonitoredEmail\MailtoUnsubscribeProcessor::class,
                'decoratedService' => [\Mautic\EmailBundle\MonitoredEmail\Processor\Unsubscribe::class, 'jw.doi.mailto_unsubscribe.processor.inner'],
                'arguments'        => [
                    '@jw.doi.mailto_unsubscribe.processor.inner',
                    '@mautic.message.search.contact',
                    '@jw.doi.oneclick.service',
                    '@monolog.logger.mautic',
                ]
            ],
            'jw.doi.form.extension.email_unsubscribe_rule' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Form\Extension\EmailUnsubscribeRuleExtension::class,
                'arguments' => ['@jw.doi.unsubscribe_rule.store', '@mautic.lead.model.field', '@jw.doi.oneclick.service', '@translator'],
                'tag'       => 'form.type_extension'
            ],
            // Link scanner protection (2.2.0): settings check + dispatch of the delayed confirmation
            'jw.doi.delayed_confirmation' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Service\DelayedConfirmationService::class,
                'arguments' => [
                    '@mautic.helper.integration',
                    '@messenger.bus.default',
                    '@mautic.helper.ip_lookup',
                    '@request_stack',
                    '@monolog.logger.mautic'
                ]
            ],
            // Handles DelayedDoiConfirmationMessage (transport jotaworks_doi, see DependencyInjection/)
            'jw.doi.delayed_confirmation.handler' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\MessageHandler\DelayedDoiConfirmationHandler::class,
                'arguments' => [
                    '@jw.doi.actionhelper',
                    '@jw.doi.nothumanclickhelper',
                    '@request_stack',
                    '@monolog.logger.mautic',
                    '@jw.doi.confirmation'
                ],
                'tag'       => 'messenger.message_handler'
            ]
        ],
        'integrations' => [
            // Name must match the file name JotaworksDoiIntegration.php (IntegrationHelper looks up mautic.integration.<name>)
            'mautic.integration.jotaworksdoi' => [
                'class'     => \MauticPlugin\JotaworksDoiBundle\Integration\JotaworksDoiIntegration::class,
                'arguments' => [
                    'event_dispatcher',
                    'mautic.helper.cache_storage',
                    'doctrine.orm.entity_manager',
                    'request_stack',
                    'router',
                    'translator',
                    'monolog.logger.mautic',
                    'mautic.helper.encryption',
                    'mautic.lead.model.lead',
                    'mautic.lead.model.company',
                    'mautic.helper.paths',
                    'mautic.core.model.notification',
                    'mautic.lead.model.field',
                    'mautic.plugin.model.integration_entity',
                    'mautic.lead.model.dnc',
                    'mautic.lead.field.fields_with_unique_identifier',
                ],
            ]
        ]
    ],
    'routes' => [
        'public' => [
            'jotaworks_doiauth_index' => [
                'path'       => '/doi/{enc}',
                'controller' => 'MauticPlugin\JotaworksDoiBundle\Controller\DoiController::indexAction',
                'defaults'   => [
                    '_controller' => 'MauticPlugin\JotaworksDoiBundle\Controller\DoiController::indexAction'
                ]
            ],
            'jotaworks_doiauth_nothuman' => [
                'path'       => '/nothuman/{hash}',
                'controller' => 'MauticPlugin\JotaworksDoiBundle\Controller\DoiController::nothumanAction',
                'defaults'   => [
                    '_controller' => 'MauticPlugin\JotaworksDoiBundle\Controller\DoiController::nothumanAction'
                ]
            ]
        ]
    ]
];
