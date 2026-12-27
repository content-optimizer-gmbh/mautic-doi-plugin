<?php

// DOI proof (jw_doi_consent). Run after consent_seed.php and the plugin update.

require __DIR__.'/lib.php';

$ids   = json_decode(file_get_contents('/tmp/doi_seed.json'), true);
$table = $p.'jw_doi_consent';
$count = static fn (string $where = '1', array $params = []): int => (int) one("SELECT COUNT(*) FROM {$table} WHERE {$where}", $params);
$of    = static fn (int $lead): int => $count('lead_id = ?', [$lead]);

echo "-- import on update\n";
check('3 of 4 confirmations imported', 3 === $count(), $count());
check('both confirmations of the same contact', 2 === $of($ids['keep']));
check('date and details taken over unchanged', 2 === $count('lead_id = ? AND date_added = ? AND ip_address IS NOT NULL', [$ids['keep'], '2025-01-02 03:04:05'])
    && 0 === (int) one("SELECT COUNT(*) FROM {$table} c JOIN {$p}audit_log a ON a.id = c.audit_log_id WHERE BINARY a.details <> BINARY c.details"));
check('proof of a merged contact went to the winner', 1 === $of($ids['winner']));
check('nothing for the deleted contact', 0 === $of($ids['deleted']));

echo "-- repeatable\n";
check('console command copies nothing twice', false !== strpos(console('jotaworks:doi:import-consents'), '0 DOI confirmation') && 3 === $count());
$em = service('doctrine.orm.entity_manager');
require_once $root.'/docroot/plugins/JotaworksDoiBundle/Migrations/Version_2_12_0.php';
$migration = new MauticPlugin\JotaworksDoiBundle\Migrations\Version_2_12_0($em, $p);
$migration->execute();
$migration->execute();
check('migration twice: no duplicates', 3 === $count(), $count());

echo "-- new confirmations\n";
$new = contact('new@doi.test');
confirm($new);
check('one row per confirmation, linked to its audit entry', 1 === $of($new->getId()) && 1 === $count('lead_id = ? AND audit_log_id IS NOT NULL', [$new->getId()]));
console('jotaworks:doi:import-consents');
check('import does not duplicate it', 1 === $of($new->getId()));

echo "-- merge\n";
$old    = contact('old@doi.test');
$double = contact('double@doi.test');
confirm($double);
service('mautic.lead.merger')->merge($old, $double);
check('merge outside of a DOI click moves the proof', 1 === $of($old->getId()));

$existing = contact('same@doi.test');
$second   = contact('', ['firstname' => 'second']);
confirm($second, ['leadFieldUpdate' => 'email=same@doi.test']);
check('merge during the DOI click keeps the proof', 1 === $of($existing->getId()), [$of($existing->getId()), $of($second->getId())]);

echo "-- report\n";
$noMail = contact('gone@doi.test');
confirm($noMail);
$db->executeStatement("UPDATE {$p}leads SET email = NULL WHERE id = ?", [$noMail->getId()]);
$report = static function (): array {
    $model  = service('mautic.report.model.report');
    $entity = new Mautic\ReportBundle\Entity\Report();
    $entity->setSource('jw.doi');
    $entity->setColumns(['l.id', 'al.ip_address', 'al.date_added', 'al.details']);
    $data = $model->getReportData($entity, service('form.factory'), ['paginate' => false, 'ignoreGraphData' => true,
        'dateFrom' => new DateTime('2024-01-01'), 'dateTo' => new DateTime('+1 day')]);

    return $data['data'];
};
$total = $count();
$rows  = $report();
check('report shows every proof, also without e-mail address', count($rows) === $total, [count($rows), $total]);

echo "-- cleanup\n";
foreach (['audit_log'] as $t) {
    $db->executeStatement("UPDATE {$p}{$t} SET date_added = '2020-01-01 00:00:00'");
}
$db->executeStatement("UPDATE {$table} SET date_added = '2020-01-01 00:00:00'");
console('mautic:maintenance:cleanup --days-old=1 -n');
check('cleanup emptied the audit log of DOI entries', 0 === (int) one("SELECT COUNT(*) FROM {$p}audit_log WHERE object = 'doi'"));
check('all proofs still there', $total === $count(), [$total, $count()]);
$db->executeStatement("UPDATE {$table} SET date_added = UTC_TIMESTAMP()");
check('report still shows them', count($report()) === $total);

echo "-- delete\n";
$model = service('mautic.lead.model.lead');
$a     = contact('del1@doi.test');
$b     = contact('del2@doi.test');
$c     = contact('del3@doi.test');
$d     = contact('del4@doi.test');
foreach ([$a, $b, $c, $d] as $lead) {
    confirm($lead);
}
[$aId, $bId, $cId, $dId] = [$a->getId(), $b->getId(), $c->getId(), $d->getId()];
$model->deleteEntity($a);
check('single delete removes the proof', 0 === $of($aId));
$model->deleteEntities([$bId, $cId]);
check('batch delete removes the proofs', 0 === $of($bId) + $of($cId));
$db->executeStatement("UPDATE {$p}leads SET last_active = '2018-01-01 00:00:00' WHERE id = ?", [$dId]);
console('mautic:maintenance:cleanup --gdpr -n');
check('cleanup --gdpr (plain SQL) removes the proof', 0 === (int) one("SELECT COUNT(*) FROM {$p}leads WHERE id = ?", [$dId]) && 0 === $of($dId));
check('no orphaned rows', 0 === (int) one("SELECT COUNT(*) FROM {$table} c LEFT JOIN {$p}leads l ON l.id = c.lead_id WHERE l.id IS NULL"));

echo "-- reload and reinstall\n";
$before = $count();
console('mautic:plugins:reload');
check('reload keeps the rows', $before === $count());
$db->executeStatement("DELETE FROM {$p}plugins WHERE bundle = 'JotaworksDoiBundle'");
console('mautic:plugins:reload');
check('plugin installed again keeps the rows', $before === $count());
$db->executeStatement("DROP TABLE {$table}");
$again = contact('again@doi.test');
confirm($again);
check('table missing: the confirmation still works', 1 === (int) one("SELECT COUNT(*) FROM {$p}audit_log WHERE object = 'doi' AND object_id = ?", [$again->getId()]));
$other = contact('other@doi.test');
service('mautic.lead.merger')->merge($other, contact('other2@doi.test'));
check('table missing: merging still works', true);
$db->executeStatement("DELETE FROM {$p}plugins WHERE bundle = 'JotaworksDoiBundle'");
console('mautic:plugins:reload');
check('install creates the table and imports the audit log', $of($again->getId()) === 1);
finish();
