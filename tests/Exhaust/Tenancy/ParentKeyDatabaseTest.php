<?php

declare(strict_types=1);

namespace tests\Exhaust\Tenancy;

use Exhaust\Tenancy\BelongsToTenant;
use Exhaust\Tenancy\ScopedViaParent;
use Exhaust\Tenancy\Tenant;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KeyStore extends Model
{
    use BelongsToTenant;

    protected $table = 'stores';
    protected $primaryKey = 'code';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];
    public $timestamps = false;
}

final class KeyShelf extends Model
{
    use ScopedViaParent;

    public const TENANT_PARENT = 'store';
    protected $table = 'shelves';
    protected $guarded = [];
    public $timestamps = false;

    /**
     * @return BelongsTo<KeyStore, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(KeyStore::class, 'store_code', 'code');
    }
}

/** The parent referenced through a column that is not its primary key: its type is unknown. */
final class KeyLabel extends Model
{
    use ScopedViaParent;

    public const TENANT_PARENT = 'branch';
    protected $table = 'labels';
    protected $guarded = [];
    public $timestamps = false;

    /**
     * @return BelongsTo<KeyBranch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(KeyBranch::class, 'branch_ref', 'ref');
    }
}

final class KeyBranch extends Model
{
    use BelongsToTenant;

    protected $table = 'branches';
    protected $guarded = [];
    public $timestamps = false;
}

final class KeyArea extends Model
{
    use ScopedViaParent;

    public const TENANT_PARENT = 'branch';
    protected $table = 'areas';
    protected $guarded = [];
    public $timestamps = false;

    /**
     * @return BelongsTo<KeyBranch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(KeyBranch::class, 'branch_id');
    }
}

/**
 * The parent key of a child row is checked as the database will store it. MySQL compares a text
 * column with a number numerically, so '7' and '007' must never be turned into integers.
 *
 * Needs EXHAUST_TEST_DB_HOST; the user must be able to create databases.
 */
final class ParentKeyDatabaseTest extends TestCase
{
    private static ?Connection $db = null;
    private static ?Capsule $capsule = null;
    private static string $database = '';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('EXHAUST_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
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
        self::$database = 'exh_parentkey_' . bin2hex(random_bytes(4));
        self::$capsule = new Capsule();
        self::$capsule->addConnection($config, 'server');
        self::$capsule->getConnection('server')->statement('CREATE DATABASE `' . self::$database . '`');
        self::$capsule->addConnection(['database' => self::$database] + $config, 'parentkey');
        self::$db = self::$capsule->getConnection('parentkey');
        self::$db->statement('create table stores (code varchar(20) primary key, empresa_id int not null)');
        self::$db->statement('create table shelves (id int auto_increment primary key, store_code varchar(20) not null, name varchar(20))');
        self::$db->statement('create table branches (id int auto_increment primary key, ref varchar(20) unique, empresa_id int not null)');
        self::$db->statement('create table areas (id int auto_increment primary key, branch_id int not null, name varchar(20))');
        self::$db->statement('create table labels (id int auto_increment primary key, branch_ref varchar(20) not null)');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$database !== '') {
            self::$capsule->getConnection('server')->statement('DROP DATABASE `' . self::$database . '`');
            self::$database = '';
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped('Set EXHAUST_TEST_DB_HOST (and friends) to run the database tests');
        }
        self::$capsule->getDatabaseManager()->setDefaultConnection('parentkey');
        Model::setConnectionResolver(self::$capsule->getDatabaseManager());
        // non-strict on purpose: the database then converts bad values instead of rejecting them
        self::$db->statement("SET SESSION sql_mode = ''");
        foreach (['stores', 'shelves', 'branches', 'areas', 'labels'] as $table) {
            self::$db->statement("TRUNCATE {$table}");
        }
        // tenant 1 owns '7' and 'A-1'; tenant 2 owns the look-alike '007' and '8'
        self::$db->table('stores')->insert([
            ['code' => '7', 'empresa_id' => 1],
            ['code' => 'A-1', 'empresa_id' => 1],
            ['code' => '007', 'empresa_id' => 2],
            ['code' => '8', 'empresa_id' => 2],
        ]);
        self::$db->table('branches')->insert([
            ['id' => 5, 'ref' => '7', 'empresa_id' => 1],
            ['id' => 500, 'ref' => '007', 'empresa_id' => 2],
        ]);
        Tenant::set(1);
    }

    protected function tearDown(): void
    {
        Tenant::clear();
    }

    /** @return array<string, array{mixed}> */
    public static function foreignStores(): array
    {
        return ['look-alike' => ['007'], 'another form of the own key' => ['07'], 'plainly foreign' => ['8'], 'foreign as integer' => [8]];
    }

    #[DataProvider('foreignStores')]
    public function test_a_text_key_that_is_not_own_is_refused_on_insert_and_update(mixed $code): void
    {
        $mine = KeyShelf::create(['store_code' => '7', 'name' => 'mine']);

        foreach ([
            'insert' => fn () => KeyShelf::create(['store_code' => $code, 'name' => 'x']),
            'update' => fn () => $mine->update(['store_code' => $code]),
        ] as $operation => $write) {
            try {
                $write();
                $this->fail("{$operation} accepted " . var_export($code, true));
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('another tenant or does not exist', $e->getMessage());
            }
        }
        $this->assertSame(['7'], self::$db->table('shelves')->pluck('store_code')->all());
    }

    public function test_own_text_keys_are_accepted_also_when_given_as_integer(): void
    {
        KeyShelf::create(['store_code' => '7', 'name' => 'a']);
        KeyShelf::create(['store_code' => 7, 'name' => 'b']);
        $shelf = KeyShelf::create(['store_code' => 'A-1', 'name' => 'c']);
        $shelf->update(['store_code' => '7']);
        KeyShelf::query()->insert([['store_code' => '7', 'name' => 'd'], ['store_code' => 'A-1', 'name' => 'e']]);

        $this->assertSame(['7', '7', '7', '7', 'A-1'], self::$db->table('shelves')->orderBy('id')->pluck('store_code')->all());
    }

    /** @return array<string, array{mixed}> */
    public static function notIntegers(): array
    {
        return ['trailing text' => ['5abc'], 'exponent' => ['5e2'], 'dash' => ['5-1'], 'negative text' => ['-5'], 'word' => ['five'], 'float' => [5.5], 'boolean' => [true]];
    }

    #[DataProvider('notIntegers')]
    public function test_an_integer_key_only_takes_integers(mixed $value): void
    {
        $mine = KeyArea::create(['branch_id' => 5, 'name' => 'mine']);

        foreach ([fn () => KeyArea::create(['branch_id' => $value, 'name' => 'x']), fn () => $mine->update(['branch_id' => $value])] as $write) {
            try {
                $write();
                $this->fail('accepted ' . var_export($value, true));
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('parent key must be', $e->getMessage());
            }
        }
        $this->assertSame([5], self::$db->table('areas')->pluck('branch_id')->all());
    }

    public function test_an_integer_key_takes_digit_strings(): void
    {
        KeyArea::create(['branch_id' => '5', 'name' => 'a']);

        $this->assertSame([5], self::$db->table('areas')->pluck('branch_id')->all());
    }

    public function test_a_referenced_column_that_is_not_the_primary_key_is_compared_as_text(): void
    {
        KeyLabel::create(['branch_ref' => '7']);

        try {
            KeyLabel::create(['branch_ref' => '007']);
            $this->fail('accepted the other tenant reference');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('another tenant or does not exist', $e->getMessage());
        }
        $this->assertSame(['7'], self::$db->table('labels')->pluck('branch_ref')->all());
    }
}
