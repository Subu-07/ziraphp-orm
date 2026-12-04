<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests\Fixtures;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class TempDirectory
{
    public static function create(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zira-orm-' . bin2hex(random_bytes(6));
        mkdir($path, 0o777, true);

        return $path;
    }

    public static function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item instanceof SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        rmdir($path);
    }

    /** Write a migration that creates (and drops) $table, optionally failing midway. */
    public static function migration(string $directory, string $name, string $table, bool $fail = false): void
    {
        $failure = $fail ? "\n                throw new \\RuntimeException('migration failed');" : '';
        file_put_contents($directory . DIRECTORY_SEPARATOR . $name . '.php', <<<PHP
            <?php

            use ZiraPHP\\Orm\\Migration\\Migration;
            use ZiraPHP\\Orm\\Schema\\Blueprint;
            use ZiraPHP\\Orm\\Schema\\Builder;

            return new class extends Migration {
                public function up(Builder \$schema): void
                {
                    \$schema->create('{$table}', function (Blueprint \$table): void {
                        \$table->id();
                    });{$failure}
                }

                public function down(Builder \$schema): void
                {
                    \$schema->dropIfExists('{$table}');
                }
            };

            PHP);
    }
}
