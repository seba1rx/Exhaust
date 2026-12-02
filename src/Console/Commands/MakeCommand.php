<?php

declare(strict_types=1);

namespace Exhaust\Console\Commands;

use Exhaust\Console\Command;
use Exhaust\Support\Paths;

/**
 * make:controller / make:model / make:job / make:command / make:middleware —
 * generates a class skeleton in the app.
 */
final class MakeCommand extends Command
{
    /** Kinds: directory under app/, namespace, description */
    private const KINDS = [
        'controller' => ['Controllers', 'App\\Controllers', 'Creates a controller (--api for a Response-based one)'],
        'model' => ['Models', 'App\\Models', 'Creates an Eloquent model (--tenant adds BelongsToTenant)'],
        'job' => ['Jobs', 'App\\Jobs', 'Creates a queued job'],
        'command' => ['Console/Commands', 'App\\Console\\Commands', 'Creates a console command'],
        'middleware' => ['Middlewares', 'App\\Middlewares', 'Creates a route middleware'],
    ];

    /**
     * @param string $kind one of kinds()
     * @throws \InvalidArgumentException on an unknown kind
     */
    public function __construct(private readonly string $kind = 'controller')
    {
        if (!isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException("Unknown make kind '{$kind}'");
        }
        $this->signature = "make:{$kind} name [--force]" . match ($kind) {
            'controller' => ' [--api]',
            'model' => ' [--tenant]',
            default => '',
        };
        $this->description = self::KINDS[$kind][2];
        $this->help = ['name' => 'Class name (sub/Dirs allowed)', '--force' => 'Overwrite an existing file'];
    }

    /**
     * Returns the supported kinds.
     *
     * @return array<int, string>
     */
    public static function kinds(): array
    {
        return array_keys(self::KINDS);
    }

    /**
     * {@inheritDoc}
     */
    protected function handle(): int
    {
        $name = str_replace('\\', '/', (string) $this->argument('name'));
        if (!preg_match('#^([A-Z][A-Za-z0-9]*/)*[A-Z][A-Za-z0-9]*$#', $name)) {
            $this->error('The name must be StudlyCase, e.g. Webhooks/UberController');
            return self::FAILURE;
        }

        [$dir, $baseNamespace] = self::KINDS[$this->kind];
        $parts = explode('/', $name);
        $class = array_pop($parts);
        $namespace = $baseNamespace . ($parts ? '\\' . implode('\\', $parts) : '');
        $file = Paths::base(Paths::appDir() . '/' . $dir . '/' . $name . '.php');

        if (is_file($file) && !$this->option('force')) {
            $this->error("{$file} already exists (use --force to overwrite).");
            return self::FAILURE;
        }
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0775, true) && !is_dir(dirname($file))) {
            $this->error('Directory ' . dirname($file) . ' can not be created.');
            return self::FAILURE;
        }

        file_put_contents($file, $this->render($namespace, $class));
        $this->info("Created: {$file}");
        return self::SUCCESS;
    }

    /**
     * Builds the source of the class.
     *
     * @param string $namespace
     * @param string $class
     * @return string PHP source
     */
    private function render(string $namespace, string $class): string
    {
        $header = "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\n";

        return $header . match ($this->kind) {
            'controller' => $this->option('api') ? <<<PHP
use Exhaust\Response\Response;

final class {$class}
{
    /**
     * @param array \$payload request payload
     * @return Response
     */
    public function __invoke(array \$payload): Response
    {
        return Response::json(['ok' => true]);
    }
}

PHP : <<<PHP
use Exhaust\Response\Commands;

class {$class} extends Controller
{
    /**
     * @param array \$payload request payload
     * @return array commands for engeen.js
     */
    public function index(array \$payload): array
    {
        return Commands::all();
    }
}

PHP,
            'model' => ($this->option('tenant') ? "use Exhaust\\Tenancy\\BelongsToTenant;\n" : '') . <<<PHP
use Illuminate\Database\Eloquent\Model;

class {$class} extends Model
{
PHP . ($this->option('tenant') ? "\n    use BelongsToTenant;\n" : '') . <<<'PHP'

    /**
     * Mass-assignable attributes
     * @var array<int, string>
     */
    protected $fillable = [];
}

PHP,
            'job' => <<<PHP
use Exhaust\Queue\Job;

final class {$class} extends Job
{
    public int \$tries = 3;

    public function __construct()
    {
    }

    /**
     * @return void
     */
    public function handle(): void
    {
    }
}

PHP,
            'command' => <<<PHP
use Exhaust\Console\Command;

final class {$class} extends Command
{
    public string \$signature = 'app:change-me';
    public string \$description = '';

    /**
     * @return int exit code
     */
    protected function handle(): int
    {
        return self::SUCCESS;
    }
}

PHP,
            'middleware' => <<<PHP
use Exhaust\Contracts\RouteMiddlewareBlueprint;
use Exhaust\Request\Request;

final class {$class} implements RouteMiddlewareBlueprint
{
    /**
     * @param Request \$request
     * @param \Closure \$next
     * @return mixed
     */
    public function handle(Request \$request, \Closure \$next): mixed
    {
        return \$next(\$request);
    }
}

PHP,
        };
    }
}
