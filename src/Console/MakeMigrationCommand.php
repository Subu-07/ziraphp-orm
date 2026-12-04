<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Migration\MigrationCreator;
use ZiraPHP\Orm\Migration\Migrator;

#[AsCommand(name: 'make:migration', description: 'Create a migration file')]
final class MakeMigrationCommand extends Command
{
    public function __construct(
        private readonly Migrator $migrator,
        private readonly MigrationCreator $creator = new MigrationCreator(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Snake-case description, e.g. create_posts_table')
            ->addOption('create', null, InputOption::VALUE_REQUIRED, 'Table the migration creates')
            ->addOption('table', null, InputOption::VALUE_REQUIRED, 'Table the migration changes')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Directory to write to (default: the first path)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = $input->getArgument('name');
        $create = $input->getOption('create');
        $table = $input->getOption('table');
        $path = $input->getOption('path');
        $path = is_string($path) && $path !== '' ? $path : ($this->migrator->paths()[0] ?? null);

        if (!is_string($name) || $path === null) {
            $output->writeln('<error>No migrations path is configured; pass --path.</error>');

            return self::INVALID;
        }

        try {
            $file = $this->creator->create(
                $name,
                $path,
                is_string($create) ? $create : (is_string($table) ? $table : null),
                is_string($create),
            );
        } catch (DatabaseException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return self::FAILURE;
        }

        $output->writeln('<info>Created ' . $file . '</info>');

        return self::SUCCESS;
    }
}
