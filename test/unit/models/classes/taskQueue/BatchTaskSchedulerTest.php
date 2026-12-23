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

namespace oat\tao\test\unit\models\classes\taskQueue;

use InvalidArgumentException;
use oat\tao\model\taskQueue\BatchTaskScheduler;
use oat\tao\model\taskQueue\QueueDispatcherInterface;
use oat\tao\model\taskQueue\Task\CallbackTaskInterface;
use PHPUnit\Framework\TestCase;

class BatchTaskSchedulerTest extends TestCase
{
    public function testSchedulesBatchesAndLinksTasks(): void
    {
        $dispatcher = $this->createMock(QueueDispatcherInterface::class);
        $first = $this->createMock(CallbackTaskInterface::class);
        $second = $this->createMock(CallbackTaskInterface::class);
        $second->method('getId')->willReturn('second');
        $first->expects($this->once())->method('addChildId')->with('second');
        $calls = [];
        $dispatcher->expects($this->exactly(2))->method('createTask')->willReturnCallback(
            static function ($action, $parameters, $label, $parent) use (&$calls, $first, $second) {
                $calls[] = [$parameters, $label, $parent];
                return count($calls) === 1 ? $first : $second;
            }
        );

        $scheduler = new BatchTaskScheduler($dispatcher);
        $result = $scheduler->schedule(
            [1, 2, 3],
            2,
            static function (): void {
            },
            static fn (array $batch): array => ['items' => $batch],
            'Batch'
        );

        $this->assertSame($first, $result);
        $this->assertSame([[['items' => [1, 2]], 'Batch', null], [['items' => [3]], 'Batch', $first]], $calls);
    }

    public function testRejectsEmptyInput(): void
    {
        $scheduler = new BatchTaskScheduler($this->createMock(QueueDispatcherInterface::class));
        $this->expectException(InvalidArgumentException::class);
        $scheduler->schedule([], 2, static function (): void {
        }, static fn (array $batch): array => $batch, 'Batch');
    }

    public function testStopsWhenTaskValidationFails(): void
    {
        $dispatcher = $this->createMock(QueueDispatcherInterface::class);
        $dispatcher->expects($this->once())->method('createTask')
            ->willReturn($this->createMock(CallbackTaskInterface::class));
        $scheduler = new BatchTaskScheduler($dispatcher);

        $this->expectException(\RuntimeException::class);
        $scheduler->schedule(
            [1, 2],
            1,
            static function (): void {
            },
            static fn (array $batch): array => $batch,
            'Batch',
            static function (): void {
                throw new \RuntimeException('Queue failed');
            }
        );
    }
}
