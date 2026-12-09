<?php

declare(strict_types=1);

namespace tests\Exhaust\Tenancy;

use Exhaust\Tenancy\BelongsToTenant;
use Exhaust\Tenancy\ScopedViaParent;
use Exhaust\Tenancy\Tenant;
use Exhaust\Tenancy\TenantNotResolvedException;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\MySqlConnection;
use PHPUnit\Framework\TestCase;

final class SqlBranch extends Model
{
    use BelongsToTenant;

    protected $table = 'branches';
    protected $guarded = [];
    public $timestamps = false;
}

final class SqlArea extends Model
{
    use ScopedViaParent;

    public const TENANT_PARENT = 'branch';
    protected $table = 'areas';
    protected $guarded = [];
    public $timestamps = false;

    /**
     * @return BelongsTo<SqlBranch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(SqlBranch::class, 'branch_id');
    }
}

final class SqlNoParent extends Model
{
    use ScopedViaParent;

    protected $table = 'orphans';
}

/**
 * SQL the write guards generate, without a database (pretend mode).
 */
final class WriteGuardsSqlTest extends TestCase
{
    private static MySqlConnection $connection;

    public static function setUpBeforeClass(): void
    {
        self::$connection = new MySqlConnection(new class extends \PDO {
            // pretend() never runs a statement, it only quotes values for its log
            public function __construct()
            {
            }

            public function quote(string $string, int $type = \PDO::PARAM_STR): string
            {
                return "'" . addslashes($string) . "'";
            }
        }, 'test');
        $resolver = new ConnectionResolver(['test' => self::$connection]);
        $resolver->setDefaultConnection('test');
        Model::setConnectionResolver($resolver);
    }

    public static function tearDownAfterClass(): void
    {
        Model::unsetConnectionResolver();
    }

    protected function tearDown(): void
    {
        Tenant::clear();
    }

    /**
     * @param callable(): mixed $callback
     * @return list<string>
     */
    private function sql(callable $callback): array
    {
        return array_column(self::$connection->pretend($callback), 'query');
    }

    public function test_instance_update_and_delete_carry_the_tenant(): void
    {
        Tenant::set(1);
        $sql = $this->sql(function (): void {
            $forged = (new SqlBranch())->newFromBuilder(['id' => 9, 'name' => 'a']);
            $forged->name = 'b';
            $forged->save();
            $forged->delete();
        });

        $this->assertSame([
            "update `branches` set `name` = 'b' where `id` = 9 and `branches`.`empresa_id` = 1",
            'delete from `branches` where `id` = 9 and `branches`.`empresa_id` = 1',
        ], $sql);
    }

    public function test_instance_of_another_tenant_or_changing_tenant_throws(): void
    {
        Tenant::set(1);
        $other = (new SqlBranch())->newFromBuilder(['id' => 9, 'empresa_id' => 2, 'name' => 'a']);
        $this->assertThrows(fn () => $other->delete());
        $other->name = 'b';
        $this->assertThrows(fn () => $other->save());

        $own = (new SqlBranch())->newFromBuilder(['id' => 9, 'empresa_id' => 1]);
        $own->empresa_id = 2;
        $this->assertThrows(fn () => $own->save());

        $this->assertThrows(fn () => (new SqlBranch(['empresa_id' => 2]))->save(), 'new row for another tenant');
        $this->assertThrows(fn () => (new SqlBranch(['empresa_id' => 1.9]))->save(), 'floats never match');
    }

    public function test_bulk_writes_need_the_tenant_condition(): void
    {
        Tenant::set(1);
        $this->assertThrows(fn () => SqlBranch::query()->withoutGlobalScopes()->update(['name' => 'x']));
        $this->assertThrows(fn () => SqlBranch::allTenants()->delete(), 'allTenants() is read-only');
        $this->assertThrows(fn () => SqlBranch::query()->withoutGlobalScopes()->where('id', 1)->orWhere('empresa_id', 1)->delete(), 'an OR-ed tenant condition is not a scope');
        $this->assertThrows(fn () => SqlBranch::query()->withoutGlobalScopes()->where('empresa_id', 1)->orWhere('id', 9)->update(['name' => 'x']), 'an OR after the tenant condition widens it');
        $this->assertThrows(fn () => SqlBranch::query()->toBase()->orWhere('id', 9)->delete(), 'an OR added to the scoped base query');
        $this->assertThrows(fn () => SqlBranch::query()->withoutGlobalScopes()->join('companies', 'companies.id', '=', 'branches.id')->where('companies.empresa_id', 1)->update(['name' => 'x']), 'the tenant column of another table');
        $this->assertSame(
            ["update `branches` as `b` set `name` = 'x' where `b`.`empresa_id` = 1"],
            $this->sql(fn () => SqlBranch::query()->withoutGlobalScopes()->from('branches as b')->where('b.empresa_id', 1)->update(['name' => 'x'])),
            'the alias of the written table counts',
        );
        $this->assertThrows(fn () => SqlBranch::query()->update(['empresa_id' => 2]), 'tenant column is not bulk-writable');
        foreach (['truncate', 'upsert', 'insertUsing'] as $op) {
            $this->assertThrows(fn () => match ($op) {
                'truncate' => SqlBranch::query()->truncate(),
                'upsert' => SqlBranch::query()->upsert([['id' => 1, 'name' => 'x']], ['id']),
                'insertUsing' => SqlBranch::query()->toBase()->insertUsing(['name'], SqlBranch::query()->select('name')->toBase()),
            }, $op);
        }

        $sql = $this->sql(fn () => SqlBranch::query()->where('id', 1)->orWhere('id', 2)->update(['name' => 'x']));
        $this->assertSame(["update `branches` set `name` = 'x' where (`id` = 1 or `id` = 2) and `branches`.`empresa_id` = 1"], $sql);
    }

    public function test_bulk_insert_fills_or_validates_the_tenant(): void
    {
        Tenant::set(1);
        $bindings = array_column(self::$connection->pretend(fn () => SqlBranch::insert([['name' => 'a'], ['name' => 'b', 'empresa_id' => '1']])), 'bindings');
        $this->assertSame([[1, 'a', '1', 'b']], $bindings);
        $this->assertThrows(fn () => SqlBranch::insert([['name' => 'a'], ['name' => 'b', 'empresa_id' => 2]]));
    }

    public function test_without_isolation_needs_a_reason_and_lifts_the_guards(): void
    {
        Tenant::set(1);
        $this->assertThrows(fn () => Tenant::withoutIsolation(fn () => null, ' '));
        $sql = $this->sql(fn () => Tenant::withoutIsolation(fn () => SqlBranch::query()->update(['name' => 'x']), 'test'));
        $this->assertSame(["update `branches` set `name` = 'x'"], $sql);
        $this->assertFalse(Tenant::isolationSuspended());

        $inner = Tenant::withoutIsolation(fn () => Tenant::run(7, fn () => [Tenant::isolationSuspended(), SqlBranch::query()->toSql()]), 'test');
        $this->assertSame([false, 'select * from `branches` where `branches`.`empresa_id` = ?'], $inner, 'acting as a tenant never inherits a bypass');

        Tenant::clear();
        $this->assertSame('select * from `branches`', Tenant::withoutIsolation(fn () => SqlBranch::query()->toSql(), 'test'), 'no tenant needed');
    }

    public function test_tenant_same_is_strict(): void
    {
        $this->assertTrue(Tenant::same('7', 7));
        $this->assertTrue(Tenant::same(7, '7'));
        $this->assertFalse(Tenant::same('7.0', 7));
        $this->assertFalse(Tenant::same(7.0, 7));
        $this->assertFalse(Tenant::same(' 7', 7));
        $this->assertFalse(Tenant::same(true, 1));
    }

    public function test_child_reads_go_through_the_parent(): void
    {
        Tenant::set(1);
        $this->assertSame(
            'select * from `areas` where exists (select * from `branches` where `areas`.`branch_id` = `branches`.`id` and `branches`.`empresa_id` = ?)',
            SqlArea::query()->toSql(),
        );
        Tenant::clear();
        $this->expectException(TenantNotResolvedException::class);
        SqlArea::query()->toSql();
    }

    public function test_child_writes_are_restricted_to_own_parents(): void
    {
        Tenant::set(1);
        $sql = $this->sql(function (): void {
            SqlArea::query()->withoutGlobalScopes()->where('id', 1)->orWhere('id', 2)->update(['name' => 'x']);
            SqlArea::query()->withoutGlobalScopes()->delete();
        });

        $own = 'select `branches`.`id` from `branches` where `branches`.`empresa_id` = 1';
        $this->assertSame([
            "update `areas` set `name` = 'x' where (`id` = 1 or `id` = 2) and `areas`.`branch_id` in ({$own})",
            "delete from `areas` where `areas`.`branch_id` in ({$own})",
        ], $sql);

        $this->assertThrows(fn () => SqlArea::insert([['name' => 'x']]), 'parent key required');
        $this->assertThrows(fn () => SqlArea::insert([['name' => 'x', 'branch_id' => 1.5]]), 'parent key must be an integer');
        $this->assertThrows(fn () => SqlArea::query()->upsert([['id' => 1]], ['id']));
        $this->assertThrows(fn () => SqlArea::query()->truncate());
        $this->assertThrows(fn () => SqlArea::query()->toBase()->from('other')->delete(), 'builder used on another table');
    }

    public function test_child_writes_can_not_escape_with_or_not_or_raw_or(): void
    {
        Tenant::set(1);
        $sql = $this->sql(function (): void {
            SqlArea::query()->withoutGlobalScopes()->where('id', 1)->orWhereNot('id', 2)->delete();
            SqlArea::query()->withoutGlobalScopes()->whereRaw('a = 1 or b = 1')->delete();
        });

        $own = '`areas`.`branch_id` in (select `branches`.`id` from `branches` where `branches`.`empresa_id` = 1)';
        $this->assertSame([
            "delete from `areas` where (`id` = 1 or not `id` = 2) and {$own}",
            "delete from `areas` where (a = 1 or b = 1) and {$own}",
        ], $sql);
    }

    public function test_child_without_parent_relation_fails_loudly(): void
    {
        Tenant::set(1);
        $this->expectException(\LogicException::class);
        SqlNoParent::query()->toSql();
    }

    /**
     * @param callable(): mixed $callback
     */
    private function assertThrows(callable $callback, string $message = ''): void
    {
        try {
            $this->sql($callback);
        } catch (\RuntimeException|\InvalidArgumentException|\LogicException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('Expected an exception' . ($message !== '' ? ": {$message}" : ''));
    }
}
