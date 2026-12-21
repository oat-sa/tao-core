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

namespace oat\tao\model\resources\Service;

use InvalidArgumentException;
use Throwable;
use oat\generis\model\data\Ontology;
use oat\generis\model\resource\Contract\ResourceDeleterInterface;
use oat\tao\model\resources\Contract\ClassDeleterInterface;
use oat\tao\model\resources\Exception\ClassDeletionException;
use oat\tao\model\resources\Exception\PartialClassDeletionException;
use oat\tao\model\task\BulkDeleteResources;
use oat\tao\model\task\BulkDeleteResourcesParams;
use oat\tao\model\task\BulkDeleteClasses;
use oat\tao\model\task\BulkDeleteClassesParams;
use oat\tao\model\taskQueue\QueueDispatcherInterface;
use oat\tao\model\taskQueue\BatchTaskScheduler;
use oat\tao\model\taskQueue\Task\TaskInterface;

/**
 * Queues and executes bulk resource and selected-class deletion batches.
 */
class BulkDeleteAllService
{
    /**
     * Maximum number of resources deleted by a single task.
     */
    public const RESOURCE_TASK_BATCH_SIZE = 50;

    /**
     * Maximum number of classes deleted by a single task.
     */
    public const CLASS_TASK_BATCH_SIZE = 5;

    private QueueDispatcherInterface $queueDispatcher;
    private Ontology $ontology;
    private ClassDeleterInterface $classDeleter;
    private ResourceDeleterInterface $resourceDeleter;

    public function __construct(
        QueueDispatcherInterface $queueDispatcher,
        Ontology $ontology,
        ClassDeleterInterface $classDeleter,
        ResourceDeleterInterface $resourceDeleter
    ) {
        $this->queueDispatcher = $queueDispatcher;
        $this->ontology = $ontology;
        $this->classDeleter = $classDeleter;
        $this->resourceDeleter = $resourceDeleter;
    }

    /**
     * Queue resource and fully selected class deletion tasks.
     *
     * Resources belonging to fully selected leaf classes are removed from
     * resource deletion batches and handled by class deletion tasks.
     *
     * @throws InvalidArgumentException
     */
    public function queue(mixed $resources, mixed $classes, string $rootClassUri): TaskInterface
    {
        $submittedResourceIds = $this->extractQueueIds($resources);
        $classPayloads = $classes === null ? [] : $classes;
        $classIds = is_array($classPayloads) ? $this->extractQueueIds($classPayloads) : [];
        $classIds = array_values(array_unique($classIds));
        $resourceIds = $this->filterResourcesIncludedInFullySelectedClasses(
            $submittedResourceIds,
            $classIds
        );

        $resourcePayloads = is_array($resources) ? array_values(array_filter(
            $resources,
            static fn (array $resource): bool => in_array($resource['id'], $resourceIds, true)
        )) : [];
        $classPayloadsById = is_array($classPayloads)
            ? array_combine(
                array_map(static fn (array $class): string => $class['id'], $classPayloads),
                $classPayloads
            )
            : [];
        $selectedClassPayloads = array_values(array_intersect_key(
            $classPayloadsById,
            array_fill_keys($classIds, true)
        ));

        $scheduler = new BatchTaskScheduler($this->queueDispatcher);
        $firstTask = null;
        if ($resourcePayloads !== []) {
            $firstTask = $scheduler->schedule(
                $resourcePayloads,
                self::RESOURCE_TASK_BATCH_SIZE,
                new BulkDeleteResources(),
                static fn (array $batch): array => [
                    BulkDeleteResourcesParams::PARAM_RESOURCE_IDS => array_column($batch, 'id'),
                    BulkDeleteResourcesParams::PARAM_RESOURCE_PAYLOADS => $batch,
                    BulkDeleteResourcesParams::PARAM_ROOT_CLASS_URI => $rootClassUri,
                ],
                __('Deleting resources')
            );
        }

        if ($selectedClassPayloads !== []) {
            $classTask = $scheduler->schedule(
                $selectedClassPayloads,
                self::CLASS_TASK_BATCH_SIZE,
                new BulkDeleteClasses(),
                static fn (array $batch): array => [
                    BulkDeleteClassesParams::PARAM_CLASS_IDS => array_column($batch, 'id'),
                    BulkDeleteClassesParams::PARAM_CLASS_PAYLOADS => $batch,
                    BulkDeleteClassesParams::PARAM_ROOT_CLASS_URI => $rootClassUri,
                ],
                __('Deleting classes')
            );
            $firstTask ??= $classTask;
        }

        if ($firstTask === null) {
            throw new \RuntimeException('No resources or classes to delete.');
        }
        return $firstTask;
    }

    /**
     * Queue one batch of resource deletions as a task.
     *
     * @param string[] $resourceIds
     * @param array<int, array{id:string,signature:string}> $resourcePayloads
     */
    public function queueResourceDeletion(
        array $resourceIds,
        array $resourcePayloads,
        ?TaskInterface $parent,
        string $rootClassUri
    ): TaskInterface {
        $task = $this->queueDispatcher->createTask(
            new BulkDeleteResources(),
            [
                BulkDeleteResourcesParams::PARAM_RESOURCE_IDS => $resourceIds,
                BulkDeleteResourcesParams::PARAM_RESOURCE_PAYLOADS => $resourcePayloads,
                BulkDeleteResourcesParams::PARAM_ROOT_CLASS_URI => $rootClassUri,
            ],
            __('Deleting resources'),
            $parent
        );
        if ($parent !== null) {
            $parent->addChildId($task->getId());
        }

        return $task;
    }

    /**
     * Queue selected class deletion as a child task.
     *
     * @param string[] $classIds
     * @param array<int, array{id:string,signature:string}> $classPayloads
     */
    public function queueClassDeletion(
        array $classIds,
        array $classPayloads = [],
        ?TaskInterface $parent = null,
        string $rootClassUri = ''
    ): TaskInterface {
        $task = $this->queueDispatcher->createTask(
            new BulkDeleteClasses(),
            [
                BulkDeleteClassesParams::PARAM_CLASS_IDS => $classIds,
                BulkDeleteClassesParams::PARAM_CLASS_PAYLOADS => $classPayloads,
                BulkDeleteClassesParams::PARAM_ROOT_CLASS_URI => $rootClassUri,
            ],
            __('Deleting classes'),
            $parent
        );
        if ($parent !== null) {
            $parent->addChildId($task->getId());
        }

        return $task;
    }

    /**
     * Delete a prebuilt batch of resources.
     *
     * @param string[] $resourceIds
     * @param array<int, array{id:string,signature:string}>|null $resourcePayloads
     * @return array{processed:int,succeeded:int,failed:int,failures:array<int,array{id:string,message:string}>}
     */
    public function deleteResources(array $resourceIds, mixed $resourcePayloads = null): array
    {
        $deleted = 0;
        $failures = [];

        foreach ($resourceIds as $resourceId) {
            try {
                $this->deleteResource((string) $resourceId);
                $deleted++;
            } catch (ClassDeletionException | PartialClassDeletionException $exception) {
                $failures[] = ['id' => (string) $resourceId, 'message' => $exception->getUserMessage()];
            } catch (Throwable $exception) {
                $failures[] = ['id' => (string) $resourceId, 'message' => $exception->getMessage()];
            }
        }

        return [
            'processed' => count($resourceIds),
            'succeeded' => $deleted,
            'failed' => count($failures),
            'failures' => $failures,
        ];
    }

    /**
     * Delete a prebuilt batch of selected classes.
     *
     * @param string[] $classIds
     * @param array<int, array{id:string,signature:string}>|null $classPayloads
     * @return array{processed:int,succeeded:int,failed:int,failures:array<int,array{id:string,message:string}>}
     */
    public function deleteClasses(array $classIds, mixed $classPayloads = null): array
    {
        $deleted = 0;
        $failures = [];
        $this->deleteSelectedClasses($classIds, $deleted, $failures);

        return [
            'processed' => count($classIds),
            'succeeded' => $deleted,
            'failed' => count($failures),
            'failures' => $failures,
        ];
    }

    /**
     * @param string[] $classIds
     * @return array{0:string[],1:string[]}
     */
    private function splitClassBatches(array $classIds): array
    {
        if ($classIds === []) {
            return [[], []];
        }

        $batches = array_chunk($classIds, self::CLASS_TASK_BATCH_SIZE);
        $firstBatch = array_shift($batches);

        return [$firstBatch, array_merge(...$batches)];
    }

    /**
     * Remove resources contained by selected classes from resource deletion.
     *
     * @param string[] $resourceIds
     * @param string[] $classIds
     * @return string[]
     */
    private function filterResourcesIncludedInFullySelectedClasses(
        array $resourceIds,
        array $classIds
    ): array {
        $notIncludedInClassIds = array_fill_keys($resourceIds, true);

        foreach ($classIds as $classId) {
            $class = $this->ontology->getClass($classId);
            foreach ($class->getInstances(false) as $instance) {
                unset($notIncludedInClassIds[$instance->getUri()]);
            }
        }

        return array_keys($notIncludedInClassIds);
    }

    /**
     * Delete selected classes and collect per-class failures.
     *
     * @param string[] $classIds
     * @param array<int, array{id:string,message:string}> $failures
     */
    private function deleteSelectedClasses(array $classIds, int &$deleted, array &$failures): void
    {
        foreach ($classIds as $classId) {
            try {
                $class = $this->ontology->getClass($classId);
                if (!$class->exists()) {
                    $deleted++;
                    continue;
                }

                $this->classDeleter->delete($class);
                $deleted++;
            } catch (ClassDeletionException | PartialClassDeletionException $exception) {
                $failures[] = [
                    'id' => $classId,
                    'message' => $exception->getMessage() . ' [' . get_class($exception) . ']'
                ];
            } catch (Throwable $exception) {
                $failures[] = ['id' => $classId, 'message' => $exception->getMessage()];
            }
        }
    }

    /**
     * Extract IDs and signatures from resource or class payloads.
     *
     * @param array<int, array{id:string,signature:string}> $items
     * @return string[]
     */
    private function extractIds(array $items): array
    {
        $resourceIds = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['id'], $item['signature']) || !is_string($item['id'])) {
                throw new InvalidArgumentException(__('Resource ids and signatures must be specified.'));
            }
            $resourceIds[] = $item['id'];
        }

        return $resourceIds;
    }

    /**
     * Extract IDs from queue payloads without performing signature validation.
     *
     * @return string[]
     */
    private function extractQueueIds(mixed $items): array
    {
        if (!is_array($items)) {
            throw new InvalidArgumentException(__('Resource ids must be specified.'));
        }
        if ($items === []) {
            return [];
        }

        $resourceIds = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['id']) || !is_string($item['id'])) {
                throw new InvalidArgumentException(__('Resource ids must be specified.'));
            }
            $resourceIds[] = $item['id'];
        }

        return $resourceIds;
    }

    /**
     * Delete an instance or class resource.
     */
    private function deleteResource(string $id): void
    {
        $resource = $this->ontology->getResource($id);
        if ($resource->isClass()) {
            $this->classDeleter->delete($this->ontology->getClass($id));
            return;
        }

        $this->resourceDeleter->delete($resource);
    }
}
