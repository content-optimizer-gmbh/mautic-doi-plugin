<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * Log of category (list) unsubscribes and re-subscribes (2.7.0).
 *
 * Mautic's per-email "unsubscribed" counter only counts DNC rows. A category unsubscribe sets no DNC,
 * so this table is the source for reports. Rows are written with DBAL by CategoryUnsubscriber; the
 * entity exists so a fresh plugin install creates the table from the metadata.
 */
class ListUnsubscribeLog
{
    public const TABLE_NAME = 'jw_doi_list_unsubscribe';

    public const ACTION_UNSUBSCRIBE = 'unsubscribe';
    public const ACTION_RESUBSCRIBE = 'resubscribe';

    /** How the request reached the plugin. */
    public const CHANNEL_ONECLICK  = 'oneclick';
    public const CHANNEL_LINK      = 'link';
    public const CHANNEL_MAILTO    = 'mailto';
    public const CHANNEL_COMPLAINT = 'complaint';
    /** ARF opt-out, e.g. Apple Mail's unsubscribe button (via JotaworksBounceBundle). */
    public const CHANNEL_OPTOUT    = 'optout';
    public const CHANNEL_FORM      = 'form';
    public const CHANNEL_DOI       = 'doi';

    private ?int $id = null;

    private int $leadId;

    private int $categoryId;

    private ?int $emailId = null;

    private string $action;

    private string $channel;

    private string $scope = 'list';

    private \DateTimeInterface $dateAdded;

    public function __construct(int $leadId, int $categoryId, string $action, string $channel)
    {
        $this->leadId     = $leadId;
        $this->categoryId = $categoryId;
        $this->action     = $action;
        $this->channel    = $channel;
        $this->dateAdded  = new \DateTime();
    }

    /**
     * @param ORM\ClassMetadata<self> $metadata
     */
    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);
        $builder->setTable(self::TABLE_NAME);
        $builder->addIndex(['lead_id'], 'jw_doi_list_unsub_lead');
        $builder->addIndex(['category_id', 'date_added'], 'jw_doi_list_unsub_category');
        $builder->addIndex(['email_id'], 'jw_doi_list_unsub_email');
        $builder->addId();
        $builder->addNamedField('leadId', Types::INTEGER, 'lead_id');
        $builder->addNamedField('categoryId', Types::INTEGER, 'category_id');
        $builder->addNamedField('emailId', Types::INTEGER, 'email_id', true);
        $builder->addNamedField('action', Types::STRING, 'action');
        $builder->addNamedField('channel', Types::STRING, 'channel');
        $builder->addNamedField('scope', Types::STRING, 'scope');
        $builder->addNamedField('dateAdded', Types::DATETIME_MUTABLE, 'date_added');
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
