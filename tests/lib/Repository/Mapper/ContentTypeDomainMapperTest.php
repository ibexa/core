<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Repository\Mapper;

use Ibexa\Contracts\Core\FieldType\FieldType as FieldTypeInterface;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as SPILanguageHandler;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler as SPITypeHandler;
use Ibexa\Contracts\Core\Repository\Values\ContentType\FieldDefinitionUpdateStruct;
use Ibexa\Core\Base\Exceptions\ContentTypeFieldDefinitionValidationException;
use Ibexa\Core\FieldType\FieldTypeRegistry;
use Ibexa\Core\FieldType\TextLine\Value as TextLineValue;
use Ibexa\Core\FieldType\ValidationError;
use Ibexa\Core\Repository\Mapper\ContentTypeDomainMapper;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinition;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\Repository\Mapper\ContentTypeDomainMapper
 */
final class ContentTypeDomainMapperTest extends TestCase
{
    private const FIELD_TYPE_IDENTIFIER = 'ezstring';

    private ContentTypeDomainMapper $mapper;

    /** @var FieldTypeRegistry&Stub */
    private FieldTypeRegistry $fieldTypeRegistry;

    protected function setUp(): void
    {
        $this->fieldTypeRegistry = $this->createStub(FieldTypeRegistry::class);

        $this->mapper = new ContentTypeDomainMapper(
            $this->createStub(SPITypeHandler::class),
            $this->createStub(SPILanguageHandler::class),
            $this->fieldTypeRegistry,
        );
    }

    public function testBuildSPIFieldDefinitionFromUpdateStructPreservesDefaultValueWhenNotSet(): void
    {
        $existingDefaultValue = new TextLineValue('Foo');
        $persistedValue = new FieldValue(['data' => 'Foo']);

        $this->configureFieldTypeRegistry($existingDefaultValue, $persistedValue);

        $updateStruct = new FieldDefinitionUpdateStruct();
        $updateStruct->position = 100;

        $spiFieldDefinition = $this->mapper->buildSPIFieldDefinitionFromUpdateStruct(
            $updateStruct,
            $this->buildFieldDefinition($existingDefaultValue),
            'eng-GB'
        );

        self::assertSame($persistedValue, $spiFieldDefinition->defaultValue);
        self::assertSame(100, $spiFieldDefinition->position);
        self::assertSame('eng-GB', $spiFieldDefinition->mainLanguageCode);
    }

    /**
     * @dataProvider provideExplicitDefaultValues
     */
    public function testBuildSPIFieldDefinitionFromUpdateStructOverridesDefaultValueWhenExplicitlySet(
        TextLineValue $newDefaultValue,
        FieldValue $persistedValue
    ): void {
        $this->configureFieldTypeRegistry($newDefaultValue, $persistedValue);

        $updateStruct = new FieldDefinitionUpdateStruct();
        $updateStruct->defaultValue = $newDefaultValue;

        $spiFieldDefinition = $this->mapper->buildSPIFieldDefinitionFromUpdateStruct(
            $updateStruct,
            $this->buildFieldDefinition(new TextLineValue('Foo')),
            'eng-GB'
        );

        self::assertSame($persistedValue, $spiFieldDefinition->defaultValue);
    }

    /**
     * @return iterable<string, array{TextLineValue, FieldValue}>
     */
    public function provideExplicitDefaultValues(): iterable
    {
        yield 'new non-empty value overrides the existing default value' => [
            new TextLineValue('Bar'),
            new FieldValue(['data' => 'Bar']),
        ];

        yield 'empty value clears the existing default value' => [
            new TextLineValue(''),
            new FieldValue(['data' => '']),
        ];
    }

    public function testBuildSPIFieldDefinitionFromUpdateStructThrowsWhenFieldTypeIsNotSearchable(): void
    {
        $fieldType = $this->createStub(FieldTypeInterface::class);
        $fieldType->method('isSearchable')->willReturn(false);
        $fieldType->method('validateValidatorConfiguration')->willReturn([]);
        $fieldType->method('validateFieldSettings')->willReturn([]);

        $this->fieldTypeRegistry
            ->method('getFieldType')
            ->willReturnMap([[self::FIELD_TYPE_IDENTIFIER, $fieldType]]);

        $updateStruct = new FieldDefinitionUpdateStruct();
        $updateStruct->isSearchable = true;

        $exception = null;
        try {
            $this->mapper->buildSPIFieldDefinitionFromUpdateStruct(
                $updateStruct,
                $this->buildFieldDefinition(new TextLineValue('Foo')),
                'eng-GB'
            );
        } catch (ContentTypeFieldDefinitionValidationException $e) {
            $exception = $e;
        }

        self::assertInstanceOf(ContentTypeFieldDefinitionValidationException::class, $exception);
        self::assertEquals(
            [
                new ValidationError(
                    "FieldType '%fieldTypeIdentifier%' is not searchable",
                    null,
                    ['%fieldTypeIdentifier%' => self::FIELD_TYPE_IDENTIFIER]
                ),
            ],
            $exception->getFieldErrors()
        );
    }

    public function testBuildSPIFieldDefinitionUpdateDoesNotFallBackToExistingDefaultValue(): void
    {
        $persistedValue = new FieldValue(['data' => null]);

        $this->configureFieldTypeRegistry(null, $persistedValue);

        $spiFieldDefinition = $this->mapper->buildSPIFieldDefinitionUpdate(
            new FieldDefinitionUpdateStruct(),
            $this->buildFieldDefinition(new TextLineValue('Foo'))
        );

        self::assertSame($persistedValue, $spiFieldDefinition->defaultValue);
        self::assertNull($spiFieldDefinition->mainLanguageCode);
    }

    private function buildFieldDefinition(TextLineValue $defaultValue): FieldDefinition
    {
        return new FieldDefinition([
            'id' => 1,
            'identifier' => 'my_name',
            'fieldTypeIdentifier' => self::FIELD_TYPE_IDENTIFIER,
            'defaultValue' => $defaultValue,
            'isTranslatable' => false,
            'isRequired' => false,
            'isInfoCollector' => false,
            'isThumbnail' => false,
            'isSearchable' => true,
            'position' => 1,
        ]);
    }

    private function configureFieldTypeRegistry(
        ?TextLineValue $expectedInput,
        FieldValue $persistedValue
    ): void {
        $acceptedValue = $expectedInput ?? new TextLineValue();

        $fieldType = $this->createMock(FieldTypeInterface::class);
        $fieldType->method('validateValidatorConfiguration')->willReturn([]);
        $fieldType->method('validateFieldSettings')->willReturn([]);
        $fieldType->method('isSearchable')->willReturn(true);
        $fieldType
            ->expects(self::once())
            ->method('acceptValue')
            ->with(self::identicalTo($expectedInput))
            ->willReturn($acceptedValue);
        $fieldType
            ->expects(self::once())
            ->method('toPersistenceValue')
            ->with($acceptedValue)
            ->willReturn($persistedValue);

        $this->fieldTypeRegistry
            ->method('getFieldType')
            ->willReturnMap([[self::FIELD_TYPE_IDENTIFIER, $fieldType]]);
    }
}
