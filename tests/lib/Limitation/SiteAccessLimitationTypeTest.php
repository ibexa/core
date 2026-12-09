<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Core\Limitation;

use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Contracts\Core\Repository\Exceptions\NotImplementedException;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\ObjectStateLimitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\SiteAccessLimitation;
use Ibexa\Contracts\Core\Repository\Values\ValueObject;
use Ibexa\Core\FieldType\ValidationError;
use Ibexa\Core\Limitation\SiteAccessLimitationType;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\SiteAccessServiceInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Test Case for LimitationType.
 */
class SiteAccessLimitationTypeTest extends Base
{
    /** @var SiteAccessServiceInterface|MockObject */
    private $siteAccessServiceMock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siteAccessServiceMock = $this->createMock(SiteAccessServiceInterface::class);
        $this->siteAccessServiceMock
            ->method('getAll')
            ->willReturn([
                new SiteAccess('ibexa_demo_site'),
                new SiteAccess('eng'),
                new SiteAccess('fre'),
            ]);
    }

    /**
     * @return SiteAccessLimitationType
     */
    public function testConstruct(): SiteAccessLimitationType
    {
        return new SiteAccessLimitationType(
            $this->siteAccessServiceMock
        );
    }

    /**
     * @return array
     */
    public static function providerForTestAcceptValue(): array
    {
        return [
            [new SiteAccessLimitation()],
            [new SiteAccessLimitation([])],
            [
                new SiteAccessLimitation(
                    [
                        'limitationValues' => [
                            sprintf('%u', crc32('ibexa_demo_site')),
                            sprintf('%u', crc32('eng')),
                            sprintf('%u', crc32('fre')),
                        ],
                    ]
                ),
            ],
            [
                new SiteAccessLimitation(
                    [
                        'limitationValues' => [
                            crc32('ibexa_demo_site'),
                            crc32('eng'),
                            crc32('fre'),
                        ],
                    ]
                ),
            ],
        ];
    }

    /**
     * @param SiteAccessLimitation $limitation
     * @param SiteAccessLimitationType $limitationType
     */
    #[Depends('testConstruct')]
    #[DataProvider('providerForTestAcceptValue')]
    public function testAcceptValue(
        SiteAccessLimitation $limitation,
        SiteAccessLimitationType $limitationType
    ): void {
        $limitationType->acceptValue($limitation);
    }

    /**
     * @return array
     */
    public static function providerForTestAcceptValueException(): array
    {
        return [
            [new ObjectStateLimitation()],
            [new SiteAccessLimitation(['limitationValues' => [true]])],
        ];
    }

    /**
     * @param Limitation $limitation
     * @param SiteAccessLimitationType $limitationType
     */
    #[Depends('testConstruct')]
    #[DataProvider('providerForTestAcceptValueException')]
    public function testAcceptValueException(
        Limitation $limitation,
        SiteAccessLimitationType $limitationType
    ): void {
        $this->expectException(InvalidArgumentException::class);

        $limitationType->acceptValue($limitation);
    }

    /**
     * @return array
     */
    public static function providerForTestValidateError(): array
    {
        return [
            [new SiteAccessLimitation(), 0],
            [new SiteAccessLimitation([]), 0],
            [
                new SiteAccessLimitation(
                    [
                        'limitationValues' => ['2339567439'],
                    ]
                ),
                1,
            ],
            [new SiteAccessLimitation(['limitationValues' => [true]]), 1],
            [
                new SiteAccessLimitation(
                    [
                        'limitationValues' => [
                            '2339567439',
                            false,
                        ],
                    ]
                ),
                2,
            ],
            [
                new SiteAccessLimitation(
                    [
                        'limitationValues' => [
                            sprintf('%u', crc32('ibexa_demo_site')),
                            sprintf('%u', crc32('eng')),
                            sprintf('%u', crc32('fre')),
                        ],
                    ]
                ),
                0,
            ],
        ];
    }

    /**
     * @param SiteAccessLimitation $limitation
     * @param int $errorCount
     * @param SiteAccessLimitationType $limitationType
     */
    #[Depends('testConstruct')]
    #[DataProvider('providerForTestValidateError')]
    public function testValidateError(
        SiteAccessLimitation $limitation,
        $errorCount,
        SiteAccessLimitationType $limitationType
    ): void {
        $validationErrors = $limitationType->validate($limitation);
        self::assertCount($errorCount, $validationErrors);
    }

    #[Depends('testConstruct')]
    public function testValidateErrorMessage(SiteAccessLimitationType $limitationType): void
    {
        $limitation = new SiteAccessLimitation(
            [
                'limitationValues' => [
                    sprintf('%u', crc32('eng')),
                    '2339567439',
                ],
            ]
        );

        self::assertEquals(
            [
                new ValidationError(
                    '$limitationValue->limitationValues[%key%] => Invalid SiteAccess value "%value%"',
                    null,
                    [
                        '%value%' => '2339567439',
                        '%key%' => 1,
                    ]
                ),
            ],
            $limitationType->validate($limitation)
        );
    }

    /**
     * @param SiteAccessLimitationType $limitationType
     */
    #[Depends('testConstruct')]
    public function testBuildValue(SiteAccessLimitationType $limitationType): void
    {
        $expected = ['test', 'test' => 9];
        $value = $limitationType->buildValue($expected);

        self::assertInstanceOf(SiteAccessLimitation::class, $value);
        self::assertIsArray($value->limitationValues);
        self::assertEquals($expected, $value->limitationValues);
    }

    /**
     * @return array
     */
    public static function providerForTestEvaluate(): array
    {
        return [
            // SiteAccess, no access
            [
                new SiteAccessLimitation(),
                new SiteAccess('behat_site'),
                false,
            ],
            // SiteAccess, no access
            [
                new SiteAccessLimitation(['limitationValues' => ['2339567439']]),
                new SiteAccess('behat_site'),
                false,
            ],
            // SiteAccess, with access
            [
                new SiteAccessLimitation(['limitationValues' => ['1817462202']]),
                new SiteAccess('behat_site'),
                true,
            ],
        ];
    }

    #[Depends('testConstruct')]
    #[DataProvider('providerForTestEvaluate')]
    public function testEvaluate(
        SiteAccessLimitation $limitation,
        ValueObject $object,
        $expected,
        SiteAccessLimitationType $limitationType
    ): void {
        $userMock = $this->getUserMock();
        $userMock->expects($this->never())->method(self::anything());

        $value = $limitationType->evaluate(
            $limitation,
            $userMock,
            $object
        );

        self::assertIsBool($value);
        self::assertEquals($expected, $value);
    }

    /**
     * @return array
     */
    public static function providerForTestEvaluateInvalidArgument(): array
    {
        return [
            // invalid limitation
            [
                new ObjectStateLimitation(),
                new SiteAccess('test'),
            ],
            // invalid object
            [
                new SiteAccessLimitation(),
                new ObjectStateLimitation(),
            ],
        ];
    }

    #[Depends('testConstruct')]
    #[DataProvider('providerForTestEvaluateInvalidArgument')]
    public function testEvaluateInvalidArgument(
        Limitation $limitation,
        ValueObject $object,
        SiteAccessLimitationType $limitationType
    ): void {
        $this->expectException(InvalidArgumentException::class);

        $userMock = $this->getUserMock();
        $userMock->expects($this->never())->method(self::anything());

        $limitationType->evaluate(
            $limitation,
            $userMock,
            $object
        );
    }

    /**
     * @param SiteAccessLimitationType $limitationType
     */
    #[Depends('testConstruct')]
    public function testGetCriterion(SiteAccessLimitationType $limitationType): void
    {
        $this->expectException(NotImplementedException::class);

        $limitationType->getCriterion(new SiteAccessLimitation(), $this->getUserMock());
    }

    /**
     * @param SiteAccessLimitationType $limitationType
     */
    #[Depends('testConstruct')]
    public function testValueSchema(SiteAccessLimitationType $limitationType): void
    {
        self::markTestSkipped('Method valueSchema() is not implemented');
    }

    #[Depends('testConstruct')]
    public function testGenerateSiteAccessValue(SiteAccessLimitationType $limitationType): void
    {
        self::assertSame('341347141', $limitationType->generateSiteAccessValue('ger'));
        self::assertSame('2582995467', $limitationType->generateSiteAccessValue('eng'));
        self::assertSame('1817462202', $limitationType->generateSiteAccessValue('behat_site'));
    }
}
