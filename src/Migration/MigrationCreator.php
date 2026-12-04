<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Migration;

use DateTimeImmutable;
use ZiraPHP\Orm\Exception\MigrationException;
use ZiraPHP\Orm\Support\Inflector;

/** Writes new migration files. */
final class MigrationCreator
{
    /**
     * @param string|null $table Table to change; guessed from names like "add_votes_to_users_table".
     * @param bool $create Whether the migration creates $table; guessed from "create_users_table".
     * @return string The new file's path.
     */
    public function create(
        string $name,
        string $path,
        ?string $table = null,
        bool $create = false,
        ?DateTimeImmutable $now = null,
    ): string {
        $name = Inflector::snake(trim($name));
        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
            throw new MigrationException(sprintf(
                'Invalid migration name "%s". Use letters, digits and underscores.',
                $name,
            ));
        }

        if ($table === null) {
            if (preg_match('/^create_(\w+?)_table$/', $name, $match) === 1) {
                [$table, $create] = [$match[1], true];
            } elseif (preg_match('/_(?:to|from|in)_(\w+?)_table$/', $name, $match) === 1) {
                $table = $match[1];
            }
        }
        if ($table !== null && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new MigrationException(sprintf('Invalid table name "%s".', $table));
        }

        if (!is_dir($path) && !mkdir($path, 0o777, true) && !is_dir($path)) {
            throw new MigrationException(sprintf('Cannot create directory "%s".', $path));
        }
        $existing = scandir($path);
        foreach ($existing === false ? [] : $existing as $file) {
            if (preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_' . preg_quote($name, '/') . '\.php$/', $file) === 1) {
                throw new MigrationException(sprintf('A migration named "%s" already exists: %s', $name, $file));
            }
        }

        $file = rtrim($path, '/\\') . DIRECTORY_SEPARATOR
            . ($now ?? new DateTimeImmutable())->format('Y_m_d_His') . '_' . $name . '.php';
        if (file_put_contents($file, $this->stub($table, $create)) === false) {
            throw new MigrationException(sprintf('Cannot write "%s".', $file));
        }

        return $file;
    }

    private function stub(?string $table, bool $create): string
    {
        [$up, $down] = match (true) {
            $table === null => ['        //', '        //'],
            $create => [
                "        \$schema->create('{$table}', function (Blueprint \$table): void {\n"
                . "            \$table->id();\n"
                . "            \$table->timestamps();\n"
                . '        });',
                "        \$schema->dropIfExists('{$table}');",
            ],
            default => [
                "        \$schema->table('{$table}', function (Blueprint \$table): void {\n"
                . "            //\n"
                . '        });',
                "        \$schema->table('{$table}', function (Blueprint \$table): void {\n"
                . "            //\n"
                . '        });',
            ],
        };

        return <<<PHP
            <?php

            declare(strict_types=1);

            use ZiraPHP\\Orm\\Migration\\Migration;
            use ZiraPHP\\Orm\\Schema\\Blueprint;
            use ZiraPHP\\Orm\\Schema\\Builder;

            return new class extends Migration {
                public function up(Builder \$schema): void
                {
            {$up}
                }

                public function down(Builder \$schema): void
                {
            {$down}
                }
            };

            PHP;
    }
}
