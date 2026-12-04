<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use ZiraPHP\Orm\Exception\DatabaseException;
use ZiraPHP\Orm\Migration\Migrator;

#[AsCommand(name: 'migrate:fresh', description: 'Drop every table, then run all migrations')]
final class MigrateFreshCommand extends Command
{
    public function __construct(private readonly Migrator $migrator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('force') !== true) {
            $question = new ConfirmationQuestion(
                sprintf(
                    'Drop every table on connection "%s"? [y/N] ',
                    $this->migrator->getConnection()->getName(),
                ),
                false,
            );
            $helper = $this->getHelper('question');
            $confirmed = $helper instanceof QuestionHelper && $helper->ask($input, $output, $question) === true;
            if (!$confirmed) {
                $output->writeln('<comment>Cancelled.</comment>');

                return self::FAILURE;
            }
        }

        $this->migrator->setOutput(static fn (string $line) => $output->writeln('  ' . $line));
        try {
            $this->migrator->getConnection()->getSchemaBuilder()->dropAllTables();
            $output->writeln('<info>Dropped all tables.</info>');
            $ran = $this->migrator->run();
        } catch (DatabaseException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return self::FAILURE;
        } finally {
            $this->migrator->setOutput(null);
        }

        $output->writeln(sprintf('<info>Ran %d migration(s).</info>', count($ran)));

        return self::SUCCESS;
    }
}
