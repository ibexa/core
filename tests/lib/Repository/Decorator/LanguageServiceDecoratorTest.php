<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Repository\Decorator;

use Ibexa\Contracts\Core\Repository\Decorator\LanguageServiceDecorator;
use Ibexa\Contracts\Core\Repository\LanguageService;
use Ibexa\Contracts\Core\Repository\Values\Content\Language;
use Ibexa\Contracts\Core\Repository\Values\Content\LanguageCreateStruct;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LanguageServiceDecoratorTest extends TestCase
{
    protected function createDecorator(MockObject $service): LanguageService
    {
        return new class($service) extends LanguageServiceDecorator {};
    }

    protected function createServiceMock(): MockObject
    {
        return $this->createMock(LanguageService::class);
    }

    public function testCreateLanguageDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [self::createStub(LanguageCreateStruct::class)];

        $serviceMock->expects($this->once())->method('createLanguage')->with(...$parameters);

        $decoratedService->createLanguage(...$parameters);
    }

    public function testUpdateLanguageNameDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [
            self::createStub(Language::class),
            'random_value_5ced05ce0e4e45.35668562',
        ];

        $serviceMock->expects($this->once())->method('updateLanguageName')->with(...$parameters);

        $decoratedService->updateLanguageName(...$parameters);
    }

    public function testEnableLanguageDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [self::createStub(Language::class)];

        $serviceMock->expects($this->once())->method('enableLanguage')->with(...$parameters);

        $decoratedService->enableLanguage(...$parameters);
    }

    public function testDisableLanguageDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [self::createStub(Language::class)];

        $serviceMock->expects($this->once())->method('disableLanguage')->with(...$parameters);

        $decoratedService->disableLanguage(...$parameters);
    }

    public function testLoadLanguageDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = ['random_value_5ced05ce0e4f44.11240129'];

        $serviceMock->expects($this->once())->method('loadLanguage')->with(...$parameters);

        $decoratedService->loadLanguage(...$parameters);
    }

    public function testLoadLanguagesDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [];

        $serviceMock->expects($this->once())->method('loadLanguages')->with(...$parameters);

        $decoratedService->loadLanguages(...$parameters);
    }

    public function testLoadLanguageByIdDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [100];

        $serviceMock->expects($this->once())->method('loadLanguageById')->with(...$parameters);

        $decoratedService->loadLanguageById(...$parameters);
    }

    public function testLoadLanguageListByCodeDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [['random_value_5ced05ce0e4fb1.09879860']];

        $serviceMock->expects($this->once())->method('loadLanguageListByCode')->with(...$parameters);

        $decoratedService->loadLanguageListByCode(...$parameters);
    }

    public function testLoadLanguageListByIdDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [['random_value_5ced05ce0e4fd1.13022531']];

        $serviceMock->expects($this->once())->method('loadLanguageListById')->with(...$parameters);

        $decoratedService->loadLanguageListById(...$parameters);
    }

    public function testDeleteLanguageDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [self::createStub(Language::class)];

        $serviceMock->expects($this->once())->method('deleteLanguage')->with(...$parameters);

        $decoratedService->deleteLanguage(...$parameters);
    }

    public function testGetDefaultLanguageCodeDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [];

        $serviceMock->expects($this->once())->method('getDefaultLanguageCode')->with(...$parameters);

        $decoratedService->getDefaultLanguageCode(...$parameters);
    }

    public function testGetConfiguredLanguageCodesDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [];

        $serviceMock->expects($this->once())->method('getConfiguredLanguageCodes')->with(...$parameters);

        $decoratedService->getConfiguredLanguageCodes(...$parameters);
    }

    public function testNewLanguageCreateStructDecorator(): void
    {
        $serviceMock = $this->createServiceMock();
        $decoratedService = $this->createDecorator($serviceMock);

        $parameters = [];

        $serviceMock->expects($this->once())->method('newLanguageCreateStruct')->with(...$parameters);

        $decoratedService->newLanguageCreateStruct(...$parameters);
    }
}
