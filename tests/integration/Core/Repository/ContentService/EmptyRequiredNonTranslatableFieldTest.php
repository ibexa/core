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

        $draft = $this->contentService->createContentDraft($content->getContentInfo());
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
     * The empty value stored in the translation is replaced with the main language value.
     *
     * @dataProvider provideDraftInitialLanguageCodes
     */
    public function testPublishVersionCopiesMainLanguageValueToTranslation(string $initialLanguageCode): void
    {
        $draft = $this->createDraftWithFieldMadeNonTranslatable('Code EN', null, $initialLanguageCode);

        $this->assertPublishedCodeFieldValues('Code EN', $draft);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDraftInitialLanguageCodes(): iterable
    {
        yield 'draft edited in the main language' => [self::ENG_US];
        yield 'draft edited in the translation' => [self::GER_DE];
    }

    public function testPublishFirstVersionCopiesMainLanguageValueToTranslation(): void
    {
        $contentType = $this->createContentType();
        $draft = $this->createDraft($contentType, [self::ENG_US => 'Code EN', self::GER_DE => null]);
        $this->makeCodeFieldRequiredAndNonTranslatable($contentType);

        $this->assertPublishedCodeFieldValues('Code EN', $draft);
    }

    public function testPublishOlderMainLanguageDraftCopiesItsValueToTranslation(): void
    {
        $olderDraft = $this->createDraftWithFieldMadeNonTranslatable('Code EN', null);
        $newerDraft = $this->contentService->createContentDraft($olderDraft->getContentInfo());
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->setField(self::CODE_FIELD, 'Newer code EN', self::ENG_US);
        $newerDraft = $this->contentService->updateContent($newerDraft->getVersionInfo(), $updateStruct);
        $this->contentService->publishVersion($newerDraft->getVersionInfo());

        $this->assertPublishedCodeFieldValues('Code EN', $olderDraft);
    }

    /**
     * The draft of the translation was created before the main language value was filled in and published.
     *
     * @dataProvider provideTranslationsToPublish
     *
     * @param string[] $translations
     */
    public function testOutdatedTranslationDraftUsesPublishedMainLanguageValue(array $translations): void
    {
        $contentType = $this->createContentType();
        $content = $this->createAndPublishContent($contentType, [self::ENG_US => null]);
        $this->makeCodeFieldRequiredAndNonTranslatable($contentType);
        $translationDraft = $this->createTranslationDraft($content, []);
        $this->publishMainLanguageCode($content, 'Code EN');

        // Without updating the draft
        $this->contentService->publishVersion($translationDraft->getVersionInfo(), $translations);
        $this->assertCodeFieldValues('Code EN', $translationDraft);
    }

    /**
     * @dataProvider provideTranslationsToPublish
     *
     * @param string[] $translations
     */
    public function testUpdateOutdatedTranslationDraft(array $translations): void
    {
        $contentType = $this->createContentType();
        $content = $this->createAndPublishContent($contentType, [self::ENG_US => null]);
        $this->makeCodeFieldRequiredAndNonTranslatable($contentType);
        $translationDraft = $this->createTranslationDraft($content, []);
        $this->publishMainLanguageCode($content, 'Code EN');

        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->initialLanguageCode = self::GER_DE;
        $updateStruct->setField(self::TITLE_FIELD, 'New title DE', self::GER_DE);
        $draft = $this->contentService->updateContent($translationDraft->getVersionInfo(), $updateStruct);

        $this->contentService->publishVersion($draft->getVersionInfo(), $translations);
        $this->assertCodeFieldValues('Code EN', $draft);
    }

    /**
     * @return iterable<string, array{string[]}>
     */
    public static function provideTranslationsToPublish(): iterable
    {
        yield 'all translations' => [[]];
        yield 'only the edited translation' => [[self::GER_DE]];
    }

    public function testUpdateTranslationDraftIsRejectedWhenPublishedValueWasEmptied(): void
    {
        $contentType = $this->createContentType();
        $content = $this->createAndPublishContent($contentType, [self::ENG_US => 'Code EN']);
        $translationDraft = $this->createTranslationDraft($content, null);
        $this->publishMainLanguageCode($content, null);
        $this->makeCodeFieldRequiredAndNonTranslatable($contentType);

        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->initialLanguageCode = self::GER_DE;
        $updateStruct->setField(self::TITLE_FIELD, 'New title DE', self::GER_DE);

        $this->assertCodeFieldErrors(
            [self::GER_DE => self::TRANSLATION_MESSAGE],
            fn (): Content => $this->contentService->updateContent($translationDraft->getVersionInfo(), $updateStruct)
        );
    }

    /**
     * @param string[]|null $fieldIdentifiersToValidate
     */
    private function createTranslationDraft(
        Content $content,
        ?array $fieldIdentifiersToValidate
    ): Content {
        $draft = $this->contentService->createContentDraft($content->getContentInfo());
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->initialLanguageCode = self::GER_DE;
        $updateStruct->setField(self::TITLE_FIELD, 'Title DE', self::GER_DE);

        return $this->contentService->updateContent(
            $draft->getVersionInfo(),
            $updateStruct,
            $fieldIdentifiersToValidate
        );
    }

    private function publishMainLanguageCode(
        Content $content,
        ?string $value
    ): void {
        $draft = $this->contentService->createContentDraft($content->getContentInfo());
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->setField(self::TITLE_FIELD, 'New title', self::ENG_US);
        $updateStruct->setField(self::CODE_FIELD, $value, self::ENG_US);
        $draft = $this->contentService->updateContent($draft->getVersionInfo(), $updateStruct);
        $this->contentService->publishVersion($draft->getVersionInfo());
    }

    private function assertPublishedCodeFieldValues(
        string $expectedValue,
        Content $draft
    ): void {
        $this->contentService->publishVersion(
            $this->contentService->loadVersionInfoById($draft->getId(), $draft->getVersionInfo()->getVersionNo())
        );

        $this->assertCodeFieldValues($expectedValue, $draft);
    }

    private function assertCodeFieldValues(
        string $expectedValue,
        Content $draft
    ): void {
        $content = $this->contentService->loadContent($draft->getId());
        self::assertSame($draft->getVersionInfo()->getVersionNo(), $content->getVersionInfo()->getVersionNo());
        self::assertTrue($content->getVersionInfo()->isPublished());
        foreach ([self::ENG_US, self::GER_DE] as $languageCode) {
            self::assertSame(
                $expectedValue,
                (string)$content->getFieldValue(self::CODE_FIELD, $languageCode),
                $languageCode
            );
        }
    }

    private function createDraftWithFieldMadeNonTranslatable(
        ?string $mainLanguageValue,
        ?string $translationValue,
        string $initialLanguageCode = self::ENG_US
    ): Content {
        $contentType = $this->createContentType();
        $content = $this->createAndPublishContent(
            $contentType,
            [self::ENG_US => $mainLanguageValue, self::GER_DE => $translationValue]
        );
        $this->makeCodeFieldRequiredAndNonTranslatable($contentType);

        return $this->contentService->createContentDraft(
            $content->getContentInfo(),
            null,
            null,
            $this->getRepository()->getContentLanguageService()->loadLanguage($initialLanguageCode)
        );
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
        return $this->contentService->publishVersion(
            $this->createDraft($contentType, $codeValues)->getVersionInfo()
        );
    }

    /**
     * @param array<string, string|null> $codeValues values of the "code" field by language code
     */
    private function createDraft(
        ContentType $contentType,
        array $codeValues
    ): Content {
        $createStruct = $this->contentService->newContentCreateStruct($contentType, self::ENG_US);
        foreach ($codeValues as $languageCode => $value) {
            $createStruct->setField(self::TITLE_FIELD, 'Title', $languageCode);
            $createStruct->setField(self::CODE_FIELD, $value, $languageCode);
        }

        return $this->contentService->createContent($createStruct);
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
