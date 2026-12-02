<?php

declare(strict_types=1);

namespace Tests\PHPUnit\MySQLIntegration;

use Assegai\Orm\DataSource\DBFactory;
use Assegai\Orm\DataSource\DataSource;
use Assegai\Orm\DataSource\DataSourceOptions;
use Assegai\Orm\Enumerations\DataSourceType;
use Assegai\Orm\Enumerations\SQLDialect;
use Assegai\Orm\Support\OrmRuntime;
use PDO;
use PHPUnit\Framework\TestCase;

final class NamedDatabasePoolTest extends TestCase
{
    public function testOneLogicalConnectionCanAddressTwoPhysicalDatabasesWithoutReusingTheWrongPoolEntry(): void
    {
        $port = filter_var(getenv('ASSEGAI_TEST_MARIADB_PORT'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1024, 'max_range' => 65535],
        ]);
        $password = getenv('ASSEGAI_TEST_MARIADB_PASSWORD');
        if ($port === false || $port === 3306 || $password === false || $password === '' || !in_array('mysql', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requires an isolated loopback MariaDB server and the assegai_test fixture account.');
        }

        $suffix = bin2hex(random_bytes(6));
        $logical = "assegai_app_$suffix";
        $physicalNames = ["assegai_staging_$suffix", "assegai_production_$suffix"];
        $credentials = ['host' => '127.0.0.1', 'port' => $port, 'user' => 'assegai_test', 'password' => $password];
        $admin = new PDO("mysql:host=127.0.0.1;port=$port", 'assegai_test', $password);
        $borrowed = [];
        try {
            foreach ($physicalNames as $physical) {
                $admin->exec("CREATE DATABASE `$physical`");
                OrmRuntime::configure(['databases' => ['mariadb' => [
                    $logical => [...$credentials, 'name' => $physical],
                ]]]);
                $source = new DataSource(new DataSourceOptions([], $logical, DataSourceType::MARIADB));
                self::assertSame($logical, $source->getName());
                self::assertSame($physical, $source->getDatabaseName());
                $connection = DBFactory::getMariaDBConnection($logical);
                $borrowed[] = $connection;
                DBFactory::retainSharedConnection($logical, SQLDialect::MARIADB, connection: $connection);
                self::assertSame($physical, $connection->query('SELECT DATABASE()')->fetchColumn());
                self::assertSame($connection, DBFactory::getMariaDBConnection($logical));
                $connection->beginTransaction();
            }

            [$first, $second] = $borrowed;
            self::assertNotSame($first, $second);
            DBFactory::releaseSharedConnection($logical, SQLDialect::MARIADB, connection: $first);
            self::assertFalse($first->inTransaction());
            self::assertTrue($second->inTransaction());
            self::assertSame($second, DBFactory::getMariaDBConnection($logical));
        } finally {
            foreach ($borrowed as $connection) {
                DBFactory::releaseSharedConnection($logical, SQLDialect::MARIADB, connection: $connection);
            }
            OrmRuntime::configure([]);
            foreach ($physicalNames as $physical) {
                $admin->exec("DROP DATABASE IF EXISTS `$physical`");
            }
        }
    }
}
