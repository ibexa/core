<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\ContentService;

use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;

/**
 * Reverse relations count only the published version of the referencing content items, so the persistence cache must
 * drop a cached count when a referencing item is published or deleted, not only when a relation is added to or removed
 * from a draft.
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

    private function createSourceReferencing(Content $target): Content
    {
        $draft = $this->contentService->createContentDraft($this->createFolder(['eng-US' => 'Source'])->getContentInfo());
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
