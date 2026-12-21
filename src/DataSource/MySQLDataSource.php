<?php

namespace Assegai\Orm\DataSource;

use Assegai\Orm\Enumerations\DataSourceType;
use Assegai\Orm\Enumerations\SQLDialect;
use Assegai\Orm\Interfaces\DataSourceInterface;
use Assegai\Orm\Support\OrmRuntime;
use InvalidArgumentException;
use PDO;

/**
 * Class MySQLDataSource. Represents a MySQL data source.
 *
 * @package Assegai\Orm\DataSource
 */
class MySQLDataSource implements DataSourceInterface
{
  protected DataSourceType $type = DataSourceType::MYSQL;
  protected bool $connected = true;
  protected PDO $client;

  /** @noinspection DuplicatedCode */
  public function __construct(protected string $name, DataSourceType $type = DataSourceType::MYSQL)
  {
    $config = OrmRuntime::getDatabaseConfig($type, $name);

    if ($config === null) {
      throw new InvalidArgumentException("Database $name not found.");
    }

    $options = DataSourceOptions::fromArray([
      ...$config,
      'database' => OrmRuntime::resolveDatabaseName($type, $name),
      'type' => $type,
    ]);
    $user = $options->username ?? 'root';
    $password = $options->password ?? '';

    $dsn = DBFactory::buildMySqlDsn($options->host, $options->port, $options->name, $options->charSet);
    $this->client = new PDO($dsn, $user, $password);
    DBFactory::applyConnectionAttributes($this->client, SQLDialect::MYSQL);
  }

  public function connect(DataSourceOptions|array|null $options): void
  {
    // Do nothing.
  }

  public function disconnect(): void
  {
    if ($this->client->inTransaction()) {
      $this->client->rollBack();
    }

    $this->connected = false;
  }

  public function isConnected(): bool
  {
    return $this->connected;
  }

  public function getClient(): PDO
  {
    return $this->client;
  }

  public function getName(): string
  {
    return $this->name;
  }
}
