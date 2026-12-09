<?php

declare(strict_types=1);

namespace tests\Exhaust\Tenancy;

use Exhaust\Logging\LogContext;
use Exhaust\Tenancy\Tenant;
use Exhaust\Tenancy\TenantNotResolvedException;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

/**
 * Tenant::resolveUsing() and Tenant::table().
 */
final class ResolverAndTableTest extends TestCase
{
    private RecordingConnection $db;

    protected function setUp(): void
    {
        $this->db = RecordingConnection::create();
        $capsule = new Capsule();
        $capsule->getDatabaseManager()->extend('recording', fn () => $this->db);
        $capsule->addConnection(['driver' => 'mysql'], 'recording');
        $capsule->setAsGlobal();
    }

    protected function tearDown(): void
    {
        Tenant::resolveUsing(null);
        Tenant::forgetListeners();
        Tenant::clear();
    }

    public function test_resolver_is_asked_while_nothing_is_set(): void
    {
        $user = null;
        Tenant::resolveUsing(function () use (&$user): ?int {
            return $user;
        });
        $this->assertFalse(Tenant::has());
        $user = 3;
        $this->assertSame(3, Tenant::require(), 'follows a login in the same request');

        $this->assertSame(8, Tenant::run(8, fn () => Tenant::id()));
        $this->assertNull(Tenant::run(null, fn () => Tenant::id()), 'run(null) is "no tenant", not "ask"');
        $this->assertSame(3, Tenant::id(), 'back to the resolver');

        Tenant::set(5);
        $this->assertSame(5, Tenant::id());
        Tenant::set(null);
        $this->assertSame(3, Tenant::id());
        Tenant::set(5);
        Tenant::clear();
        $this->assertSame(3, Tenant::id(), 'clear() keeps the resolver');

        Tenant::resolveUsing(null);
        $this->assertNull(Tenant::id());
    }

    public function test_run_without_tenant_stays_without_after_nesting(): void
    {
        Tenant::resolveUsing(fn (): int => 3);
        $seen = Tenant::run(null, fn () => [Tenant::run(4, fn () => Tenant::id()), Tenant::id()]);
        $this->assertSame([4, null], $seen);
    }

    public function test_resolver_is_not_reentered_and_survives_its_own_exception(): void
    {
        $calls = 0;
        Tenant::resolveUsing(function () use (&$calls): ?int {
            if (++$calls === 1) {
                throw new \RuntimeException('database down');
            }
            $this->assertNull(Tenant::id(), 'inside itself there is no tenant yet');
            return 2;
        });
        try {
            Tenant::id();
            $this->fail('the exception must come out');
        } catch (\RuntimeException) {
        }
        $this->assertSame(2, Tenant::id());
        $this->assertSame(2, $calls);
    }

    public function test_listeners_see_the_value_being_switched_to(): void
    {
        Tenant::resolveUsing(fn (): int => 3);
        $seen = [];
        Tenant::onChange(function () use (&$seen): void {
            $seen[] = Tenant::id();
        });
        Tenant::run(7, fn () => null);
        $this->assertSame([7, 3], $seen);
    }

    public function test_a_failing_resolver_does_not_break_logging(): void
    {
        Tenant::resolveUsing(fn () => throw new \RuntimeException('database down'));
        $this->assertArrayNotHasKey('tenant', LogContext::all());
    }

    public function test_table_is_filtered_even_with_or_conditions(): void
    {
        Tenant::set(1);
        $this->assertSame('select * from `sales` where `sales`.`empresa_id` = ?', Tenant::table('sales', 'recording')->toSql());

        $query = Tenant::table('sales', 'recording')->where('a', 1)->orWhere('b', 2);
        $this->assertSame('select * from `sales` where (`sales`.`empresa_id` = ? and `a` = ? or `b` = ?) and `sales`.`empresa_id` = ?', $query->toSql());
        $this->assertSame([1, 1, 2, 1], $query->getBindings());

        $this->assertSame(
            'select * from `sales` where `sales`.`empresa_id` = ? and (`a` = ? or `b` = ?)',
            Tenant::table('sales', 'recording')->where(fn ($q) => $q->where('a', 1)->orWhere('b', 2))->toSql(),
            'a nested OR is left alone',
        );
        $this->assertStringStartsWith('select * from `sales` as `s` where `s`.`empresa_id` = ?', Tenant::table('sales as s', 'recording')->toSql());
        $this->assertStringEndsWith('and `shop` = ?', Tenant::table('sales', 'recording', 'shop')->where('shop', 9)->toSql());
    }

    public function test_table_embedded_in_another_query_keeps_its_filter(): void
    {
        Tenant::set(1);
        $inner = fn () => Tenant::table('b', 'recording')->select('id')->where('x', 1)->orWhere('y', 2);
        $grouped = 'select `id` from `b` where (`b`.`empresa_id` = ? and `x` = ? or `y` = ?) and `b`.`empresa_id` = ?';

        foreach ([
            $this->db->query()->from('a')->whereExists($inner()),
            $this->db->query()->from('a')->where('id', '=', $inner()),
            $this->db->query()->from('a')->union($inner()),
        ] as $outer) {
            $this->assertStringContainsString($grouped, $outer->toSql());
            $this->assertSame(substr_count($outer->toSql(), '?'), count($outer->getBindings()));
        }
    }

    public function test_table_delete_by_id_with_an_alias(): void
    {
        Tenant::set(1);
        Tenant::table('sales as s', 'recording')->delete(3);
        $this->assertSame([['delete from `sales` as `s` where `s`.`empresa_id` = ? and `s`.`id` = ?', [1, 3]]], $this->db->writes());
    }

    public function test_table_query_is_not_run_under_another_tenant(): void
    {
        Tenant::set(1);
        $query = Tenant::table('sales', 'recording');
        $this->assertSame([], $query->get()->all());

        $this->expectException(\RuntimeException::class);
        Tenant::run(2, fn () => $query->get());
    }

    public function test_table_writes_are_guarded(): void
    {
        Tenant::set(1);
        Tenant::table('sales', 'recording')->where('id', 4)->orWhere('id', 5)->update(['total' => 0]);
        Tenant::table('sales', 'recording')->insert(['total' => 10]);
        Tenant::table('sales', 'recording')->orWhere('id', 5)->delete(7);

        $this->assertSame([
            ['update `sales` set `total` = ? where (`sales`.`empresa_id` = ? and `id` = ? or `id` = ?) and `sales`.`empresa_id` = ?', [0, 1, 4, 5, 1]],
            ['insert into `sales` (`total`, `empresa_id`) values (?, ?)', [10, 1]],
            ['delete from `sales` where (`sales`.`empresa_id` = ? or `id` = ?) and `sales`.`empresa_id` = ? and `sales`.`id` = ?', [1, 5, 1, 7]],
        ], $this->db->writes());

        $this->expectException(\RuntimeException::class);
        Tenant::table('sales', 'recording')->insert(['empresa_id' => 2, 'total' => 1]);
    }

    public function test_table_needs_a_tenant_unless_isolation_is_suspended(): void
    {
        $this->assertSame('select * from `sales`', Tenant::withoutIsolation(fn () => Tenant::table('sales', 'recording')->toSql(), 'report'));

        $this->expectException(TenantNotResolvedException::class);
        Tenant::table('sales', 'recording');
    }
}
