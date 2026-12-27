<?php

declare(strict_types=1);

namespace MauticPlugin\JotaworksDoiBundle\Command;

use MauticPlugin\JotaworksDoiBundle\Service\ConsentStore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Repeats the import of DOI confirmations from audit_log, e.g. after old audit_log rows were restored from a backup.
 */
class ImportConsentsCommand extends Command
{
    private ConsentStore $consents;

    public function __construct(ConsentStore $consents)
    {
        $this->consents = $consents;
        parent::__construct('jotaworks:doi:import-consents');
    }

    protected function configure(): void
    {
        $this->setDescription('Copies DOI confirmations from audit_log into jw_doi_consent (repeatable, no duplicates).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->consents->ensureTable();
        $output->writeln(sprintf('%d DOI confirmation(s) copied from audit_log.', $this->consents->importFromAuditLog()));

        return Command::SUCCESS;
    }
}
