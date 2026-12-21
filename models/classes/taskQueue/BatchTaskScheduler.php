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

namespace oat\tao\model\taskQueue;

use InvalidArgumentException;
use oat\tao\model\taskQueue\Task\TaskInterface;

/** Creates linked tasks; queue workers may execute them in any order. */
class BatchTaskScheduler
{
    public function __construct(private QueueDispatcherInterface $dispatcher)
    {
    }

    /**
     * @param array<mixed> $items
     * @param callable(array): array $parameterBuilder
     * @param callable(TaskInterface): void|null $taskValidator
     */
    public function schedule(
        array $items,
        int $batchSize,
        callable $action,
        callable $parameterBuilder,
        string $label,
        ?callable $taskValidator = null
    ): TaskInterface {
        if ($items === [] || $batchSize < 1) {
            throw new InvalidArgumentException('A non-empty item list and a positive batch size are required.');
        }

        $first = null;
        $parent = null;
        foreach (array_chunk($items, $batchSize) as $batch) {
            $task = $this->dispatcher->createTask($action, $parameterBuilder($batch), $label, $parent);
            if ($taskValidator !== null) {
                $taskValidator($task);
            }
            if ($parent !== null) {
                $parent->addChildId($task->getId());
            }
            $first ??= $task;
            $parent = $task;
        }

        return $first;
    }
}
