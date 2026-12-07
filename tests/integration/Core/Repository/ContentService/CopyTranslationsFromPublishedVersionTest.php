<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\ContentService;

use DateTime;
use Ibexa\Contracts\Core\Repository\Exceptions\ContentFieldValidationException;
use Ibexa\Contracts\Core\Repository\Exceptions\Exception;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Contracts\Core\Repository\Values\ContentType\FieldDefinitionCreateStruct;
use Ibexa\Core\FieldType\TextLine;
use Ibexa\Core\Repository\Values\Content\ContentUpdateStruct;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;

/**
 * @covers \Ibexa\Contracts\Core\Repository\ContentService
 */
final class CopyTranslationsFromPublishedVersionTest extends RepositoryTestCase
{
    private const US_LANGUAGE_CODE = 'eng-US';
    private const GER_LANGUAGE_CODE = 'ger-DE';
    private const ENG_LANGUAGE_CODE = 'eng-GB';
    private const CONTENT_TYPE_IDENTIFIER = 'custom';

    /**
     * @throws Exception
     */
    public function testCopyTranslationsFromPublishedVersionCopiesEmptyValues(): void
    {
        $this->createContentType();

        $contentService = $this->getIbexaTestCore()->getContentService();

        // Creating and publishing content in eng-US language
        $publishedContent = $this->createAndPublishContent('Test title');

        // Creating a draft and publishing in ger-DE language with empty 'title' field
        $gerDraft = $contentService->createContentDraft($publishedContent->contentInfo);
        $usDraft = $contentService->createContentDraft($publishedContent->contentInfo);

        $this->updateTitle($gerDraft, self::GER_LANGUAGE_CODE, null);
        $contentService->publishVersion($gerDraft->getVersionInfo(), [self::GER_LANGUAGE_CODE]);

        // Creating a draft and publishing in eng-GB language with empty 'title' field
        $this->updateTitle($usDraft, self::ENG_LANGUAGE_CODE, null);
        $publishedUsContent = $contentService->publishVersion($usDraft->getVersionInfo(), [self::ENG_LANGUAGE_CODE]);

        $usFieldInUsContent = $publishedUsContent->getField('title', self::ENG_LANGUAGE_CODE);
        self::assertInstanceOf(Field::class, $usFieldInUsContent);

        $usFieldValueInUsContent = $usFieldInUsContent->getValue();
        self::assertInstanceOf(TextLine\Value::class, $usFieldValueInUsContent);
        self::assertSame('', $usFieldValueInUsContent->text);

        $gerFieldInUsContent = $publishedUsContent->getField('title', self::GER_LANGUAGE_CODE);
        self::assertInstanceOf(Field::class, $gerFieldInUsContent);

        $gerFieldValueInUsContent = $gerFieldInUsContent->getValue();
        self::assertInstanceOf(TextLine\Value::class, $gerFieldValueInUsContent);
        self::assertSame('', $gerFieldValueInUsContent->text);
    }

    /**
     * @throws Exception
     */
    public function testCopyTranslationsFromPublishedVersionSkipsValidationOfCopiedTranslations(): void
    {
        $this->createContentType();

        $gerDraft = $this->createOutdatedGerDraftWithInvalidPublishedUsTitle('German title');

        $content = $this->getIbexaTestCore()->getContentService()->publishVersion(
            $gerDraft->getVersionInfo(),
            [self::GER_LANGUAGE_CODE]
        );

        self::assertEquals(
            new TextLine\Value('German title'),
            $content->getFieldValue('title', self::GER_LANGUAGE_CODE)
        );
        self::assertEquals(
            new TextLine\Value('A considerably longer English title'),
            $content->getFieldValue('title', self::US_LANGUAGE_CODE)
        );
    }

    /**
     * @throws Exception
     */
    public function testPublishVersionValidatesPublishedTranslation(): void
    {
        $this->createContentType();

        $gerDraft = $this->createOutdatedGerDraftWithInvalidPublishedUsTitle('A German title that is too long');

        $this->expectException(ContentFieldValidationException::class);

        $this->getIbexaTestCore()->getContentService()->publishVersion(
            $gerDraft->getVersionInfo(),
            [self::GER_LANGUAGE_CODE]
        );
    }

    /**
     * @throws Exception
     */
    private function createOutdatedGerDraftWithInvalidPublishedUsTitle(string $gerTitle): Content
    {
        $contentService = $this->getIbexaTestCore()->getContentService();
        $contentTypeService = $this->getIbexaTestCore()->getContentTypeService();

        $publishedContent = $this->createAndPublishContent('Short title');

        $gerDraft = $contentService->createContentDraft($publishedContent->getContentInfo());
        $this->updateTitle($gerDraft, self::GER_LANGUAGE_CODE, $gerTitle);

        $usDraft = $contentService->createContentDraft($publishedContent->getContentInfo());
        $this->updateTitle($usDraft, self::US_LANGUAGE_CODE, 'A considerably longer English title');
        $contentService->publishVersion($usDraft->getVersionInfo(), [self::US_LANGUAGE_CODE]);

        $fieldDefinitionUpdateStruct = $contentTypeService->newFieldDefinitionUpdateStruct();
        $fieldDefinitionUpdateStruct->validatorConfiguration = [
            'StringLengthValidator' => ['maxStringLength' => 20],
        ];
        $contentTypeDraft = $contentTypeService->createContentTypeDraft(
            $contentTypeService->loadContentTypeByIdentifier(self::CONTENT_TYPE_IDENTIFIER)
        );
        $contentTypeService->updateFieldDefinition(
            $contentTypeDraft,
            $contentTypeDraft->getFieldDefinitions()->get('title'),
            $fieldDefinitionUpdateStruct
        );
        $contentTypeService->publishContentTypeDraft($contentTypeDraft);

        return $gerDraft;
    }

    /**
     * @throws Exception
     */
    private function createAndPublishContent(string $title): Content
    {
        $contentService = $this->getIbexaTestCore()->getContentService();
        $contentTypeService = $this->getIbexaTestCore()->getContentTypeService();
        $contentType = $contentTypeService->loadContentTypeByIdentifier(self::CONTENT_TYPE_IDENTIFIER);

        $contentCreateStruct = $contentService->newContentCreateStruct($contentType, self::US_LANGUAGE_CODE);
        $contentCreateStruct->setField('title', $title);
        $contentDraft = $contentService->createContent(
            $contentCreateStruct,
            [$this->getIbexaTestCore()->getLocationService()->newLocationCreateStruct(2)],
        );

        return $contentService->publishVersion($contentDraft->getVersionInfo());
    }

    /**
     * @throws Exception
     */
    private function updateTitle(
        Content $draft,
        string $languageCode,
        ?string $title
    ): void {
        $contentUpdateStruct = new ContentUpdateStruct([
            'initialLanguageCode' => $languageCode,
        ]);
        $contentUpdateStruct->setField('title', $title);
        $this->getIbexaTestCore()->getContentService()->updateContent($draft->getVersionInfo(), $contentUpdateStruct);
    }

    private function createContentType(): void
    {
        $permissionResolver = $this->getIbexaTestCore()->getPermissionResolver();
        $contentTypeService = $this->getIbexaTestCore()->getContentTypeService();

        $typeCreate = $contentTypeService->newContentTypeCreateStruct(self::CONTENT_TYPE_IDENTIFIER);

        $typeCreate->mainLanguageCode = 'eng-US';
        $typeCreate->remoteId = '1234567890abcdef';
        $typeCreate->urlAliasSchema = '<title>';
        $typeCreate->nameSchema = '<title>';
        $typeCreate->names = [
            self::US_LANGUAGE_CODE => 'Some content type',
        ];
        $typeCreate->descriptions = [
            self::US_LANGUAGE_CODE => '',
        ];
        $typeCreate->creatorId = $permissionResolver->getCurrentUserReference()->getUserId();
        $typeCreate->creationDate = new DateTime();

        $typeCreate->addFieldDefinition(
            new FieldDefinitionCreateStruct(
                [
                    'fieldTypeIdentifier' => 'ezstring',
                    'identifier' => 'title',
                    'names' => ['eng-US' => 'Title'],
                    'isRequired' => false,
                    'isTranslatable' => true,
                ],
            )
        );

        $contentTypeDraft = $contentTypeService->createContentType(
            $typeCreate,
            [$contentTypeService->loadContentTypeGroupByIdentifier('Content')],
        );
        $contentTypeService->publishContentTypeDraft($contentTypeDraft);
    }
}
