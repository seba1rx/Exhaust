<?php

declare(strict_types=1);

namespace tests\Exhaust\DB;

use Exhaust\DB\DBConnection\DatabaseHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The DSN and session statements DatabaseHandler builds for each driver */
final class DsnTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, string, ?string}>
     */
    public static function connections(): array
    {
        $base = ['host' => 'db', 'database' => 'app', 'port' => 5432];

        return [
            'mysql' => [['driver' => 'mysql'] + $base, 'mysql:host=db;dbname=app;port=5432;charset=utf8mb4', null],
            'mariadb with its own charset' => [['driver' => 'mariadb', 'charset' => 'latin1', 'timezone' => '+00:00'] + $base, 'mariadb:host=db;dbname=app;port=5432;charset=latin1', "SET time_zone = '+00:00'"],
            'pgsql takes no charset' => [['driver' => 'pgsql'] + $base, 'pgsql:host=db;dbname=app;port=5432', null],
            'pgsql with a time zone' => [['driver' => 'pgsql', 'timezone' => 'America/Santiago'] + $base, 'pgsql:host=db;dbname=app;port=5432', "SET TIME ZONE 'America/Santiago'"],
            'no port' => [['driver' => 'pgsql', 'host' => 'db', 'database' => 'app'], 'pgsql:host=db;dbname=app', null],
        ];
    }

    /**
     * @param array<string, mixed> $settings
     */
    #[DataProvider('connections')]
    public function test_each_driver_gets_what_it_understands(array $settings, string $dsn, ?string $statement): void
    {
        $this->assertSame($dsn, DatabaseHandler::dsn((object) $settings));
        $this->assertSame($statement, DatabaseHandler::timezoneStatement((object) $settings));
    }

    public function test_a_time_zone_cannot_close_the_quotes(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DatabaseHandler::timezoneStatement((object) ['driver' => 'pgsql', 'timezone' => "UTC'; DROP TABLE users; --"]);
    }
}
