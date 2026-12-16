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

/**
 * @covers \Ibexa\Core\MaintenanceMode\TargetResolver
 */
final class TargetResolverTest extends TestCase
{
    private TargetResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new TargetResolver(
            ['site', 'site_fr', 'admin'],
            ['site_group' => ['site', 'site_fr'], 'admin_group' => ['admin']]
        );
    }

    public function testValidateAcceptsSiteAccessesAndGroups(): void
    {
        $this->resolver->validate(['site', 'admin_group']);

        $this->addToAssertionCount(1);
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
     * @param string[] $targets
     * @param string[] $groups
     */
    public function testMatches(
        array $targets,
        string $siteAccessName,
        array $groups,
        bool $expected
    ): void {
        $siteAccess = new SiteAccess($siteAccessName);
        $siteAccess->groups = array_map(static fn (string $name): SiteAccessGroup => new SiteAccessGroup($name), $groups);

        self::assertSame($expected, $this->resolver->matches($targets, $siteAccess));
    }

    /**
     * @return iterable<string, array{string[], string, string[], bool}>
     */
    public function provideMatches(): iterable
    {
        yield 'no targets means all' => [[], 'site', ['site_group'], true];
        yield 'by name' => [['site'], 'site', ['site_group'], true];
        yield 'by group' => [['site_group'], 'site_fr', ['site_group'], true];
        yield 'other siteaccess' => [['admin'], 'site', ['site_group'], false];
        yield 'other group' => [['admin_group'], 'site', ['site_group'], false];
    }

    /**
     * @dataProvider provideExpand
     *
     * @param string[] $targets
     * @param string[] $expected
     */
    public function testExpand(
        array $targets,
        array $expected
    ): void {
        self::assertSame($expected, $this->resolver->expand($targets));
    }

    /**
     * @return iterable<string, array{string[], string[]}>
     */
    public function provideExpand(): iterable
    {
        yield 'all' => [[], ['site', 'site_fr', 'admin']];
        yield 'group' => [['site_group'], ['site', 'site_fr']];
        yield 'mixed without duplicates' => [['site_group', 'site', 'admin'], ['site', 'site_fr', 'admin']];
    }
}
