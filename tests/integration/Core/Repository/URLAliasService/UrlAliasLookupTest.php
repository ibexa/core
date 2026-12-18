<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\URLAliasService;

use Ibexa\Contracts\Core\Repository\Exceptions\Exception;
use Ibexa\Contracts\Core\Repository\URLAliasService;
use Ibexa\Contracts\Core\Repository\Values\Content\URLAlias;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;

/**
 * @covers \Ibexa\Contracts\Core\Repository\URLAliasService
 */
final class UrlAliasLookupTest extends RepositoryTestCase
{
    /**
     * @throws Exception
     */
    public function testLookup(): void
    {
        $urlAliasService = $this->getIbexaTestCore()->getServiceByClassName(URLAliasService::class);
        $folder = $this->createFolder(['eng-US' => 'Foo']);
        $folderMainLocation = $folder->getVersionInfo()->getContentInfo()->getMainLocation();
        $urlAlias = $urlAliasService->lookup('/Foo');
        self::assertSame(
            $folderMainLocation->id,
            $urlAlias->destination
        );
        $systemUrlAliasList = iterator_to_array($urlAliasService->listLocationAliases($folderMainLocation, false));
        self::assertCount(1, $systemUrlAliasList);
        self::assertEquals($urlAlias, $systemUrlAliasList[0]);
    }

    /**
     * @throws Exception
     */
    public function testLookupVirtualUrlAlias(): void
    {
        $urlAliasService = $this->getIbexaTestCore()->getServiceByClassName(URLAliasService::class);
        $folder = $this->createFolder(['eng-US' => 'Foo']);
        $folderMainLocation = $folder->getVersionInfo()->getContentInfo()->getMainLocation();
        self::assertNotNull($folderMainLocation);

        $urlAliasService->createUrlAlias($folderMainLocation, '/parent/child', 'eng-US');

        $virtualAlias = $urlAliasService->lookup('/parent');

        self::assertSame(URLAlias::VIRTUAL, $virtualAlias->type);
        self::assertNull($virtualAlias->destination);
        self::assertSame('/parent', $virtualAlias->path);
    }
}
