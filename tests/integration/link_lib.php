<?php

// Helpers for the link tests. Used with the old plugin version (link_seed.php) and the new one.

require __DIR__.'/lib.php';

use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\Lead;

function doiMail(): int
{
    global $p;
    $id = (int) one("SELECT id FROM {$p}emails WHERE name = 'DOI test'");
    if ($id) {
        return $id;
    }
    $mail = new Email();
    $mail->setName('DOI test');
    $mail->setSubject('Please confirm');
    $mail->setEmailType('template');
    $mail->setTemplate('mautic_code_mode');
    $mail->setCustomHtml('<html><body><a href="{doi_url}">Confirm</a></body></html>');
    $mail->setIsPublished(true);
    $mail->setPublicPreview(true);
    service('mautic.email.model.email')->saveEntity($mail);

    return $mail->getId();
}

/** Sends a DOI mail like the campaign action does and returns the link path the recipient got. */
function sendDoi(Lead $lead, array $extra = []): string
{
    global $p;
    $data = doiConfig($lead, $extra + ['email_id' => doiMail()]);
    unset($data['leadEmail']);
    service('mautic.tracker.contact')->setSystemContact($lead);
    service('jw.doi.email.service')->sendDoiEmail($lead, ['email' => doiMail()], $data, []);

    return linkOf($lead);
}

/** Path of the link in the last DOI mail of the contact. */
function linkOf(Lead $lead): string
{
    global $p;
    $tokens = unserialize((string) one("SELECT tokens FROM {$p}email_stats WHERE lead_id = ? ORDER BY id DESC LIMIT 1", [$lead->getId()]));

    return (string) parse_url($tokens['{doi_url}'], PHP_URL_PATH);
}

function unsubscribe(Lead $lead): void
{
    service('mautic.lead.model.dnc')->addDncForContact($lead->getId(), 'email', Mautic\LeadBundle\Entity\DoNotContact::UNSUBSCRIBED, 'test');
}
