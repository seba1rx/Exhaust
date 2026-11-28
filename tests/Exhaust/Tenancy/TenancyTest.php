<?php

declare(strict_types=1);

namespace tests\Exhaust\Tenancy;

use Exhaust\Exceptions\HttpException;
use Exhaust\Request\Request;
use Exhaust\Tenancy\BelongsToTenant;
use Exhaust\Tenancy\ResolveTenant;
use Exhaust\Tenancy\Tenant;
use Exhaust\Tenancy\TenantNotResolvedException;
use Exhaust\Tenancy\TenantScope;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use PHPUnit\Framework\TestCase;

final class TenantOrder extends Model
{
    use BelongsToTenant;

    protected $table = 'orders';
    protected $guarded = [];
}

final class TenantStore extends Model
{
    use BelongsToTenant;

    public const TENANT_COLUMN = 'company_id';
    protected $table = 'stores';
}

final class TenancyTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // a connection that never connects: only SQL generation is exercised
        $connection = new MySqlConnection(fn () => throw new \RuntimeException('no database in unit tests'), 'test');
        $resolver = new ConnectionResolver(['test' => $connection]);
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

    public function test_tenant_context(): void
    {
        $this->assertFalse(Tenant::has());
        Tenant::set(5);
        $this->assertSame(5, Tenant::require());
        $this->assertSame('x', Tenant::run('x', fn () => Tenant::id()));
        $this->assertSame(5, Tenant::id());

        Tenant::clear();
        $this->expectException(TenantNotResolvedException::class);
        Tenant::require();
    }

    public function test_queries_are_scoped_to_the_current_tenant(): void
    {
        Tenant::set(42);
        $query = TenantOrder::query()->where('status', 'new');

        $this->assertSame('select * from `orders` where `status` = ? and `orders`.`empresa_id` = ?', $query->toSql());
        $this->assertSame(['new', 42], $query->getBindings());
        $this->assertStringContainsString('`stores`.`company_id` = ?', TenantStore::query()->toSql());
    }

    public function test_query_without_tenant_fails_instead_of_leaking(): void
    {
        $this->expectException(TenantNotResolvedException::class);
        TenantOrder::query()->toSql();
    }

    public function test_all_tenants_skips_the_scope(): void
    {
        $this->assertSame('select * from `orders`', TenantOrder::allTenants()->toSql());
    }

    public function test_creating_fills_the_tenant_and_updates_cannot_change_it(): void
    {
        $order = new TenantOrder(['status' => 'new']);
        Tenant::set(7);
        // fire the creating listeners without hitting the database
        TenantOrder::getEventDispatcher()->dispatch('eloquent.creating: ' . TenantOrder::class, $order);
        $this->assertSame(7, $order->empresa_id);

        $existing = (new TenantOrder())->newFromBuilder(['id' => 1, 'empresa_id' => 7]);
        $existing->empresa_id = 8;
        $this->expectException(\LogicException::class);
        TenantOrder::getEventDispatcher()->dispatch('eloquent.updating: ' . TenantOrder::class, $existing);
    }

    public function test_column_for(): void
    {
        $this->assertSame('empresa_id', (new TenantOrder())->getTenantColumn());
        $this->assertSame('company_id', TenantScope::columnFor(new TenantStore()));
    }

    public function test_resolve_tenant_middleware(): void
    {
        $mw = new ResolveTenant(fn (Request $r) => $r->header('X-Empresa-Id'));
        $seen = $mw->handle(Request::create('GET', '/', ['X-Empresa-Id' => '9']), fn () => Tenant::id());

        $this->assertSame('9', $seen);
        $this->assertNull(Tenant::id(), 'cleared after the request');

        $this->expectException(HttpException::class);
        $mw->handle(Request::create('GET', '/'), fn () => null);
    }

    public function test_optional_resolve_tenant(): void
    {
        $mw = new ResolveTenant(fn () => null, required: false);
        $this->assertNull($mw->handle(Request::create('GET', '/'), fn () => Tenant::id()));
    }
}
