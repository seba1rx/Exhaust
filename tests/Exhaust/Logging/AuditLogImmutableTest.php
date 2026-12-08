<?php

declare(strict_types=1);

namespace tests\Exhaust\Logging;

use Exhaust\Logging\AuditLog;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use PHPUnit\Framework\TestCase;

/** Event types that can be recorded but never changed (needs MySQL, see DatabaseDriversTest) */
final class AuditLogImmutableTest extends TestCase
{
    private ?Connection $db = null;

    protected function setUp(): void
    {
        $host = getenv('EXHAUST_TEST_DB_HOST');
        if ($host === false || $host === '') {
            $this->markTestSkipped('Set EXHAUST_TEST_DB_HOST (and friends) to run the database driver tests');
        }
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'mysql',
            'host' => $host,
            'port' => getenv('EXHAUST_TEST_DB_PORT') ?: '3306',
            'database' => getenv('EXHAUST_TEST_DB_DATABASE') ?: 'exhaust_test',
            'username' => getenv('EXHAUST_TEST_DB_USERNAME') ?: 'root',
            'password' => getenv('EXHAUST_TEST_DB_PASSWORD') ?: '',
            'charset' => 'utf8mb4',
            'prefix' => 'exh_' . bin2hex(random_bytes(3)) . '_',
        ]);
        $this->db = $capsule->getConnection();
        AuditLog::createTable($this->db->getSchemaBuilder());
        AuditLog::using($this->db);
    }

    protected function tearDown(): void
    {
        $this->db?->getSchemaBuilder()->dropIfExists('audit_events');
        AuditLog::reset();
    }

    public function test_an_immutable_event_can_not_be_updated(): void
    {
        AuditLog::immutable(['admin.']);
        $admin = AuditLog::record('admin.user.deleted');
        $webhook = AuditLog::record('uber.order.created');

        $this->assertTrue(AuditLog::update($webhook, 'processed'));
        try {
            AuditLog::update($admin, 'processed');
            $this->fail('The event was updated');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('admin.user.deleted', $e->getMessage());
        }
        $this->assertSame('received', $this->db->table('audit_events')->where('id', $admin)->value('status'));
    }

    public function test_reset_forgets_the_immutable_types(): void
    {
        AuditLog::immutable(['admin.']);
        AuditLog::reset();
        AuditLog::using($this->db);

        $this->assertTrue(AuditLog::update(AuditLog::record('admin.x'), 'processed'));
    }
}
