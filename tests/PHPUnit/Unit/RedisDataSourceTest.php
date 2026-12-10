<?php

namespace Tests\PHPUnit\Unit;

use Assegai\Orm\DataSource\DataSourceFactory;
use Assegai\Orm\Enumerations\DataSourceType;
use Assegai\Orm\Support\OrmRuntime;
use LogicException;
use PHPUnit\Framework\TestCase;
use Predis\Client;

final class RedisDataSourceTest extends TestCase
{
    public function testConfiguredRedisDataSourceReportsMissingClient(): void
    {
        if (class_exists(Client::class)) {
            self::markTestSkipped('Requires an ORM installation without Predis.');
        }

        OrmRuntime::configure(['databases' => ['redis' => ['cache' => []]]]);

        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Redis data sources require predis/predis (^3.7.1) in your application.');

            DataSourceFactory::create(DataSourceType::REDIS, 'cache');
        } finally {
            OrmRuntime::configure([]);
        }
    }
}
