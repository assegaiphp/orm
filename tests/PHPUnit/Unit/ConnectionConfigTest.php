<?php

namespace Tests\PHPUnit\Unit;

use Assegai\Orm\DataSource\DBFactory;
use Assegai\Orm\DataSource\DataSource;
use Assegai\Orm\DataSource\DataSourceFactory;
use Assegai\Orm\DataSource\DataSourceOptions;
use Assegai\Orm\DataSource\SQLCharacterSet;
use Assegai\Orm\DataSource\Schema;
use Assegai\Orm\DataSource\SchemaOptions;
use Assegai\Orm\DataSource\SQLiteDataSource;
use Assegai\Orm\Enumerations\DataSourceType;
use Assegai\Orm\Util\SqlDialectHelper;
use Assegai\Orm\Enumerations\SQLDialect;
use Assegai\Orm\Support\OrmRuntime;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Unit\mocks\MockEntity;

final class ConnectionConfigTest extends TestCase
{
    public function testResolvesPhysicalDatabaseNamesWithoutChangingSourceKeys(): void
    {
        OrmRuntime::configure(['databases' => [
            'mysql' => [
                'app' => ['name' => 'app_prod'],
                'unchanged' => [],
                'both' => ['database' => 'older_prod', 'name' => 'preferred_prod'],
                'database_only' => ['database' => 'older_prod'],
                'maria_fallback' => ['name' => 'maria_shared'],
            ],
            'mariadb' => ['app' => ['name' => 'maria_prod']],
            'pgsql' => ['app' => ['name' => 'pg_prod']],
            'mssql' => ['app' => ['name' => 'ms_prod']],
        ]]);

        try {
            self::assertSame('app_prod', OrmRuntime::resolveDatabaseName(DataSourceType::MYSQL, 'app'));
            self::assertSame('unchanged', OrmRuntime::resolveDatabaseName(DataSourceType::MYSQL, 'unchanged'));
            self::assertSame('older_prod', OrmRuntime::resolveDatabaseName(DataSourceType::MYSQL, 'both'));
            self::assertSame('older_prod', OrmRuntime::resolveDatabaseName(DataSourceType::MYSQL, 'database_only'));
            self::assertSame('maria_prod', OrmRuntime::resolveDatabaseName(DataSourceType::MARIADB, 'app'));
            self::assertSame('maria_shared', OrmRuntime::resolveDatabaseName(DataSourceType::MARIADB, 'maria_fallback'));
            self::assertSame('pg_prod', OrmRuntime::resolveDatabaseName(DataSourceType::POSTGRESQL, 'app'));
            self::assertSame('ms_prod', OrmRuntime::resolveDatabaseName(DataSourceType::MSSQL, 'app'));

            $source = (new ReflectionClass(DataSource::class))->newInstanceWithoutConstructor();
            $options = (new ReflectionClass(DataSource::class))->getMethod('resolveOptions')->invoke(
                $source,
                new DataSourceOptions(entities: [], name: 'app', type: DataSourceType::MYSQL),
            );
            self::assertSame('app', $options->name);

            $ddl = (new ReflectionClass(Schema::class))->getMethod('getDDLStatementFromEntity');
            self::assertStringContainsString('`app_prod`.`mocks`', $ddl->invoke(
                null,
                MockEntity::class,
                new SchemaOptions(dbName: 'app', dialect: SQLDialect::MYSQL),
            ));
            self::assertStringContainsString('`older_prod`.`mocks`', $ddl->invoke(
                null,
                MockEntity::class,
                new SchemaOptions(dbName: 'both', dialect: SQLDialect::MYSQL),
            ));
            self::assertStringContainsString('`maria_prod`.`mocks`', $ddl->invoke(
                null,
                MockEntity::class,
                new SchemaOptions(dbName: 'app', dialect: SQLDialect::MARIADB),
            ));
        } finally {
            OrmRuntime::configure([]);
        }
    }

    public function testIncludesConfiguredCharsetInMySqlDsn(): void
    {
        $dsn = DBFactory::buildMySqlDsn('localhost', 3306, 'assegai', SQLCharacterSet::UTF8MB4);

        self::assertSame('mysql:host=127.0.0.1;port=3306;dbname=assegai;charset=utf8mb4', $dsn);
    }

    public function testOneApplicationKeyCanAddressDifferentDatabasesByEnvironment(): void
    {
        $logical = 'lenga_db';
        try {
            foreach (['staging_lenga_db', 'u787858_lenga_db'] as $physical) {
                OrmRuntime::configure(['databases' => ['mariadb' => [$logical => ['name' => $physical]]]]);
                self::assertSame($physical, OrmRuntime::resolveDatabaseName(DataSourceType::MARIADB, $logical));
                self::assertSame('mysql:host=127.0.0.1;port=3306;dbname=' . $physical, DBFactory::buildMySqlDsn(
                    '127.0.0.1', 3306, OrmRuntime::resolveDatabaseName(DataSourceType::MARIADB, $logical), charSet: null,
                ));
            }
        } finally {
            OrmRuntime::configure([]);
        }
    }

    public function testNormalizesLocalhostToTcpForPortBasedMySqlConnections(): void
    {
        $dsn = DBFactory::buildMySqlDsn('localhost', 3307, 'assegai', SQLCharacterSet::UTF8MB4);

        self::assertSame('mysql:host=127.0.0.1;port=3307;dbname=assegai;charset=utf8mb4', $dsn);
    }

    public function testBuildsMsSqlDsnWithServerAndDatabaseSegments(): void
    {
        $dsn = DBFactory::buildMsSqlDsn('127.0.0.1', 1433, 'assegai');

        self::assertSame('sqlsrv:Server=127.0.0.1,1433;Database=assegai;Encrypt=yes;TrustServerCertificate=no', $dsn);
    }

    public function testExplicitMsSqlTrustOptionSurvivesRuntimeConfigResolution(): void
    {
        $name = 'mssql_' . uniqid('', true);
        OrmRuntime::configure([
            'databases' => [
                DataSourceType::MSSQL->value => [
                    $name => [
                        'host' => 'runtime.example.test',
                        'trustServerCertificate' => false,
                    ],
                ],
            ],
        ]);

        try {
            $options = new DataSourceOptions(
                entities: [],
                name: $name,
                type: DataSourceType::MSSQL,
                trustServerCertificate: true,
            );
            $reflection = new ReflectionClass(DataSource::class);
            /** @var DataSource $dataSource */
            $dataSource = $reflection->newInstanceWithoutConstructor();
            /** @var DataSourceOptions $resolved */
            $resolved = $reflection->getMethod('resolveOptions')->invoke($dataSource, $options);

            self::assertTrue($resolved->trustServerCertificate);
            self::assertSame('runtime.example.test', $resolved->host);
        } finally {
            OrmRuntime::configure([]);
        }
    }

    public function testRuntimeMsSqlTrustOptionAppliesWithoutCallerOverride(): void
    {
        $name = 'mssql_' . uniqid('', true);
        OrmRuntime::configure([
            'databases' => [
                DataSourceType::MSSQL->value => [
                    $name => [
                        'host' => 'runtime.example.test',
                        'trustServerCertificate' => true,
                    ],
                ],
            ],
        ]);

        try {
            $reflection = new ReflectionClass(DataSource::class);
            /** @var DataSource $dataSource */
            $dataSource = $reflection->newInstanceWithoutConstructor();
            $resolveOptions = $reflection->getMethod('resolveOptions');

            $unspecified = new DataSourceOptions(
                entities: [],
                name: $name,
                type: DataSourceType::MSSQL,
            );
            $runtimeDefault = $resolveOptions->invoke(
                $dataSource,
                DataSourceOptions::fromArray($unspecified->toArray()),
            );
            $explicitOverride = $resolveOptions->invoke($dataSource, new DataSourceOptions(
                entities: [],
                name: $name,
                type: DataSourceType::MSSQL,
                trustServerCertificate: false,
            ));

            self::assertTrue($runtimeDefault->trustServerCertificate);
            self::assertFalse($explicitOverride->trustServerCertificate);
            self::assertFalse($unspecified->hasExplicitTrustServerCertificate());
        } finally {
            OrmRuntime::configure([]);
        }
    }

    public function testMsSqlSharedConnectionsArePartitionedByCertificateTrustPolicy(): void
    {
        OrmRuntime::configure(['databases' => ['mssql' => ['app' => ['name' => 'production']]]]);
        try {
            $factory = new ReflectionClass(DBFactory::class);
            $settings = $factory->getMethod('namedSqlSettings');
            $cacheKey = $factory->getMethod('namedSqlCacheKey');
            $verified = $settings->invoke(null, 'app', DataSourceType::MSSQL, false);
            $trusted = $settings->invoke(null, 'app', DataSourceType::MSSQL, true);
            self::assertStringContainsString('TrustServerCertificate=no', $verified[0]);
            self::assertStringContainsString('TrustServerCertificate=yes', $trusted[0]);
            self::assertNotSame($cacheKey->invoke(null, 'app', $verified), $cacheKey->invoke(null, 'app', $trusted));
        } finally {
            OrmRuntime::configure([]);
        }
    }

    public function testDoesNotQualifyMsSqlTablesWithDatabaseName(): void
    {
        self::assertSame('[mocks]', SqlDialectHelper::qualifyTable('mocks', 'master', SQLDialect::MSSQL));
    }

    public function testQualifiesSchemaAwareTablesWhenSchemaIsProvided(): void
    {
        self::assertSame(
            '"reporting"."mocks"',
            SqlDialectHelper::qualifyTable('mocks', 'assegai', SQLDialect::POSTGRESQL, 'reporting')
        );
        self::assertSame(
            '[reporting].[mocks]',
            SqlDialectHelper::qualifyTable('mocks', 'master', SQLDialect::MSSQL, 'reporting')
        );
    }

    public function testAppliesSafeDefaultMysqlPdoAttributes(): void
    {
        $attributes = DBFactory::getDefaultPdoAttributes(SQLDialect::MYSQL);

        self::assertSame(PDO::ERRMODE_EXCEPTION, $attributes[PDO::ATTR_ERRMODE]);
        self::assertSame(PDO::FETCH_ASSOC, $attributes[PDO::ATTR_DEFAULT_FETCH_MODE]);
        self::assertFalse($attributes[PDO::ATTR_STRINGIFY_FETCHES]);
        self::assertFalse($attributes[PDO::ATTR_EMULATE_PREPARES]);
    }

    public function testAppliesSafeDefaultPostgreSqlPdoAttributes(): void
    {
        $attributes = DBFactory::getDefaultPdoAttributes(SQLDialect::POSTGRESQL);

        self::assertSame(PDO::ERRMODE_EXCEPTION, $attributes[PDO::ATTR_ERRMODE]);
        self::assertSame(PDO::FETCH_ASSOC, $attributes[PDO::ATTR_DEFAULT_FETCH_MODE]);
        self::assertFalse($attributes[PDO::ATTR_STRINGIFY_FETCHES]);
        self::assertFalse($attributes[PDO::ATTR_EMULATE_PREPARES]);
    }

    public function testReadsCharSetFromOptionsArrays(): void
    {
        $options = DataSourceOptions::fromArray([
            'database' => 'assegai',
            'type' => DataSourceType::MYSQL,
            'charset' => 'utf8mb4',
        ]);

        self::assertSame(SQLCharacterSet::UTF8MB4, $options->charSet);
    }

    public function testReportsRequiredDriverMetadataPerDialect(): void
    {
        self::assertSame('pdo_mysql', DBFactory::getRequiredPdoExtension(SQLDialect::MYSQL));
        self::assertSame('mysql', DBFactory::getRequiredPdoDriverName(SQLDialect::MYSQL));
        self::assertSame('pdo_pgsql', DBFactory::getRequiredPdoExtension(SQLDialect::POSTGRESQL));
        self::assertSame('pgsql', DBFactory::getRequiredPdoDriverName(SQLDialect::POSTGRESQL));
        self::assertSame('pdo_sqlsrv', DBFactory::getRequiredPdoExtension(SQLDialect::MSSQL));
        self::assertSame('sqlsrv', DBFactory::getRequiredPdoDriverName(SQLDialect::MSSQL));
        self::assertSame('pdo_sqlite', DBFactory::getRequiredPdoExtension(SQLDialect::SQLITE));
        self::assertSame('sqlite', DBFactory::getRequiredPdoDriverName(SQLDialect::SQLITE));
    }

    public function testCachesSqliteConnectionsAcrossFactoryCalls(): void
    {
        $path = sys_get_temp_dir() . '/assegai-sqlite-factory-' . uniqid('', true) . '.sqlite';
        self::cleanupSqliteFiles($path);

        $first = DBFactory::getSQLiteConnection($path);
        $second = DBFactory::getSQLiteConnection($path);

        self::assertSame($first, $second);

        DBFactory::disconnectConnection($path, SQLDialect::SQLITE);
        $first = null;
        $second = null;
        self::cleanupSqliteFiles($path);
    }

    public function testRetainingBeforeOpenKeepsATransactionUntilTheFinalBorrowerReleases(): void
    {
        $path = sys_get_temp_dir() . '/assegai-early-' . bin2hex(random_bytes(6)) . '.sqlite';
        $dialect = SQLDialect::SQLITE;

        try {
            DBFactory::retainSharedConnection($path, $dialect);
            DBFactory::retainSharedConnection($path, $dialect);
            self::assertFileDoesNotExist($path);

            $first = DBFactory::getSQLiteConnection($path);
            $second = DBFactory::getSQLiteConnection($path);
            self::assertSame($first, $second);
            $first->beginTransaction();

            DBFactory::releaseSharedConnection($path, $dialect);
            self::assertTrue($second->inTransaction());
            DBFactory::releaseSharedConnection($path, $dialect, connection: $second);
            self::assertFalse($second->inTransaction());
        } finally {
            DBFactory::disconnectConnection($path, $dialect);
            unset($first, $second);
            self::cleanupSqliteFiles($path);
        }
    }

    public function testUnopenedRetainsStayWithTheirOriginalPhysicalTarget(): void
    {
        $name = 'sqlite_pending_' . bin2hex(random_bytes(6));
        $firstPath = sys_get_temp_dir() . "/$name-first.sqlite";
        $secondPath = sys_get_temp_dir() . "/$name-second.sqlite";
        $dialect = SQLDialect::SQLITE;

        try {
            OrmRuntime::configure(['databases' => ['sqlite' => [$name => ['path' => $firstPath]]]]);
            DBFactory::retainSharedConnection($name, $dialect);
            DBFactory::retainSharedConnection($name, $dialect);
            self::assertFileDoesNotExist($firstPath);

            OrmRuntime::configure(['databases' => ['sqlite' => [$name => ['path' => $secondPath]]]]);
            try {
                DBFactory::retainSharedConnection($name, $dialect);
                self::fail('Name-only retain must not attach to an earlier mapping');
            } catch (LogicException) {
                self::assertFileDoesNotExist($secondPath);
            }
            $replacement = DBFactory::getSQLiteConnection($name);
            $replacement->beginTransaction();
            try {
                DBFactory::releaseSharedConnection($name, $dialect);
                self::fail('A reservation and an open connection must not be resolved by name alone');
            } catch (LogicException) {
                self::assertTrue($replacement->inTransaction());
            }

            DBFactory::releaseSharedConnection($name, $dialect, connection: $replacement);
            self::assertFalse($replacement->inTransaction());

            // Release by name must not use the replacement's config.
            DBFactory::releaseSharedConnection($name, $dialect);
            $original = DBFactory::getSQLiteConnection($firstPath);
            DBFactory::retainSharedConnection($firstPath, $dialect, connection: $original);
            $original->beginTransaction();
            DBFactory::releaseSharedConnection($firstPath, $dialect, connection: $original);
            self::assertTrue($original->inTransaction());
            DBFactory::releaseSharedConnection($firstPath, $dialect);
            self::assertFalse($original->inTransaction());
        } finally {
            OrmRuntime::configure([]);
            DBFactory::disconnectConnection($firstPath, $dialect);
            DBFactory::disconnectConnection($secondPath, $dialect);
            unset($original, $replacement);
            self::cleanupSqliteFiles($firstPath);
            self::cleanupSqliteFiles($secondPath);
        }
    }

    public function testEarlySqlServerRetainsKeepCertificatePoliciesSeparate(): void
    {
        $name = 'mssql_early_' . bin2hex(random_bytes(6));
        $dialect = SQLDialect::MSSQL;
        OrmRuntime::configure(['databases' => ['mssql' => [$name => ['name' => 'audit_db']]]]);

        try {
            DBFactory::retainSharedConnection($name, $dialect, false);
            DBFactory::retainSharedConnection($name, $dialect, true);
            OrmRuntime::configure([]);

            try {
                DBFactory::releaseSharedConnection($name, $dialect);
                self::fail('Name-only release must not choose between two certificate policies');
            } catch (LogicException $failure) {
                self::assertStringContainsString('Multiple pool targets', $failure->getMessage());
            }

            DBFactory::releaseSharedConnection($name, $dialect, false);
            DBFactory::releaseSharedConnection($name, $dialect);
        } finally {
            OrmRuntime::configure([]);
            DBFactory::disconnectConnection($name, $dialect, false);
            DBFactory::disconnectConnection($name, $dialect, true);
        }
    }

    public function testRemappedSharedConnectionsRequireTheirHandleForUnambiguousCleanup(): void
    {
        $key = 'sqlite_remap_' . bin2hex(random_bytes(6));
        $firstPath = sys_get_temp_dir() . "/$key-first.sqlite";
        $secondPath = sys_get_temp_dir() . "/$key-second.sqlite";
        $options = new DataSourceOptions(entities: [], name: $key, type: DataSourceType::SQLITE);
        $first = $second = null;

        try {
            OrmRuntime::configure(['databases' => ['sqlite' => [$key => ['path' => $firstPath]]]]);
            $first = new DataSource($options);
            $firstClient = $first->getClient();
            $firstClient->exec('CREATE TABLE pending (value TEXT)');
            $firstClient->beginTransaction();
            $firstClient->exec("INSERT INTO pending VALUES ('first')");

            OrmRuntime::configure(['databases' => ['sqlite' => [$key => ['path' => $secondPath]]]]);
            $second = new DataSource($options);
            $secondClient = $second->getClient();
            self::assertNotSame($firstClient, $secondClient);
            self::assertSame($secondClient, DBFactory::getSQLiteConnection($key));
            $secondClient->exec('CREATE TABLE pending (value TEXT)');
            $secondClient->beginTransaction();
            $secondClient->exec("INSERT INTO pending VALUES ('second')");

            foreach (['retainSharedConnection', 'releaseSharedConnection', 'disconnectConnection'] as $operation) {
                try {
                    DBFactory::$operation($key, SQLDialect::SQLITE);
                    self::fail("$operation must reject an ambiguous logical name");
                } catch (LogicException) {
                    self::assertTrue($firstClient->inTransaction());
                    self::assertTrue($secondClient->inTransaction());
                }
            }

            $first->disconnect();
            self::assertFalse($firstClient->inTransaction());
            self::assertSame(0, (int) $firstClient->query('SELECT COUNT(*) FROM pending')->fetchColumn());
            self::assertTrue($secondClient->inTransaction());
            self::assertSame('second', $secondClient->query('SELECT value FROM pending')->fetchColumn());

            OrmRuntime::configure([]);
            DBFactory::disconnectConnection($key, SQLDialect::SQLITE);
            self::assertFalse($secondClient->inTransaction());
        } finally {
            $first?->disconnect();
            $second?->disconnect();
            OrmRuntime::configure([]);
            unset($firstClient, $secondClient);
            self::cleanupSqliteFiles($firstPath);
            self::cleanupSqliteFiles($secondPath);
        }
    }

    public function testAppliesSqliteBusyTimeoutPragma(): void
    {
        $connection = DBFactory::getSQLiteConnection(':memory:');
        $busyTimeout = (int) $connection->query('PRAGMA busy_timeout')->fetchColumn();

        self::assertSame(5000, $busyTimeout);

        DBFactory::disconnectConnection(':memory:', SQLDialect::SQLITE);
    }

    public function testEnablesWalModeForFileBackedSqliteConnections(): void
    {
        $path = sys_get_temp_dir() . '/assegai-sqlite-wal-' . uniqid('', true) . '.sqlite';
        self::cleanupSqliteFiles($path);

        $connection = DBFactory::getSQLiteConnection($path);
        $journalMode = strtolower((string) $connection->query('PRAGMA journal_mode')->fetchColumn());

        self::assertSame('wal', $journalMode);

        DBFactory::disconnectConnection($path, SQLDialect::SQLITE);
        self::cleanupSqliteFiles($path);
    }

    public function testFileBackedSqliteDataSourcesReuseManagedConnections(): void
    {
        $path = sys_get_temp_dir() . '/assegai-sqlite-datasource-' . uniqid('', true) . '.sqlite';
        self::cleanupSqliteFiles($path);

        $first = new DataSource(new DataSourceOptions(entities: [], name: $path, type: DataSourceType::SQLITE));
        $second = new DataSource(new DataSourceOptions(entities: [], name: $path, type: DataSourceType::SQLITE));

        self::assertSame($first->getClient(), $second->getClient());

        $first->disconnect();
        $second->disconnect();
        self::cleanupSqliteFiles($path);
    }

    public function testDisconnectDoesNotRollbackSharedSqliteTransactionsFromAnotherDataSource(): void
    {
        $path = sys_get_temp_dir() . '/assegai-sqlite-shared-tx-' . uniqid('', true) . '.sqlite';
        self::cleanupSqliteFiles($path);

        $first = new DataSource(new DataSourceOptions(entities: [], name: $path, type: DataSourceType::SQLITE));
        $second = new DataSource(new DataSourceOptions(entities: [], name: $path, type: DataSourceType::SQLITE));
        $first->getClient()->exec('CREATE TABLE tx_probe (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $first->getClient()->beginTransaction();
        $first->getClient()->exec("INSERT INTO tx_probe (name) VALUES ('pending')");

        $second->disconnect();

        self::assertTrue($first->getClient()->inTransaction());
        self::assertSame(1, (int) $first->getClient()->query('SELECT COUNT(*) FROM tx_probe')->fetchColumn());

        $first->getClient()->rollBack();
        $first->disconnect();
        self::cleanupSqliteFiles($path);
    }

    public function testDisconnectRollsBackActiveSqliteTransactions(): void
    {
        $path = sys_get_temp_dir() . '/assegai-sqlite-transaction-' . uniqid('', true) . '.sqlite';
        self::cleanupSqliteFiles($path);

        $dataSource = new DataSource(new DataSourceOptions(entities: [], name: $path, type: DataSourceType::SQLITE));
        $dataSource->getClient()->exec('CREATE TABLE tx_probe (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
        $dataSource->getClient()->beginTransaction();
        $dataSource->getClient()->exec("INSERT INTO tx_probe (name) VALUES ('pending')");

        $dataSource->disconnect();

        $freshDataSource = new DataSource(new DataSourceOptions(entities: [], name: $path, type: DataSourceType::SQLITE));
        $rowCount = (int) $freshDataSource->getClient()->query('SELECT COUNT(*) FROM tx_probe')->fetchColumn();

        self::assertSame(0, $rowCount);

        $freshDataSource->disconnect();
        self::cleanupSqliteFiles($path);
    }

    public function testDataSourceFactoryCanCreateSqliteDataSources(): void
    {
        $name = 'sqlite_factory_' . uniqid('', true);
        $path = sys_get_temp_dir() . '/assegai-sqlite-factory-runtime-' . uniqid('', true) . '.sqlite';
        self::cleanupSqliteFiles($path);

        OrmRuntime::mergeConfig([
            'databases' => [
                'sqlite' => [
                    $name => ['path' => $path],
                ],
            ],
        ]);

        $dataSource = DataSourceFactory::create(DataSourceType::SQLITE, $name);

        self::assertInstanceOf(SQLiteDataSource::class, $dataSource);
        self::assertSame($name, $dataSource->getName());
        self::assertTrue($dataSource->isConnected());

        $dataSource->disconnect();
        self::cleanupSqliteFiles($path);
    }

    private static function cleanupSqliteFiles(string $path): void
    {
        foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }
}
