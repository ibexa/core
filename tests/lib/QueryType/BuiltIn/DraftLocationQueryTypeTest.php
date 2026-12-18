<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\QueryType\BuiltIn;

use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\LocationQuery;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\LogicalAnd;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\MatchNone;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\Visibility;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\QueryType\BuiltIn\AbstractLocationQueryType;
use Ibexa\Core\QueryType\BuiltIn\AncestorsQueryType;
use Ibexa\Core\QueryType\BuiltIn\ChildrenQueryType;
use Ibexa\Core\QueryType\BuiltIn\SiblingsQueryType;
use Ibexa\Core\QueryType\BuiltIn\SortClausesFactoryInterface;
use Ibexa\Core\QueryType\BuiltIn\SubtreeQueryType;
use Ibexa\Core\Repository\Values\Content\Location;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\QueryType\BuiltIn\AbstractLocationQueryType
 */
final class DraftLocationQueryTypeTest extends TestCase
{
    /**
     * @dataProvider provideQueryTypeClasses
     *
     * @param class-string<AbstractLocationQueryType> $queryTypeClass
     */
    public function testGetQueryMatchesNothingForDraftLocationOfNeverPublishedContent(string $queryTypeClass): void
    {
        $queryType = new $queryTypeClass(
            $this->createStub(Repository::class),
            $this->createStub(ConfigResolverInterface::class),
            $this->createStub(SortClausesFactoryInterface::class)
        );

        // Shape built by PreviewLocationProvider when previewing the first version of content
        $location = new Location([
            'status' => Location::STATUS_DRAFT,
            'parentLocationId' => 2,
            'depth' => 2,
            'pathString' => '/1/2/x/',
        ]);

        self::assertEquals(
            new LocationQuery([
                'filter' => new LogicalAnd([
                    new MatchNone(),
                    new Visibility(Visibility::VISIBLE),
                ]),
            ]),
            $queryType->getQuery([
                'location' => $location,
                'filter' => ['siteaccess_aware' => false],
            ])
        );
    }

    /**
     * @return iterable<string, array{class-string<AbstractLocationQueryType>}>
     */
    public function provideQueryTypeClasses(): iterable
    {
        yield 'Ancestors' => [AncestorsQueryType::class];
        yield 'Children' => [ChildrenQueryType::class];
        yield 'Siblings' => [SiblingsQueryType::class];
        yield 'Subtree' => [SubtreeQueryType::class];
    }
}
