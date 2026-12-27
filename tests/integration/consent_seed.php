<?php

// Runs with the OLD plugin version: leaves confirmations only in audit_log, to be imported by the update.

require __DIR__.'/lib.php';

$keep    = contact('keep@doi.test');
$loser   = contact('loser@doi.test');
$winner  = contact('winner@doi.test');
$deleted = contact('deleted@doi.test');
confirm($keep);
confirm($keep);
confirm($loser);
confirm($deleted);
service('mautic.lead.merger')->merge($winner, $loser);
$ids = ['keep' => $keep->getId(), 'winner' => $winner->getId(), 'deleted' => $deleted->getId()];
service('mautic.lead.model.lead')->deleteEntity($deleted);
$db->executeStatement("UPDATE {$p}audit_log SET date_added = '2025-01-02 03:04:05' WHERE object = 'doi' AND object_id = ?", [$ids['keep']]);
file_put_contents('/tmp/doi_seed.json', json_encode($ids));
check('seed: 4 confirmations in audit_log', 4 === (int) one("SELECT COUNT(*) FROM {$p}audit_log WHERE object = 'doi'"));
finish();
