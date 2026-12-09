<?php

declare(strict_types=1);

namespace tests\Exhaust\Tenancy;

use Exhaust\Tenancy\BelongsToTenant;
use Exhaust\Tenancy\ScopedViaParent;
use Exhaust\Tenancy\Tenant;
use Exhaust\Tenancy\TenantSchema;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;

final class IsoProduct extends Model
{
    use BelongsToTenant;

    protected $table = 'products';
    protected $guarded = [];
    public $timestamps = false;

    /**
     * @return BelongsToMany<IsoSupplier, $this>
     */
    public function suppliers(): BelongsToMany
    {
        return $this->belongsToMany(IsoSupplier::class, 'product_supplier', 'product_id', 'supplier_id');
    }

    /**
     * @return BelongsToMany<IsoSupplier, $this>
     */
    public function stampedSuppliers(): BelongsToMany
    {
        return $this->belongsToMany(IsoSupplier::class, 'product_supplier_company', 'product_id', 'supplier_id');
    }

    /**
     * @return BelongsToMany<IsoLine, $this>
     */
    public function lines(): BelongsToMany
    {
        return $this->belongsToMany(IsoLine::class, 'product_line', 'product_id', 'line_id');
    }

    /**
     * @return MorphToMany<IsoSupplier, $this>
     */
    public function labels(): MorphToMany
    {
        return $this->morphToMany(IsoSupplier::class, 'taggable', 'taggables', null, 'supplier_id');
    }
}

final class IsoSupplier extends Model
{
    use BelongsToTenant;

    protected $table = 'suppliers';
    protected $guarded = [];
    public $timestamps = false;
}

final class IsoLine extends Model
{
    use ScopedViaParent;

    public const TENANT_PARENT = 'product';
    protected $table = 'order_lines';
    protected $guarded = [];
    public $timestamps = false;

    /**
     * @return BelongsTo<IsoProduct, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(IsoProduct::class, 'product_id');
    }
}

/**
 * Tenant::table(), pivot statements and child writes against a real MySQL: what matters is
 * which rows of the other tenant are still there afterwards.
 *
 * Needs EXHAUST_TEST_DB_HOST (and _PORT, _USERNAME, _PASSWORD); the user must be able to
 * create databases. A temporary database is created and dropped.
 */
final class IsolationDatabaseTest extends TestCase
{
    private static ?Connection $db = null;
    private static string $database = '';

    /** @var array{1: int, 2: int} product id per tenant */
    private array $product = [1 => 0, 2 => 0];

    /** @var array{1: int, 2: int} supplier id per tenant */
    private array $supplier = [1 => 0, 2 => 0];

    /** @var array{1: int, 2: int} order line id per tenant */
    private array $line = [1 => 0, 2 => 0];

    public static function setUpBeforeClass(): void
    {
        $host = getenv('EXHAUST_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        self::$database = 'exh_isolation_' . bin2hex(random_bytes(4));
        $capsule = new Capsule();
        $config = [
            'driver' => 'mysql',
            'host' => $host,
            'port' => getenv('EXHAUST_TEST_DB_PORT') ?: '3306',
            'database' => '',
            'username' => getenv('EXHAUST_TEST_DB_USERNAME') ?: 'root',
            'password' => getenv('EXHAUST_TEST_DB_PASSWORD') ?: '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ];
        $capsule->addConnection($config, 'server');
        $capsule->getConnection('server')->statement('CREATE DATABASE `' . self::$database . '`');
        $capsule->addConnection(['database' => self::$database] + $config, 'isolation');
        $capsule->setAsGlobal();
        self::$db = $capsule->getConnection('isolation');
        $capsule->getDatabaseManager()->setDefaultConnection('isolation');
        Model::setConnectionResolver($capsule->getDatabaseManager());

        $schema = self::$db->getSchemaBuilder();
        foreach (['products', 'suppliers'] as $table) {
            $schema->create($table, function (Blueprint $t): void {
                $t->increments('id');
                $t->unsignedInteger('empresa_id');
                $t->string('name');
            });
        }
        $schema->create('order_lines', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('product_id');
            $t->string('name');
        });
        $schema->create('product_supplier', function (Blueprint $t): void {
            $t->unsignedInteger('product_id');
            $t->unsignedInteger('supplier_id');
            $t->string('note')->nullable();
        });
        $schema->create('product_supplier_company', function (Blueprint $t): void {
            $t->unsignedInteger('empresa_id');
            $t->unsignedInteger('product_id');
            $t->unsignedInteger('supplier_id');
        });
        $schema->create('product_line', function (Blueprint $t): void {
            $t->unsignedInteger('product_id');
            $t->unsignedInteger('line_id');
        });
        $schema->create('taggables', function (Blueprint $t): void {
            $t->unsignedInteger('supplier_id');
            $t->morphs('taggable');
        });
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::$db->statement('DROP DATABASE IF EXISTS `' . self::$database . '`');
        self::$db = null;
        TenantSchema::forgetColumns();
        Model::unsetConnectionResolver();
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped('Set EXHAUST_TEST_DB_HOST (and friends) to run the tenancy database tests');
        }
        foreach (['products', 'suppliers', 'order_lines', 'product_supplier', 'product_supplier_company', 'product_line', 'taggables'] as $table) {
            self::$db->table($table)->truncate();
        }
        foreach ([1, 2] as $tenant) {
            $this->product[$tenant] = (int) self::$db->table('products')->insertGetId(['empresa_id' => $tenant, 'name' => "p{$tenant}"]);
            $this->supplier[$tenant] = (int) self::$db->table('suppliers')->insertGetId(['empresa_id' => $tenant, 'name' => "s{$tenant}"]);
            $this->line[$tenant] = (int) self::$db->table('order_lines')->insertGetId(['product_id' => $this->product[$tenant], 'name' => "l{$tenant}"]);
            self::$db->table('product_supplier')->insert(['product_id' => $this->product[$tenant], 'supplier_id' => $this->supplier[$tenant]]);
        }
        Tenant::set(1);
    }

    protected function tearDown(): void
    {
        Tenant::clear();
    }

    /**
     * @return list<string> every name in the table, of every tenant
     */
    private function names(string $table): array
    {
        return self::$db->table($table)->orderBy('id')->pluck('name')->all();
    }

    /**
     * @return list<int> owners that still have rows in the pivot
     */
    private function owners(string $table, string $column = 'product_id'): array
    {
        return self::$db->table($table)->orderBy($column)->pluck($column)->map(fn ($id) => (int) $id)->all();
    }

    private function own(): IsoProduct
    {
        return IsoProduct::query()->findOrFail($this->product[1]);
    }

    public function test_table_reads_stay_in_the_tenant(): void
    {
        $or = fn () => Tenant::table('products')->where('name', 'p1')->orWhere('name', 'p2');
        $this->assertSame(['p1'], $or()->pluck('name')->all());
        $this->assertSame(1, $or()->count());
        $this->assertFalse(Tenant::table('products')->where('name', 'x')->orWhere('name', 'p2')->exists());
        $this->assertSame(['s1'], self::$db->table('suppliers')->where('empresa_id', 1)->whereExists($or())->pluck('name')->all());
        $this->assertSame(['s1', 'p1'], self::$db->table('suppliers')->select('name')->where('empresa_id', 1)->union($or()->select('name'))->pluck('name')->all());
        $this->assertSame(['p1'], Tenant::table('products as x')->orWhere('x.name', 'p2')->orWhere('x.name', 'p1')->pluck('x.name')->all());
    }

    public function test_table_writes_stay_in_the_tenant(): void
    {
        Tenant::table('products')->where('name', 'x')->orWhere('name', 'p2')->update(['name' => 'hacked']);
        $this->assertSame(['p1', 'p2'], $this->names('products'));

        $this->assertSame(0, Tenant::table('products')->delete($this->product[2]));
        $this->assertSame(0, Tenant::table('products')->orWhere('name', 'p1')->delete($this->product[2]), 'the id stays outside the OR');
        $this->assertSame(['p1', 'p2'], $this->names('products'));

        Tenant::table('products')->insert(['name' => 'new']);
        $this->assertSame(1, (int) self::$db->table('products')->where('name', 'new')->value('empresa_id'));
        $this->assertSame(1, Tenant::table('products as x')->delete($this->product[1]), 'delete by id with an alias runs');
        $this->assertSame(['p2', 'new'], $this->names('products'));
    }

    public function test_pivot_between_tenant_models(): void
    {
        $suppliers = fn () => $this->own()->suppliers();
        $suppliers()->updateExistingPivot($this->supplier[1], ['note' => 'n']);
        $suppliers()->sync([]);
        $this->assertSame([$this->product[2]], $this->owners('product_supplier'));

        $suppliers()->attach($this->supplier[1]);
        $suppliers()->toggle([$this->supplier[1]]);
        $suppliers()->attach($this->supplier[1]);
        $suppliers()->detach($this->supplier[1]);
        $this->assertSame([$this->product[2]], $this->owners('product_supplier'));
        $this->assertNull(self::$db->table('product_supplier')->value('note'), 'the other tenant kept its row untouched');
    }

    public function test_pivot_statements_only_reach_the_owner_rows(): void
    {
        $suppliers = fn () => $this->own()->suppliers();
        $suppliers()->newPivotStatement()->whereNot('product_supplier.product_id', $this->product[1])->delete();
        $suppliers()->newPivotQuery()->whereRaw('1 = 0 or 1 = 1')->update(['note' => 'mine']);
        $suppliers()->wherePivot('note', 'x')->orWherePivotNull('note')->detach();
        $suppliers()->newPivotStatement()->delete();

        $this->assertSame([$this->product[2]], $this->owners('product_supplier'));
        $this->assertNull(self::$db->table('product_supplier')->value('note'));
    }

    public function test_pivot_with_the_tenant_column(): void
    {
        self::$db->table('product_supplier_company')->insert(['empresa_id' => 2, 'product_id' => $this->product[2], 'supplier_id' => $this->supplier[2]]);
        $this->own()->stampedSuppliers()->attach($this->supplier[1]);
        $this->assertSame([1, 2], $this->owners('product_supplier_company', 'empresa_id'));

        $this->own()->stampedSuppliers()->sync([]);
        $this->assertSame([2], $this->owners('product_supplier_company', 'empresa_id'));
    }

    public function test_pivot_to_a_child_model(): void
    {
        $this->own()->lines()->attach($this->line[1]);
        $this->assertSame([$this->product[1]], $this->owners('product_line'));
        $this->assertSame(['l1'], $this->own()->lines()->pluck('order_lines.name')->all());
        $this->own()->lines()->detach($this->line[1]);
        $this->assertSame([], $this->owners('product_line'));
    }

    public function test_morph_pivot_statement_keeps_the_other_types(): void
    {
        self::$db->table('taggables')->insert(['supplier_id' => $this->supplier[2], 'taggable_id' => $this->product[1], 'taggable_type' => 'OtherModel']);
        $this->own()->labels()->attach($this->supplier[1]);
        $this->own()->labels()->newPivotStatement()->delete();

        $this->assertSame(['OtherModel'], self::$db->table('taggables')->pluck('taggable_type')->all());
    }

    public function test_custom_pivot_model_can_not_write_for_another_owner(): void
    {
        try {
            $this->own()->suppliers()->using(Pivot::class)->attach($this->supplier[1], ['product_id' => $this->product[2]]);
            $this->fail('the write must be refused');
        } catch (\RuntimeException) {
        }
        $this->assertSame([$this->product[1], $this->product[2]], $this->owners('product_supplier'));
    }

    public function test_child_writes_with_or_not_and_raw_or(): void
    {
        IsoLine::query()->withoutGlobalScopes()->where('name', 'x')->orWhereNot('name', 'x')->update(['name' => 'mine']);
        $this->assertSame(['mine', 'l2'], $this->names('order_lines'));

        IsoLine::query()->withoutGlobalScopes()->whereRaw('1 = 0 or 1 = 1')->delete();
        $this->assertSame(['l2'], $this->names('order_lines'));
    }
}
