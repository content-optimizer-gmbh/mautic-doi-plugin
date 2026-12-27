<?php

// Runs with the OLD plugin version: sends real long links that are clicked after the update.

require __DIR__.'/link_lib.php';

use Mautic\LeadBundle\Entity\Lead;

$links = [];
$send  = static function (string $name, array $extra = []) use (&$links): Lead {
    $lead         = contact($name.'@doi.test');
    $links[$name] = ['path' => sendDoi($lead, $extra), 'id' => $lead->getId()];

    return $lead;
};
$anHourAgo = static function (Lead $lead) use ($db, $p): void {
    $db->executeStatement("UPDATE {$p}email_stats SET date_sent = date_sent - INTERVAL 1 HOUR WHERE lead_id = ?", [$lead->getId()]);
};

$send('old-open');
$anHourAgo($lead = $send('old-unsub-after'));
unsubscribe($lead);

$lead = contact('old-unsub-before@doi.test');
unsubscribe($lead);
$db->executeStatement("UPDATE {$p}lead_donotcontact SET date_added = date_added - INTERVAL 1 DAY WHERE lead_id = ?", [$lead->getId()]);
$links['old-unsub-before'] = ['path' => sendDoi($lead), 'id' => $lead->getId()];

$lead = $send('old-confirmed');
confirm($lead, service('mautic.helper.encryption')->decrypt(strtr(rawurldecode(basename($links['old-confirmed']['path'])), '._-', '+/='), true));

$lead = $send('old-unknown');
$db->executeStatement("DELETE FROM {$p}email_stats WHERE lead_id = ?", [$lead->getId()]);
unsubscribe($lead);

$loser  = $send('old-merged');
$winner = contact('old-winner@doi.test');
service('mautic.lead.merger')->merge($winner, $loser);
$links['old-merged']['winner'] = $winner->getId();

$lead = $send('old-deleted');
service('mautic.lead.model.lead')->deleteEntity($lead);

// shows the behaviour before 2.13.0: every click runs the actions again and lifts a later unsubscribe
$repeat = contact('before@doi.test');
$url    = 'http://doi.test'.sendDoi($repeat);
$click  = static fn () => $kernel->handle(Symfony\Component\HttpFoundation\Request::create($url))->getStatusCode();
$click();
unsubscribe($repeat);
service('doctrine.orm.entity_manager')->clear(); // like a new request
$status = $click();
check('before the update: a second click removes the unsubscribe', false === one("SELECT 1 FROM {$p}lead_donotcontact WHERE lead_id = ?", [$repeat->getId()]), $status);

file_put_contents('/tmp/doi_links.json', json_encode($links));
check('seed: old links are long', strlen($links['old-open']['path']) > 200, $links['old-open']['path']);
finish();
