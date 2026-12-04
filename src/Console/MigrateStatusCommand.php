<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Migration\Migrator;

#[AsCommand(name: 'migrate:status', description: 'Show which migrations have run')]
final class MigrateStatusCommand extends Command
{
    public function __construct(private readonly Migrator $migrator)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $status = $this->migrator->status();
        } catch (DatabaseException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return self::FAILURE;
        }

        if ($status === []) {
            $output->writeln('<comment>No migrations found.</comment>');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($status as $migration) {
            $rows[] = [
                $migration['migration'],
                $migration['ran'] ? '<info>Ran</info>' : '<comment>Pending</comment>',
                $migration['batch'] ?? '',
            ];
        }
        (new Table($output))->setHeaders(['Migration', 'Status', 'Batch'])->setRows($rows)->render();

        return self::SUCCESS;
    }
}
