<?php

declare(strict_types=1);

namespace tests\Exhaust\Tenancy;

use Exhaust\Tenancy\BelongsToTenant;
use Exhaust\Tenancy\ScopedViaParent;
use Exhaust\Tenancy\Tenant;
use Exhaust\Tenancy\TenantSchema;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use PHPUnit\Framework\TestCase;

final class PivotOwner extends Model
{
    use BelongsToTenant;

    protected $table = 'owners';
    protected $guarded = [];
    public $timestamps = false;

    /**
     * @return BelongsToMany<PivotSupplier, $this>
     */
    public function suppliers(): BelongsToMany
    {
        return $this->belongsToMany(PivotSupplier::class, 'owner_supplier', 'owner_id', 'supplier_id');
    }

    /**
     * @return BelongsToMany<PivotLine, $this>
     */
    public function lines(): BelongsToMany
    {
        return $this->belongsToMany(PivotLine::class, 'owner_line', 'owner_id', 'line_id');
    }
}

final class PivotSupplier extends Model
{
    use BelongsToTenant;

    protected $table = 'suppliers';
    public $timestamps = false;
}

final class PivotLine extends Model
{
    use ScopedViaParent;

    public const TENANT_PARENT = 'owner';
    protected $table = 'order_lines';
    public $timestamps = false;

    /**
     * @return BelongsTo<PivotOwner, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(PivotOwner::class, 'owner_id');
    }
}

/**
 * Pivot writes are statements on the pivot table, not on the related model's table.
 */
final class PivotStatementTest extends TestCase
{
    private RecordingConnection $db;

    protected function setUp(): void
    {
        $this->db = RecordingConnection::create();
        $resolver = new ConnectionResolver(['test' => $this->db]);
        $resolver->setDefaultConnection('test');
        Model::setConnectionResolver($resolver);
        Tenant::set(1);
    }

    protected function tearDown(): void
    {
        Tenant::clear();
        TenantSchema::forgetColumns();
        Model::unsetConnectionResolver();
    }

    private function owner(): PivotOwner
    {
        return (new PivotOwner())->newFromBuilder(['id' => 5, 'empresa_id' => 1]);
    }

    public function test_pivot_to_a_tenant_model_does_not_get_the_tenant_column(): void
    {
        $this->owner()->suppliers()->attach(9);
        $this->owner()->suppliers()->detach(9);

        $this->assertSame([
            ['insert into `owner_supplier` (`owner_id`, `supplier_id`) values (?, ?)', [5, 9]],
            ['delete from `owner_supplier` where (`owner_supplier`.`owner_id` = ? and `owner_supplier`.`supplier_id` in (?)) and `owner_supplier`.`owner_id` = ?', [5, 9, 5]],
        ], $this->db->writes());
    }

    public function test_pivot_to_a_child_model_can_be_written(): void
    {
        $this->owner()->lines()->attach(3);
        $this->owner()->lines()->detach(3);

        $this->assertSame([
            ['insert into `owner_line` (`line_id`, `owner_id`) values (?, ?)', [3, 5]],
            ['delete from `owner_line` where (`owner_line`.`owner_id` = ? and `owner_line`.`line_id` in (?)) and `owner_line`.`owner_id` = ?', [5, 3, 5]],
        ], $this->db->writes());
    }

    public function test_a_direct_pivot_statement_needs_an_own_parent(): void
    {
        $other = (new PivotOwner())->newFromBuilder(['id' => 6, 'empresa_id' => 2]);
        $this->db->parentExists = false;

        $this->expectException(\RuntimeException::class);
        $other->suppliers()->newPivotStatement()->insert(['owner_id' => 6, 'supplier_id' => 9]);
    }

    public function test_an_or_condition_on_the_pivot_stays_on_the_owner_rows(): void
    {
        $this->owner()->suppliers()->wherePivot('a', 1)->orWherePivot('b', 2)->detach(9);
        [$sql] = $this->db->writes()[0];

        $this->assertStringEndsWith(') and `owner_supplier`.`owner_id` = ?', $sql);
        $this->assertStringStartsWith('delete from `owner_supplier` where (', $sql);
    }

    public function test_a_bare_pivot_statement_only_reaches_the_owner_rows(): void
    {
        $this->owner()->suppliers()->newPivotStatement()->delete();
        $this->owner()->suppliers()->newPivotStatement()->update(['note' => 'x']);

        $this->assertSame([
            ['delete from `owner_supplier` where `owner_supplier`.`owner_id` = ?', [5]],
            ['update `owner_supplier` set `note` = ? where `owner_supplier`.`owner_id` = ?', ['x', 5]],
        ], $this->db->writes());
    }

    public function test_pivot_rows_can_not_be_written_or_moved_to_another_owner(): void
    {
        $statement = fn () => $this->owner()->suppliers()->newPivotStatement();
        foreach ([
            fn () => $statement()->insert(['owner_id' => 6, 'supplier_id' => 9]),
            fn () => $this->owner()->suppliers()->attach(9, ['owner_id' => 6]),
            fn () => $statement()->update(['owner_id' => 6]),
            fn () => $statement()->truncate(),
            fn () => $statement()->upsert(['owner_id' => 5], ['owner_id']),
        ] as $write) {
            try {
                $write();
                $this->fail('the write must be refused');
            } catch (\RuntimeException) {
            }
        }
        $this->assertSame([], $this->db->writes());
    }

    public function test_not_and_raw_conditions_do_not_replace_the_owner_condition(): void
    {
        $this->owner()->suppliers()->newPivotStatement()->whereNot('owner_supplier.owner_id', 5)->delete();
        $this->owner()->suppliers()->newPivotQuery()->whereRaw('a = 1 or b = 1')->delete();

        $this->assertSame([
            'delete from `owner_supplier` where (not `owner_supplier`.`owner_id` = ?) and `owner_supplier`.`owner_id` = ?',
            'delete from `owner_supplier` where (`owner_supplier`.`owner_id` = ? and a = 1 or b = 1) and `owner_supplier`.`owner_id` = ?',
        ], array_column($this->db->writes(), 0));
    }

    public function test_a_custom_pivot_model_can_not_write_for_another_owner(): void
    {
        $relation = fn () => $this->owner()->suppliers()->using(\Illuminate\Database\Eloquent\Relations\Pivot::class);
        foreach ([
            fn () => $relation()->attach(9, ['owner_id' => 6]),
            fn () => $relation()->attach([9 => ['owner_id' => 6]]),
            fn () => $relation()->updateExistingPivot(9, ['owner_id' => 6]),
        ] as $write) {
            try {
                $write();
                $this->fail('the write must be refused');
            } catch (\RuntimeException) {
            }
        }
        $this->assertSame([], $this->db->writes());
    }

    public function test_pivot_with_a_tenant_column_is_stamped_and_scoped(): void
    {
        $this->db->tenantTables = ['owner_supplier'];
        $this->owner()->suppliers()->attach(9);

        $this->assertSame([['insert into `owner_supplier` (`empresa_id`, `owner_id`, `supplier_id`) values (?, ?, ?)', [1, 5, 9]]], $this->db->writes());
    }
}
