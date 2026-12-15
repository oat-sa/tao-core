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

use oat\generis\model\data\Ontology;
use oat\tao\model\resources\Command\ResourceTransferCommand;
use oat\tao\model\resources\Contract\ResourceTransferInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Copies a batch of instances to a destination class.
 *
 * Each item is transferred independently: a failure on one item is logged,
 * recorded in the result, and never aborts the remaining items of the batch.
 */
class BulkInstanceCopyService
{
    public const MESSAGE_CLASS_NOT_COPYABLE = 'Resource is a class and cannot be copied as an instance';

    private ResourceTransferInterface $resourceTransfer;
    private Ontology $ontology;
    private LoggerInterface $logger;

    public function __construct(
        ResourceTransferInterface $resourceTransfer,
        Ontology $ontology,
        LoggerInterface $logger
    ) {
        $this->resourceTransfer = $resourceTransfer;
        $this->ontology = $ontology;
        $this->logger = $logger;
    }

    /**
     * @param string[] $ids List of instance URIs to copy
     * @param string $destinationClassUri URI of the destination class
     * @param string|null $aclMode One of ResourceTransferCommand::ACL_* or null (defaults to destination ACL)
     *
     * @return array{
     *     processed: int,
     *     succeeded: int,
     *     failed: int,
     *     failures: array<int, array{id: string, message: string}>
     * }
     */
    public function copyAll(array $ids, string $destinationClassUri, ?string $aclMode): array
    {
        $succeeded = 0;
        $failures = [];

        foreach ($ids as $id) {
            try {
                $this->copyInstance((string)$id, $destinationClassUri, $aclMode);
                $succeeded++;
            } catch (Throwable $exception) {
                $this->logger->error(
                    'Error copying instance {uri} to {destination}: {message}',
                    [
                        'uri' => $id,
                        'destination' => $destinationClassUri,
                        'message' => $exception->getMessage(),
                        'exception' => $exception,
                    ]
                );

                $failures[] = [
                    'id' => (string)$id,
                    'message' => $exception->getMessage(),
                ];
            }
        }

        $failed = count($failures);

        return [
            'processed' => $succeeded + $failed,
            'succeeded' => $succeeded,
            'failed' => $failed,
            'failures' => $failures,
        ];
    }

    /**
     * Copy queued multiselect resources while retaining their shared class structure.
     * This method is used only by the asynchronous Copy To task.
     *
     * @param string[] $ids
     * @param string $destinationClassUri
     * @param string|null $aclMode
     * @return array{processed:int,succeeded:int,failed:int,failures:array<int,array{id:string,message:string}>}
     */
    public function copyAllAsync(array $ids, string $destinationClassUri, ?string $aclMode): array
    {
        $selection = $this->classifyAsyncSelection($ids);
        $result = [
            'succeeded' => 0,
            'failures' => $selection['failures'],
        ];

        $this->copySelectedClasses($selection['classes'], $destinationClassUri, $aclMode, $result);
        $this->copySelectedInstances($selection['instances'], $destinationClassUri, $aclMode, $result);

        return $this->createAsyncCopyResult($result);
    }

    /**
     * Separate explicitly selected classes from instances and record lookup failures.
     *
     * @param string[] $ids
     * @return array{classes:string[],instances:string[],failures:array<int,array{id:string,message:string}>}
     */
    private function classifyAsyncSelection(array $ids): array
    {
        $selection = ['classes' => [], 'instances' => [], 'failures' => []];
        foreach (array_unique(array_map('strval', $ids)) as $id) {
            try {
                $resource = $this->ontology->getResource($id);
                $key = $resource->isClass() ? 'classes' : 'instances';
                $selection[$key][] = $id;
            } catch (Throwable $exception) {
                $selection['failures'][] = ['id' => $id, 'message' => $exception->getMessage()];
            }
        }

        return $selection;
    }

    /**
     * Copy explicitly selected classes with their complete class trees.
     *
     * @param string[] $classIds
     * @param array{succeeded:int,failures:array<int,array{id:string,message:string}>} $result
     */
    private function copySelectedClasses(
        array $classIds,
        string $destinationClassUri,
        ?string $aclMode,
        array &$result
    ): void {
        foreach ($classIds as $classId) {
            $this->copyAsyncGroup([$classId], $classId, $destinationClassUri, $aclMode, null, $result);
        }
    }

    /**
     * Copy instances through their closest shared source class, or use one
     * class path per instance when no shared class represents the selection.
     *
     * @param string[] $instanceIds
     * @param array{succeeded:int,failures:array<int,array{id:string,message:string}>} $result
     */
    private function copySelectedInstances(
        array $instanceIds,
        string $destinationClassUri,
        ?string $aclMode,
        array &$result
    ): void {
        if ($instanceIds === []) {
            return;
        }

        try {
            $sourceClass = $this->findCommonSourceClass($instanceIds);
        } catch (Throwable) {
            $sourceClass = null;
        }
        if ($sourceClass === null) {
            $this->copySelectedInstancesIndividually($instanceIds, $destinationClassUri, $aclMode, $result);
            return;
        }

        $this->copyAsyncGroup(
            $instanceIds,
            $sourceClass->getUri(),
            $destinationClassUri,
            $aclMode,
            $instanceIds,
            $result
        );
    }

    /**
     * Copy each selected instance through its own matching class path.
     *
     * @param string[] $instanceIds
     * @param array{succeeded:int,failures:array<int,array{id:string,message:string}>} $result
     */
    private function copySelectedInstancesIndividually(
        array $instanceIds,
        string $destinationClassUri,
        ?string $aclMode,
        array &$result
    ): void {
        foreach ($instanceIds as $instanceId) {
            $this->copyAsyncInstanceWithStructure($instanceId, $destinationClassUri, $aclMode, $result);
        }
    }

    /**
     * Build the task result from its success count and per-resource failures.
     *
     * @param array{succeeded:int,failures:array<int,array{id:string,message:string}>} $result
     * @return array{processed:int,succeeded:int,failed:int,failures:array<int,array{id:string,message:string}>}
     */
    private function createAsyncCopyResult(array $result): array
    {
        $failed = count($result['failures']);

        return [
            'processed' => $result['succeeded'] + $failed,
            'succeeded' => $result['succeeded'],
            'failed' => $failed,
            'failures' => $result['failures'],
        ];
    }

    /**
     * Copy one instance through the nearest class shared with the destination.
     * Record a per-instance failure if no compatible source path is found.
     *
     * @param array{succeeded:int,failures:array<int,array{id:string,message:string}>} $result
     */
    private function copyAsyncInstanceWithStructure(
        string $instanceId,
        string $destinationClassUri,
        ?string $aclMode,
        array &$result
    ): void {
        try {
            $sourceClass = $this->findSourceClassForDestination($instanceId, $destinationClassUri);
        } catch (Throwable $exception) {
            $this->recordAsyncCopyFailure($instanceId, $destinationClassUri, $exception, $result);

            return;
        }

        if ($sourceClass === null) {
            $exception = new RuntimeException(
                sprintf(
                    'Unable to find a source class for resource "%s" in the destination class hierarchy.',
                    $instanceId
                )
            );
            $this->recordAsyncCopyFailure($instanceId, $destinationClassUri, $exception, $result);

            return;
        }

        $this->copyAsyncGroup(
            [$instanceId],
            $sourceClass->getUri(),
            $destinationClassUri,
            $aclMode,
            [$instanceId],
            $result
        );
    }

    /**
     * @param string[] $ids
     * @param string[]|null $selectedInstanceUris Null means copy the full class tree.
     * @param array{succeeded:int,failures:array<int,array{id:string,message:string}>} $result
     */
    private function copyAsyncGroup(
        array $ids,
        string $sourceClassUri,
        string $destinationClassUri,
        ?string $aclMode,
        ?array $selectedInstanceUris,
        array &$result
    ): void {
        $copiedIds = [];
        try {
            $options = $selectedInstanceUris !== null
                ? [
                    ResourceTransferCommand::OPTION_SELECTED_INSTANCE_URIS => $selectedInstanceUris,
                    ResourceTransferCommand::OPTION_INSTANCE_COPY_CALLBACK => static function (string $id) use (
                        &$copiedIds,
                        &$result
                    ): void {
                        if (isset($copiedIds[$id])) {
                            return;
                        }

                        $copiedIds[$id] = true;
                        $result['succeeded']++;
                    },
                ]
                : [];
            $this->resourceTransfer->transfer(new ResourceTransferCommand(
                $sourceClassUri,
                $destinationClassUri,
                $aclMode,
                ResourceTransferCommand::TRANSFER_MODE_COPY,
                $options
            ));
            if ($selectedInstanceUris === null) {
                $result['succeeded'] += count($ids);
            }
        } catch (Throwable $exception) {
            foreach ($ids as $id) {
                if (!isset($copiedIds[$id])) {
                    $this->recordAsyncCopyFailure($id, $destinationClassUri, $exception, $result);
                }
            }
        }
    }

    /**
     * Log and retain a failed resource copy for the queued task report.
     *
     * @param array{succeeded:int,failures:array<int,array{id:string,message:string}>} $result
     */
    private function recordAsyncCopyFailure(
        string $resourceUri,
        string $destinationClassUri,
        Throwable $exception,
        array &$result
    ): void {
        $this->logAsyncCopyFailure($resourceUri, $destinationClassUri, $exception);
        $result['failures'][] = ['id' => $resourceUri, 'message' => $exception->getMessage()];
    }

    private function logAsyncCopyFailure(string $sourceUri, string $destinationClassUri, Throwable $exception): void
    {
        $this->logger->error(
            'Error copying resource {uri} to {destination}: {message}',
            [
                'uri' => $sourceUri,
                'destination' => $destinationClassUri,
                'message' => $exception->getMessage(),
                'exception' => $exception,
            ]
        );
    }

    /**
     * Find the closest class that contains every selected instance.
     *
     * @param string[] $ids
     */
    private function findCommonSourceClass(array $ids): ?\core_kernel_classes_Class
    {
        $resourceTypes = [];
        foreach (array_unique(array_map('strval', $ids)) as $id) {
            $types = $this->getResourceTypes($id);
            if ($types === null) {
                return null;
            }
            $resourceTypes[] = $types;
        }

        $candidateAncestors = $this->getClassAndAncestors($resourceTypes[0][0]);
        foreach ($candidateAncestors as $candidate) {
            if ($this->isCommonAncestorOfResourceTypes($candidate, $resourceTypes)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Check whether a class is an ancestor of every selected resource type.
     *
     * @param \core_kernel_classes_Class[][] $resourceTypes
     */
    private function isCommonAncestorOfResourceTypes(\core_kernel_classes_Class $candidate, array $resourceTypes): bool
    {
        foreach ($resourceTypes as $types) {
            foreach ($types as $type) {
                if ($type->equals($candidate) || $type->isSubClassOf($candidate)) {
                    continue;
                }

                return false;
            }
        }

        return true;
    }

    /**
     * @return \core_kernel_classes_Class[]|null
     */
    private function getResourceTypes(string $resourceUri): ?array
    {
        try {
            $resource = $this->ontology->getResource($resourceUri);
            if ($resource->isClass()) {
                return null;
            }

            $types = array_values($resource->getTypes());

            return $types === [] ? null : $types;
        } catch (Throwable) {
            return null;
        }
    }

    private function findSourceClassForDestination(
        string $instanceId,
        string $destinationClassUri
    ): ?\core_kernel_classes_Class {
        $resourceTypes = $this->getResourceTypes($instanceId);
        if ($resourceTypes === null) {
            return null;
        }

        $destinationAncestors = $this->getClassAndAncestors($this->ontology->getClass($destinationClassUri));
        $destinationAncestorUris = array_fill_keys(
            array_map(static fn (\core_kernel_classes_Class $class): string => $class->getUri(), $destinationAncestors),
            true
        );

        foreach ($this->getClassAndAncestors($resourceTypes[0]) as $candidate) {
            if (!isset($destinationAncestorUris[$candidate->getUri()])) {
                continue;
            }

            foreach ($resourceTypes as $type) {
                if (!$type->equals($candidate) && !$type->isSubClassOf($candidate)) {
                    continue 2;
                }
            }

            return $candidate;
        }

        return null;
    }

    /**
     * @return core_kernel_classes_Class[]
     */
    private function getClassAndAncestors(\core_kernel_classes_Class $class, array &$visited = []): array
    {
        $classes = [];
        $queue = [$class];
        while ($queue !== []) {
            $candidate = array_shift($queue);
            $classUri = $candidate->getUri();
            if (isset($visited[$classUri])) {
                continue;
            }
            $visited[$classUri] = true;
            $classes[] = $candidate;

            foreach ($candidate->getParentClasses() as $parentClass) {
                if (!isset($visited[$parentClass->getUri()])) {
                    $queue[] = $parentClass;
                }
            }
        }

        return $classes;
    }

    private function copyInstance(string $id, string $destinationClassUri, ?string $aclMode): void
    {
        if ($this->ontology->getResource($id)->isClass()) {
            throw new RuntimeException(
                sprintf('%s (uri: %s)', self::MESSAGE_CLASS_NOT_COPYABLE, $id)
            );
        }

        $this->resourceTransfer->transfer(
            new ResourceTransferCommand(
                $id,
                $destinationClassUri,
                $aclMode,
                ResourceTransferCommand::TRANSFER_MODE_COPY
            )
        );
    }
}
