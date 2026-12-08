<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Search\Legacy\Content\Common\Gateway;

use Doctrine\DBAL\ParameterType;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\LanguagePriorityConditionBuilder;
use Ibexa\Tests\Core\Persistence\Legacy\Content\LanguageHandlerMock;
use Ibexa\Tests\Core\Persistence\Legacy\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(LanguagePriorityConditionBuilder::class)]
final class LanguagePriorityConditionBuilderTest extends TestCase
{
    public function testLoadLanguageIdsKeepsTheOrderOfTheCodes(): void
    {
        self::assertSame([8, 2, 4], $this->createBuilder()->loadLanguageIds(['ger-DE', 'eng-US', 'eng-GB']));
    }

    public function testLoadLanguageIdsThrowsOnAMissingLanguage(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('fre-FR');

        $this->createBuilder()->loadLanguageIds(['eng-US', 'fre-FR']);
    }

    /**
     * @param string[] $languages
     * @param list<int> $expectedLanguageIds
     */
    #[DataProvider('provideLanguageFilters')]
    public function testResolveMatchedLanguageIdsPicksTheFirstTranslationInTheLanguageFilter(
        array $languages,
        array $expectedLanguageIds
    ): void {
        $connection = $this->getDatabaseConnection();
        $this->insertLanguages();
        $rows = [];
        foreach ([1 => [8, 2], 2 => [4], 3 => [2, 4]] as $contentId => $languageIds) {
            $connection->insert('ibexa_content', ['id' => $contentId, 'initial_language_id' => $languageIds[0]]);
            foreach ($languageIds as $languageId) {
                $connection->insert('ibexa_content_translation', ['content_id' => $contentId, 'language_id' => $languageId]);
            }
            $rows[] = ['contentobject_id' => $contentId, 'matched_language_id' => $languageIds[0]];
        }
        $rows[] = end($rows);

        $rows = $this->createBuilder()->resolveMatchedLanguageIds($rows, ['languages' => $languages], 'contentobject_id');

        self::assertSame($expectedLanguageIds, array_column($rows, 'matched_language_id'));
    }

    /**
     * @return iterable<string, array{string[], list<int>}>
     */
    public static function provideLanguageFilters(): iterable
    {
        yield 'no language filter' => [[], [8, 4, 2, 2]];
        yield 'eng-GB before eng-US' => [['eng-GB', 'eng-US'], [2, 4, 4, 4]];
        yield 'eng-US before ger-DE' => [['eng-US', 'ger-DE'], [2, 4, 2, 2]];
        yield 'only ger-DE, main language for the rest' => [['ger-DE'], [8, 4, 2, 2]];
    }

    /**
     * @param list<int> $expectedContentIds
     */
    #[DataProvider('provideMatchedContent')]
    public function testBuildTranslationConditionMatchesContentTranslatedIntoTheLanguages(
        bool $matchAlwaysAvailable,
        array $expectedContentIds
    ): void {
        $connection = $this->getDatabaseConnection();
        $this->insertLanguages();
        foreach ([1 => [2, false], 2 => [8, true], 3 => [8, false]] as $contentId => [$languageId, $alwaysAvailable]) {
            $connection->insert(
                'ibexa_content',
                ['id' => $contentId, 'initial_language_id' => $languageId, 'always_available' => $alwaysAvailable],
                ['always_available' => ParameterType::BOOLEAN]
            );
            $connection->insert(
                'ibexa_content_translation',
                ['content_id' => $contentId, 'language_id' => $languageId]
            );
        }

        $query = $connection->createQueryBuilder();
        $query
            ->select('c.id')
            ->from('ibexa_content', 'c')
            ->where($this->createBuilder()->buildTranslationCondition($query, [2, 4], $matchAlwaysAvailable))
            ->orderBy('c.id');

        self::assertSame($expectedContentIds, array_map('intval', $query->executeQuery()->fetchFirstColumn()));
    }

    /**
     * @return iterable<string, array{bool, list<int>}>
     */
    public static function provideMatchedContent(): iterable
    {
        yield 'translated into the languages' => [false, [1]];
        yield 'translated into the languages or always available' => [true, [1, 2]];
    }

    #[DataProvider('provideTranslationConditions')]
    public function testBuildTranslationConditionKeepsTheAlwaysAvailableAlternativeInsideTheExists(
        bool $matchAlwaysAvailable,
        string $expectedCondition
    ): void {
        $query = $this->getDatabaseConnection()->createQueryBuilder();

        self::assertSame(
            $expectedCondition,
            $this->createBuilder()->buildTranslationCondition($query, [2, 4], $matchAlwaysAvailable)
        );
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function provideTranslationConditions(): iterable
    {
        yield 'translated into the languages' => [
            false,
            'EXISTS (SELECT 1 FROM ibexa_content_translation ct WHERE (ct.content_id = c.id)'
            . ' AND (ct.language_id IN (:dcValue1)))',
        ];
        yield 'translated into the languages or always available' => [
            true,
            'EXISTS (SELECT 1 FROM ibexa_content_translation ct WHERE (ct.content_id = c.id)'
            . ' AND ((ct.language_id IN (:dcValue1)) OR (c.always_available = :dcValue2)))',
        ];
    }

    private function insertLanguages(): void
    {
        foreach ([2 => 'eng-US', 4 => 'eng-GB', 8 => 'ger-DE'] as $languageId => $locale) {
            $this->getDatabaseConnection()->insert(
                'ibexa_content_language',
                ['id' => $languageId, 'disabled' => 0, 'locale' => $locale, 'name' => $locale]
            );
        }
    }

    private function createBuilder(): LanguagePriorityConditionBuilder
    {
        return new LanguagePriorityConditionBuilder($this->getDatabaseConnection(), new LanguageHandlerMock());
    }
}
