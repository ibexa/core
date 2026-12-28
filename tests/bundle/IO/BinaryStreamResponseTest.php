<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\IO;

use DateTime;
use Ibexa\Bundle\IO\BinaryStreamResponse;
use Ibexa\Core\IO\Exception\BinaryFileNotFoundException;
use Ibexa\Core\IO\IOServiceInterface;
use Ibexa\Core\IO\Values\BinaryFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @covers \Ibexa\Bundle\IO\BinaryStreamResponse
 */
final class BinaryStreamResponseTest extends TestCase
{
    private const FILE_CONTENTS = '0123456789';

    public function testPrepareThrowsWhenFileIsMissingInStorage(): void
    {
        $file = $this->createBinaryFile('missing.png');
        $ioService = $this->createMock(IOServiceInterface::class);
        $ioService
            ->expects(self::once())
            ->method('getFileInputStream')
            ->with($file)
            ->willThrowException(new BinaryFileNotFoundException('missing.png'));

        $response = new BinaryStreamResponse($file, $ioService);

        $this->expectException(BinaryFileNotFoundException::class);
        $response->prepare(new Request());
    }

    /**
     * @dataProvider provideForTestSendContent
     */
    public function testSendContent(
        ?string $range,
        int $expectedStatusCode,
        string $expectedContent
    ): void {
        $request = new Request();
        if ($range !== null) {
            $request->headers->set('Range', $range);
        }

        $file = $this->createBinaryFile('image.png');
        $response = new BinaryStreamResponse(
            $file,
            $this->createIOServiceOpeningFilesOnce([[$file, self::FILE_CONTENTS]])
        );
        $response->prepare($request);

        $this->expectOutputString($expectedContent);
        $response->sendContent();

        self::assertSame($expectedStatusCode, $response->getStatusCode());
        self::assertSame((string)strlen($expectedContent), $response->headers->get('Content-Length'));
    }

    /**
     * @return iterable<string, array{string|null, int, string}>
     */
    public static function provideForTestSendContent(): iterable
    {
        yield 'whole file' => [null, 200, self::FILE_CONTENTS];
        yield 'range from the middle' => ['bytes=2-5', 206, '2345'];
        yield 'range from offset to the end' => ['bytes=7-', 206, '789'];
    }

    public function testPrepareDoesNotOpenFileForUnsatisfiableRange(): void
    {
        $ioService = $this->createMock(IOServiceInterface::class);
        $ioService->expects(self::never())->method('getFileInputStream');

        $request = new Request();
        $request->headers->set('Range', 'bytes=20-30');

        $response = new BinaryStreamResponse($this->createBinaryFile('image.png'), $ioService);
        $response->prepare($request);

        $this->expectOutputString('');
        $response->sendContent();

        self::assertSame(416, $response->getStatusCode());
        self::assertSame('bytes */10', $response->headers->get('Content-Range'));
        self::assertSame('0', $response->headers->get('Content-Length'));
    }

    public function testRepeatedPrepareOpensFileOnce(): void
    {
        $file = $this->createBinaryFile('image.png');
        $response = new BinaryStreamResponse(
            $file,
            $this->createIOServiceOpeningFilesOnce([[$file, self::FILE_CONTENTS]])
        );
        $response->prepare(new Request());
        $response->prepare(new Request());

        $this->expectOutputString(self::FILE_CONTENTS);
        $response->sendContent();
    }

    public function testSendContentSendsFileSetAfterPrepare(): void
    {
        $file = $this->createBinaryFile('image.png');
        $otherFile = $this->createBinaryFile('other.png');

        $response = new BinaryStreamResponse(
            $file,
            $this->createIOServiceOpeningFilesOnce([[$file, self::FILE_CONTENTS], [$otherFile, 'abcdefghij']])
        );
        $response->prepare(new Request());
        $response->setFile($otherFile);

        $this->expectOutputString('abcdefghij');
        $response->sendContent();
    }

    private function createBinaryFile(string $id): BinaryFile
    {
        return new BinaryFile([
            'id' => $id,
            'size' => strlen(self::FILE_CONTENTS),
            'mtime' => new DateTime('2026-01-01 12:00:00'),
        ]);
    }

    /**
     * @param list<array{BinaryFile, string}> $files files with their contents
     */
    private function createIOServiceOpeningFilesOnce(array $files): IOServiceInterface
    {
        $ioService = $this->createMock(IOServiceInterface::class);
        $ioService
            ->expects(self::exactly(count($files)))
            ->method('getFileInputStream')
            ->willReturnMap(array_map(
                static function (array $row): array {
                    $stream = fopen('php://memory', 'rb+');
                    self::assertNotFalse($stream);
                    fwrite($stream, $row[1]);
                    rewind($stream);

                    return [$row[0], $stream];
                },
                $files
            ));

        return $ioService;
    }
}
