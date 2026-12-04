<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Migration\Migrator;

#[AsCommand(name: 'migrate', description: 'Run pending database migrations')]
final class MigrateCommand extends Command
{
    public function __construct(private readonly Migrator $migrator)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->migrator->setOutput(static fn (string $line) => $output->writeln('  ' . $line));
        try {
            $ran = $this->migrator->run();
        } catch (DatabaseException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return self::FAILURE;
        } finally {
            $this->migrator->setOutput(null);
        }

        $output->writeln($ran === []
            ? '<info>Nothing to migrate.</info>'
            : sprintf('<info>Ran %d migration(s).</info>', count($ran)));

        return self::SUCCESS;
    }
}
