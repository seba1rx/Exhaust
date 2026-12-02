<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Support\Paths;
use Exhaust\Tenancy\BelongsToTenant;
use Exhaust\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Model;

/**
 * tenancy:audit — finds models whose table has the tenant column but that do not use BelongsToTenant.
 */
final class TenancyAuditCommand extends Command
{
    public string $signature = 'tenancy:audit [--path=] [--column=]';
    public string $description = 'Lists Eloquent models with a tenant column that are not tenant-scoped';
    public array $help = ['--path' => 'Models directory (default <App dir>/Models, from composer.json)', '--column' => 'Tenant column (default empresa_id)'];

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $column = (string) ($this->option('column') ?: TenantScope::$defaultColumn);
        $rows = [];
        $unsafe = 0;

        foreach (self::modelClasses(Paths::base((string) ($this->option('path') ?: Paths::appDir() . '/Models'))) as $class) {
            $model = new $class();
            $scoped = in_array(BelongsToTenant::class, self::traitsOf($class), true);
            try {
                $hasColumn = $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), $scoped ? TenantScope::columnFor($model) : $column);
            } catch (\Throwable $e) {
                $rows[] = [$class, $model->getTable(), '?', $scoped ? 'yes' : 'no', 'can not inspect: ' . $e->getMessage()];
                continue;
            }

            $status = match (true) {
                $hasColumn && !$scoped => 'UNSAFE: has tenant column without BelongsToTenant',
                $scoped && !$hasColumn => 'BROKEN: uses BelongsToTenant but the column is missing',
                default => 'ok',
            };
            if ($status !== 'ok') {
                $unsafe++;
            }
            $rows[] = [$class, $model->getTable(), $hasColumn ? 'yes' : 'no', $scoped ? 'yes' : 'no', $status];
        }

        if ($rows === []) {
            $this->info('No Eloquent models found.');
            return self::SUCCESS;
        }
        $this->table(['Model', 'Table', "Has {$column}", 'Scoped', 'Status'], $rows);
        return $unsafe > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Finds the Eloquent model classes defined under a directory.
     *
     * @param string $dir
     * @return array<int, class-string<Model>>
     */
    public static function modelClasses(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (!preg_match('/^namespace\s+([^;]+);/m', $source, $ns) || !preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $source, $cls)) {
                continue;
            }
            $class = trim($ns[1]) . '\\' . $cls[1];
            if (!class_exists($class)) {
                require_once $file->getPathname();
            }
            if (class_exists($class) && is_subclass_of($class, Model::class) && !(new \ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }
        sort($classes);
        return $classes;
    }

    /**
     * Returns every trait used by a class and its parents (and traits of traits).
     *
     * @param class-string $class
     * @return array<int, string>
     */
    private static function traitsOf(string $class): array
    {
        $traits = [];
        do {
            $traits = array_merge($traits, class_uses($class) ?: []);
        } while ($class = get_parent_class($class));

        $queue = $traits;
        while ($trait = array_shift($queue)) {
            foreach (class_uses($trait) ?: [] as $used) {
                if (!in_array($used, $traits, true)) {
                    $traits[] = $used;
                    $queue[] = $used;
                }
            }
        }
        return array_values(array_unique($traits));
    }
}
