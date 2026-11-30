<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\User\Role\Gateway;

use Doctrine\DBAL\ParameterType;
use Ibexa\Contracts\Core\Persistence\User\Role;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway\DoctrineDatabase;
use Ibexa\Tests\Core\Persistence\Legacy\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(DoctrineDatabase::class)]
class DoctrineDatabaseTest extends TestCase
{
    /**
     * Database gateway to test.
     *
     * @var DoctrineDatabase
     */
    protected $databaseGateway;

    /**
     * Inserts DB fixture.
     *
     * @throws \Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->insertDatabaseFixture(
            __DIR__ . '/../../_fixtures/roles.php'
        );
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public function testCreateRole(): void
    {
        $gateway = $this->getDatabaseGateway();

        $spiRole = new Role([
            'identifier' => 'new_role',
            'status' => Role::STATUS_DRAFT,
        ]);
        $gateway->createRole($spiRole);
        $query = $this->getDatabaseConnection()->createQueryBuilder();

        self::assertQueryResult(
            [
                [
                    'id' => '6',
                    'name' => 'new_role',
                    'version' => -1,
                ],
            ],
            $query
                ->select('id', 'name', 'version')
                ->from(Gateway::ROLE_TABLE)
                ->where(
                    $query->expr()->eq(
                        'name',
                        $query->createPositionalParameter('new_role', ParameterType::STRING)
                    )
                )
        );
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public function testLoadRoleAssignment(): void
    {
        $gateway = $this->getDatabaseGateway();

        self::assertEquals(
            [
                [
                    'contentobject_id' => '12',
                    'id' => '25',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '2',
                ],
            ],
            $gateway->loadRoleAssignment(25)
        );
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public function testLoadRoleAssignmentsByGroupId(): void
    {
        $gateway = $this->getDatabaseGateway();

        self::assertEquals(
            [
                [
                    'contentobject_id' => '11',
                    'id' => '28',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
                [
                    'contentobject_id' => '11',
                    'id' => '34',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '5',
                ],
                [
                    'contentobject_id' => '11',
                    'id' => '40',
                    'limit_identifier' => 'Section',
                    'limit_value' => '3',
                    'role_id' => '4',
                ],
            ],
            $gateway->loadRoleAssignmentsByGroupId(11)
        );
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public function testLoadRoleAssignmentsByRoleId(): void
    {
        $gateway = $this->getDatabaseGateway();

        self::assertEquals(
            [
                [
                    'contentobject_id' => '11',
                    'id' => '28',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
                [
                    'contentobject_id' => '42',
                    'id' => '31',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
                [
                    'contentobject_id' => '59',
                    'id' => '37',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
            ],
            $gateway->loadRoleAssignmentsByRoleId(1)
        );
    }

    public function testLoadRoleAssignmentsByRoleIdWithOffsetAndLimit(): void
    {
        $gateway = $this->getDatabaseGateway();

        self::assertEquals(
            [
                [
                    'contentobject_id' => '11',
                    'id' => '28',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
                [
                    'contentobject_id' => '42',
                    'id' => '31',
                    'limit_identifier' => '',
                    'limit_value' => '',
                    'role_id' => '1',
                ],
            ],
            $gateway->loadRoleAssignmentsByRoleIdWithOffsetAndLimit(1, 0, 2)
        );
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public function testLoadRolesReturnsPoliciesInStableOrder(): void
    {
        $connection = $this->getDatabaseConnection();
        $connection->insert(Gateway::POLICY_TABLE, ['id' => 3, 'role_id' => 1, 'module_name' => 'content', 'function_name' => 'pdf']);
        $connection->insert(Gateway::POLICY_TABLE, ['id' => 2, 'role_id' => 3, 'module_name' => 'user', 'function_name' => 'login']);
        $connection->insert(Gateway::POLICY_TABLE, ['id' => 1, 'role_id' => 3, 'module_name' => 'content', 'function_name' => 'read']);
        $connection->insert(Gateway::POLICY_LIMITATION_TABLE, ['id' => 1, 'policy_id' => 1, 'identifier' => 'Section']);
        $connection->insert(Gateway::POLICY_LIMITATION_TABLE, ['id' => 2, 'policy_id' => 1, 'identifier' => 'Class']);
        $connection->insert(Gateway::POLICY_LIMITATION_VALUE_TABLE, ['id' => 1, 'limitation_id' => 2, 'value' => 'image']);
        $connection->insert(Gateway::POLICY_LIMITATION_VALUE_TABLE, ['id' => 2, 'limitation_id' => 2, 'value' => 'banner']);
        $connection->insert(Gateway::POLICY_LIMITATION_VALUE_TABLE, ['id' => 3, 'limitation_id' => 1, 'value' => 'standard']);

        self::assertSame(
            [
                ['1', '3', null, null],
                ['2', null, null, null],
                ['3', '1', 'Class', 'banner'],
                ['3', '1', 'Class', 'image'],
                ['3', '1', 'Section', 'standard'],
                ['3', '2', null, null],
                ['4', null, null, null],
                ['5', null, null, null],
            ],
            array_map(
                static fn (array $row): array => [
                    (string)$row['ibexa_role_id'],
                    $row['ibexa_policy_id'] === null ? null : (string)$row['ibexa_policy_id'],
                    $row['ibexa_policy_limitation_identifier'],
                    $row['ibexa_policy_limitation_value_value'],
                ],
                $this->getDatabaseGateway()->loadRoles()
            )
        );
    }

    /**
     * Returns a ready to test DoctrineDatabase gateway.
     *
     * @return DoctrineDatabase
     */
    protected function getDatabaseGateway(): DoctrineDatabase
    {
        if (!isset($this->databaseGateway)) {
            $this->databaseGateway = new DoctrineDatabase(
                $this->getDatabaseConnection()
            );
        }

        return $this->databaseGateway;
    }
}
