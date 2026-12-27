<?php

// Short links, single use, expiry, old links, timeline. Run after link_seed.php and the plugin update.
// Clicks go over real HTTP to PHP's built-in web server (several workers, so that clicks can run in parallel).

require __DIR__.'/link_lib.php';

$old      = json_decode(file_get_contents('/tmp/doi_links.json'), true);
$requests = $p.'jw_doi_request';
$consents = $p.'jw_doi_consent';
// a router: without it the built-in server answers paths containing a dot (old links) with its own 404
file_put_contents('/tmp/doi_router.php', '<?php $_SERVER["SCRIPT_NAME"] = $_SERVER["PHP_SELF"] = "/index.php"; unset($_SERVER["PATH_INFO"]); require '.var_export($root.'/docroot/index.php', true).';');
$server = proc_open(
    'exec env PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:8099 -t '.escapeshellarg($root.'/docroot').' /tmp/doi_router.php',
    [1 => ['file', '/tmp/doi_server.log', 'a'], 2 => ['file', '/tmp/doi_server.log', 'a']],
    $pipes
);
sleep(1);

/** @return array<int, array{status:int, location:string, body:string}> */
function clicks(array $paths): array
{
    $multi   = curl_multi_init();
    $handles = [];
    foreach ($paths as $path) {
        $h = curl_init('http://127.0.0.1:8099'.$path);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['Host: doi.test'], CURLOPT_USERAGENT => 'Mozilla/5.0 (test)']);
        curl_multi_add_handle($multi, $h);
        $handles[] = $h;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.1);
    } while ($running);

    return array_map(static function ($h) {
        $raw = (string) curl_multi_getcontent($h);
        preg_match('/^Location: (.*)$/mi', $raw, $m);

        return ['status' => curl_getinfo($h, CURLINFO_HTTP_CODE), 'location' => trim($m[1] ?? ''), 'body' => $raw];
    }, $handles);
}

function click(string $path): array
{
    return clicks([$path])[0];
}

function proofs(int $leadId): int
{
    global $p;

    return (int) one("SELECT COUNT(*) FROM {$p}jw_doi_consent WHERE lead_id = ?", [$leadId]);
}

function tagged(int $leadId): bool
{
    global $p;

    return (bool) one("SELECT 1 FROM {$p}lead_tags_xref x JOIN {$p}lead_tags t ON t.id = x.tag_id WHERE x.lead_id = ? AND t.tag = 'doi-confirmed'", [$leadId]);
}

function dnc(int $leadId): bool
{
    global $p;

    return (bool) one("SELECT 1 FROM {$p}lead_donotcontact WHERE lead_id = ? AND channel = 'email'", [$leadId]);
}

function state(string $path): array
{
    global $db, $p;

    return $db->fetchAssociative("SELECT * FROM {$p}jw_doi_request WHERE token_hash = ?", [hash('sha256', basename($path))]) ?: [];
}

echo "-- create\n";
$a    = contact('a@doi.test');
$path = sendDoi($a);
check('link is short: /doi/ + 22 characters', 1 === preg_match('~^/doi/[A-Za-z0-9_-]{22}$~', $path), $path);
$row = state($path);
check('only the hash is stored', $row && 0 === (int) one("SELECT COUNT(*) FROM {$requests} WHERE config LIKE ? OR token_hash = ?", ['%'.basename($path).'%', basename($path)]));
check('snapshot, send date, 30 days by default', 'pending' === $row['status'] && null !== $row['date_sent']
    && 30 * 86400 === strtotime($row['date_expires']) - strtotime($row['date_sent']) && ['doi-confirmed'] === unserialize($row['config'])['add_tags'], $row);
$never = contact('never@doi.test');
check('validity 0 = no expiry', null === state(sendDoi($never, ['link_validity_days' => 0]))['date_expires']);
check('no click tracking for the link', 0 === (int) one("SELECT COUNT(*) FROM {$p}page_redirects WHERE url LIKE '%doi%'"));
$b     = contact('b@doi.test');
$pathB = sendDoi($b);
check('every recipient gets an own token', $pathB !== $path);
$before = (int) one("SELECT COUNT(*) FROM {$requests}");
$preview = click('/email/preview/'.doiMail());
check('preview shows the placeholder and creates no token', 200 === $preview['status'] && false !== strpos($preview['body'], '{doi_url}')
    && $before === (int) one("SELECT COUNT(*) FROM {$requests}"), $preview['status']);

echo "-- confirm\n";
$r = click($path);
check('first click redirects and applies', 302 === $r['status'] && 'http://doi.test/thanks' === $r['location'] && tagged($a->getId()) && 1 === proofs($a->getId()), $r);
$row = state($path);
check('send and confirmation time recorded', 'confirmed' === $row['status'] && null !== $row['date_confirmed'], $row);
unsubscribe($a);
$r = click($path);
check('second click: same redirect, unsubscribe stays, nothing runs again', 302 === $r['status'] && 'http://doi.test/thanks' === $r['location'] && dnc($a->getId()) && 1 === proofs($a->getId()));
$many = clicks(array_fill(0, 6, $pathB));
check('6 parallel clicks: all redirected', 6 === count(array_filter($many, static fn ($r) => 302 === $r['status'])), array_column($many, 'status'));
check('6 parallel clicks: confirmed once', 1 === proofs($b->getId()), proofs($b->getId()));

echo "-- failing action\n";
$f     = contact('fail@doi.test');
$pathF = sendDoi($f);
$db->executeStatement("CREATE TRIGGER doi_fail BEFORE INSERT ON {$p}lead_tags_xref FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test'");
$r = click($pathF);
check('error page, not marked as done', 500 === $r['status'] && 'pending' === state($pathF)['status'], [$r['status'], state($pathF)['status'] ?? null]);
$db->executeStatement('DROP TRIGGER doi_fail');
$r = click($pathF);
check('next click completes it', 302 === $r['status'] && tagged($f->getId()) && 'confirmed' === state($pathF)['status']);

echo "-- wrong and expired\n";
check('unknown token: hint page 404', 404 === click('/doi/'.str_repeat('x', 22))['status']);
check('garbage long link: 404', 404 === click('/doi/'.str_repeat('x', 300))['status']);
$e     = contact('exp@doi.test');
$pathE = sendDoi($e);
$db->executeStatement("UPDATE {$requests} SET date_expires = '2000-01-01' WHERE lead_id = ?", [$e->getId()]);
$r = click($pathE);
check('expired: hint page 410, nothing changes', 410 === $r['status'] && '' === $r['location'] && !tagged($e->getId()) && 0 === proofs($e->getId()) && 'pending' === state($pathE)['status'], $r['status']);
check('hint page asks to sign up again', 1 === preg_match('/sign up again|neu anmelden/', $r['body']), substr($r['body'], -600));

echo "-- merge\n";
$loser  = contact('m-loser@doi.test');
$pathM  = sendDoi($loser, ['url' => 'http://doi.test/thanks?c={contactfield=email}']);
$winner = contact('m-winner@doi.test');
service('mautic.lead.merger')->merge($winner, $loser);
check('open link moves to the surviving contact', (int) state($pathM)['lead_id'] === $winner->getId());
$r = click($pathM);
check('click confirms the survivor', 302 === $r['status'] && tagged($winner->getId()) && 1 === proofs($winner->getId())
    && false !== strpos($r['location'], 'm-winner'), $r);

$exist  = contact('typed@doi.test');
$typed  = contact('', ['firstname' => 'typed']);
$pathT  = sendDoi2($typed);
$r      = click($pathT);
$second = click($pathT);
check('merge during the click: request and proof at the survivor', 302 === $r['status'] && (int) state($pathT)['lead_id'] === $exist->getId() && 1 === proofs($exist->getId()), [$r['status'], state($pathT)['lead_id'] ?? null, $exist->getId()]);
check('second click after merge still succeeds', 302 === $second['status'] && 1 === proofs($exist->getId()));

echo "-- old long links (sent with 2.11.0)\n";
$o = static fn (string $n): array => $old[$n];
$r = click($o('old-open')['path']);
check('open old link confirms', 302 === $r['status'] && tagged($o('old-open')['id']) && 1 === proofs($o('old-open')['id']), $r['status']);
unsubscribe(service('mautic.lead.model.lead')->getEntity($o('old-open')['id']));
$r = click($o('old-open')['path']);
check('old link works only once', 302 === $r['status'] && dnc($o('old-open')['id']) && 1 === proofs($o('old-open')['id']));
$r = click($o('old-unsub-after')['path']);
check('unsubscribed after sending: stays unsubscribed, no actions', 302 === $r['status'] && dnc($o('old-unsub-after')['id']) && !tagged($o('old-unsub-after')['id']) && 0 === proofs($o('old-unsub-after')['id']), $r['status']);
$r = click($o('old-unsub-before')['path']);
check('unsubscribed before sending: confirmation lifts it as before', 302 === $r['status'] && !dnc($o('old-unsub-before')['id']) && tagged($o('old-unsub-before')['id']), $r['status']);
$had = proofs($o('old-confirmed')['id']);
unsubscribe(service('mautic.lead.model.lead')->getEntity($o('old-confirmed')['id']));
$db->executeStatement("UPDATE {$p}lead_donotcontact SET date_added = '2000-01-01' WHERE lead_id = ?", [$o('old-confirmed')['id']]);
$r = click($o('old-confirmed')['path']);
check('already confirmed before the update: not applied again', 302 === $r['status'] && dnc($o('old-confirmed')['id']) && 1 === $had && 1 === proofs($o('old-confirmed')['id']), [$r['status'], $had]);
$r = click($o('old-unknown')['path']);
check('send date unknown and unsubscribed: stays unsubscribed', 302 === $r['status'] && dnc($o('old-unknown')['id']) && !tagged($o('old-unknown')['id']), $r['status']);
$r = click($o('old-merged')['path']);
check('old link of a merged contact confirms the survivor', 302 === $r['status'] && tagged($o('old-merged')['winner']), $r['status']);
check('old link of a deleted contact: 404', 404 === click($o('old-deleted')['path'])['status']);

echo "-- timeline and cleanup\n";
$types = static function (int $id): array {
    $lead   = service('mautic.lead.model.lead')->getEntity($id);
    $events = service('mautic.lead.model.lead')->getEngagements($lead, ['search' => '', 'includeEvents' => ['jwdoi.sent', 'jwdoi.confirmed'], 'excludeEvents' => []])['events'];

    return array_count_values(array_column($events, 'event'));
};
check('timeline shows send and confirmation', ['jwdoi.sent' => 1, 'jwdoi.confirmed' => 1] == $types($a->getId()), $types($a->getId()));
foreach (['audit_log', 'lead_event_log'] as $t) {
    $db->executeStatement("UPDATE {$p}{$t} SET date_added = '2020-01-01'");
}
console('mautic:maintenance:cleanup --days-old=1 -n');
check('cleanup keeps links and timeline', 'confirmed' === state($path)['status'] && ['jwdoi.sent' => 1, 'jwdoi.confirmed' => 1] == $types($a->getId()));
$id = $a->getId();
service('mautic.lead.model.lead')->deleteEntity($a);
check('delete removes the requests of the contact', 0 === (int) one("SELECT COUNT(*) FROM {$requests} WHERE lead_id = ?", [$id]));

echo "-- form action setting\n";
$type = static fn (array $data) => service('form.factory')->createNamed('properties', MauticPlugin\JotaworksDoiBundle\Form\Type\EmailSendType::class, $data, ['update_select' => 'formaction_properties_email', 'csrf_protection' => false])->get('link_validity_days')->getData();
check('existing action shows the default 30', 30 === (int) $type([]));
check('saved value is kept, also 0', 0 === (int) $type(['link_validity_days' => 0]) && 7 === (int) $type(['link_validity_days' => 7]));

echo "-- form: real submission\n";
$form = new Mautic\FormBundle\Entity\Form();
$form->setName('doi form');
$form->setAlias('doiform');
$form->setIsPublished(true);
$form->setPostAction('message');
$field = new Mautic\FormBundle\Entity\Field();
$field->setLabel('Email');
$field->setAlias('email');
$field->setType('email');
$field->setMappedObject('contact');
$field->setMappedField('email');
$field->setForm($form);
$form->addField(0, $field);
$action = new Mautic\FormBundle\Entity\Action();
$action->setName('doi');
$action->setType('jw.email.send.lead');
$action->setForm($form);
// saved before 2.13.0: no link_validity_days
$action->setProperties(['email' => doiMail(), 'post_url' => 'http://doi.test/f', 'add_campaign_doi_success_tags' => ['doi-confirmed']]);
$form->addAction(0, $action);
service('mautic.form.model.form')->getRepository()->saveEntity($form);
service('mautic.form.model.form')->createTableSchema($form, true);
$submit = curl_init('http://127.0.0.1:8099/form/submit?formId='.$form->getId());
curl_setopt_array($submit, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Host: doi.test'], CURLOPT_USERAGENT => 'Mozilla/5.0 (test)',
    CURLOPT_POSTFIELDS => http_build_query(['mauticform' => ['email' => 'form@doi.test', 'formId' => $form->getId(), 'formName' => 'doiform']])]);
curl_exec($submit);
$formLead = service('mautic.lead.model.lead')->getEntity((int) one("SELECT id FROM {$p}leads WHERE email = 'form@doi.test'"));
$pathForm = $formLead ? linkOf($formLead) : '';
$row      = $pathForm ? state($pathForm) : [];
check('form submission sends a short link', 1 === preg_match('~^/doi/[\w-]{22}$~', $pathForm), [curl_getinfo($submit, CURLINFO_HTTP_CODE), $pathForm]);
check('request knows form, submission and the default 30 days', $row && (int) $row['form_id'] === $form->getId() && $row['submission_id'] > 0
    && 30 * 86400 === strtotime($row['date_expires']) - strtotime($row['date_sent']), $row);
$r = click($pathForm);
check('and the link confirms', 302 === $r['status'] && tagged($formLead->getId()), $r['status']);

echo "-- campaign: real trigger\n";
$campaign = new Mautic\CampaignBundle\Entity\Campaign();
$campaign->setName('doi');
$campaign->setIsPublished(true);
$event = new Mautic\CampaignBundle\Entity\Event();
$event->setCampaign($campaign);
$event->setName('send doi');
$event->setType('doi.email.send');
$event->setEventType('action');
$event->setTriggerMode('immediate');
$event->setProperties(['email' => doiMail(), 'post_url' => 'http://doi.test/c', 'link_validity_days' => 7, 'add_campaign_doi_success_tags' => ['doi-confirmed']]);
$campaign->addEvent(0, $event);
$em = service('doctrine.orm.entity_manager');
$em->persist($campaign);
$em->persist($event);
$em->flush();
$campaign->setCanvasSettings(['nodes' => [['id' => $event->getId(), 'positionX' => 0, 'positionY' => 0]],
    'connections' => [['sourceId' => 'lists', 'targetId' => $event->getId(), 'anchors' => ['source' => 'leadsource', 'target' => 'top']]]]);
$em->flush();
$members = [];
foreach (['camp1@doi.test', 'camp2@doi.test'] as $mail) {
    $members[] = $lead = contact($mail);
    $db->insert($p.'campaign_leads', ['campaign_id' => $campaign->getId(), 'lead_id' => $lead->getId(), 'date_added' => gmdate('Y-m-d H:i:s'),
        'manually_added' => 1, 'manually_removed' => 0, 'rotation' => 1]);
}
console('mautic:campaigns:trigger --campaign-id='.$campaign->getId().' -n');
$links = array_map('linkOf', $members);
check('each campaign recipient has an own short link', 2 === count(array_unique($links)) && 1 === preg_match('~^/doi/[\w-]{22}$~', $links[0]), $links);
$rows = array_map('state', $links);
check('request knows the campaign event and the 7 days', (int) $rows[0]['campaign_event_id'] === $event->getId()
    && 7 * 86400 === strtotime($rows[0]['date_expires']) - strtotime($rows[0]['date_sent']) && (int) $rows[0]['lead_id'] === $members[0]->getId());

echo "-- link scanner protection (worker)\n";
$integration = new Mautic\PluginBundle\Entity\Integration();
$integration->setName('JotaworksDoi');
$integration->setPlugin($em->getRepository(Mautic\PluginBundle\Entity\Plugin::class)->findOneBy(['bundle' => 'JotaworksDoiBundle']));
$integration->setIsPublished(true);
$integration->setFeatureSettings(['linkscanner_protection' => 1, 'linkscanner_delay' => 1]);
$em->persist($integration);
$em->flush();
foreach ([MauticPlugin\JotaworksDoiBundle\Integration\JotaworksDoiIntegration::FEATURE_LINKSCANNER_PROTECTION => 1] as $key => $value) {
    $integration->setFeatureSettings([$key => $value, MauticPlugin\JotaworksDoiBundle\Integration\JotaworksDoiIntegration::FEATURE_LINKSCANNER_DELAY => 1]);
}
$em->flush();
console('messenger:setup-transports jotaworks_doi');
$w     = contact('worker@doi.test');
$pathW = sendDoi($w);
$r1    = click($pathW);
$r2    = click($pathW);
check('delayed: redirect at once, nothing applied yet', 302 === $r1['status'] && 302 === $r2['status'] && 0 === proofs($w->getId()) && 'pending' === state($pathW)['status'], [$r1['status'], proofs($w->getId())]);
sleep(2);
console('messenger:consume jotaworks_doi --limit=2 --time-limit=30');
check('worker applies two queued clicks once', 1 === proofs($w->getId()) && tagged($w->getId()) && 'confirmed' === state($pathW)['status'], proofs($w->getId()));
$s     = contact('scanner@doi.test');
$pathS = sendDoi($s);
$hash  = unserialize(state($pathS)['config'])['hash'];
click('/nothuman/'.$hash);
click($pathS);
sleep(2);
console('messenger:consume jotaworks_doi --limit=1 --time-limit=30');
check('bait link hit: discarded, link stays usable', 0 === proofs($s->getId()) && 'pending' === state($pathS)['status'], state($pathS)['status'] ?? null);

proc_terminate($server);
finish();

/** DOI mail to a contact without address whose confirmation writes one (merge during the click). */
function sendDoi2(Mautic\LeadBundle\Entity\Lead $lead): string
{
    $model = service('mautic.lead.model.lead');
    $model->setFieldValues($lead, ['email' => 'tmp-typed@doi.test'], false, false);
    $model->saveEntity($lead);

    return sendDoi($lead, ['leadFieldUpdate' => 'email=typed@doi.test']);
}
