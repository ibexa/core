<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Cache;

/**
 * @internal
 */
trait ReverseRelationsTagsTrait
{
    /**
     * Returns the tags of the cached reverse relation counts of the given (referenced) content items.
     *
     * @param int[] $destinationContentIds
     *
     * @return list<string>
     */
    private function getReverseRelationsTags(array $destinationContentIds): array
    {
        return array_map(
            fn (int $contentId): string => $this->cacheIdentifierGenerator->generateTag('content_reverse_relations', [$contentId]),
            array_values(array_unique($destinationContentIds))
        );
    }
}
