<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\DB\Migrations\MigrationRunner;

/**
 * make:migration — creates an empty, timestamped migration file.
 */
final class MakeMigrationCommand extends Command
{
    public string $signature = 'make:migration name [--create=] [--path=]';
    public string $description = 'Creates a new migration file';
    public array $help = [
        'name' => 'snake_case description, e.g. create_orders_table',
        '--create' => 'Table to create (adds a create/drop skeleton)',
        '--path' => 'Migrations directory (defaults to database/migrations)',
    ];

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $name = (string) $this->argument('name');
        if (!preg_match('/^[a-z0-9_]+$/', $name)) {
            $this->error('The name must be snake_case (a-z, 0-9, _).');
            return self::FAILURE;
        }

        $table = $this->option('create');
        $up = $table
            ? "        \$this->schema()->create('{$table}', function (Blueprint \$t): void {\n            \$t->id();\n            \$t->timestamps();\n        });"
            : '        //';
        $down = $table ? "        \$this->schema()->dropIfExists('{$table}');" : '        //';

        $dir = $this->option('path') ?: MigrationRunner::defaultPath(function_exists('app') ? (app()->conf->migrations ?? null) : null);
        $file = self::write((string) $dir, $name, <<<PHP
<?php

use Exhaust\DB\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration {
    public function up(): void
    {
{$up}
    }

    public function down(): void
    {
{$down}
    }
};

PHP);
        $this->info("Migration created: {$file}");
        return self::SUCCESS;
    }

    /**
     * Writes a migration file named with the current timestamp.
     *
     * @param string $dir migrations directory (created when missing)
     * @param string $name snake_case name
     * @param string $contents PHP source
     * @return string path of the new file
     * @throws \RuntimeException when the file can not be written
     */
    public static function write(string $dir, string $name, string $contents): string
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Directory '{$dir}' can not be created");
        }
        $file = rtrim($dir, '/') . '/' . date('Y_m_d_His') . '_' . $name . '.php';
        if (file_put_contents($file, $contents) === false) {
            throw new \RuntimeException("Migration '{$file}' can not be written");
        }
        return $file;
    }
}
