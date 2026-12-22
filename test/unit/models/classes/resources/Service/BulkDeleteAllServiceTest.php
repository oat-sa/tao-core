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

use core_kernel_classes_Class;
use core_kernel_classes_Resource;
use oat\generis\model\data\Ontology;
use oat\generis\model\resource\Contract\ResourceDeleterInterface;
use oat\generis\model\resource\exception\ResourceDeletionException;
use oat\tao\model\resources\Exception\PartialClassDeletionException;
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
use oat\tao\model\accessControl\PermissionCheckerInterface;
use oat\tao\model\security\SignatureValidator;
use oat\tao\model\security\SecurityException;
use oat\tao\model\task\BulkDeleteSelection;

class BulkDeleteAllServiceTest extends TestCase
{
    private BulkDeleteAllService $sut;
    private PermissionCheckerInterface $permissionChecker;
    private SignatureValidator $signatureValidator;

    /** @var QueueDispatcherInterface|MockObject */
    private $queueDispatcher;

    /** @var Ontology|MockObject */
    private $ontology;

    /** @var ClassDeleterInterface|MockObject */
    private $classDeleter;

    /** @var ResourceDeleterInterface|MockObject */
    private $resourceDeleter;

    public function setUp(): void
    {
        $this->queueDispatcher = $this->createMock(QueueDispatcherInterface::class);
        $this->ontology = $this->createMock(Ontology::class);
        $this->classDeleter = $this->createMock(ClassDeleterInterface::class);
        $this->resourceDeleter = $this->createMock(ResourceDeleterInterface::class);

        $this->permissionChecker = $this->createMock(PermissionCheckerInterface::class);
        $this->permissionChecker->method('hasWriteAccess')->willReturnCallback(
            static fn (string $id): bool => $id !== 'no-write'
        );
        $this->signatureValidator = $this->createMock(SignatureValidator::class);
        $this->sut = new BulkDeleteAllService(
            $this->queueDispatcher,
            $this->ontology,
            $this->classDeleter,
            $this->resourceDeleter,
            $this->permissionChecker,
            $this->signatureValidator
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

    public function testQueueCreatesOneTaskForCompleteMixedSelection(): void
    {
        $root = $this->createMock(core_kernel_classes_Class::class);
        $class = $this->createMock(core_kernel_classes_Class::class);
        $class->method('isSubClassOf')->with($root)->willReturn(true);
        $member = $this->createMock(core_kernel_classes_Resource::class);
        $member->method('getUri')->willReturn('member');
        $member->method('isInstanceOf')->with($root)->willReturn(true);
        $other = $this->createMock(core_kernel_classes_Resource::class);
        $other->method('isInstanceOf')->with($root)->willReturn(true);
        $classResource = $this->createMock(core_kernel_classes_Resource::class);
        $classResource->method('isClass')->willReturn(true);
        $class->method('getInstances')->with(false)->willReturn([$member]);
        $this->ontology->method('getClass')->willReturnMap([['root', $root], ['class-1', $class]]);
        $this->ontology->method('getResource')->willReturnMap([
            ['class-1', $classResource], ['member', $member], ['other', $other],
        ]);
        $selection = [
            ['id' => 'class-1', 'signature' => 'signed-class'],
            ['id' => 'member', 'signature' => 'signed-member'],
            ['id' => 'other', 'signature' => 'signed-other'],
        ];
        $this->signatureValidator->expects($this->once())->method('checkSignatures')->with($selection);
        $task = $this->createMock(CallbackTaskInterface::class);
        $this->queueDispatcher->expects($this->once())->method('createTask')->with(
            $this->isInstanceOf(BulkDeleteSelection::class),
            ['resourceIds' => ['other'], 'classIds' => ['class-1'], 'rootClassUri' => 'root'],
            $this->anything()
        )->willReturn($task);

        $this->assertSame($task, $this->sut->queue($selection, [$selection[0]], 'root'));
    }

    public function testQueueRejectsEmptySelection(): void
    {
        $this->queueDispatcher->expects($this->never())->method('createTask');
        $this->expectException(\InvalidArgumentException::class);
        $this->sut->queue([], [], 'root');
    }

    public function testQueueRejectsUnsignedSelection(): void
    {
        $this->queueDispatcher->expects($this->never())->method('createTask');
        $this->expectException(\InvalidArgumentException::class);
        $this->sut->queue([['id' => 'one']], [], 'root');
    }

    public function testQueueRejectsResourceOutsideRoot(): void
    {
        $root = $this->createMock(core_kernel_classes_Class::class);
        $resource = $this->createMock(core_kernel_classes_Resource::class);
        $resource->method('isInstanceOf')->willReturn(false);
        $this->ontology->method('getClass')->with('root')->willReturn($root);
        $this->ontology->method('getResource')->with('other')->willReturn($resource);
        $this->queueDispatcher->expects($this->never())->method('createTask');
        $this->expectException(SecurityException::class);
        $this->sut->queue([['id' => 'other', 'signature' => 'signed']], [], 'root');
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

    public function testDeleteResourcesContinuesAfterDeniedResourceAndReportsUserReason(): void
    {
        $denied = $this->createMock(core_kernel_classes_Resource::class);
        $allowed = $this->createMock(core_kernel_classes_Resource::class);
        $this->ontology->method('getResource')->willReturnMap([['denied', $denied], ['allowed', $allowed]]);
        $this->resourceDeleter->expects($this->exactly(2))->method('delete')->willReturnCallback(
            static function ($resource) use ($denied): void {
                if ($resource === $denied) {
                    throw new ResourceDeletionException('Internal storage details', 'Resource is in use');
                }
            }
        );

        $this->assertSame([
            'processed' => 2,
            'succeeded' => 1,
            'failed' => 1,
            'failures' => [['id' => 'denied', 'message' => 'Resource is in use']],
        ], $this->sut->deleteResources(['denied', 'allowed']));
    }

    public function testDeleteClassesContinuesAfterDeniedClassAndReportsUserReason(): void
    {
        $denied = $this->createMock(core_kernel_classes_Class::class);
        $allowed = $this->createMock(core_kernel_classes_Class::class);
        $denied->method('exists')->willReturn(true);
        $allowed->method('exists')->willReturn(true);
        $this->ontology->method('getClass')->willReturnMap([['denied', $denied], ['allowed', $allowed]]);
        $this->classDeleter->expects($this->exactly(2))->method('delete')->willReturnCallback(
            static function ($class) use ($denied): void {
                if ($class === $denied) {
                    throw new PartialClassDeletionException(
                        'Internal storage details',
                        'Some items could not be deleted'
                    );
                }
            }
        );

        $this->assertSame([
            'processed' => 2,
            'succeeded' => 1,
            'failed' => 1,
            'failures' => [['id' => 'denied', 'message' => 'Some items could not be deleted']],
        ], $this->sut->deleteClasses(['denied', 'allowed']));
    }


    public function testDeleteSelectionAggregatesBatchesAndPermissionFailuresWithoutDeletingDeniedResources(): void
    {
        $resource = $this->createMock(core_kernel_classes_Resource::class);
        $resource->method('isInstanceOf')->willReturn(true);
        $this->ontology->method('getResource')->willReturn($resource);
        $class = $this->createMock(core_kernel_classes_Class::class);
        $class->method('exists')->willReturn(true);
        $this->ontology->method('getClass')->willReturn($class);
        $this->resourceDeleter->expects($this->exactly(51))->method('delete')->with($resource);
        $this->classDeleter->expects($this->once())->method('delete')->with($class);
        $ids = array_merge(['no-write'], array_map(static fn (int $id): string => 'id-' . $id, range(1, 51)));

        $result = $this->sut->deleteSelection($ids, ['allowed-class', 'no-write'], 'root');

        $this->assertSame(54, $result['processed']);
        $this->assertSame(52, $result['succeeded']);
        $this->assertSame(2, $result['failed']);
        $this->assertCount(2, $result['failures']);
        foreach ($result['failures'] as $failure) {
            $this->assertSame('no-write', $failure['id']);
            $this->assertStringContainsString('Permission denied', $failure['message']);
        }
    }


    public function testWorkerSkipsResourceMovedOutsideRootAfterScheduling(): void
    {
        $root = $this->createMock(core_kernel_classes_Class::class);
        $moved = $this->createMock(core_kernel_classes_Resource::class);
        $moved->method('isInstanceOf')->willReturn(false);
        $this->ontology->method('getClass')->with('root')->willReturn($root);
        $this->ontology->method('getResource')->with('moved')->willReturn($moved);
        $this->resourceDeleter->expects($this->never())->method('delete');

        $result = $this->sut->deleteSelection(['moved'], [], 'root');

        $this->assertSame(0, $result['succeeded']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame('moved', $result['failures'][0]['id']);
        $this->assertStringContainsString('not part of root', $result['failures'][0]['message']);
    }

    public function testQueueRejectsInvalidSignatureBeforeScheduling(): void
    {
        $this->signatureValidator->method('checkSignatures')->willThrowException(
            new SecurityException('Invalid signature')
        );
        $this->queueDispatcher->expects($this->never())->method('createTask');
        $this->expectException(SecurityException::class);
        $this->sut->queue([['id' => 'resource', 'signature' => 'forged']], [], 'root');
    }

    public function testQueueRejectsClassOutsideSignedSelection(): void
    {
        $root = $this->createMock(core_kernel_classes_Class::class);
        $resource = $this->createMock(core_kernel_classes_Resource::class);
        $resource->method('isInstanceOf')->willReturn(true);
        $this->ontology->method('getClass')->with('root')->willReturn($root);
        $this->ontology->method('getResource')->with('one')->willReturn($resource);
        $this->queueDispatcher->expects($this->never())->method('createTask');
        $this->expectException(\InvalidArgumentException::class);
        $this->sut->queue([['id' => 'one', 'signature' => 'signed']], [['id' => 'injected-class']], 'root');
    }
}
