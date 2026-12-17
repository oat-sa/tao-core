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

use common_exception_Unauthorized;
use InvalidArgumentException;
use Throwable;
use oat\generis\model\data\Ontology;
use oat\generis\model\resource\Contract\ResourceDeleterInterface;
use oat\tao\model\accessControl\PermissionChecker;
use oat\tao\model\resources\Contract\ClassDeleterInterface;
use oat\tao\model\resources\Exception\ClassDeletionException;
use oat\tao\model\resources\Exception\PartialClassDeletionException;
use oat\tao\model\security\SecurityException;
use oat\tao\model\security\SignatureValidator;
use oat\tao\model\task\BulkDeleteAll;
use oat\tao\model\taskQueue\QueueDispatcherInterface;
use oat\tao\model\taskQueue\Task\TaskInterface;

class BulkDeleteAllService
{
    private QueueDispatcherInterface $queueDispatcher;
    private PermissionChecker $permissionChecker;
    private SignatureValidator $signatureValidator;
    private Ontology $ontology;
    private ClassDeleterInterface $classDeleter;
    private ResourceDeleterInterface $resourceDeleter;

    public function __construct(
        QueueDispatcherInterface $queueDispatcher,
        PermissionChecker $permissionChecker,
        SignatureValidator $signatureValidator,
        Ontology $ontology,
        ClassDeleterInterface $classDeleter,
        ResourceDeleterInterface $resourceDeleter
    ) {
        $this->queueDispatcher = $queueDispatcher;
        $this->permissionChecker = $permissionChecker;
        $this->signatureValidator = $signatureValidator;
        $this->ontology = $ontology;
        $this->classDeleter = $classDeleter;
        $this->resourceDeleter = $resourceDeleter;
    }

    /**
     * Validate selected resources and queue their deletion.
     *
     * @throws InvalidArgumentException
     * @throws common_exception_Unauthorized
     * @throws SecurityException
     */
    public function queue(mixed $items, mixed $classes, string $rootClassUri): TaskInterface
    {
        $ids = $this->validateItems($items, $rootClassUri);
        $classIds = $this->validateEmptyClassCandidates($classes, $ids, $rootClassUri);

        return $this->queueDispatcher->createTask(
            new BulkDeleteAll(),
            [
                BulkDeleteAll::PARAM_IDS => $ids,
                BulkDeleteAll::PARAM_CLASS_IDS => $classIds,
            ],
            __('Deleting %d resources', count($ids))
        );
    }

    /**
     * @param string[] $ids
     * @return array{processed:int,succeeded:int,failed:int,failures:array<int,array{id:string,message:string}>}
     */
    public function deleteAll(array $ids, array $classIds = []): array
    {
        $deleted = 0;
        $failures = [];

        foreach ($ids as $id) {
            try {
                $this->deleteResource((string) $id);
                $deleted++;
            } catch (ClassDeletionException | PartialClassDeletionException $exception) {
                $failures[] = ['id' => (string) $id, 'message' => $exception->getUserMessage()];
            } catch (Throwable $exception) {
                $failures[] = ['id' => (string) $id, 'message' => $exception->getMessage()];
            }
        }

        $this->deleteEmptyClasses($classIds, $failures);

        return [
            'processed' => count($ids),
            'succeeded' => $deleted,
            'failed' => count($failures),
            'failures' => $failures,
        ];
    }

    private function validateItems(mixed $items, string $rootClassUri): array
    {
        if (!is_array($items) || $items === []) {
            throw new InvalidArgumentException(__('Resource ids must be specified.'));
        }

        $ids = $this->extractIds($items);
        $this->signatureValidator->checkSignatures($items);
        $this->validateRootMembership($ids, $rootClassUri);
        $this->validateWriteAccess($ids);

        return $ids;
    }

    private function validateEmptyClassCandidates(mixed $classes, array $ids, string $rootClassUri): array
    {
        if ($classes === null || $classes === []) {
            return [];
        }
        if (!is_array($classes)) {
            throw new InvalidArgumentException(__('Class ids must be specified.'));
        }

        $classIds = array_values(array_unique($this->extractIds($classes)));
        $this->signatureValidator->checkSignatures($classes);
        $this->validateRootMembership($classIds, $rootClassUri);
        $this->validateWriteAccess($classIds);

        return $this->filterFullySelectedLeafClasses($classIds, $ids);
    }

    private function filterFullySelectedLeafClasses(array $classIds, array $ids): array
    {
        $selectedIds = array_fill_keys($ids, true);
        $selectedClassIds = array_fill_keys($ids, true);
        $eligibleClassIds = [];

        foreach ($classIds as $classId) {
            if (isset($selectedClassIds[$classId])) {
                continue;
            }

            $class = $this->ontology->getClass($classId);
            if ($class->getSubClasses() !== []) {
                continue;
            }

            $instances = $class->getInstances(false);
            if ($instances === []) {
                continue;
            }

            $allInstancesSelected = true;
            foreach ($instances as $instance) {
                if (!isset($selectedIds[$instance->getUri()])) {
                    $allInstancesSelected = false;
                    break;
                }
            }

            if ($allInstancesSelected) {
                $eligibleClassIds[] = $classId;
            }
        }

        return $eligibleClassIds;
    }

    private function deleteEmptyClasses(array $classIds, array &$failures): void
    {
        foreach ($classIds as $classId) {
            try {
                $class = $this->ontology->getClass($classId);
                if ($class->getInstances(false) !== [] || $class->getSubClasses() !== []) {
                    continue;
                }

                $this->classDeleter->delete($class);
            } catch (ClassDeletionException | PartialClassDeletionException $exception) {
                $failures[] = ['id' => $classId, 'message' => $exception->getUserMessage()];
            } catch (Throwable $exception) {
                $failures[] = ['id' => $classId, 'message' => $exception->getMessage()];
            }
        }
    }

    private function extractIds(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['id'], $item['signature']) || !is_string($item['id'])) {
                throw new InvalidArgumentException(__('Resource ids and signatures must be specified.'));
            }
            $ids[] = $item['id'];
        }

        return $ids;
    }

    private function validateRootMembership(array $ids, string $rootClassUri): void
    {
        $rootClass = $this->ontology->getClass($rootClassUri);
        foreach ($ids as $id) {
            $resource = $this->ontology->getResource($id);
            if ($resource->isClass()) {
                $resourceClass = $this->ontology->getClass($id);
                $belongsToRoot = $resourceClass->isSubClassOf($rootClass) || $resourceClass->equals($rootClass);
            } else {
                $belongsToRoot = $resource->isInstanceOf($rootClass);
            }

            if (!$belongsToRoot) {
                throw new SecurityException(
                    sprintf('Security issue: resource %s is not within root class %s', $id, $rootClassUri)
                );
            }
        }
    }

    private function deleteResource(string $id): void
    {
        $resource = $this->ontology->getResource($id);
        if ($resource->isClass()) {
            $this->classDeleter->delete($this->ontology->getClass($id));
            return;
        }

        $this->resourceDeleter->delete($resource);
    }

    private function validateWriteAccess(array $ids): void
    {
        foreach ($ids as $id) {
            if (!$this->permissionChecker->hasWriteAccess($id)) {
                throw new common_exception_Unauthorized(
                    __('Permission denied to write to resource "%s".', $id)
                );
            }
        }
    }
}
