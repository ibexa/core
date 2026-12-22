<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\ContentService;

use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\ContentTypeService;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\ContentType\ContentType;
use Ibexa\Contracts\Core\Repository\Values\Translation\Message;
use Ibexa\Core\Base\Exceptions\ContentFieldValidationException;
use Ibexa\Core\FieldType\ValidationError;
use Ibexa\Tests\Integration\Core\Repository\BaseTest;

/**
 * @covers \Ibexa\Core\Repository\Validator\ContentCreateStructValidator
 * @covers \Ibexa\Core\Repository\Validator\ContentUpdateStructValidator
 * @covers \Ibexa\Core\Repository\Validator\VersionValidator
 */
final class EmptyRequiredNonTranslatableFieldTest extends BaseTest
{
    private const CONTENT_TYPE_IDENTIFIER = 'non_translatable_test';
    private const TITLE_FIELD = 'title';
    private const CODE_FIELD = 'code';
    private const ENG_US = 'eng-US';
    private const GER_DE = 'ger-DE';

    private const MAIN_LANGUAGE_MESSAGE = "Value for required field definition 'code' with language 'eng-US' is empty";
    private const TRANSLATION_MESSAGE = "Value for required field definition 'code' is empty in the main language 'eng-US'. "
        . "The field is not translatable and the 'ger-DE' translation uses the main language value, so fill it in the main language.";

    private ContentService $contentService;

    private ContentTypeService $contentTypeService;

    protected function setUp(): void
    {
        parent::setUp();

        $repository = $this->getRepository();
        $this->contentService = $repository->getContentService();
        $this->contentTypeService = $repository->getContentTypeService();
    }

    public function testCreateContent(): void
    {
        $contentType = $this->createContentType();
        $this->makeCodeFieldRequiredAndNonTranslatable($contentType);
        $contentType = $this->contentTypeService->loadContentTypeByIdentifier(self::CONTENT_TYPE_IDENTIFIER);

        $createStruct = $this->contentService->newContentCreateStruct($contentType, self::ENG_US);
        $createStruct->setField(self::TITLE_FIELD, 'Title EN', self::ENG_US);
        $createStruct->setField(self::TITLE_FIELD, 'Title DE', self::GER_DE);

        $this->assertCodeFieldErrors(
            [
                self::ENG_US => self::MAIN_LANGUAGE_MESSAGE,
                self::GER_DE => self::TRANSLATION_MESSAGE,
            ],
            fn (): Content => $this->contentService->createContent($createStruct)
        );
    }

    public function testUpdateContentTranslation(): void
    {
        $contentType = $this->createContentType();
        $content = $this->createAndPublishContent($contentType, [self::ENG_US => null]);
        $this->makeCodeFieldRequiredAndNonTranslatable($contentType);

        $draft = $this->contentService->createContentDraft($content->contentInfo);
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->initialLanguageCode = self::GER_DE;
        $updateStruct->setField(self::TITLE_FIELD, 'Title DE', self::GER_DE);

        $this->assertCodeFieldErrors(
            [self::GER_DE => self::TRANSLATION_MESSAGE],
            fn (): Content => $this->contentService->updateContent($draft->getVersionInfo(), $updateStruct)
        );
    }

    /**
     * The translation still stores its own value, from when the field was translatable.
     */
    public function testPublishVersionIsRejectedWhenOnlyTranslationHoldsValue(): void
    {
        $draft = $this->createDraftWithFieldMadeNonTranslatable(null, 'Code DE');

        $this->assertCodeFieldErrors(
            [
                self::ENG_US => self::MAIN_LANGUAGE_MESSAGE,
                self::GER_DE => self::TRANSLATION_MESSAGE,
            ],
            fn (): Content => $this->contentService->publishVersion($draft->getVersionInfo())
        );
    }

    /**
     * The empty value stored in the translation cannot be edited, so it must not block publishing.
     */
    public function testPublishVersionUsesMainLanguageValue(): void
    {
        $draft = $this->createDraftWithFieldMadeNonTranslatable('Code EN', null);

        $content = $this->contentService->publishVersion($draft->getVersionInfo());

        self::assertTrue($content->getVersionInfo()->isPublished());
    }

    private function createDraftWithFieldMadeNonTranslatable(
        ?string $mainLanguageValue,
        ?string $translationValue
    ): Content {
        $contentType = $this->createContentType();
        $content = $this->createAndPublishContent(
            $contentType,
            [self::ENG_US => $mainLanguageValue, self::GER_DE => $translationValue]
        );
        $this->makeCodeFieldRequiredAndNonTranslatable($contentType);

        return $this->contentService->createContentDraft($content->contentInfo);
    }

    private function createContentType(): ContentType
    {
        $createStruct = $this->contentTypeService->newContentTypeCreateStruct(self::CONTENT_TYPE_IDENTIFIER);
        $createStruct->mainLanguageCode = self::ENG_US;
        $createStruct->names = [self::ENG_US => self::CONTENT_TYPE_IDENTIFIER];
        foreach ([self::TITLE_FIELD, self::CODE_FIELD] as $position => $fieldIdentifier) {
            $fieldCreateStruct = $this->contentTypeService->newFieldDefinitionCreateStruct($fieldIdentifier, 'ezstring');
            $fieldCreateStruct->position = $position + 1;
            $createStruct->addFieldDefinition($fieldCreateStruct);
        }

        $this->contentTypeService->publishContentTypeDraft(
            $this->contentTypeService->createContentType(
                $createStruct,
                [$this->contentTypeService->loadContentTypeGroupByIdentifier('Content')]
            )
        );

        return $this->contentTypeService->loadContentTypeByIdentifier(self::CONTENT_TYPE_IDENTIFIER);
    }

    /**
     * @param array<string, string|null> $codeValues values of the "code" field by language code
     */
    private function createAndPublishContent(
        ContentType $contentType,
        array $codeValues
    ): Content {
        $createStruct = $this->contentService->newContentCreateStruct($contentType, self::ENG_US);
        foreach ($codeValues as $languageCode => $value) {
            $createStruct->setField(self::TITLE_FIELD, 'Title', $languageCode);
            $createStruct->setField(self::CODE_FIELD, $value, $languageCode);
        }

        return $this->contentService->publishVersion(
            $this->contentService->createContent($createStruct)->getVersionInfo()
        );
    }

    private function makeCodeFieldRequiredAndNonTranslatable(ContentType $contentType): void
    {
        $draft = $this->contentTypeService->createContentTypeDraft($contentType);
        $codeField = $draft->getFieldDefinition(self::CODE_FIELD);
        self::assertNotNull($codeField);

        $updateStruct = $this->contentTypeService->newFieldDefinitionUpdateStruct();
        $updateStruct->isRequired = true;
        $updateStruct->isTranslatable = false;

        $this->contentTypeService->updateFieldDefinition($draft, $codeField, $updateStruct);
        $this->contentTypeService->publishContentTypeDraft($draft);
    }

    /**
     * @param array<string, string> $expectedMessages messages by language code
     * @param callable(): Content $operation
     */
    private function assertCodeFieldErrors(
        array $expectedMessages,
        callable $operation
    ): void {
        try {
            $operation();
        } catch (ContentFieldValidationException $e) {
            $fieldErrors = $e->getFieldErrors();
            self::assertCount(1, $fieldErrors);

            $messages = [];
            foreach (reset($fieldErrors) as $languageCode => $error) {
                self::assertInstanceOf(ValidationError::class, $error);
                $message = $error->getTranslatableMessage();
                self::assertInstanceOf(Message::class, $message);
                $messages[$languageCode] = (string)$message;
            }
            self::assertEquals($expectedMessages, $messages);

            return;
        }

        self::fail('Expected ContentFieldValidationException to be thrown');
    }
}
