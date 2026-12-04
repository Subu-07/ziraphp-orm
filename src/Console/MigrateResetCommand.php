<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Migration\Migrator;

#[AsCommand(name: 'migrate:reset', description: 'Roll back every migration')]
final class MigrateResetCommand extends Command
{
    public function __construct(private readonly Migrator $migrator)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->migrator->setOutput(static fn (string $line) => $output->writeln('  ' . $line));
        try {
            $rolledBack = $this->migrator->reset();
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
