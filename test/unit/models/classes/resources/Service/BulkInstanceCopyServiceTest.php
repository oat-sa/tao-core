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

    /** @var ResourceTransferInterface|MockObject */
    private $resourceTransfer;

    /** @var Ontology|MockObject */
    private $ontology;

    /** @var LoggerInterface|MockObject */
    private $logger;

    protected function setUp(): void
    {
        $this->resourceTransfer = $this->createMock(ResourceTransferInterface::class);
        $this->ontology = $this->createMock(Ontology::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->sut = new BulkInstanceCopyService(
            $this->resourceTransfer,
            $this->ontology,
            $this->logger
        );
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

    public function testCopyAllAsyncPreservesClassTreeForPartialSelection(): void
    {
        $sourceClass = $this->createClassMock('sourceClassUri');
        $this->mockAsyncInstances([
            'selected1' => [$sourceClass],
            'selected2' => [$sourceClass],
        ]);

        $this->resourceTransfer
            ->expects($this->once())
            ->method('transfer')
            ->with($this->callback(function (ResourceTransferCommand $command): bool {
                $this->assertSame('sourceClassUri', $command->getFrom());
                $this->assertSame('destinationClassUri', $command->getTo());
                $this->assertSame(
                    ['selected1', 'selected2'],
                    $command->getOptions()[ResourceTransferCommand::OPTION_SELECTED_INSTANCE_URIS]
                );

                return true;
            }))
            ->willReturn(new ResourceTransferResult('copiedClassUri'));

        $result = $this->sut->copyAllAsync(['selected1', 'selected2'], 'destinationClassUri', null);

        $this->assertSame(2, $result['processed']);
        $this->assertSame(2, $result['succeeded']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame([], $result['failures']);
    }

    public function testCopyAllAsyncCopiesItemsThroughSourceClassWhenNoCommonSourceClassExists(): void
    {
        $rootClass = $this->createClassMock('rootClassUri');
        $sourceClass1 = $this->createClassMock('sourceClass1Uri', [$rootClass], ['rootClassUri']);
        $sourceClass2 = $this->createClassMock('sourceClass2Uri', [$rootClass], ['rootClassUri']);
        $destinationClass = $this->createClassMock('destinationClassUri', [$rootClass], ['rootClassUri']);

        $this->mockAsyncInstances([
            'selected1' => [$sourceClass1],
            'selected2' => [$sourceClass2],
        ]);
        $this->ontology
            ->method('getClass')
            ->with('destinationClassUri')
            ->willReturn($destinationClass);

        $commands = [];
        $this->resourceTransfer
            ->expects($this->exactly(2))
            ->method('transfer')
            ->willReturnCallback(function (ResourceTransferCommand $command) use (&$commands): ResourceTransferResult {
                $commands[] = $command;

                return new ResourceTransferResult($command->getFrom() . '-copy');
            });

        $result = $this->sut->copyAllAsync(['selected1', 'selected2'], 'destinationClassUri', null);

        $this->assertSame(2, $result['succeeded']);
        $this->assertCount(2, $commands);
        $this->assertSame(['rootClassUri', 'rootClassUri'], array_map(
            static fn(ResourceTransferCommand $command): string => $command->getFrom(),
            $commands
        ));
        $this->assertSame(
            [['selected1'], ['selected2']],
            array_map(
                static fn(ResourceTransferCommand $command): array =>
                $command->getOptions()[ResourceTransferCommand::OPTION_SELECTED_INSTANCE_URIS],
                $commands
            )
        );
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

    public function testSourceItemsRemainUnchangedAfterCopy(): void
    {
        $store = ['uri1' => true, 'uri2' => true, 'destinationClassUri' => true];
        $copyCounter = 0;

        // Simulates InstanceCopier copy semantics: a COPY leaves the source
        // untouched and registers a new URI, while a MOVE removes the source
        // (which would make the "source unchanged" assertions below fail).
        $copyTransfer = new class($store, $copyCounter) implements ResourceTransferInterface {
            /** @var array<string, true> */
            public array $store;
            public int $copyCounter;

            public function __construct(array $store, int $copyCounter)
            {
                $this->store = $store;
                $this->copyCounter = $copyCounter;
            }

            public function transfer(ResourceTransferCommand $command): ResourceTransferResult
            {
                $from = $command->getFrom();

                if (!isset($this->store[$from])) {
                    throw new RuntimeException(sprintf('Source "%s" does not exist', $from));
                }

                if ($command->isMoveTo()) {
                    unset($this->store[$from]);

                    return new ResourceTransferResult($from);
                }

                $destination = $from . '_copy_' . ++$this->copyCounter;
                $this->store[$destination] = true;

                return new ResourceTransferResult($destination);
            }
        };

        $sut = new BulkInstanceCopyService(
            $copyTransfer,
            $this->mockOntologyForInstances(['uri1', 'uri2']),
            $this->createMock(LoggerInterface::class)
        );

        $result = $sut->copyAll(
            ['uri1', 'uri2'],
            'destinationClassUri',
            null
        );

        $this->assertSame(2, $result['succeeded']);
        $this->assertSame([], $result['failures']);

        $uris = array_keys($copyTransfer->store);

        // Original instances are untouched (still exist, same URIs)...
        $this->assertContains('uri1', $uris);
        $this->assertContains('uri2', $uris);

        // ...and the copies are new resources with different URIs.
        $copyUri1 = 'uri1_copy_1';
        $copyUri2 = 'uri2_copy_2';

        $this->assertContains($copyUri1, $uris);
        $this->assertContains($copyUri2, $uris);
        $this->assertNotSame('uri1', $copyUri1);
        $this->assertNotSame('uri2', $copyUri2);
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

    private function mockOntologyForInstances(array $uris): Ontology
    {
        $ontology = $this->createMock(Ontology::class);
        $ontology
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

        return $ontology;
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
