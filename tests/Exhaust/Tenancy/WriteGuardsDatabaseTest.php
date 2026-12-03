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
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;

final class DbBranch extends Model
{
    use BelongsToTenant;

    protected $table = 'branches';
    protected $guarded = [];
    public $timestamps = false;

    /**
     * @return BelongsToMany<DbTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(DbTag::class, 'branch_tag', 'branch_id', 'tag_id');
    }

    /**
     * @return BelongsToMany<DbTag, $this>
     */
    public function pivotTags(): BelongsToMany
    {
        return $this->belongsToMany(DbTag::class, 'branch_tag', 'branch_id', 'tag_id')->using(DbBranchTag::class);
    }

    /**
     * @return MorphToMany<DbTag, $this>
     */
    public function labels(): MorphToMany
    {
        return $this->morphToMany(DbTag::class, 'taggable', 'taggables', null, 'tag_id');
    }
}

final class DbBranchTag extends Pivot
{
    protected $table = 'branch_tag';
    public $timestamps = false;
}

final class DbSoftBranch extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $table = 'soft_branches';
    protected $guarded = [];
    public $timestamps = false;
}

final class DbTag extends Model
{
    protected $table = 'tags';
    protected $guarded = [];
    public $timestamps = false;
}

final class DbArea extends Model
{
    use ScopedViaParent;

    public const TENANT_PARENT = 'branch';
    protected $table = 'areas';
    protected $guarded = [];
    public $timestamps = false;

    /**
     * @return BelongsTo<DbBranch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(DbBranch::class, 'branch_id');
    }
}

final class DbDesk extends Model
{
    use ScopedViaParent;

    public const TENANT_PARENT = 'area';
    protected $table = 'desks';
    protected $guarded = [];
    public $timestamps = false;

    /**
     * @return BelongsTo<DbArea, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(DbArea::class, 'area_id');
    }
}

/**
 * Write guards against a real MySQL, in a temporary database dropped afterwards.
 *
 * Needs EXHAUST_TEST_DB_HOST (and _PORT, _USERNAME, _PASSWORD); the user must be able to
 * create databases.
 */
final class WriteGuardsDatabaseTest extends TestCase
{
    private static ?Connection $db = null;
    private static string $database = '';

    /** @var array{1: int, 2: int} branch id per tenant */
    private array $branch = [1 => 0, 2 => 0];

    /** @var array{1: int, 2: int} area id per tenant */
    private array $area = [1 => 0, 2 => 0];

    public static function setUpBeforeClass(): void
    {
        $host = getenv('EXHAUST_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        self::$database = 'exh_tenancy_' . bin2hex(random_bytes(4));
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
        $capsule->addConnection(['database' => self::$database] + $config, 'tenancy');
        self::$db = $capsule->getConnection('tenancy');
        $capsule->getDatabaseManager()->setDefaultConnection('tenancy');
        Model::setConnectionResolver($capsule->getDatabaseManager());

        $schema = self::$db->getSchemaBuilder();
        $schema->create('branches', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('empresa_id');
            $t->string('name');
            TenantSchema::parentKey($t);
        });
        $schema->create('areas', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('branch_id');
            $t->string('name');
        });
        $schema->create('desks', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('area_id');
            $t->string('name');
        });
        $schema->create('tags', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('name');
        });
        $schema->create('branch_tag', function (Blueprint $t): void {
            $t->unsignedInteger('branch_id');
            $t->unsignedInteger('tag_id');
        });
        $schema->create('taggables', function (Blueprint $t): void {
            $t->unsignedInteger('tag_id');
            $t->morphs('taggable');
        });
        $schema->create('soft_branches', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('empresa_id');
            $t->string('name');
            $t->softDeletes();
        });
        $schema->create('orders', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('empresa_id');
            $t->unsignedInteger('branch_id');
        });
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db === null) {
            return;
        }
        self::$db->statement('DROP DATABASE IF EXISTS `' . self::$database . '`');
        self::$db = null;
        Model::unsetConnectionResolver();
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped('Set EXHAUST_TEST_DB_HOST (and friends) to run the tenancy database tests');
        }
        foreach (['taggables', 'soft_branches', 'branch_tag', 'tags', 'desks', 'areas', 'branches', 'orders'] as $table) {
            self::$db->table($table)->truncate();
        }
        foreach ([1, 2] as $tenant) {
            $this->branch[$tenant] = (int) self::$db->table('branches')->insertGetId(['empresa_id' => $tenant, 'name' => "b{$tenant}"]);
            $this->area[$tenant] = (int) self::$db->table('areas')->insertGetId(['branch_id' => $this->branch[$tenant], 'name' => "a{$tenant}"]);
            self::$db->table('desks')->insert(['area_id' => $this->area[$tenant], 'name' => "d{$tenant}"]);
        }
        self::$db->table('tags')->insert(['name' => 't']);
    }

    protected function tearDown(): void
    {
        Tenant::clear();
    }

    /**
     * @return array<string, string> name per id
     */
    private function names(string $table): array
    {
        return self::$db->table($table)->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
    }

    public function test_forged_instance_writes_affect_no_other_tenant(): void
    {
        Tenant::set(1);
        $forged = (new DbBranch())->newFromBuilder(['id' => $this->branch[2], 'name' => 'b2']);
        $forged->name = 'hacked';
        $forged->save();
        $forged->delete();

        $this->assertSame([$this->branch[1] => 'b1', $this->branch[2] => 'b2'], $this->names('branches'));
    }

    public function test_bulk_insert_and_update_stay_in_the_tenant(): void
    {
        Tenant::set(1);
        DbBranch::insert([['name' => 'n1'], ['name' => 'n2', 'empresa_id' => 1]]);
        $this->assertSame(3, self::$db->table('branches')->where('empresa_id', 1)->count());

        $this->assertSame(3, DbBranch::query()->update(['name' => 'mine']));
        $this->assertSame('b2', self::$db->table('branches')->where('empresa_id', 2)->value('name'));

        try {
            DbBranch::query()->withoutGlobalScopes()->update(['name' => 'all']);
            $this->fail('unscoped update accepted');
        } catch (\RuntimeException) {
        }
        $this->assertSame('b2', self::$db->table('branches')->where('empresa_id', 2)->value('name'));

        $this->assertSame(4, Tenant::withoutIsolation(fn () => DbBranch::query()->update(['name' => 'all']), 'test'));
    }

    public function test_child_writes_through_every_path_stay_in_the_tenant(): void
    {
        Tenant::set(1);
        $this->assertSame([$this->area[1]], DbArea::query()->pluck('id')->all(), 'reads');
        $this->assertNull(DbArea::query()->find($this->area[2]));
        $this->assertSame(['d1'], DbDesk::query()->pluck('name')->all(), 'chained through the area');

        $this->assertSame(1, DbArea::query()->withoutGlobalScopes()->update(['name' => 'x']));
        $this->assertSame(1, DbArea::query()->withoutGlobalScopes()->where('id', $this->area[2])->orWhere('id', '>', 0)->update(['name' => 'y']));
        $this->assertSame(0, DbArea::query()->toBase()->delete($this->area[2]));
        $this->assertSame(1, DbDesk::query()->withoutGlobalScopes()->update(['name' => 'z']));

        $forged = (new DbArea())->newFromBuilder(['id' => $this->area[2], 'branch_id' => $this->branch[1], 'name' => 'a2']);
        $forged->name = 'hacked';
        $forged->save();
        $this->assertSame('a2', $this->names('areas')[$this->area[2]]);

        foreach ([
            'insert foreign parent' => fn () => DbArea::insert(['branch_id' => $this->branch[2], 'name' => 'n']),
            'create foreign parent' => fn () => DbArea::create(['branch_id' => $this->branch[2], 'name' => 'n']),
            'move to a foreign parent' => fn () => DbArea::query()->update(['branch_id' => $this->branch[2]]),
            'missing parent' => fn () => DbArea::insert(['branch_id' => 999999, 'name' => 'n']),
        ] as $case => $write) {
            try {
                $write();
                $this->fail("accepted: {$case}");
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(2, self::$db->table('areas')->count());

        DbArea::create(['branch_id' => $this->branch[1], 'name' => 'own']);
        $this->assertSame(3, self::$db->table('areas')->count());
    }

    public function test_pivot_writes_need_an_own_parent(): void
    {
        Tenant::set(1);
        $tag = (int) self::$db->table('tags')->value('id');

        $own = DbBranch::query()->findOrFail($this->branch[1]);
        $own->tags()->attach($tag);
        $own->labels()->attach($tag);
        Tenant::withoutIsolation(function () use ($tag): void {
            $foreign = DbBranch::query()->findOrFail($this->branch[2]);
            $foreign->tags()->attach($tag);
            $foreign->labels()->attach($tag);
        }, 'fixture');

        $forged = (new DbBranch())->newFromBuilder(['id' => $this->branch[2]]);
        foreach ([
            'attach' => fn () => $forged->tags()->attach($tag),
            'detach' => fn () => $forged->tags()->detach(),
            'sync' => fn () => $forged->tags()->sync([]),
            'updateExistingPivot' => fn () => $forged->tags()->updateExistingPivot($tag, ['tag_id' => $tag]),
            'custom pivot attach' => fn () => $forged->pivotTags()->attach($tag),
            'custom pivot detach' => fn () => $forged->pivotTags()->detach($tag),
            'morph attach' => fn () => $forged->labels()->attach($tag),
            'morph detach' => fn () => $forged->labels()->detach(),
        ] as $case => $write) {
            try {
                $write();
                $this->fail("pivot write on a foreign parent accepted: {$case}");
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(2, self::$db->table('branch_tag')->count());
        $this->assertSame(2, self::$db->table('taggables')->count());
    }

    public function test_soft_deletes_work_with_the_tenant_trait(): void
    {
        Tenant::set(1);
        $own = DbSoftBranch::create(['name' => 'own']);
        $foreignId = Tenant::withoutIsolation(fn () => (int) DbSoftBranch::create(['name' => 'foreign', 'empresa_id' => 2])->getKey(), 'fixture');

        $own->delete();
        $this->assertNotNull(self::$db->table('soft_branches')->where('id', $own->getKey())->value('deleted_at'), 'a soft delete stays soft');
        $own->restore();
        $this->assertNull(self::$db->table('soft_branches')->where('id', $own->getKey())->value('deleted_at'));

        $forged = (new DbSoftBranch())->newFromBuilder(['id' => $foreignId]);
        $forged->delete();
        $forged->forceDelete();
        $this->assertSame(['own' => null, 'foreign' => null], self::$db->table('soft_branches')->pluck('deleted_at', 'name')->all());

        $loaded = (new DbSoftBranch())->newFromBuilder(['id' => $foreignId, 'empresa_id' => 2]);
        $this->expectException(\RuntimeException::class);
        $loaded->forceDelete();
    }

    public function test_composite_foreign_key_refuses_cross_tenant_children(): void
    {
        self::$db->table('orders')->insert([
            ['empresa_id' => 1, 'branch_id' => $this->branch[1]],
            ['empresa_id' => 1, 'branch_id' => $this->branch[2]],
        ]);
        $this->assertSame(1, TenantSchema::crossTenantRows(self::$db, 'orders', 'branch_id', 'branches'));

        self::$db->table('orders')->where('branch_id', $this->branch[2])->delete();
        $this->assertSame(0, TenantSchema::crossTenantRows(self::$db, 'orders', 'branch_id', 'branches'));
        self::$db->getSchemaBuilder()->table('orders', fn (Blueprint $t) => TenantSchema::foreignKey($t, 'branch_id', 'branches'));

        try {
            self::$db->table('orders')->insert(['empresa_id' => 1, 'branch_id' => $this->branch[2]]);
            $this->fail('the database accepted a cross-tenant child');
        } catch (QueryException $e) {
            $this->assertSame('23000', $e->getCode());
        } finally {
            self::$db->getSchemaBuilder()->table('orders', fn (Blueprint $t) => $t->dropForeign('orders_branch_id_empresa_id_tenant_fk'));
        }
    }

    public function test_set_null_is_refused_for_composite_keys(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TenantSchema::foreignKey(new Blueprint(self::$db, 'orders'), 'branch_id', 'branches', onDelete: 'set null');
    }
}
