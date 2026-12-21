<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\tao\test\unit\model\resources\Service;

use core_kernel_classes_Class;
use core_kernel_classes_Resource;
use oat\generis\model\data\Ontology;
use oat\generis\model\resource\Contract\ResourceDeleterInterface;
use oat\tao\model\resources\Contract\ClassDeleterInterface;
use oat\tao\model\resources\Service\BulkDeleteAllService;
use oat\tao\model\task\BulkDeleteClasses;
use oat\tao\model\task\BulkDeleteClassesParams;
use oat\tao\model\task\BulkDeleteResources;
use oat\tao\model\task\BulkDeleteResourcesParams;
use oat\tao\model\taskQueue\QueueDispatcherInterface;
use oat\tao\model\taskQueue\Task\CallbackTaskInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class BulkDeleteAllServiceTest extends TestCase
{
    private BulkDeleteAllService $sut;

    /** @var QueueDispatcherInterface|MockObject */
    private $queueDispatcher;

    /** @var Ontology|MockObject */
    private $ontology;

    /** @var ClassDeleterInterface|MockObject */
    private $classDeleter;

    /** @var ResourceDeleterInterface|MockObject */
    private $resourceDeleter;

    protected function setUp(): void
    {
        $this->queueDispatcher = $this->createMock(QueueDispatcherInterface::class);
        $this->ontology = $this->createMock(Ontology::class);
        $this->classDeleter = $this->createMock(ClassDeleterInterface::class);
        $this->resourceDeleter = $this->createMock(ResourceDeleterInterface::class);

        $this->sut = new BulkDeleteAllService(
            $this->queueDispatcher,
            $this->ontology,
            $this->classDeleter,
            $this->resourceDeleter
        );
    }

    public function testDeleteResourcesExecutesOnlyResourceIds(): void
    {
        $resource = $this->createMock(core_kernel_classes_Resource::class);
        $this->ontology->method('getResource')->with('resource-1')->willReturn($resource);
        $this->resourceDeleter
            ->expects($this->once())
            ->method('delete')
            ->with($resource);

        $result = $this->sut->deleteResources(
            ['resource-1'],
            [['id' => 'resource-1', 'signature' => 'signature-1']]
        );

        $this->assertSame(1, $result['processed']);
        $this->assertSame(1, $result['succeeded']);
        $this->assertSame(0, $result['failed']);
    }

    public function testQueueSplitsResourcesAndLinksTasks(): void
    {
        $first = $this->createMock(CallbackTaskInterface::class);
        $second = $this->createMock(CallbackTaskInterface::class);
        $second->method('getId')->willReturn('second');
        $first->expects($this->once())->method('addChildId')->with('second');
        $calls = [];
        $this->queueDispatcher->expects($this->exactly(2))->method('createTask')->willReturnCallback(
            static function ($action, $parameters, $label, $parent) use (&$calls, $first, $second) {
                $calls[] = [$parameters, $parent];
                return count($calls) === 1 ? $first : $second;
            }
        );
        $resources = array_map(static fn (int $id): array => ['id' => 'resource-' . $id], range(1, 51));

        $this->assertSame($first, $this->sut->queue($resources, [], 'root'));
        $this->assertCount(50, $calls[0][0][BulkDeleteResourcesParams::PARAM_RESOURCE_IDS]);
        $this->assertSame(['resource-51'], $calls[1][0][BulkDeleteResourcesParams::PARAM_RESOURCE_IDS]);
        $this->assertSame($first, $calls[1][1]);
    }

    public function testQueueRejectsEmptySelection(): void
    {
        $this->expectException(RuntimeException::class);
        $this->sut->queue([], [], 'root');
    }

    public function testDeleteClassesExecutesOnlyClassIds(): void
    {
        $class = $this->createMock(core_kernel_classes_Class::class);
        $class->method('exists')->willReturn(true);
        $this->ontology->method('getClass')->with('class-1')->willReturn($class);
        $this->classDeleter
            ->expects($this->once())
            ->method('delete')
            ->with($class);

        $result = $this->sut->deleteClasses(
            ['class-1'],
            [['id' => 'class-1', 'signature' => 'signature-1']]
        );

        $this->assertSame(1, $result['processed']);
        $this->assertSame(1, $result['succeeded']);
        $this->assertSame(0, $result['failed']);
    }

    public function testDeleteClassesTreatsAlreadyAbsentClassAsDeleted(): void
    {
        $class = $this->createMock(core_kernel_classes_Class::class);
        $class->method('exists')->willReturn(false);
        $this->ontology->method('getClass')->with('class-1')->willReturn($class);
        $this->classDeleter
            ->expects($this->never())
            ->method('delete');

        $result = $this->sut->deleteClasses(['class-1']);

        $this->assertSame(1, $result['processed']);
        $this->assertSame(1, $result['succeeded']);
        $this->assertSame(0, $result['failed']);
    }

    public function testQueueResourceDeletionCreatesResourceTaskWithoutClassIds(): void
    {
        $task = $this->createMock(CallbackTaskInterface::class);

        $this->queueDispatcher
            ->expects($this->once())
            ->method('createTask')
            ->with(
                $this->callback(static fn ($action): bool => $action instanceof BulkDeleteResources),
                $this->callback(static function (array $params): bool {
                    return $params[BulkDeleteResourcesParams::PARAM_RESOURCE_IDS] === ['resource-1']
                        && $params[BulkDeleteResourcesParams::PARAM_RESOURCE_PAYLOADS] === [
                            ['id' => 'resource-1', 'signature' => 'signature-1'],
                        ];
                }),
                $this->anything(),
                null
            )
            ->willReturn($task);

        $this->assertSame(
            $task,
            $this->sut->queueResourceDeletion(
                ['resource-1'],
                [['id' => 'resource-1', 'signature' => 'signature-1']],
                null,
                'root-class'
            )
        );
    }

    public function testQueueClassDeletionCreatesClassTaskWithoutResourceIds(): void
    {
        $task = $this->createMock(CallbackTaskInterface::class);

        $this->queueDispatcher
            ->expects($this->once())
            ->method('createTask')
            ->with(
                $this->callback(static fn ($action): bool => $action instanceof BulkDeleteClasses),
                $this->callback(static function (array $params): bool {
                    return $params[BulkDeleteClassesParams::PARAM_CLASS_IDS] === ['class-1']
                        && $params[BulkDeleteClassesParams::PARAM_CLASS_PAYLOADS] === [
                            ['id' => 'class-1', 'signature' => 'signature-1'],
                        ];
                }),
                $this->anything(),
                null
            )
            ->willReturn($task);

        $this->assertSame(
            $task,
            $this->sut->queueClassDeletion(
                ['class-1'],
                [['id' => 'class-1', 'signature' => 'signature-1']],
                null,
                'root-class'
            )
        );
    }

    public function testDeleteResourcesReportsFailure(): void
    {
        $resource = $this->createMock(core_kernel_classes_Resource::class);
        $this->ontology->method('getResource')->with('resource-1')->willReturn($resource);
        $this->resourceDeleter
            ->expects($this->once())
            ->method('delete')
            ->willThrowException(new RuntimeException('deletion failed'));

        $result = $this->sut->deleteResources(['resource-1']);

        $this->assertSame(1, $result['processed']);
        $this->assertSame(0, $result['succeeded']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(
            [['id' => 'resource-1', 'message' => 'deletion failed']],
            $result['failures']
        );
    }
}
