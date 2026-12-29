<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\ContentService;

use FilesystemIterator;
use Ibexa\Contracts\Core\FieldType\Value;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\ContentTypeService;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\ContentType\ContentType;
use Ibexa\Core\Base\Exceptions\ContentFieldValidationException;
use Ibexa\Core\FieldType\BinaryBase\Value as BinaryBaseValue;
use Ibexa\Core\FieldType\BinaryFile\Value as BinaryFileValue;
use Ibexa\Core\FieldType\Image\Value as ImageValue;
use Ibexa\Core\FieldType\Media\Value as MediaValue;
use Ibexa\Core\FieldType\TextLine\Value as TextLineValue;
use Ibexa\Tests\Integration\Core\Repository\BaseTest;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * @covers \Ibexa\Core\Repository\ContentService::publishVersion
 */
final class PublishNonTranslatableFieldsTest extends BaseTest
{
    private const CONTENT_TYPE_IDENTIFIER = 'publish_non_translatable_test';
    private const TITLE_FIELD = 'title';
    private const TESTED_FIELD = 'tested';
    private const ENG_US = 'eng-US';
    private const ENG_GB = 'eng-GB';
    private const GER_DE = 'ger-DE';
    private const LANGUAGES = [self::ENG_US, self::GER_DE, self::ENG_GB];
    private const IMAGE_PATH = __DIR__ . '/../FieldType/_fixtures/image.jpg';

    private ContentService $contentService;

    private ContentTypeService $contentTypeService;

    protected function setUp(): void
    {
        parent::setUp();

        $repository = $this->getRepository();
        $this->contentService = $repository->getContentService();
        $this->contentTypeService = $repository->getContentTypeService();
    }

    /**
     * @dataProvider provideFileValues
     */
    public function testEmptyMainLanguageFileReplacesTranslationFiles(
        string $fieldTypeIdentifier,
        Value $value
    ): void {
        $contentType = $this->createContentType();
        $this->addTestedField($contentType, $fieldTypeIdentifier, true);
        $content = $this->createAndPublishContent([self::GER_DE => $value, self::ENG_GB => $value]);
        $this->updateFieldDefinition(self::TESTED_FIELD, ['isTranslatable' => false]);

        $draft = $this->contentService->createContentDraft($content->getContentInfo());
        $content = $this->publish($draft);

        $fieldType = $this->getRepository()->getFieldTypeService()->getFieldType($fieldTypeIdentifier);
        foreach (self::LANGUAGES as $languageCode) {
            $publishedValue = $content->getFieldValue(self::TESTED_FIELD, $languageCode);
            self::assertNotNull($publishedValue);
            self::assertTrue($fieldType->isEmptyValue($publishedValue), $languageCode);
        }
    }

    /**
     * @return iterable<string, array{string, Value}>
     */
    public static function provideFileValues(): iterable
    {
        $data = [
            'inputUri' => self::IMAGE_PATH,
            'fileName' => 'file.jpg',
            'fileSize' => filesize(self::IMAGE_PATH),
        ];

        yield 'binary file' => ['ezbinaryfile', new BinaryFileValue($data)];
        yield 'media' => ['ezmedia', new MediaValue($data)];
    }

    public function testFieldAddedAfterCreatingDraftIsFilledInAllTranslations(): void
    {
        $contentType = $this->createContentType();
        $content = $this->createAndPublishContent([]);
        $translationDraft = $this->contentService->createContentDraft(
            $content->getContentInfo(),
            null,
            null,
            $this->getRepository()->getContentLanguageService()->loadLanguage(self::GER_DE)
        );

        $this->addTestedField($contentType, 'ezstring', false);
        $mainDraft = $this->contentService->createContentDraft($content->getContentInfo());
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->setField(self::TESTED_FIELD, 'New value', self::ENG_US);
        $this->publish($this->contentService->updateContent($mainDraft->getVersionInfo(), $updateStruct));

        $content = $this->publish($translationDraft);

        foreach (self::LANGUAGES as $languageCode) {
            self::assertSame(
                'New value',
                (string)$content->getFieldValue(self::TESTED_FIELD, $languageCode),
                $languageCode
            );
        }
    }

    /**
     * The name schema uses the non-translatable field, ger-DE was published after creating the draft.
     */
    public function testTranslationMissingInDraftUsesPublishedValueAndName(): void
    {
        $this->addTestedField($this->createContentType(), 'ezstring', false);
        $typeDraft = $this->contentTypeService->createContentTypeDraft($this->loadContentType());
        $typeUpdateStruct = $this->contentTypeService->newContentTypeUpdateStruct();
        $typeUpdateStruct->nameSchema = '<title> <tested>';
        $this->contentTypeService->updateContentTypeDraft($typeDraft, $typeUpdateStruct);
        $this->contentTypeService->publishContentTypeDraft($typeDraft);

        $content = $this->createAndPublishContent(
            [self::ENG_US => new TextLineValue('old')],
            [self::ENG_US, self::ENG_GB]
        );
        $translationDraft = $this->contentService->createContentDraft(
            $content->getContentInfo(),
            null,
            null,
            $this->getRepository()->getContentLanguageService()->loadLanguage(self::ENG_GB)
        );

        $mainDraft = $this->contentService->createContentDraft($content->getContentInfo());
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->setField(self::TESTED_FIELD, 'new', self::ENG_US);
        $updateStruct->setField(self::TITLE_FIELD, 'Title', self::GER_DE);
        $this->publish($this->contentService->updateContent($mainDraft->getVersionInfo(), $updateStruct));

        $content = $this->publish($translationDraft);

        self::assertEqualsCanonicalizing(self::LANGUAGES, $content->getVersionInfo()->getLanguageCodes());
        foreach (self::LANGUAGES as $languageCode) {
            self::assertSame('new', (string)$content->getFieldValue(self::TESTED_FIELD, $languageCode), $languageCode);
            self::assertSame('Title new', $content->getVersionInfo()->getName($languageCode), $languageCode);
        }
    }

    public function testImageUsedByTranslationSurvivesDeletingMainLanguage(): void
    {
        $contentType = $this->createContentType();
        $this->addTestedField($contentType, 'ezimage', false);
        $content = $this->createAndPublishContent([
            self::ENG_US => new ImageValue([
                'inputUri' => self::IMAGE_PATH,
                'fileName' => 'image.jpg',
                'fileSize' => filesize(self::IMAGE_PATH),
                'alternativeText' => 'Image',
            ]),
        ]);
        $this->assertTranslationImageExists($content);
        $firstVersionNo = $content->getVersionInfo()->getVersionNo();

        $draft = $this->contentService->createContentDraft($content->getContentInfo());
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->setField(self::TITLE_FIELD, 'New title', self::ENG_US);
        $content = $this->publish($this->contentService->updateContent($draft->getVersionInfo(), $updateStruct));

        $this->contentService->deleteVersion(
            $this->contentService->loadVersionInfoById($content->getId(), $firstVersionNo)
        );
        $metadataUpdateStruct = $this->contentService->newContentMetadataUpdateStruct();
        $metadataUpdateStruct->mainLanguageCode = self::GER_DE;
        $this->contentService->updateContentMetadata($content->getContentInfo(), $metadataUpdateStruct);
        $this->contentService->deleteTranslation(
            $this->contentService->loadContentInfo($content->getId()),
            self::ENG_US
        );

        $this->assertTranslationImageExists($this->contentService->loadContent($content->getId()));
    }

    /**
     * @dataProvider provideFieldTypesStoringFiles
     */
    public function testReplacingFileDoesNotLeaveOrphanedFiles(string $fieldTypeIdentifier): void
    {
        $initialFiles = $this->getStoredFiles();
        $this->addTestedField($this->createContentType(), $fieldTypeIdentifier, false);
        $content = $this->createAndPublishContent([
            self::ENG_US => $this->createFileValue($fieldTypeIdentifier, 'image.jpg'),
        ]);

        $draft = $this->createDraftWithReplacedFile($content, $fieldTypeIdentifier);
        self::assertCount(2, array_diff($this->getStoredFiles(), $initialFiles), 'One file per version is expected');

        // Saving the draft again, with the value it already has
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->setField(
            self::TESTED_FIELD,
            $draft->getFieldValue(self::TESTED_FIELD, self::ENG_US),
            self::ENG_US
        );
        $this->publish($this->contentService->updateContent($draft->getVersionInfo(), $updateStruct));

        $this->contentService->deleteVersion($this->contentService->loadVersionInfoById($content->getId(), 1));
        $this->assertAllLanguagesUseSameFile($this->contentService->loadContent($content->getId()));
        self::assertCount(1, array_diff($this->getStoredFiles(), $initialFiles));

        $this->contentService->deleteContent($this->contentService->loadContentInfo($content->getId()));
        self::assertSame([], array_diff($this->getStoredFiles(), $initialFiles));
    }

    /**
     * @dataProvider provideFieldTypesStoringFiles
     */
    public function testAddingTranslationWhileReplacingFile(string $fieldTypeIdentifier): void
    {
        $this->addTestedField($this->createContentType(), $fieldTypeIdentifier, false);
        $content = $this->createAndPublishContent(
            [self::ENG_US => $this->createFileValue($fieldTypeIdentifier, 'image.jpg')],
            [self::ENG_US]
        );

        $draft = $this->contentService->createContentDraft($content->getContentInfo());
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->setField(self::TITLE_FIELD, 'Titel', self::GER_DE);
        $updateStruct->setField(
            self::TESTED_FIELD,
            $this->createFileValue($fieldTypeIdentifier, 'image.png'),
            self::ENG_US
        );
        $draft = $this->contentService->updateContent($draft->getVersionInfo(), $updateStruct);

        $this->assertAllLanguagesUseSameFile($this->publish($draft));
    }

    /**
     * @dataProvider provideFieldTypesStoringFiles
     */
    public function testRejectedPublishingKeepsDraftFiles(string $fieldTypeIdentifier): void
    {
        $this->addTestedField($this->createContentType(), $fieldTypeIdentifier, true);
        $values = [];
        foreach (self::LANGUAGES as $languageCode) {
            $values[$languageCode] = $this->createFileValue($fieldTypeIdentifier, 'image.jpg');
        }
        $draft = $this->createDraft($values, self::LANGUAGES, '');
        $this->updateFieldDefinition(self::TESTED_FIELD, ['isTranslatable' => false]);
        $this->updateFieldDefinition(self::TITLE_FIELD, ['isRequired' => true]);
        $draftFiles = $this->getStoredFiles();

        try {
            $this->contentService->publishVersion($draft->getVersionInfo());
            self::fail('Expected ContentFieldValidationException to be thrown');
        } catch (ContentFieldValidationException $e) {
            self::assertSame($draftFiles, $this->getStoredFiles());
        }
    }

    /**
     * The draft is the only version using its file, the published version already uses another one.
     *
     * @dataProvider provideFieldTypesStoringFiles
     */
    public function testRejectedPublishingOfOutdatedTranslationDraftKeepsDraftFiles(string $fieldTypeIdentifier): void
    {
        $this->addTestedField($this->createContentType(), $fieldTypeIdentifier, false);
        $content = $this->createAndPublishContent([
            self::ENG_US => $this->createFileValue($fieldTypeIdentifier, 'image.jpg'),
        ]);
        $firstVersionNo = $content->getVersionInfo()->getVersionNo();

        $translationDraft = $this->contentService->createContentDraft($content->getContentInfo());
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->initialLanguageCode = self::GER_DE;
        $updateStruct->setField(self::TITLE_FIELD, '', self::GER_DE);
        $translationDraft = $this->contentService->updateContent($translationDraft->getVersionInfo(), $updateStruct);

        $this->publish($this->createDraftWithReplacedFile($content, $fieldTypeIdentifier));
        $this->contentService->deleteVersion(
            $this->contentService->loadVersionInfoById($content->getId(), $firstVersionNo)
        );
        $this->updateFieldDefinition(self::TITLE_FIELD, ['isRequired' => true]);
        $storedFiles = $this->getStoredFiles();

        try {
            $this->contentService->publishVersion($translationDraft->getVersionInfo());
            self::fail('Expected ContentFieldValidationException to be thrown');
        } catch (ContentFieldValidationException $e) {
            self::assertSame($storedFiles, $this->getStoredFiles());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFieldTypesStoringFiles(): iterable
    {
        yield 'image' => ['ezimage'];
        yield 'binary file' => ['ezbinaryfile'];
        yield 'media' => ['ezmedia'];
    }

    /**
     * @dataProvider provideNonTranslatableFieldPresence
     */
    public function testPublishingSelectedTranslationKeepsDraftCreator(bool $hasNonTranslatableField): void
    {
        $contentType = $this->createContentType();
        if ($hasNonTranslatableField) {
            $this->addTestedField($contentType, 'ezstring', false);
        }
        $content = $this->createAndPublishContent([]);
        $creator = $this->createUserVersion1();

        $draft = $this->contentService->createContentDraft($content->getContentInfo(), null, $creator);
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->creatorId = $creator->getUserId();
        foreach (self::LANGUAGES as $languageCode) {
            $updateStruct->setField(self::TITLE_FIELD, 'New title', $languageCode);
        }
        $draft = $this->contentService->updateContent($draft->getVersionInfo(), $updateStruct);
        self::assertSame($creator->getUserId(), $draft->getVersionInfo()->creatorId);

        $this->contentService->publishVersion($draft->getVersionInfo(), [self::GER_DE]);

        self::assertSame(
            $creator->getUserId(),
            $this->contentService->loadContent($content->getId())->getVersionInfo()->creatorId
        );
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideNonTranslatableFieldPresence(): iterable
    {
        yield 'with a non-translatable field' => [true];
        yield 'without non-translatable fields' => [false];
    }

    private function createFileValue(
        string $fieldTypeIdentifier,
        string $fileName
    ): Value {
        $path = dirname(self::IMAGE_PATH) . '/' . $fileName;
        $data = ['inputUri' => $path, 'fileName' => $fileName, 'fileSize' => filesize($path)];

        switch ($fieldTypeIdentifier) {
            case 'ezimage':
                return new ImageValue($data);
            case 'ezmedia':
                return new MediaValue($data);
            default:
                return new BinaryFileValue($data);
        }
    }

    private function createDraftWithReplacedFile(
        Content $content,
        string $fieldTypeIdentifier
    ): Content {
        $draft = $this->contentService->createContentDraft($content->getContentInfo());
        $updateStruct = $this->contentService->newContentUpdateStruct();
        $updateStruct->setField(
            self::TESTED_FIELD,
            $this->createFileValue($fieldTypeIdentifier, 'image.png'),
            self::ENG_US
        );

        return $this->contentService->updateContent($draft->getVersionInfo(), $updateStruct);
    }

    private function assertAllLanguagesUseSameFile(Content $content): void
    {
        $mainFileId = $this->getFileId($content, self::ENG_US);
        self::assertNotEmpty($mainFileId);
        foreach ($content->getVersionInfo()->getLanguageCodes() as $languageCode) {
            self::assertSame($mainFileId, $this->getFileId($content, $languageCode), $languageCode);
        }
    }

    private function getFileId(
        Content $content,
        string $languageCode
    ): ?string {
        $value = $content->getFieldValue(self::TESTED_FIELD, $languageCode);
        self::assertTrue($value instanceof ImageValue || $value instanceof BinaryBaseValue);

        return $value->id;
    }

    /**
     * @return string[]
     */
    private function getStoredFiles(): array
    {
        $rootDir = $this->getConfigValue('ibexa.io.dir.root');
        if (!is_dir($rootDir)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($rootDir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            $files[] = $file->getPathname();
        }
        sort($files);

        return $files;
    }

    private function assertTranslationImageExists(Content $content): void
    {
        $value = $content->getFieldValue(self::TESTED_FIELD, self::GER_DE);
        self::assertInstanceOf(ImageValue::class, $value);
        self::assertNotNull($value->uri);

        $storageDir = $this->getConfigValue('ibexa.io.dir.storage');
        self::assertFileExists(
            $this->getConfigValue('ibexa.io.dir.root') . str_replace($storageDir, '', ltrim($value->uri, '/'))
        );
    }

    private function publish(Content $draft): Content
    {
        $this->contentService->publishVersion($draft->getVersionInfo());

        return $this->contentService->loadContent($draft->getId());
    }

    private function createContentType(): ContentType
    {
        $createStruct = $this->contentTypeService->newContentTypeCreateStruct(self::CONTENT_TYPE_IDENTIFIER);
        $createStruct->mainLanguageCode = self::ENG_US;
        $createStruct->names = [self::ENG_US => self::CONTENT_TYPE_IDENTIFIER];
        $createStruct->nameSchema = '<title>';
        $createStruct->addFieldDefinition(
            $this->contentTypeService->newFieldDefinitionCreateStruct(self::TITLE_FIELD, 'ezstring')
        );

        $this->contentTypeService->publishContentTypeDraft(
            $this->contentTypeService->createContentType(
                $createStruct,
                [$this->contentTypeService->loadContentTypeGroupByIdentifier('Content')]
            )
        );

        return $this->loadContentType();
    }

    private function loadContentType(): ContentType
    {
        return $this->contentTypeService->loadContentTypeByIdentifier(self::CONTENT_TYPE_IDENTIFIER);
    }

    private function addTestedField(
        ContentType $contentType,
        string $fieldTypeIdentifier,
        bool $isTranslatable
    ): void {
        $draft = $this->contentTypeService->createContentTypeDraft($contentType);
        $createStruct = $this->contentTypeService->newFieldDefinitionCreateStruct(
            self::TESTED_FIELD,
            $fieldTypeIdentifier
        );
        $createStruct->isTranslatable = $isTranslatable;
        $createStruct->position = 2;
        $this->contentTypeService->addFieldDefinition($draft, $createStruct);
        $this->contentTypeService->publishContentTypeDraft($draft);
    }

    /**
     * @param array<string, bool> $properties
     */
    private function updateFieldDefinition(
        string $fieldIdentifier,
        array $properties
    ): void {
        $draft = $this->contentTypeService->createContentTypeDraft($this->loadContentType());
        $fieldDefinition = $draft->getFieldDefinition($fieldIdentifier);
        self::assertNotNull($fieldDefinition);

        $updateStruct = $this->contentTypeService->newFieldDefinitionUpdateStruct();
        foreach ($properties as $name => $value) {
            $updateStruct->{$name} = $value;
        }
        $this->contentTypeService->updateFieldDefinition($draft, $fieldDefinition, $updateStruct);
        $this->contentTypeService->publishContentTypeDraft($draft);
    }

    /**
     * @param array<string, Value> $testedFieldValues values of the tested field by language code
     * @param string[] $languageCodes
     */
    private function createAndPublishContent(
        array $testedFieldValues,
        array $languageCodes = self::LANGUAGES
    ): Content {
        return $this->publish($this->createDraft($testedFieldValues, $languageCodes, 'Title'));
    }

    /**
     * @param array<string, Value> $testedFieldValues values of the tested field by language code
     * @param string[] $languageCodes
     */
    private function createDraft(
        array $testedFieldValues,
        array $languageCodes,
        string $title
    ): Content {
        $createStruct = $this->contentService->newContentCreateStruct($this->loadContentType(), self::ENG_US);
        foreach ($languageCodes as $languageCode) {
            $createStruct->setField(self::TITLE_FIELD, $title, $languageCode);
        }
        foreach ($testedFieldValues as $languageCode => $value) {
            $createStruct->setField(self::TESTED_FIELD, $value, $languageCode);
        }
        $locationCreateStruct = $this->getRepository()->getLocationService()->newLocationCreateStruct(2);

        return $this->contentService->createContent($createStruct, [$locationCreateStruct]);
    }
}
