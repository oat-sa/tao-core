<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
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

use common_exception_Unauthorized;
use core_kernel_classes_Class;
use core_kernel_classes_Resource;
use InvalidArgumentException;
use oat\generis\model\data\Ontology;
use oat\tao\model\accessControl\PermissionChecker;
use oat\tao\model\resources\Command\ResourceTransferCommand;
use oat\tao\model\resources\Contract\ResourceTransferInterface;
use oat\tao\model\resources\ResourceTransferResult;
use oat\tao\model\resources\Service\BulkMoveAllService;
use oat\tao\model\security\SecurityException;
use oat\tao\model\security\SignatureValidator;
use oat\tao\model\task\BulkMoveAll;
use oat\tao\model\taskQueue\QueueDispatcherInterface;
use oat\tao\model\taskQueue\Task\CallbackTaskInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

class BulkMoveAllServiceTest extends TestCase
{
    private BulkMoveAllService $sut;

    /** @var QueueDispatcherInterface|MockObject */
    private $queueDispatcher;

    /** @var PermissionChecker|MockObject */
    private $permissionChecker;

    /** @var SignatureValidator|MockObject */
    private $signatureValidator;

    /** @var Ontology|MockObject */
    private $ontology;

    /** @var ResourceTransferInterface|MockObject */
    private $resourceTransfer;

    /** @var LoggerInterface|MockObject */
    private $logger;

    /** @var CallbackTaskInterface|MockObject */
    private $task;

    protected function setUp(): void
    {
        $this->queueDispatcher = $this->createMock(QueueDispatcherInterface::class);
        $this->permissionChecker = $this->createMock(PermissionChecker::class);
        $this->signatureValidator = $this->createMock(SignatureValidator::class);
        $this->ontology = $this->createMock(Ontology::class);
        $this->resourceTransfer = $this->createMock(ResourceTransferInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->task = $this->createMock(CallbackTaskInterface::class);

        $this->sut = new BulkMoveAllService(
            $this->queueDispatcher,
            $this->permissionChecker,
            $this->signatureValidator,
            $this->ontology,
            $this->resourceTransfer,
            $this->logger
        );
    }

    public function testQueueValidatesAndEnqueuesBulkMoveTask(): void
    {
        $items = [['id' => 'resource-1', 'signature' => 'signature-1']];
        $this->configureValidQueueRequest($items);

        $this->queueDispatcher
            ->expects($this->once())
            ->method('createTask')
            ->with(
                $this->callback(static fn ($task): bool => $task instanceof BulkMoveAll),
                [
                    BulkMoveAll::PARAM_IDS => ['resource-1'],
                    BulkMoveAll::PARAM_DESTINATION => 'destination-class',
                    BulkMoveAll::PARAM_ACL_MODE => ResourceTransferCommand::ACL_KEEP_ORIGINAL,
                ],
                $this->anything()
            )
            ->willReturn($this->task);

        $this->assertSame(
            $this->task,
            $this->sut->queue(
                $items,
                'destination-class',
                'root-class',
                ResourceTransferCommand::ACL_KEEP_ORIGINAL
            )
        );
    }

    public function testQueueRejectsEmptySelection(): void
    {
        $this->queueDispatcher->expects($this->never())->method('createTask');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No instances specified.');

        $this->sut->queue([], 'destination-class', 'root-class', null);
    }

    public function testQueueSplitsInstancesIntoLinkedBatches(): void
    {
        $root = $this->createMock(core_kernel_classes_Class::class);
        $destination = $this->createMock(core_kernel_classes_Class::class);
        $resource = $this->createMock(core_kernel_classes_Resource::class);
        $resource->method('isInstanceOf')->willReturn(true);
        $destination->method('isClass')->willReturn(true);
        $destination->method('isSubClassOf')->willReturn(true);
        $this->ontology->method('getClass')->willReturnMap([['root', $root], ['destination', $destination]]);
        $this->ontology->method('getResource')->willReturn($resource);
        $this->permissionChecker->method('hasWriteAccess')->willReturn(true);
        $second = $this->createMock(CallbackTaskInterface::class);
        $second->method('getId')->willReturn('second');
        $this->task->expects($this->once())->method('addChildId')->with('second');
        $calls = [];
        $this->queueDispatcher->expects($this->exactly(2))->method('createTask')->willReturnCallback(
            function ($action, $parameters, $label, $parent) use (&$calls, $second) {
                $calls[] = [$parameters, $parent];
                return count($calls) === 1 ? $this->task : $second;
            }
        );
        $items = array_map(static fn (int $id): array => [
            'id' => 'resource-' . $id,
            'signature' => 'signature',
        ], range(1, 51));

        $this->assertSame($this->task, $this->sut->queue($items, 'destination', 'root', null));
        $this->assertCount(50, $calls[0][0][BulkMoveAll::PARAM_IDS]);
        $this->assertSame(['resource-51'], $calls[1][0][BulkMoveAll::PARAM_IDS]);
        $this->assertSame($this->task, $calls[1][1]);
    }

    public function testQueueRejectsResourcesOutsideRootClass(): void
    {
        $rootClass = $this->createMock(core_kernel_classes_Class::class);
        $resource = $this->createMock(core_kernel_classes_Resource::class);
        $resource->method('isClass')->willReturn(false);
        $resource->method('isInstanceOf')->with($rootClass)->willReturn(false);
        $this->ontology->method('getClass')->with('root-class')->willReturn($rootClass);
        $this->ontology->method('getResource')->with('resource-1')->willReturn($resource);
        $this->signatureValidator->expects($this->never())->method('checkSignatures');
        $this->queueDispatcher->expects($this->never())->method('createTask');

        $this->expectException(SecurityException::class);

        $this->sut->queue(
            [['id' => 'resource-1', 'signature' => 'signature-1']],
            'destination-class',
            'root-class',
            null
        );
    }

    public function testQueueRejectsDestinationWithoutWritePermission(): void
    {
        $items = [['id' => 'resource-1', 'signature' => 'signature-1']];
        $this->configureValidQueueRequest($items, false);
        $this->queueDispatcher->expects($this->never())->method('createTask');

        $this->expectException(common_exception_Unauthorized::class);

        $this->sut->queue($items, 'destination-class', 'root-class', null);
    }

    public function testQueueRejectsSelectionWhenSourceLacksWritePermission(): void
    {
        $items = [['id' => 'resource-1', 'signature' => 'signature-1']];
        $this->configureValidQueueRequest($items, true, false);
        $this->queueDispatcher->expects($this->never())->method('createTask');

        $this->expectException(common_exception_Unauthorized::class);

        $this->sut->queue($items, 'destination-class', 'root-class', null);
    }

    public function testMoveAllUsesMoveCommandAndReportsPerResourceFailures(): void
    {
        $this->resourceTransfer
            ->expects($this->exactly(3))
            ->method('transfer')
            ->willReturnCallback(
                static function (ResourceTransferCommand $command): ResourceTransferResult {
                    if ($command->getFrom() === 'resource-2') {
                        throw new RuntimeException('transfer failed');
                    }

                    if (!$command->isMoveTo()) {
                        throw new RuntimeException('Expected a move command');
                    }

                    return new ResourceTransferResult($command->getFrom());
                }
            );
        $this->logger->expects($this->once())->method('error');

        $result = $this->sut->moveAll(
            ['resource-1', 'resource-2', 'resource-3'],
            'destination-class',
            ResourceTransferCommand::ACL_KEEP_ORIGINAL
        );

        $this->assertSame(3, $result['processed']);
        $this->assertSame(2, $result['succeeded']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(
            [['id' => 'resource-2', 'message' => 'transfer failed']],
            $result['failures']
        );
    }

    private function configureValidQueueRequest(
        array $items,
        bool $hasDestinationWriteAccess = true,
        bool $hasSourceWriteAccess = true
    ): void {
        $rootClass = $this->createMock(core_kernel_classes_Class::class);
        $destinationClass = $this->createMock(core_kernel_classes_Class::class);
        $resource = $this->createMock(core_kernel_classes_Resource::class);

        $resource->method('isClass')->willReturn(false);
        $resource->method('isInstanceOf')->with($rootClass)->willReturn(true);
        $destinationClass->method('isClass')->willReturn(true);
        $destinationClass->method('isSubClassOf')->with($rootClass)->willReturn(true);
        $destinationClass->method('getLabel')->willReturn('Destination');

        $this->ontology
            ->method('getClass')
            ->willReturnMap([
                ['root-class', $rootClass],
                ['destination-class', $destinationClass],
            ]);
        $this->ontology->method('getResource')->with('resource-1')->willReturn($resource);
        $this->signatureValidator->expects($this->once())->method('checkSignatures')->with($items);
        $this->permissionChecker
            ->expects($this->exactly($hasSourceWriteAccess ? 2 : 1))
            ->method('hasWriteAccess')
            ->willReturnCallback(static fn(string $uri): bool => $uri === 'destination-class'
                ? $hasDestinationWriteAccess
                : $hasSourceWriteAccess);
    }
}
