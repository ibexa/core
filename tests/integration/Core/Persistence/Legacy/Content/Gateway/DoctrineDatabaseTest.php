<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\Legacy\Content\Gateway;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use Ibexa\Core\Persistence\Legacy\Content\Gateway\DoctrineDatabase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(DoctrineDatabase::class)]
final class DoctrineDatabaseTest extends IbexaKernelTestCase
{
    private const int CONTENT_ID = 2342;

    private const int VERSION_NO = 1;

    private const int ADMINISTRATOR_CONTENT_ID = 14;

    private DoctrineDatabase $gateway;

    private ?Connection $concurrentConnection = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::loadSchema();
        self::loadFixtures();

        self::setAdministratorUser();

        $gateway = self::getContainer()->get(DoctrineDatabase::class . '.inner');
        self::assertInstanceOf(DoctrineDatabase::class, $gateway);

        $this->gateway = $gateway;
    }

    protected function tearDown(): void
    {
        $connection = self::getDoctrineConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        $this->concurrentConnection?->close();
        $this->concurrentConnection = null;

        parent::tearDown();
    }

    public function testInsertVersionThrowsOnDuplicateContentIdAndVersionNo(): void
    {
        $versionInfo = $this->getVersionInfoFixture();

        self::assertGreaterThan(0, $this->gateway->insertVersion($versionInfo, []));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->gateway->insertVersion($versionInfo, []);
    }

    public function testGetLastVersionNumberForUpdateReturnsLastVersionNumber(): void
    {
        $versionInfo = $this->getVersionInfoFixture();
        $this->gateway->insertVersion($versionInfo, []);
        ++$versionInfo->versionNo;
        $this->gateway->insertVersion($versionInfo, []);

        self::assertSame(
            self::VERSION_NO + 1,
            $this->gateway->getLastVersionNumberForUpdate(self::CONTENT_ID)
        );
    }

    public function testGetLastVersionNumberForUpdateLocksContentItemForOtherConnections(): void
    {
        $connection = self::getDoctrineConnection();
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite does not support row locks');
        }

        $isMySQL = $platform instanceof AbstractMySQLPlatform;
        $this->concurrentConnection = DriverManager::getConnection($connection->getParams());
        $this->concurrentConnection->executeStatement(
            $isMySQL ? 'SET SESSION innodb_lock_wait_timeout = 1' : "SET lock_timeout = '1s'"
        );
        $lockQuery = $this->concurrentConnection->createQueryBuilder()
            ->select('id')
            ->from('ibexa_content')
            ->where('id = :content_id')
            ->setParameter('content_id', self::ADMINISTRATOR_CONTENT_ID)
            ->forUpdate();

        $connection->beginTransaction();
        $this->gateway->getLastVersionNumberForUpdate(self::ADMINISTRATOR_CONTENT_ID);

        if ($isMySQL) {
            $this->expectException(LockWaitTimeoutException::class);
        } else {
            $this->expectException(DriverException::class);
            $this->expectExceptionMessageMatches('/55P03/');
        }
        $lockQuery->executeQuery();
    }

    private function getVersionInfoFixture(): VersionInfo
    {
        $versionInfo = new VersionInfo();

        $versionInfo->id = null;
        $versionInfo->versionNo = self::VERSION_NO;
        $versionInfo->creatorId = 14;
        $versionInfo->status = VersionInfo::STATUS_DRAFT;
        $versionInfo->creationDate = 1312278322;
        $versionInfo->modificationDate = 1312278323;
        $versionInfo->initialLanguageCode = 'eng-GB';
        $versionInfo->contentInfo = new ContentInfo(
            [
                'id' => self::CONTENT_ID,
                'alwaysAvailable' => true,
            ]
        );

        return $versionInfo;
    }
}
