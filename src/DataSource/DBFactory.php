<?php

namespace Assegai\Orm\DataSource;

use Assegai\Orm\Enumerations\DataSourceType;
use Assegai\Orm\Enumerations\SQLDialect;
use Assegai\Orm\Exceptions\DataSourceConnectionException;
use Assegai\Orm\Support\OrmRuntime;
use Assegai\Orm\Util\SqlDialectHelper;
use LogicException;
use PDO;
use PDOException;
use WeakMap;

/**
 * The `DBFactory` class houses static methods for creating **Database
 * connection objects**.
 */
final class DBFactory
{
    /**
     * @var array|array[]
     */
    private static array $connections = [
        'mysql' => [],
        'mariadb' => [],
        'pgsql' => [],
        'mssql' => [],
        'sqlite' => [],
        'mongodb' => [],
    ];

    /** @var array<string, array<string, array{trust: ?bool, names: array<string, array<string, true>>, references: int}>> */
    private static array $poolEntries = [];

    /** @var WeakMap<PDO, array{string, string}>|null */
    private static ?WeakMap $connectionEntries = null;

    /**
     * @param string $dbName
     * @param SQLDialect|null $dialect
     * @return PDO
     * @throws DataSourceConnectionException
     */
    public static function getSQLConnection(string $dbName, ?SQLDialect $dialect = SQLDialect::MYSQL): PDO
    {
        return match ($dialect) {
            SQLDialect::MARIADB => self::getMariaDBConnection(dbName: $dbName),
            SQLDialect::MSSQL => self::getMsSqlConnection(dbName: $dbName),
            SQLDialect::POSTGRESQL => self::getPostgresSQLConnection(dbName: $dbName),
            SQLDialect::SQLITE => self::getSQLiteConnection(dbName: $dbName),
            default => self::getMySQLConnection(dbName: $dbName)
        };
    }

    /**
     * @param string $dbName
     * @return PDO
     * @throws DataSourceConnectionException
     */
    public static function getMariaDBConnection(string $dbName): PDO
    {
        return self::getMysqlFamilyConnection($dbName, DataSourceType::MARIADB);
    }

    /**
     * @param string $dbName
     * @return PDO
     * @throws DataSourceConnectionException
     */
    public static function getMySQLConnection(string $dbName): PDO
    {
        return self::getMysqlFamilyConnection($dbName, DataSourceType::MYSQL);
    }

    private static function getMysqlFamilyConnection(string $dbName, DataSourceType $driver): PDO
    {
        return self::getNamedSqlConnection($dbName, $driver);
    }

    private static function getNamedSqlConnection(string $key, DataSourceType $type, ?bool $trust = null): PDO
    {
        $dialect = SqlDialectHelper::fromDataSourceType($type);
        self::ensureDriverIsAvailable($dialect);
        $target = self::namedSqlTarget($key, $type, $trust);
        if ($target === null) {
            throw new DataSourceConnectionException($type);
        }

        [$pool, $entry, $settings] = $target;
        [$dsn, $username, $password, $trust] = $settings;
        $connection = self::$connections[$pool][$entry] ?? null;
        if ($connection === null) {
            try {
                $connection = new PDO($dsn, $username, $password);
                self::applyConnectionAttributes($connection, $dialect);
            } catch (PDOException) {
                throw new DataSourceConnectionException($type);
            }
        }

        self::rememberConnection($pool, $entry, $connection, $dialect, [$key], $trust);
        return $connection;
    }

    /** @return array{string, string, array{string, string, string, ?bool}}|null */
    private static function namedSqlTarget(string $key, DataSourceType $type, ?bool $trust): ?array
    {
        $settings = $key !== '' ? self::namedSqlSettings($key, $type, $trust) : null;
        return $settings === null ? null : [
            OrmRuntime::resolveDatabaseConfigType($type, $key)->value,
            self::namedSqlCacheKey($key, $settings),
            $settings,
        ];
    }

    /** @return array{string, string, string, ?bool}|null */
    private static function namedSqlSettings(string $key, DataSourceType $type, ?bool $trust): ?array
    {
        $config = OrmRuntime::getDatabaseConfig($type, $key);
        if ($config === null) {
            return null;
        }
        $options = DataSourceOptions::fromArray([
            ...$config,
            'database' => OrmRuntime::resolveDatabaseName($type, $key),
            'type' => $type,
        ]);
        $trust = $type === DataSourceType::MSSQL ? ($trust ?? $options->trustServerCertificate) : null;
        [$dsn, $defaultUser] = match ($type) {
            DataSourceType::MSSQL => [
                self::buildMsSqlDsn($options->host, $options->port, $options->name, $trust ?? false),
                'sa',
            ],
            DataSourceType::POSTGRESQL => [self::buildPostgreSqlDsn($options->host, $options->port, $options->name), 'postgres'],
            default => [self::buildMySqlDsn($options->host, $options->port, $options->name, $options->charSet), 'root'],
        };

        return [$dsn, $options->username ?? $defaultUser, $options->password ?? '', $trust];
    }

    /** @param array{string, string, string, ?bool} $settings */
    private static function namedSqlCacheKey(string $key, array $settings): string
    {
        return hash('sha256', serialize([$key, $settings]));
    }

    /** @param list<string> $names */
    private static function rememberConnection(
        string $pool,
        string $key,
        PDO $connection,
        SQLDialect $dialect,
        array $names,
        ?bool $trust = null,
    ): void
    {
        self::$connections[$pool][$key] = $connection;
        self::$connectionEntries ??= new WeakMap();
        self::$connectionEntries[$connection] = [$pool, $key];
        self::rememberPoolEntry($pool, $key, $dialect, $names, $trust);
    }

    /** @param list<string> $names */
    private static function rememberPoolEntry(
        string $pool,
        string $key,
        SQLDialect $dialect,
        array $names,
        ?bool $trust,
    ): void
    {
        self::$poolEntries[$pool][$key] ??= ['trust' => $trust, 'names' => [], 'references' => 0];
        foreach ($names as $name) {
            self::$poolEntries[$pool][$key]['names'][$dialect->value][$name] = true;
        }
    }

    /**
     * @param string $type
     * @param string $dbName
     * @return void
     * @throws DataSourceConnectionException
     */
    private static function validateDatabaseDetails(string $type, string $dbName): void
    {
        $databases = OrmRuntime::getDatabaseConfigs();

        if (!isset($databases[$type]) || !isset($databases[$type][$dbName])) {
            throw new DataSourceConnectionException(self::getDataSourceTypeForConnectionPool($type));
        }
    }

    private static function getDataSourceTypeForConnectionPool(string $type): DataSourceType
    {
        return match ($type) {
            'mariadb' => DataSourceType::MARIADB,
            'mssql' => DataSourceType::MSSQL,
            'pgsql' => DataSourceType::POSTGRESQL,
            'sqlite' => DataSourceType::SQLITE,
            'mongodb' => DataSourceType::MONGODB,
            default => DataSourceType::MYSQL,
        };
    }

    public static function buildMySqlDsn(
        string           $host,
        int              $port,
        string           $database,
        ?SQLCharacterSet $charSet = SQLCharacterSet::UTF8MB4
    ): string
    {
        $host = self::normalizeMySqlHostForDsn($host, $port);

        $segments = [
            sprintf('mysql:host=%s', $host),
            sprintf('port=%d', $port),
            sprintf('dbname=%s', $database),
        ];

        if ($charSet instanceof SQLCharacterSet) {
            $segments[] = sprintf('charset=%s', $charSet->value);
        }

        return implode(';', $segments);
    }

    private static function normalizeMySqlHostForDsn(string $host, int $port): string
    {
        if (strcasecmp($host, 'localhost') === 0 && $port > 0) {
            return '127.0.0.1';
        }

        return $host;
    }

    public static function applyConnectionAttributes(PDO $connection, SQLDialect $dialect): void
    {
        foreach (self::getDefaultPdoAttributes($dialect) as $attribute => $value) {
            $connection->setAttribute($attribute, $value);
        }

        if ($dialect === SQLDialect::SQLITE) {
            $connection->exec('PRAGMA foreign_keys = ON');
            $connection->exec('PRAGMA busy_timeout = 5000');

            if (self::shouldEnableSqliteWal($connection)) {
                $connection->exec('PRAGMA journal_mode = WAL');
                $connection->exec('PRAGMA synchronous = NORMAL');
            }
        }
    }

    public static function getDefaultPdoAttributes(SQLDialect $dialect): array
    {
        $attributes = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];

        if (in_array($dialect, [SQLDialect::MYSQL, SQLDialect::MARIADB, SQLDialect::POSTGRESQL], true)) {
            $attributes[PDO::ATTR_EMULATE_PREPARES] = false;
        }

        return $attributes;
    }

    private static function shouldEnableSqliteWal(PDO $connection): bool
    {
        $databasePath = self::getPrimarySqliteDatabasePath($connection);

        return is_string($databasePath)
            && $databasePath !== ''
            && $databasePath !== ':memory:';
    }

    private static function getPrimarySqliteDatabasePath(PDO $connection): ?string
    {
        $statement = $connection->query('PRAGMA database_list');

        if ($statement === false) {
            return null;
        }

        $database = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        if (!is_array($database)) {
            return null;
        }

        $path = $database['file'] ?? null;

        return is_string($path) ? $path : null;
    }

    /**
     * @param string $dbName
     * @return PDO
     * @throws DataSourceConnectionException
     */
    public static function getPostgresSQLConnection(string $dbName): PDO
    {
        return self::getNamedSqlConnection($dbName, DataSourceType::POSTGRESQL);
    }

    public static function buildPostgreSqlDsn(string $host, int $port, string $database): string
    {
        return sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $database);
    }

    /**
     * Build the SQL Server PDO DSN for a database connection.
     *
     * @param string $host The SQL Server host name or address.
     * @param int $port The SQL Server TCP port.
     * @param string $database The database name.
     * @param bool $trustServerCertificate Whether to disable SQL Server certificate verification.
     * @return string Returns the SQL Server PDO DSN.
     */
    public static function buildMsSqlDsn(
        string $host,
        int $port,
        string $database,
        bool $trustServerCertificate = false,
    ): string
    {
        $server = $port > 0
            ? sprintf('%s,%d', $host, $port)
            : $host;

        return sprintf(
            'sqlsrv:Server=%s;Database=%s;Encrypt=yes;TrustServerCertificate=%s',
            $server,
            $database,
            $trustServerCertificate ? 'yes' : 'no',
        );
    }

    /**
     * Retrieve or create a shared SQL Server connection from the runtime config.
     *
     * @param string $dbName The configured SQL Server database name.
     * @param bool|null $trustServerCertificate Optional resolved certificate trust policy.
     * @return PDO Returns the cached SQL Server connection.
     * @throws DataSourceConnectionException When the connection cannot be created.
     */
    public static function getMsSqlConnection(string $dbName, ?bool $trustServerCertificate = null): PDO
    {
        return self::getNamedSqlConnection($dbName, DataSourceType::MSSQL, $trustServerCertificate);
    }

    /**
     * @param string $dbName
     * @param string|null $path Explicit SQLite path to open under the logical name.
     * @return PDO
     * @throws DataSourceConnectionException
     */
    public static function getSQLiteConnection(string $dbName, ?string $path = null): PDO
    {
        $type = 'sqlite';
        self::ensureDriverIsAvailable(SQLDialect::SQLITE);

        if (empty($dbName) && $path === null) {
            throw new DataSourceConnectionException();
        }

        try {
            $path = self::sqliteTarget($dbName, $path);
            if ($path === null) {
                throw new DataSourceConnectionException(DataSourceType::SQLITE);
            }

            $connection = self::$connections[$type][$path] ?? null;
            if ($connection === null) {
                $connection = new PDO(dsn: "sqlite:$path");
                self::applyConnectionAttributes($connection, SQLDialect::SQLITE);
            }

            self::rememberConnection($type, $path, $connection, SQLDialect::SQLITE, [$dbName, $path]);
            return $connection;
        } catch (PDOException) {
            throw new DataSourceConnectionException(DataSourceType::SQLITE);
        }
    }

    private static function sqliteTarget(string $dbName, ?string $path = null): ?string
    {
        $path ??= self::isDirectSqlitePath($dbName)
            ? $dbName
            : (OrmRuntime::getDatabaseConfig(DataSourceType::SQLITE, $dbName)['path'] ?? null);

        return empty($path) ? null : SqlDialectHelper::normalizeSqlitePath((string)$path);
    }

    private static function isDirectSqlitePath(string $path): bool
    {
        return $path === ':memory:'
            || str_starts_with($path, 'file:')
            || str_contains($path, DIRECTORY_SEPARATOR)
            || str_contains($path, '/')
            || preg_match('/\.(sqlite|sqlite3|db)$/i', $path) === 1;
    }

    /**
     * Count a borrower without opening the connection, or retain an exact PDO that is already open.
     * @throws LogicException If the name has no known target or cannot identify one target safely.
     */
    public static function retainSharedConnection(
        string $dbName,
        ?SQLDialect $dialect = SQLDialect::MYSQL,
        ?bool $trustServerCertificate = null,
        ?PDO $connection = null,
    ): void
    {
        $dialect = self::poolDialect($dialect);
        $entry = self::poolEntry($dbName, $dialect, $trustServerCertificate, $connection);
        if ($connection === null) {
            $target = self::reservationTarget($dbName, $dialect, $trustServerCertificate);
            if ($target !== null) {
                [$pool, $key, $trust] = $target;
                if ($entry !== null && $entry !== [$pool, $key]) {
                    throw new LogicException('The data source was remapped. Pass the PDO connection explicitly.');
                }
                $names = $dialect === SQLDialect::SQLITE ? [$dbName, $key] : [$dbName];
                self::rememberPoolEntry($pool, $key, $dialect, $names, $trust);
                $entry = [$pool, $key];
            } elseif ($entry === null) {
                throw new LogicException('Configure the data source before retaining it by name.');
            }
        }
        if ($entry !== null) {
            [$pool, $key] = $entry;
            self::$poolEntries[$pool][$key]['references']++;
        }
    }

    /** @return array{string, string, ?bool}|null */
    private static function reservationTarget(string $dbName, SQLDialect $dialect, ?bool $trust): ?array
    {
        if ($dialect === SQLDialect::SQLITE) {
            $path = self::sqliteTarget($dbName);
            return $path === null ? null : ['sqlite', $path, null];
        }
        $type = DataSourceType::from($dialect->value);
        $target = self::namedSqlTarget($dbName, $type, $trust);
        if ($target === null) {
            return null;
        }

        [$pool, $key, [, , , $resolvedTrust]] = $target;
        return [$pool, $key, $resolvedTrust];
    }

    private static function poolDialect(?SQLDialect $dialect): SQLDialect
    {
        return match ($dialect) {
            SQLDialect::MARIADB, SQLDialect::MSSQL, SQLDialect::POSTGRESQL, SQLDialect::SQLITE => $dialect,
            default => SQLDialect::MYSQL,
        };
    }

    /** @return array{string, string}|null */
    private static function poolEntry(
        string $dbName,
        ?SQLDialect $dialect,
        ?bool $trustServerCertificate,
        ?PDO $connection = null,
    ): ?array
    {
        if ($connection !== null) {
            return self::$connectionEntries[$connection] ?? null;
        }

        $dialect = self::poolDialect($dialect);
        $normalizedPath = $dialect === SQLDialect::SQLITE && self::isDirectSqlitePath($dbName)
            ? SqlDialectHelper::normalizeSqlitePath($dbName)
            : $dbName;

        // Use the recorded target, even if its runtime config was removed or remapped.
        $match = null;
        foreach (self::$poolEntries as $pool => $entries) {
            foreach ($entries as $key => $entry) {
                $names = $entry['names'][$dialect->value] ?? [];
                if ((!isset($names[$dbName]) && !isset($names[$normalizedPath]))
                    || ($dialect === SQLDialect::MSSQL && $trustServerCertificate !== null && $entry['trust'] !== $trustServerCertificate)) {
                    continue;
                }
                if ($match !== null) {
                    throw new LogicException('Multiple pool targets match this name. Pass the PDO connection explicitly.');
                }
                $match = [$pool, $key];
            }
        }

        return $match;
    }

    /** @throws LogicException If the name identifies multiple pool targets. Pass the PDO to select one. */
    public static function releaseSharedConnection(
        string $dbName,
        ?SQLDialect $dialect = SQLDialect::MYSQL,
        ?bool $trustServerCertificate = null,
        ?PDO $connection = null,
    ): void
    {
        $entry = self::poolEntry($dbName, $dialect, $trustServerCertificate, $connection);
        if ($entry === null) {
            return;
        }

        [$type, $cacheKey] = $entry;
        $references = self::$poolEntries[$type][$cacheKey]['references'];
        if ($references > 1) {
            self::$poolEntries[$type][$cacheKey]['references']--;
            return;
        }

        self::disconnectPoolEntry($type, $cacheKey);
    }

    /** @throws LogicException If the name identifies multiple pool targets. Pass the PDO to select one. */
    public static function disconnectConnection(
        string $dbName,
        ?SQLDialect $dialect = SQLDialect::MYSQL,
        ?bool $trustServerCertificate = null,
        ?PDO $connection = null,
    ): void
    {
        $entry = self::poolEntry($dbName, $dialect, $trustServerCertificate, $connection);
        if ($entry !== null) {
            self::disconnectPoolEntry(...$entry);
        }
    }

    private static function disconnectPoolEntry(string $type, string $cacheKey): void
    {
        $connection = self::$connections[$type][$cacheKey] ?? null;

        unset(self::$poolEntries[$type][$cacheKey]);
        unset(self::$connections[$type][$cacheKey]);
        if ($connection instanceof PDO) {
            if (self::$connectionEntries !== null) {
                unset(self::$connectionEntries[$connection]);
            }
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        }
    }

    public static function getRequiredPdoExtension(SQLDialect $dialect): ?string
    {
        return match ($dialect) {
            SQLDialect::MYSQL, SQLDialect::MARIADB => 'pdo_mysql',
            SQLDialect::POSTGRESQL => 'pdo_pgsql',
            SQLDialect::MSSQL => 'pdo_sqlsrv',
            SQLDialect::SQLITE => 'pdo_sqlite',
            default => null,
        };
    }

    public static function getRequiredPdoDriverName(SQLDialect $dialect): ?string
    {
        return match ($dialect) {
            SQLDialect::MYSQL, SQLDialect::MARIADB => 'mysql',
            SQLDialect::POSTGRESQL => 'pgsql',
            SQLDialect::MSSQL => 'sqlsrv',
            SQLDialect::SQLITE => 'sqlite',
            default => null,
        };
    }

    private static function ensureDriverIsAvailable(SQLDialect $dialect): void
    {
        $extension = self::getRequiredPdoExtension($dialect);
        $driver = self::getRequiredPdoDriverName($dialect);

        if ($extension === null || $driver === null) {
            return;
        }

        if (!extension_loaded($extension) || !in_array($driver, PDO::getAvailableDrivers(), true)) {
            $type = match ($dialect) {
            SQLDialect::MARIADB => DataSourceType::MARIADB,
            SQLDialect::MSSQL => DataSourceType::MSSQL,
            SQLDialect::POSTGRESQL => DataSourceType::POSTGRESQL,
            SQLDialect::SQLITE => DataSourceType::SQLITE,
            default => DataSourceType::MYSQL,
        };

            throw new DataSourceConnectionException(
                $type,
                sprintf('Missing required PDO driver. Install or enable the %s extension to use %s.', $extension, $type->value),
            );
        }
    }

    /**
     * @param string $dbName
     * @return PDO
     * @throws DataSourceConnectionException
     */
    public static function getMongoDbConnection(string $dbName): PDO
    {
        $type = 'mongodb';

        if (empty($dbName)) {
            throw new DataSourceConnectionException();
        }

        if (!isset(self::$connections[$type][$dbName]) || empty(self::$connections[$type][$dbName])) {
            self::validateDatabaseDetails(type: $type, dbName: $dbName);
            $config = OrmRuntime::getDatabaseConfigs()[$type][$dbName];

            try {
                # TODO #16 Implement mongodb connection @amasiye
            } catch (PDOException) {
                die(new DataSourceConnectionException(DataSourceType::MONGODB));
            }
        }

        return self::$connections[$type][$dbName];
    }
}
