<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Limitation;

use Ibexa\Contracts\Core\Persistence\Content\Handler as ContentHandlerInterface;
use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as LanguageHandlerInterface;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\LanguageLimitation;
use Ibexa\Core\FieldType\ValidationError;
use Ibexa\Core\Limitation\LanguageLimitationType;
use PHPUnit\Framework\TestCase;

final class LanguageLimitationTypeTest extends TestCase
{
    public function testValidateErrorMessage(): void
    {
        $languageHandler = $this->createStub(LanguageHandlerInterface::class);
        $languageHandler
            ->method('loadListByLanguageCodes')
            ->willReturn(['eng-GB' => new Language(['languageCode' => 'eng-GB'])]);

        $limitationType = new LanguageLimitationType(
            $languageHandler,
            $this->createStub(ContentHandlerInterface::class),
            []
        );

        self::assertEquals(
            [
                new ValidationError(
                    "limitationValues[] => '%languageCodes%' translation(s) do not exist",
                    null,
                    [
                        '%languageCodes%' => 'ger-DE, fre-FR',
                    ]
                ),
            ],
            $limitationType->validate(
                new LanguageLimitation(['limitationValues' => ['eng-GB', 'ger-DE', 'fre-FR']])
            )
        );
    }
}
