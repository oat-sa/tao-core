<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\tao\test\unit\model\resources\Service;

use core_kernel_classes_Resource;
use core_kernel_classes_Class;
use oat\generis\model\data\Ontology;
use oat\tao\model\resources\Contract\RootClassesListServiceInterface;
use oat\tao\model\resources\Command\ResourceTransferCommand;
use oat\tao\model\resources\Contract\ResourceTransferInterface;
use oat\tao\model\resources\ResourceTransferResult;
use oat\tao\model\resources\Service\BulkInstanceCopyService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

class BulkInstanceCopyServiceTest extends TestCase
{
    private BulkInstanceCopyService $sut;
    private RootClassesListServiceInterface $rootClasses;

    /** @var ResourceTransferInterface|MockObject */
    private $resourceTransfer;

    /** @var Ontology|MockObject */
    private $ontology;

    /** @var LoggerInterface|MockObject */
    private $logger;

    public function setUp(): void
    {
        $this->resourceTransfer = $this->createMock(ResourceTransferInterface::class);
        $this->ontology = $this->createMock(Ontology::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->rootClasses = $this->createMock(RootClassesListServiceInterface::class);
        $this->sut = new BulkInstanceCopyService(
            $this->resourceTransfer,
            $this->ontology,
            $this->logger,
            $this->rootClasses
        );
    }

    public function testSelectedClassIncludesExplicitlySelectedItems(): void
    {
        $class = $this->createMock(core_kernel_classes_Class::class);
        $class->method('getUri')->willReturn('class');
        $class->method('isClass')->willReturn(true);
        $item = $this->createMock(core_kernel_classes_Resource::class);
        $item->method('getTypes')->willReturn([$class]);
        $this->ontology->method('getResource')->willReturnMap([
            ['class', $class],
            ['item', $item],
        ]);
        $this->ontology->method('getClass')->with('class')->willReturn($class);
        $this->resourceTransfer->expects($this->once())->method('transfer')
            ->with($this->callback(static function (ResourceTransferCommand $command): bool {
                return $command->getFrom() === 'class' && $command->getTo() === 'destination';
            }))
            ->willReturn(new ResourceTransferResult('copiedClass'));

        $result = $this->sut->copyAllAsync(['class', 'item'], 'destination', null);

        $this->assertSame(1, $result['succeeded']);
        $this->assertSame([], $result['failures']);
    }

    /** @dataProvider hierarchyFailureProvider */
    public function testHierarchyFailureDoesNotAbortOtherCopies(string $failure): void
    {
        $selectedClass = $this->createClassMock('selected');
        $selectedClass->method('isClass')->willReturn(true);
        $brokenClass = $this->createMock(core_kernel_classes_Class::class);
        $brokenClass->method('getUri')->willReturn('broken');
        $isBrokenClass = in_array($failure, ['getClass', 'classHierarchy'], true);
        $brokenClass->method('isClass')->willReturn($isBrokenClass);
        $brokenClass->method('isSubClassOf')->willThrowException(new RuntimeException('hierarchy unavailable'));
        $brokenItem = $this->createMock(core_kernel_classes_Resource::class);
        if ($failure === 'getTypes') {
            $brokenItem->method('getTypes')->willThrowException(new RuntimeException('hierarchy unavailable'));
        } else {
            $brokenItem->method('getTypes')->willReturn([$brokenClass]);
        }
        $root = $this->createClassMock('root');
        $validItem = $this->createMock(core_kernel_classes_Resource::class);
        $validItem->method('getTypes')->willReturn([$root]);
        $this->rootClasses->method('listUris')->willReturn(['root']);
        $this->ontology->method('getResource')->willReturnMap([
            ['selected', $selectedClass],
            ['broken', $isBrokenClass ? $brokenClass : $brokenItem],
            ['valid', $validItem],
        ]);
        $this->ontology->method('getClass')->willReturnCallback(
            static function (string $id) use ($selectedClass, $brokenClass, $failure): core_kernel_classes_Class {
                if ($id === 'broken') {
                    if ($failure === 'classHierarchy') {
                        return $brokenClass;
                    }
                    throw new RuntimeException('hierarchy unavailable');
                }

                return $selectedClass;
            }
        );
        $sources = [];
        $this->resourceTransfer->expects($this->exactly(2))->method('transfer')
            ->willReturnCallback(
                static function (ResourceTransferCommand $command) use (&$sources): ResourceTransferResult {
                    $sources[] = $command->getFrom();

                    return new ResourceTransferResult('copied-' . $command->getFrom());
                }
            );

        $result = $this->sut->copyAllAsync(['broken', 'selected', 'valid'], 'destination', null);

        $this->assertSame(['selected', 'valid'], $sources);
        $this->assertSame(3, $result['processed']);
        $this->assertSame(2, $result['succeeded']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame([['id' => 'broken', 'message' => 'hierarchy unavailable']], $result['failures']);
    }

    public function hierarchyFailureProvider(): array
    {
        return [['getClass'], ['getTypes'], ['isSubClassOf'], ['classHierarchy']];
    }

    public function testCopyAllReturnsSuccessMix(): void
    {
        $this->mockInstances(['uri1', 'uri2', 'uri3']);

        $this->resourceTransfer
            ->expects($this->exactly(3))
            ->method('transfer')
            ->willReturnCallback(
                function (ResourceTransferCommand $command): ResourceTransferResult {
                    if ($command->getFrom() === 'uri3') {
                        throw new RuntimeException('boom');
                    }

                    return new ResourceTransferResult($command->getFrom() . '-copy');
                }
            );

        $this->logger
            ->expects($this->once())
            ->method('error');

        $this->assertSame(
            [
                'processed' => 3,
                'succeeded' => 2,
                'failed' => 1,
                'failures' => [
                    ['id' => 'uri3', 'message' => 'boom'],
                ],
            ],
            $this->sut->copyAll(
                ['uri1', 'uri2', 'uri3'],
                'destinationClassUri',
                ResourceTransferCommand::ACL_KEEP_ORIGINAL
            )
        );
    }

    public function testFailingItemDoesNotAbortTheBatch(): void
    {
        $this->mockInstances(['uri1', 'uri2', 'uri3']);

        $this->resourceTransfer
            ->expects($this->exactly(3))
            ->method('transfer')
            ->willReturnCallback(
                function (ResourceTransferCommand $command): ResourceTransferResult {
                    if ($command->getFrom() === 'uri1') {
                        throw new RuntimeException('first item fails');
                    }

                    return new ResourceTransferResult($command->getFrom() . '-copy');
                }
            );

        $result = $this->sut->copyAll(
            ['uri1', 'uri2', 'uri3'],
            'destinationClassUri',
            null
        );

        $this->assertSame(3, $result['processed']);
        $this->assertSame(2, $result['succeeded']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(
            [['id' => 'uri1', 'message' => 'first item fails']],
            $result['failures']
        );
    }

    public function testClassUriIsRecordedAsFailureWithoutTransfer(): void
    {
        $classResource = $this->createMock(core_kernel_classes_Resource::class);
        $classResource
            ->method('isClass')
            ->willReturn(true);

        $this->ontology
            ->method('getResource')
            ->with('classUri')
            ->willReturn($classResource);

        $this->resourceTransfer
            ->expects($this->never())
            ->method('transfer');

        $result = $this->sut->copyAll(
            ['classUri'],
            'destinationClassUri',
            null
        );

        $this->assertSame(
            [
                'processed' => 1,
                'succeeded' => 0,
                'failed' => 1,
                'failures' => [
                    [
                        'id' => 'classUri',
                        'message' => 'Resource is a class and cannot be copied as an instance (uri: classUri)',
                    ],
                ],
            ],
            $result
        );
    }

    public function testPartialSelectionCopiesOnlyItemsDirectlyWithDestinationSchemaAndAcl(): void
    {
        $sourceClass = $this->createClassMock('sourceClassUri');
        $this->mockAsyncInstances(['selected1' => [$sourceClass], 'selected2' => [$sourceClass]]);
        $sources = [];
        $this->resourceTransfer->expects($this->exactly(2))->method('transfer')
            ->willReturnCallback(function (ResourceTransferCommand $command) use (&$sources): ResourceTransferResult {
                $sources[] = $command->getFrom();
                $this->assertSame('destinationClassUri', $command->getTo());
                $this->assertTrue($command->isCopyTo());
                $this->assertTrue($command->keepOriginalAcl());
                $this->assertSame([ResourceTransferCommand::OPTION_COPY_TRANSLATIONS => true], $command->getOptions());

                return new ResourceTransferResult('copied-' . $command->getFrom());
            });

        $result = $this->sut->copyAllAsync(
            ['selected1', 'selected2', 'selected1'],
            'destinationClassUri',
            ResourceTransferCommand::ACL_KEEP_ORIGINAL
        );

        $this->assertSame(['selected1', 'selected2'], $sources);
        $this->assertSame(['processed' => 2, 'succeeded' => 2, 'failed' => 0, 'failures' => []], $result);
    }

    public function testPartialSelectionContinuesAfterAnIndividualCopyFailure(): void
    {
        $sourceClass = $this->createClassMock('sourceClassUri');
        $this->mockAsyncInstances(['selected1' => [$sourceClass], 'selected2' => [$sourceClass]]);
        $sources = [];
        $this->resourceTransfer->expects($this->exactly(2))->method('transfer')
            ->willReturnCallback(static function (ResourceTransferCommand $command) use (&$sources) {
                $sources[] = $command->getFrom();
                if ($command->getFrom() === 'selected1') {
                    throw new RuntimeException('copy denied');
                }

                return new ResourceTransferResult('copied');
            });
        $this->logger->expects($this->once())->method('error');

        $result = $this->sut->copyAllAsync(['selected1', 'selected2'], 'destinationClassUri', null);

        $this->assertSame(['selected1', 'selected2'], $sources);
        $this->assertSame(2, $result['processed']);
        $this->assertSame(1, $result['succeeded']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame([['id' => 'selected1', 'message' => 'copy denied']], $result['failures']);
    }

    public function testMixedSelectionCopiesOnlySelectedBranchesIntoDestination(): void
    {
        $root = $this->createClassMock('root');
        $classB = $this->createClassMock('B', [$root], ['root']);
        $classB->method('isClass')->willReturn(true);
        $classC = $this->createClassMock('C', [$root], ['root']);
        $itemCA = $this->createMock(core_kernel_classes_Resource::class);
        $itemCA->method('getTypes')->willReturn([$classC]);
        $itemA = $this->createMock(core_kernel_classes_Resource::class);
        $itemA->method('getTypes')->willReturn([$root]);
        $this->rootClasses->method('listUris')->willReturn(['root']);
        $this->ontology->method('getClass')->with('B')->willReturn($classB);
        $this->ontology->method('getResource')->willReturnMap([
            ['B', $classB], ['CA', $itemCA], ['A', $itemA],
        ]);
        $commands = [];
        $this->resourceTransfer->expects($this->exactly(3))->method('transfer')
            ->willReturnCallback(static function (ResourceTransferCommand $command) use (&$commands) {
                $commands[$command->getFrom()] = $command;
                return new ResourceTransferResult('copied-' . $command->getFrom());
            });

        $result = $this->sut->copyAllAsync(['B', 'CA', 'A'], 'destinationA', null);

        $this->assertSame(3, $result['succeeded']);
        $this->assertSame([], $result['failures']);
        $this->assertCount(3, $commands);
        foreach (['B', 'CA', 'A'] as $source) {
            $this->assertSame('destinationA', $commands[$source]->getTo());
        }
        $this->assertSame([ResourceTransferCommand::OPTION_COPY_TRANSLATIONS => true], $commands['B']->getOptions());
        $this->assertSame([ResourceTransferCommand::OPTION_COPY_TRANSLATIONS => true], $commands['A']->getOptions());
        $this->assertSame([ResourceTransferCommand::OPTION_COPY_TRANSLATIONS => true], $commands['CA']->getOptions());
    }

    public function testItemsFromDifferentClassesCopyDirectlyWithoutClassWrappers(): void
    {
        $root = $this->createClassMock('root');
        $left = $this->createClassMock('left', [$root], ['root']);
        $right = $this->createClassMock('right', [$root], ['root']);
        $this->mockAsyncInstances(['itemL' => [$left], 'itemR' => [$right]]);
        $sources = [];
        $this->resourceTransfer->expects($this->exactly(2))->method('transfer')
            ->willReturnCallback(static function (ResourceTransferCommand $command) use (&$sources) {
                $sources[] = $command->getFrom();
                return new ResourceTransferResult('copied');
            });

        $result = $this->sut->copyAllAsync(['itemL', 'itemR'], 'destination', null);

        $this->assertSame(['itemL', 'itemR'], $sources);
        $this->assertSame(2, $result['succeeded']);
    }

    public function testAllFailedStillReportsCounts(): void
    {
        $this->mockInstances(['uri1', 'uri2']);

        $this->resourceTransfer
            ->method('transfer')
            ->willThrowException(new RuntimeException('transfer error'));

        $result = $this->sut->copyAll(
            ['uri1', 'uri2'],
            'destinationClassUri',
            null
        );

        $this->assertSame(2, $result['processed']);
        $this->assertSame(0, $result['succeeded']);
        $this->assertSame(2, $result['failed']);
        $this->assertCount(2, $result['failures']);
    }

    public function testTransferCommandCarriesCopyModeAndAcl(): void
    {
        $this->mockInstances(['uri1']);

        $this->resourceTransfer
            ->expects($this->once())
            ->method('transfer')
            ->with(
                new ResourceTransferCommand(
                    'uri1',
                    'destinationClassUri',
                    ResourceTransferCommand::ACL_KEEP_ORIGINAL,
                    ResourceTransferCommand::TRANSFER_MODE_COPY
                )
            )
            ->willReturn(new ResourceTransferResult('uri1-copy'));

        $this->sut->copyAll(
            ['uri1'],
            'destinationClassUri',
            ResourceTransferCommand::ACL_KEEP_ORIGINAL
        );
    }

    private function mockInstances(array $uris): void
    {
        $this->ontology
            ->method('getResource')
            ->willReturnCallback(
                function ($uri) use ($uris) {
                    $resource = $this->createMock(core_kernel_classes_Resource::class);
                    $resource
                        ->method('isClass')
                        ->willReturn(!in_array($uri, $uris, true));

                    return $resource;
                }
            );
    }

    /**
     * @param array<string, core_kernel_classes_Class[]> $typesByUri
     */
    private function mockAsyncInstances(array $typesByUri): void
    {
        $this->ontology
            ->method('getResource')
            ->willReturnCallback(function (string $uri) use ($typesByUri): core_kernel_classes_Resource {
                $resource = $this->createMock(core_kernel_classes_Resource::class);
                $resource->method('isClass')->willReturn(false);
                $resource->method('getTypes')->willReturn($typesByUri[$uri] ?? []);

                return $resource;
            });
    }

    /**
     * @param core_kernel_classes_Class[] $parents
     * @param string[] $ancestorUris
     */
    private function createClassMock(
        string $uri,
        array $parents = [],
        array $ancestorUris = []
    ): core_kernel_classes_Class {
        $class = $this->createMock(core_kernel_classes_Class::class);
        $class->method('getUri')->willReturn($uri);
        $class->method('getParentClasses')->willReturn($parents);
        $class->method('equals')->willReturnCallback(
            static fn(core_kernel_classes_Class $other): bool => $other->getUri() === $uri
        );
        $class->method('isSubClassOf')->willReturnCallback(
            static fn(core_kernel_classes_Class $parent): bool => in_array($parent->getUri(), $ancestorUris, true)
        );

        return $class;
    }
}
