<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\Filter\CriterionQueryBuilder\Content;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Filter\FilteringCriterion;
use Ibexa\Core\Persistence\Legacy\Filter\CriterionQueryBuilder\Content\ObjectStateIdQueryBuilder;
use Ibexa\Tests\Core\Persistence\Legacy\Filter\BaseCriterionVisitorQueryBuilderTestCase;

/**
 * @covers \Ibexa\Core\Persistence\Legacy\Filter\CriterionQueryBuilder\Content\ObjectStateIdQueryBuilder
 */
final class ObjectStateIdQueryBuilderTest extends BaseCriterionVisitorQueryBuilderTestCase
{
    /**
     * @return iterable<string, array{FilteringCriterion, string, array<string, int[]>}>
     */
    public function getFilteringCriteriaQueryData(): iterable
    {
        yield 'ObjectStateId IN (11, 12)' => [
            new Criterion\ObjectStateId([11, 12]),
            self::getObjectStateSubquery(1),
            ['dcValue1' => [11, 12]],
        ];

        yield 'ObjectStateId=11 AND ObjectStateId=15 (states of different groups)' => [
            new Criterion\LogicalAnd([
                new Criterion\ObjectStateId(11),
                new Criterion\ObjectStateId(15),
            ]),
            sprintf(
                '(%s) AND (%s)',
                self::getObjectStateSubquery(1),
                self::getObjectStateSubquery(2)
            ),
            ['dcValue1' => [11], 'dcValue2' => [15]],
        ];

        yield 'NOT ObjectStateId=11 (excludes content in state 11, regardless of its states in other groups)' => [
            new Criterion\LogicalNot(new Criterion\ObjectStateId(11)),
            sprintf('NOT (%s)', self::getObjectStateSubquery(1)),
            ['dcValue1' => [11]],
        ];

        yield 'two policies with ObjectState limitations on two groups' => [
            new Criterion\LogicalOr([
                new Criterion\LogicalAnd([
                    new Criterion\ObjectStateId([11]),
                    new Criterion\ObjectStateId([15]),
                ]),
                new Criterion\LogicalAnd([
                    new Criterion\ObjectStateId([11]),
                    new Criterion\ObjectStateId([16]),
                ]),
            ]),
            sprintf(
                '((%s) AND (%s)) OR ((%s) AND (%s))',
                self::getObjectStateSubquery(1),
                self::getObjectStateSubquery(2),
                self::getObjectStateSubquery(3),
                self::getObjectStateSubquery(4)
            ),
            ['dcValue1' => [11], 'dcValue2' => [15], 'dcValue3' => [11], 'dcValue4' => [16]],
        ];
    }

    public function testBuildQueryConstraintDoesNotJoinObjectStateLinkTable(): void
    {
        $queryBuilder = $this->getQueryBuilder();
        $objectStateIdQueryBuilder = new ObjectStateIdQueryBuilder();

        $objectStateIdQueryBuilder->buildQueryConstraint($queryBuilder, new Criterion\ObjectStateId(11));
        $objectStateIdQueryBuilder->buildQueryConstraint($queryBuilder, new Criterion\ObjectStateId(15));

        self::assertSame([], $queryBuilder->getQueryPart('join'));
    }

    /**
     * Builds the expected object state sub-select, bound to the `:dcValue<N>` query parameter.
     */
    private static function getObjectStateSubquery(int $parameterIndex): string
    {
        return sprintf(
            'content.id IN (SELECT osl.contentobject_id FROM ezcobj_state_link osl '
            . 'WHERE osl.contentobject_state_id IN (:dcValue%d))',
            $parameterIndex
        );
    }

    protected function getCriterionQueryBuilders(): iterable
    {
        return [new ObjectStateIdQueryBuilder()];
    }
}
