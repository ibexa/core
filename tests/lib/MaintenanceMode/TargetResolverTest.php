<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\MaintenanceMode;

use Ibexa\Core\MaintenanceMode\TargetResolver;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccessGroup;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @covers \Ibexa\Core\MaintenanceMode\TargetResolver
 */
final class TargetResolverTest extends TestCase
{
    use TargetResolverFactoryTrait;

    private TargetResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = $this->createTargetResolver();
    }

    public function testValidateAcceptsSiteAccessesAndGroups(): void
    {
        $this->resolver->validate(['site', 'admin_group']);

        $this->addToAssertionCount(1);
    }

    public function testAllTargetsNeedNoSiteAccessList(): void
    {
        $resolver = $this->createTargetResolverWithoutSiteAccessList();

        $resolver->validate(null);

        self::assertTrue($resolver->matches(null, new SiteAccess('site')));
    }

    /**
     * B2: with Site Factory and the database down, named targets cannot be checked.
     */
    public function testNamedTargetsFailClearlyWithoutSiteAccessList(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to list the SiteAccesses (Site Factory reads them from the database): Connection refused');

        $this->createTargetResolverWithoutSiteAccessList()->validate(['site']);
    }

    public function testFindUnknown(): void
    {
        self::assertSame(['sitee', 'nope'], $this->resolver->findUnknown(['site', 'sitee', 'admin_group', 'nope']));
    }

    public function testGroupsTheSiteAccessesByRepository(): void
    {
        $resolver = $this->createTargetResolver(['admin' => 'b2b']);

        self::assertSame(['default' => ['site', 'site_fr'], 'b2b' => ['admin']], $resolver->getSiteAccessNamesByRepository());
        self::assertSame(['site', 'site_fr'], $resolver->getSiteAccessNamesOfCurrentRepository());
        self::assertSame('default', $resolver->getCurrentRepositoryAlias());
    }

    public function testValidateRejectsUnknownTargets(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nope, other');

        $this->resolver->validate(['site', 'nope', 'other']);
    }

    /**
     * @dataProvider provideMatches
     *
     * @param string[]|null $targets
     * @param string[] $groups
     */
    public function testMatches(
        ?array $targets,
        string $siteAccessName,
        array $groups,
        bool $expected
    ): void {
        $siteAccess = new SiteAccess($siteAccessName);
        $siteAccess->groups = array_map(static fn (string $name): SiteAccessGroup => new SiteAccessGroup($name), $groups);

        self::assertSame($expected, $this->resolver->matches($targets, $siteAccess));
    }

    /**
     * @return iterable<string, array{string[]|null, string, string[], bool}>
     */
    public function provideMatches(): iterable
    {
        yield 'null means all' => [null, 'site', ['site_group'], true];
        yield 'by name' => [['site'], 'site', ['site_group'], true];
        yield 'by group' => [['site_group'], 'site_fr', ['site_group'], true];
        yield 'other siteaccess' => [['admin'], 'site', ['site_group'], false];
        yield 'other group' => [['admin_group'], 'site', ['site_group'], false];
    }

    /**
     * @dataProvider provideExpand
     *
     * @param string[]|null $targets
     * @param string[] $expected
     */
    public function testExpand(
        ?array $targets,
        array $expected
    ): void {
        self::assertSame($expected, $this->resolver->expand($targets));
    }

    /**
     * @return iterable<string, array{string[]|null, string[]}>
     */
    public function provideExpand(): iterable
    {
        yield 'all' => [null, ['site', 'site_fr', 'admin']];
        yield 'group' => [['site_group'], ['site', 'site_fr']];
        yield 'mixed without duplicates' => [['site_group', 'site', 'admin'], ['site', 'site_fr', 'admin']];
    }
}
