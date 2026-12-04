<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Migration\Migrator;

#[AsCommand(name: 'migrate:rollback', description: 'Roll back the last batch of migrations')]
final class MigrateRollbackCommand extends Command
{
    public function __construct(private readonly Migrator $migrator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('step', null, InputOption::VALUE_REQUIRED, 'Number of batches to roll back', '1');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $step = $input->getOption('step');
        if (!is_string($step) || !ctype_digit($step) || (int) $step < 1) {
            $output->writeln('<error>--step must be a positive integer.</error>');

            return self::INVALID;
        }

        $this->migrator->setOutput(static fn (string $line) => $output->writeln('  ' . $line));
        try {
            $rolledBack = $this->migrator->rollback((int) $step);
        } catch (DatabaseException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return self::FAILURE;
        } finally {
            $this->migrator->setOutput(null);
        }

        $output->writeln($rolledBack === []
            ? '<info>Nothing to roll back.</info>'
            : sprintf('<info>Rolled back %d migration(s).</info>', count($rolledBack)));

        return self::SUCCESS;
    }
}
