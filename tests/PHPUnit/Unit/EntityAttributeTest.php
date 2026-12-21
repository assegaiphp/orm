<?php

namespace Tests\PHPUnit\Unit;

use Assegai\Orm\Attributes\Entity;
use Assegai\Orm\Attributes\SqlEntityOptions;
use Assegai\Orm\Enumerations\DataSourceType;
use Assegai\Orm\Enumerations\SQLDialect;
use PHPUnit\Framework\TestCase;

final class EntityAttributeTest extends TestCase
{
    public function testDriverDefaultsToNull(): void
    {
        $entity = new Entity();

        self::assertNull($entity->driver);
    }

    public function testExplicitDriverIsPreserved(): void
    {
        $entity = new Entity(driver: DataSourceType::MSSQL);

        self::assertSame(DataSourceType::MSSQL, $entity->driver);
    }

    public function testDataSourceNamePrefersExplicitDataSourceAlias(): void
    {
        $entity = new Entity(dataSource: 'primary', database: 'legacy');

        self::assertSame('primary', $entity->getDataSourceName());
    }

    public function testDataSourceNameFallsBackToLegacyDatabaseProperty(): void
    {
        $entity = new Entity(database: 'legacy');

        self::assertSame('legacy', $entity->getDataSourceName());
        self::assertSame('legacy', $entity->dataSourceName());
    }

    public function testRenamedAccessorsHonorLegacyOverrides(): void
    {
        $entity = new class extends Entity {
            public function dataSourceName(): ?string
            {
                return 'overridden';
            }
        };

        self::assertSame('overridden', $entity->getDataSourceName());
    }

    public function testDeprecatedDialectAccessorsMatchTheNewNames(): void
    {
        foreach ([
            new Entity(engine: 'InnoDB', schema: 'public', withRowId: false),
            new SqlEntityOptions(engine: 'InnoDB', schema: 'public', withRowId: false),
        ] as $options) {
            self::assertSame($options->getEngineForDialect(SQLDialect::MYSQL), $options->engineForDialect(SQLDialect::MYSQL));
            self::assertSame($options->getSchemaForDialect(SQLDialect::POSTGRESQL), $options->schemaForDialect(SQLDialect::POSTGRESQL));
            self::assertSame($options->getWithoutRowIdForDialect(SQLDialect::SQLITE), $options->withoutRowIdForDialect(SQLDialect::SQLITE));
        }
    }

    public function testEngineOnlyAppliesToMySqlFamilyDialects(): void
    {
        $entity = new Entity(engine: 'MyISAM');

        self::assertSame('MyISAM', $entity->getEngineForDialect(SQLDialect::MYSQL));
        self::assertSame('MyISAM', $entity->getEngineForDialect(DataSourceType::MARIADB));
        self::assertNull($entity->getEngineForDialect(SQLDialect::SQLITE));
        self::assertNull($entity->getEngineForDialect(SQLDialect::POSTGRESQL));
    }

    public function testSchemaOnlyAppliesToSchemaAwareDialects(): void
    {
        $entity = new Entity(schema: 'reporting');

        self::assertSame('reporting', $entity->getSchemaForDialect(SQLDialect::POSTGRESQL));
        self::assertSame('reporting', $entity->getSchemaForDialect(DataSourceType::MSSQL));
        self::assertNull($entity->getSchemaForDialect(SQLDialect::MYSQL));
        self::assertNull($entity->getSchemaForDialect(SQLDialect::SQLITE));
    }

    public function testWithoutRowIdOnlyAppliesToSqliteWhenExplicitlyConfigured(): void
    {
        self::assertNull((new Entity())->getWithoutRowIdForDialect(SQLDialect::SQLITE));
        self::assertTrue((new Entity(withRowId: false))->getWithoutRowIdForDialect(SQLDialect::SQLITE));
        self::assertFalse((new Entity(withRowId: true))->getWithoutRowIdForDialect(SQLDialect::SQLITE));
        self::assertNull((new Entity(withRowId: false))->getWithoutRowIdForDialect(SQLDialect::MYSQL));
    }

    public function testSqlEntityOptionsOnlyApplyOnSupportedDialects(): void
    {
        $sqlOptions = new SqlEntityOptions(engine: 'MyISAM', schema: 'reporting', withRowId: false);

        self::assertSame('MyISAM', $sqlOptions->getEngineForDialect(SQLDialect::MYSQL));
        self::assertSame('reporting', $sqlOptions->getSchemaForDialect(SQLDialect::POSTGRESQL));
        self::assertTrue($sqlOptions->getWithoutRowIdForDialect(SQLDialect::SQLITE));
        self::assertNull($sqlOptions->getEngineForDialect(SQLDialect::MSSQL));
        self::assertNull($sqlOptions->getSchemaForDialect(SQLDialect::MYSQL));
    }
}
