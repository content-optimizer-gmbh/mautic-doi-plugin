<?php

// List unsubscribe log (jw_doi_list_unsubscribe) on delete, merge and cleanup; field lists with spaces.

require __DIR__.'/lib.php';

$table = $p.'jw_doi_list_unsubscribe';
$of    = static fn (int $lead): int => (int) one("SELECT COUNT(*) FROM {$table} WHERE lead_id = ?", [$lead]);
$log   = static function (int $lead, int $category = 1) use ($db, $table): void {
    $db->insert($table, ['lead_id' => $lead, 'category_id' => $category, 'action' => 'unsubscribe', 'channel' => 'link', 'scope' => 'list', 'date_added' => '2026-01-02 03:04:05']);
};
$orphans = static fn (): int => (int) one("SELECT COUNT(*) FROM {$table} u LEFT JOIN {$p}leads l ON l.id = u.lead_id WHERE l.id IS NULL");
$model   = service('mautic.lead.model.lead');
/** Number the cleanup command prints for this table, null without a row. */
$stat = static fn (string $out): ?int => preg_match('/DOI: [^|]*\|\s*(\d+)/', $out, $m) ? (int) $m[1] : null;

echo "-- delete\n";
$keep = contact('keep@life.test');
$log($keep->getId());
$single = contact('single@life.test');
$log($id = $single->getId());
$log($id, 2);
$model->deleteEntity($single);
check('single delete removes the rows', 0 === $of($id), $of($id));
$batch = [];
foreach (['b1', 'b2'] as $name) {
    $batch[] = $lead = contact($name.'@life.test')->getId();
    $log($lead);
}
$model->deleteEntities($batch);
check('batch delete removes the rows', 0 === $of($batch[0]) + $of($batch[1]));
check('rows of other contacts stay', 1 === $of($keep->getId()));

echo "-- merge\n";
$winner = contact('winner@life.test');
$loser  = contact('loser@life.test');
$log($winner->getId());
$log($loserId = $loser->getId());
$log($loserId, 2);
service('mautic.lead.merger')->merge($winner, $loser);
check('merge moves the rows to the winner, same category included', 3 === $of($winner->getId()) && 0 === $of($loserId), [$of($winner->getId()), $of($loserId)]);

echo "-- cleanup\n";
$old = static function (string $email, bool $identified) use ($db, $p, $log): int {
    $id = contact($email)->getId();
    $db->executeStatement("UPDATE {$p}leads SET last_active = '2018-01-01 00:00:00'".($identified ? '' : ', date_identified = NULL').' WHERE id = ?', [$id]);
    $log($id);

    return $id;
};
$log(99999999);
$before = $orphans();
$dry    = $stat(console('mautic:maintenance:cleanup --days-old=365 --dry-run -n'));
check('dry run reports the orphaned rows', 1 === $before && $dry === $before, [$before, $dry]);
check('dry run deletes nothing', $before === $orphans());
$visitor = $old('visitor@life.test', false);
$gdpr    = $old('gdpr@life.test', true);
$done    = $stat(console('mautic:maintenance:cleanup --days-old=365 -n'));
check('cleanup removes the rows of deleted visitors and old orphans', 0 === $orphans() && 0 === $of($visitor) && 2 === $done, [$orphans(), $of($visitor), $done]);
check('identified contact untouched without --gdpr', 1 === $of($gdpr));
$dry = $stat(console('mautic:maintenance:cleanup --gdpr --dry-run -n'));
check('--gdpr dry run deletes nothing', 1 === $of($gdpr) && 0 === $dry, [$of($gdpr), $dry]);
$done = $stat(console('mautic:maintenance:cleanup --gdpr -n'));
check('--gdpr removes the rows', 0 === $of($gdpr) && 1 === $done, [$of($gdpr), $done]);
check('rows of living contacts stay', 1 === $of($keep->getId()) && 3 === $of($winner->getId()));

echo "-- field list with spaces\n";
$value = static fn (int $id, string $field) => one("SELECT {$field} FROM {$p}leads WHERE id = ?", [$id]);
$lead  = contact('fields@life.test');
confirm($lead, ['leadFieldUpdate' => ' firstname = Anna , lastname=Berg,city= Bad Ischl , company = {email} , position = {uuid}']);
$id = $lead->getId();
check('after confirmation: every field is set, values trimmed', ['Anna', 'Berg', 'Bad Ischl', 'fields@life.test'] === [$value($id, 'firstname'), $value($id, 'lastname'), $value($id, 'city'), $value($id, 'company')],
    [$value($id, 'firstname'), $value($id, 'lastname'), $value($id, 'city'), $value($id, 'company')]);
check('{uuid} after a space', 40 === strlen((string) $value($id, 'position')), $value($id, 'position'));
$started = $model->getEntity(contact('before@life.test')->getId());
service('jw.doi.email.service')->leadFieldUpdate(['lead_field_update_before' => 'firstname=Ben, lastname=Tal'], $started);
check('before the confirmation: second field is set', 'Ben' === $value($started->getId(), 'firstname') && 'Tal' === $value($started->getId(), 'lastname'), $value($started->getId(), 'lastname'));

echo "-- table missing (files copied, plugin not reloaded)\n";
$last = contact('last@life.test');
$db->executeStatement("RENAME TABLE {$table} TO {$table}_off");
$model->deleteEntity($last);
check('deleting still works', false === one("SELECT id FROM {$p}leads WHERE email = 'last@life.test'"));
check('cleanup still works, without the row', null === $stat(console('mautic:maintenance:cleanup --days-old=365 --dry-run -n')));
$db->executeStatement("RENAME TABLE {$table}_off TO {$table}");
finish();
