<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\ContentService;

use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\TrashService;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Contracts\Test\Core\IbexaTestCoreInterface;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;

/**
 * Reverse relations count only the published version of the referencing content items, so the persistence cache must
 * drop a cached count when a referencing item is published, deleted, trashed or copied (also as a part of a subtree), not
 * only when a relation is added to or removed from a draft.
 *
 * @covers \Ibexa\Contracts\Core\Repository\ContentService
 */
final class ReverseRelationCountTest extends RepositoryTestCase
{
    private ContentService $contentService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->contentService = $this->getIbexaTestCore()->getContentService();
    }

    public function testCountsAUseInTheFirstPublishedVersionAfterTheCountWasCached(): void
    {
        $target = $this->createFolder(['eng-US' => 'Target']);
        $draft = $this->createFolderDraft(['eng-US' => 'Source']);
        $this->contentService->addRelation($draft->getVersionInfo(), $target->getContentInfo());
        self::assertSame(0, $this->contentService->countReverseRelations($target->getContentInfo()));

        $source = $this->contentService->publishVersion($draft->getVersionInfo());

        $this->assertReverseRelationSources([$source], $target);
    }

    public function testCountsAUsePublishedAfterTheCountWasCached(): void
    {
        $target = $this->createFolder(['eng-US' => 'Target']);
        $source = $this->createFolder(['eng-US' => 'Source']);
        $draft = $this->contentService->createContentDraft($source->getContentInfo());
        $this->contentService->addRelation($draft->getVersionInfo(), $target->getContentInfo());
        self::assertSame(0, $this->contentService->countReverseRelations($target->getContentInfo()));

        $this->contentService->publishVersion($draft->getVersionInfo());

        $this->assertReverseRelationSources([$source], $target);
    }

    public function testDropsAUseRemovedByAPublicationAfterTheCountWasCached(): void
    {
        $target = $this->createFolder(['eng-US' => 'Target']);
        $source = $this->createSourceReferencing($target);
        $draft = $this->contentService->createContentDraft($source->getContentInfo());
        $this->contentService->deleteRelation($draft->getVersionInfo(), $target->getContentInfo());
        self::assertSame(1, $this->contentService->countReverseRelations($target->getContentInfo()));

        $this->contentService->publishVersion($draft->getVersionInfo());

        $this->assertReverseRelationSources([], $target);
    }

    public function testDropsTheUsesOfADeletedContentItem(): void
    {
        $target = $this->createFolder(['eng-US' => 'Target']);
        $source = $this->createSourceReferencing($target);
        self::assertSame(1, $this->contentService->countReverseRelations($target->getContentInfo()));

        $this->contentService->deleteContent($source->getContentInfo());

        $this->assertReverseRelationSources([], $target);
    }

    public function testDropsTheUsesOfADeletedContentItemWithoutALocation(): void
    {
        $target = $this->createFolder(['eng-US' => 'Target']);
        $contentType = $this->getIbexaTestCore()->getContentTypeService()->loadContentTypeByIdentifier('folder');
        $createStruct = $this->contentService->newContentCreateStruct($contentType, 'eng-US');
        $createStruct->setField('name', 'Source without a location');
        $draft = $this->contentService->createContent($createStruct);
        $this->contentService->addRelation($draft->getVersionInfo(), $target->getContentInfo());
        $source = $this->contentService->publishVersion($draft->getVersionInfo());
        self::assertSame(1, $this->contentService->countReverseRelations($target->getContentInfo()));

        $this->contentService->deleteContent($source->getContentInfo());

        $this->assertReverseRelationSources([], $target);
    }

    /**
     * @dataProvider provideSubtreeRemovals
     *
     * @param callable(IbexaTestCoreInterface, Location): void $remove
     */
    public function testDropsTheUsesInARemovedSubtree(callable $remove): void
    {
        $target = $this->createFolder(['eng-US' => 'Target']);
        $subtreeRoot = $this->createFolder(['eng-US' => 'Subtree root']);
        $child = $this->createFolder(['eng-US' => 'Child'], $this->getMainLocation($subtreeRoot)->getId());
        $this->createSourceReferencing($target, $this->getMainLocation($child)->getId());
        $sourceOutside = $this->createSourceReferencing($target);
        self::assertSame(2, $this->contentService->countReverseRelations($target->getContentInfo()));

        $remove($this->getIbexaTestCore(), $this->getMainLocation($subtreeRoot));

        $this->assertReverseRelationSources([$sourceOutside], $target);
    }

    /**
     * @return iterable<string, array{callable(IbexaTestCoreInterface, Location): void}>
     */
    public static function provideSubtreeRemovals(): iterable
    {
        yield 'deleted content item' => [
            static function (
                IbexaTestCoreInterface $core,
                Location $location
            ): void {
                $core->getContentService()->deleteContent($location->getContentInfo());
            },
        ];
        yield 'deleted location' => [
            static function (
                IbexaTestCoreInterface $core,
                Location $location
            ): void {
                $core->getLocationService()->deleteLocation($location);
            },
        ];
        yield 'trashed location' => [
            static function (
                IbexaTestCoreInterface $core,
                Location $location
            ): void {
                $core->getServiceByClassName(TrashService::class)->trash($location);
            },
        ];
    }

    public function testCountsTheUsesInACopiedSubtree(): void
    {
        $target = $this->createFolder(['eng-US' => 'Target']);
        $subtreeRoot = $this->createFolder(['eng-US' => 'Subtree root']);
        $source = $this->createSourceReferencing($target, $this->getMainLocation($subtreeRoot)->getId());
        self::assertSame(1, $this->contentService->countReverseRelations($target->getContentInfo()));

        $locationService = $this->getIbexaTestCore()->getLocationService();
        $copiedRoot = $locationService->copySubtree(
            $this->getMainLocation($subtreeRoot),
            $locationService->loadLocation(self::CONTENT_TREE_ROOT_ID)
        );

        $copiedSource = $locationService->loadLocationChildren($copiedRoot)->locations[0]->getContent();
        $this->assertReverseRelationSources([$copiedSource, $source], $target);
    }

    private function getMainLocation(Content $content): Location
    {
        $location = $content->getContentInfo()->getMainLocation();
        self::assertNotNull($location);

        return $location;
    }

    private function createSourceReferencing(
        Content $target,
        int $parentLocationId = self::CONTENT_TREE_ROOT_ID
    ): Content {
        $source = $this->createFolder(['eng-US' => 'Source'], $parentLocationId);
        $draft = $this->contentService->createContentDraft($source->getContentInfo());
        $this->contentService->addRelation($draft->getVersionInfo(), $target->getContentInfo());

        return $this->contentService->publishVersion($draft->getVersionInfo());
    }

    /**
     * @param list<Content> $expectedSources
     */
    private function assertReverseRelationSources(
        array $expectedSources,
        Content $target
    ): void {
        $expectedIds = array_map(static fn (Content $source): int => $source->getId(), $expectedSources);
        self::assertSame(count($expectedIds), $this->contentService->countReverseRelations($target->getContentInfo()));

        $sourceIds = [];
        foreach ($this->contentService->loadReverseRelationList($target->getContentInfo())->items as $item) {
            $relation = $item->getRelation();
            self::assertNotNull($relation);
            $sourceIds[] = $relation->getSourceContentInfo()->getId();
        }
        self::assertSame($expectedIds, $sourceIds);
    }
}
