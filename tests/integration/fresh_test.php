<?php

// Runs after a first-time install of the working copy.

require __DIR__.'/lib.php';

check('table created on first install', 1 === (int) one('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$p.'jw_doi_consent']));
check('with cascading foreign key', 'CASCADE' === one('SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$p.'jw_doi_consent']));
$lead = contact('fresh@doi.test');
confirm($lead);
check('confirmation is recorded', 1 === (int) one("SELECT COUNT(*) FROM {$p}jw_doi_consent WHERE lead_id = ?", [$lead->getId()]));
finish();
